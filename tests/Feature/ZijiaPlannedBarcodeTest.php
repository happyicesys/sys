<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use App\Models\Vend;
use App\Models\ZijiaLibrarySku;
use App\Models\ZijiaSkuApplication;
use App\Services\CardSettlement\CardSettlementHealthCheck;
use App\Services\SmartFreezer\FreezerRecognitionService;
use App\Services\SmartFreezer\Zijia\ZijiaBarcodeSync;
use App\Services\SmartFreezer\Zijia\ZijiaPlannedBarcode;
use App\Services\SmartFreezer\Zijia\ZijiaSkuApplicationService;
use App\Services\SmartFreezer\Zijia\ZijiaSkuLinks;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Barcode first in mark1 (Brian, 2026-11-29). Zijia's library never carries the 商品编码 staff type in the portal, so
 * "Italian Coffee Tiramisu Eclair" (mark1 E-02) never met their "Italian Tiramisu Eclair". A barcode chosen in mark1
 * and typed in the portal links the product by that exact code once Zijia approves it; the name is the fallback.
 */
class ZijiaPlannedBarcodeTest extends TestCase
{
    use RefreshDatabase;

    private Vend $freezer;

    /** @var list<array<string, mixed>> Zijia's library, as the live API lists it */
    private array $library = [];

    private bool $libraryDown = false;

    protected function setUp(): void
    {
        parent::setUp();
        config(['smart_freezer.zijia.algorithm.base_url' => 'https://algo.test', 'smart_freezer.zijia.algorithm.app_id' => 'app-1']);
        $this->freezer = Vend::create(['code' => 50001, 'machine_type' => Vend::MACHINE_TYPE_SMART_FREEZER, 'is_active' => 1, 'operator_id' => 1]);
        Http::fake(['algo.test/*' => fn ($request) => $this->answer($request->data())]);
    }

    private function answer(array $data)
    {
        if ($this->libraryDown) {
            return Http::response('down', 503);
        }
        $rows = array_values(array_filter($this->library, fn ($s) => (! isset($data['skuName']) || str_contains(mb_strtolower($s['skuName']), mb_strtolower($data['skuName'])))
            && (! isset($data['productCode']) || str_starts_with($s['productCode'], $data['productCode']))));
        $size = (int) ($data['pageSize'] ?? 50);
        $current = (int) ($data['current'] ?? 1);

        return Http::response([
            'list' => array_slice($rows, ($current - 1) * $size, $size),
            'totalCount' => count($rows),
            'totalPage' => (int) ceil(count($rows) / $size),
            'currentPage' => $current,
        ]);
    }

    private function registered(string $name, string $code): void
    {
        static $next = 1795800000000000;
        $this->library[] = ['skuName' => $name, 'productCode' => $code, 'sysSkuId' => $next++, 'spec' => '1克', 'updatedTime' => '2026-11-28 09:51:40'];
    }

    private function onFreezer(string $name, string $code, ?string $barcode = null): Product
    {
        $product = Product::forceCreate(['code' => $code, 'name' => $name, 'operator_id' => 1, 'barcode' => $barcode]);
        $channel = 11 + (int) DB::table('vend_channels')->where('vend_id', $this->freezer->id)->count();
        DB::table('vend_channels')->insert(['vend_id' => $this->freezer->id, 'code' => $channel, 'product_id' => $product->id, 'amount' => 100, 'is_active' => true]);

        return $product;
    }

    private function plan(Product $product, string $code): void
    {
        app(ZijiaPlannedBarcode::class)->set($product, $code);
    }

    private function user(array $permissions): User
    {
        $user = User::factory()->create(['operator_id' => 1]);
        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'web');
            $user->givePermissionTo($permission);
        }

        return $user;
    }

    public function test_the_e02_case_links_by_barcode_although_the_names_differ(): void
    {
        $eclair = $this->onFreezer('Italian Coffee Tiramisu Eclair', 'E-02');
        $this->plan($eclair, '2026112801');
        $this->registered('Italian Tiramisu Eclair', '2026112801');

        app(ZijiaBarcodeSync::class)->run();

        $this->assertSame('2026112801', $eclair->fresh()->barcode);
        $this->assertContains('2026112801', app(FreezerRecognitionService::class)->candidateCodes($this->freezer));
        $this->assertDatabaseHas('user_logs', ['auditable_type' => Product::class, 'auditable_id' => $eclair->id, 'source' => 'zijia-sync']);
        $this->assertSame([], app(ZijiaSkuLinks::class)->coverage()[$this->freezer->id]['missing']);
    }

    public function test_a_planned_barcode_never_reaches_the_ai_before_zijia_lists_it(): void
    {
        $eclair = $this->onFreezer('Italian Coffee Tiramisu Eclair', 'E-02');
        $this->plan($eclair, '2026112901');

        app(ZijiaBarcodeSync::class)->run();

        // An sn their library does not know makes Zijia reject the whole sale.
        $this->assertNull($eclair->fresh()->barcode);
        $this->assertSame([], app(FreezerRecognitionService::class)->candidateCodes($this->freezer));
        $missing = app(ZijiaSkuLinks::class)->coverage()[$this->freezer->id]['missing'][0];
        $this->assertSame(ZijiaSkuLinks::REASON_WAITING_FOR_ZIJIA, $missing['reason']);
        $this->assertSame('2026112901', $missing['planned_barcode']);
        $this->assertSame(ZijiaBarcodeSync::OUTCOME_WAITING_FOR_ZIJIA, app(ZijiaBarcodeSync::class)->lastResults()[$eclair->id]['outcome']);

        $section = collect(app(CardSettlementHealthCheck::class)->run())->firstWhere('key', 'freezer_no_barcode');
        $this->assertStringContainsString('waiting for the service provider to approve barcode 2026112901', $section['items'][0]['text']);
    }

    public function test_barcode_first_then_the_name_when_zijia_does_not_list_the_barcode(): void
    {
        // Registered in the portal under another barcode (typed differently there): the exact name still links it.
        $bar = $this->onFreezer('Kit Kat Eclair', 'E-06');
        $this->plan($bar, '2026112999');
        $this->registered('Kit Kat Eclair', '2026112806');

        app(ZijiaBarcodeSync::class)->run();

        $this->assertSame('2026112806', $bar->fresh()->barcode);
    }

    public function test_a_planned_barcode_is_used_before_a_name_that_points_elsewhere(): void
    {
        $bar = $this->onFreezer('Lychee Rose Eclair', 'E-03');
        $this->plan($bar, '2026112802');
        $this->registered('Lychee Rose Eclair', '2026112777'); // an older registration with the same name
        $this->registered('Lychee Rose Eclair v2', '2026112802');

        app(ZijiaBarcodeSync::class)->run();

        $this->assertSame('2026112802', $bar->fresh()->barcode);
    }

    public function test_a_product_on_no_freezer_yet_is_linked_by_its_planned_barcode_too(): void
    {
        $product = Product::forceCreate(['code' => 'E-09', 'name' => 'Citron Yuzu Eclair (new)', 'operator_id' => 1]);
        $this->onFreezer('Something else', 'X-01', '2026110001');
        $this->registered('Something else', '2026110001');
        $this->plan($product, '2026112809');
        $this->registered('Citron Yuzu Eclair', '2026112809');

        app(ZijiaBarcodeSync::class)->run();

        $this->assertSame('2026112809', $product->fresh()->barcode);
    }

    public function test_a_planned_barcode_another_product_already_carries_is_left_for_a_person(): void
    {
        $other = $this->onFreezer('Old Eclair', 'E-90', '2026112801');
        $eclair = $this->onFreezer('Italian Coffee Tiramisu Eclair', 'E-02');
        // Set straight in the DB: the form itself refuses a code another product holds.
        $eclair->forceFill(['zijia_planned_barcode' => '2026112801'])->save();
        $this->registered('Italian Tiramisu Eclair', '2026112801');

        app(ZijiaBarcodeSync::class)->run();

        $this->assertNull($eclair->fresh()->barcode);
        $this->assertSame('2026112801', $other->fresh()->barcode);
        $this->assertSame(ZijiaBarcodeSync::OUTCOME_PLANNED_TAKEN, app(ZijiaBarcodeSync::class)->lastResults()[$eclair->id]['outcome']);
    }

    public function test_generate_takes_todays_next_code_no_one_holds_in_mark1_or_at_zijia(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 29)->setTime(10, 0));
        Product::forceCreate(['code' => 'A', 'name' => 'A', 'operator_id' => 1, 'barcode' => '2026112901']);
        ZijiaLibrarySku::query()->create(['sys_sku_id' => '1795900000000001', 'product_code' => '2026112902', 'sku_name' => 'x', 'name_key' => 'x']);
        $this->registered('Someone else\'s product', '2026112903'); // only in their live library
        ZijiaSkuApplication::query()->forceCreate(['product_id' => 1, 'application_no' => '1', 'status' => 'draft', 'source' => 'mark1', 'product_code' => '2026112904']);
        $product = $this->onFreezer('Pistachio Kunafa Eclair', 'E-07');

        $code = app(ZijiaPlannedBarcode::class)->generate($product);

        $this->assertSame('2026112905', $code);
        $this->assertSame('2026112905', $product->fresh()->zijia_planned_barcode);
        $this->assertNull($product->fresh()->barcode);
        $this->assertNotNull($product->fresh()->zijia_planned_barcode_at);
    }

    public function test_generate_refuses_when_their_library_does_not_answer(): void
    {
        $this->libraryDown = true;
        $product = $this->onFreezer('Pistachio Kunafa Eclair', 'E-07');

        $this->expectException(DomainException::class);
        app(ZijiaPlannedBarcode::class)->generate($product);
    }

    public function test_set_refuses_a_product_with_a_barcode_a_bad_code_and_a_code_another_product_holds(): void
    {
        $service = app(ZijiaPlannedBarcode::class);
        $linked = $this->onFreezer('Linked', 'E-01', '2026110301');
        $other = $this->onFreezer('Other', 'E-05');
        $service->set($other, '2026112804');
        $free = $this->onFreezer('Free', 'E-08');

        foreach ([[$linked, '2026112999'], [$free, 'E 08!'], [$free, '2026112804'], [$free, '2026110301']] as [$product, $code]) {
            try {
                $service->set($product, $code);
                $this->fail("{$product->code} took {$code}");
            } catch (DomainException) {
                $this->assertNotSame($code, $product->fresh()->zijia_planned_barcode);
            }
        }

        $service->set($other, null);
        $this->assertNull($other->fresh()->zijia_planned_barcode);
        $this->assertNull($other->fresh()->zijia_planned_barcode_at);
    }

    public function test_the_product_page_shows_it_and_a_new_draft_starts_with_it(): void
    {
        $product = $this->onFreezer('Italian Coffee Tiramisu Eclair', 'E-02');
        $this->plan($product, '2026112801');

        $data = app(ZijiaSkuApplicationService::class)->pageData($product->fresh());

        $this->assertSame('2026112801', $data['planned_barcode']);
        $this->assertSame('2026112801', $data['defaults']['product_code']);
    }

    /** Brian, 2026-12-03: created in their portal, its code keyed in here, pulled at once. */
    public function test_a_code_keyed_in_is_linked_at_once_and_says_what_it_is(): void
    {
        $product = Product::forceCreate(['code' => 'EZ-101', 'name' => 'Rokka Vanilla Cone', 'operator_id' => 1]);
        $this->registered('Rokka Vanilla Cone（65g）', '8859003200342');
        $this->actingAs($this->user(['read products', 'update products']))
            ->post("/products/{$product->id}/provider-barcode", ['action' => 'set', 'code' => '8859003200342'])
            ->assertSessionHasNoErrors()->assertSessionHas('success', 'Linked to the service provider\'s "Rokka Vanilla Cone（65g）" (8859003200342).');
        $this->assertSame('8859003200342', $product->fresh()->barcode);
        $this->assertTrue(ZijiaSkuApplication::query()->where('product_id', $product->id)->where('source', 'vms4')->exists(), 'details pulled');
    }

    public function test_a_code_zijia_does_not_list_waits_and_is_not_put_on_the_product(): void
    {
        $product = Product::forceCreate(['code' => 'EZ-102', 'name' => 'Rokka', 'operator_id' => 1]);
        $this->actingAs($this->user(['read products', 'update products']))
            ->post("/products/{$product->id}/provider-barcode", ['action' => 'set', 'code' => '2026120399'])->assertSessionHasNoErrors();
        $this->assertNull($product->fresh()->barcode);
        $this->assertSame('2026120399', $product->fresh()->zijia_planned_barcode);
    }

    public function test_the_endpoint_needs_update_products_and_reports_a_refusal(): void
    {
        $product = $this->onFreezer('Italian Coffee Tiramisu Eclair', 'E-02');
        $reader = $this->user(['read products']);
        $this->actingAs($reader)->post("/products/{$product->id}/provider-barcode", ['action' => 'set', 'code' => '2026112801'])->assertForbidden();

        $editor = $this->user(['read products', 'update products']);
        $this->actingAs($editor)->post("/products/{$product->id}/provider-barcode", ['action' => 'set', 'code' => '2026112801'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('2026112801', $product->fresh()->zijia_planned_barcode);
        $this->assertDatabaseHas('user_logs', ['auditable_type' => Product::class, 'auditable_id' => $product->id, 'user_id' => $editor->id]);

        $this->actingAs($editor)->post("/products/{$product->id}/provider-barcode", ['action' => 'set', 'code' => 'bad code!'])
            ->assertSessionHasErrors('planned_barcode');

        $this->actingAs($editor)->post("/products/{$product->id}/provider-barcode", ['action' => 'set', 'code' => ''])
            ->assertSessionHasNoErrors();
        $this->assertNull($product->fresh()->zijia_planned_barcode);
    }
}
