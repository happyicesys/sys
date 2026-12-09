<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductMapping;
use App\Models\ProductMappingItem;
use App\Models\User;
use App\Models\Vend;
use App\Models\ZijiaSkuApplication;
use App\Services\ProductMapping\FreezerAiTrainingStatus as Status;
use App\Services\SmartFreezer\Zijia\ZijiaLibraryImport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * The freezer Product Mapping says which mapped SKU the AI cannot recognise yet (Brian, 2026-12-07: "if that SKU
 * haven't been trained … haven't submitted the application or cannot be found within the portal … put in a badge or a
 * prompt").
 */
class ProductMappingAiTrainingStatusTest extends TestCase
{
    use RefreshDatabase;

    private int $appNo = 1000;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('operators')->insertOrIgnore([
            'id' => 1, 'code' => 'HIPL', 'name' => 'HIPL', 'country_id' => 1,
            'timezone' => 'Asia/Singapore', 'is_active' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function product(string $code, array $attributes = []): Product
    {
        return Product::forceCreate($attributes + [
            'code' => $code, 'name' => "Product {$code}", 'operator_id' => 1, 'is_active' => true, 'is_inventory' => true,
        ]);
    }

    private function application(Product $product, array $attributes): ZijiaSkuApplication
    {
        return ZijiaSkuApplication::forceCreate($attributes + [
            'product_id' => $product->id, 'application_no' => (string) $this->appNo++,
            'sku_name' => $product->name, 'source' => ZijiaSkuApplication::SOURCE_MARK1,
        ]);
    }

    private function mapping(string $type = Vend::MACHINE_TYPE_SMART_FREEZER): ProductMapping
    {
        return ProductMapping::forceCreate([
            'name' => 'Mapping '.$type, 'operator_id' => 1, 'is_active' => true,
            'machine_type' => $type, 'is_smart' => $type === Vend::MACHINE_TYPE_SMART_FREEZER,
        ]);
    }

    private function item(ProductMapping $mapping, Product $product, string $code): void
    {
        ProductMappingItem::forceCreate(['product_mapping_id' => $mapping->id, 'product_id' => $product->id, 'channel_code' => $code]);
    }

    public function test_each_untrained_state_is_told_apart(): void
    {
        $trained = $this->product('CC-01', ['barcode' => '9726436016148']);
        $gone = $this->product('CC-02', ['barcode' => '111']);
        Cache::forever('zijia-barcode-sync:import-results', [
            $gone->id => ['outcome' => ZijiaLibraryImport::OUTCOME_NOT_IN_LIBRARY],
            $trained->id => ['outcome' => 'imported'],
        ]);
        $none = $this->product('EZ-101');
        $planned = $this->product('E-02', ['zijia_planned_barcode' => '2026112801']);
        $draft = $this->product('EZ-102');
        $this->application($draft, ['status' => ZijiaSkuApplication::STATUS_DRAFT]);
        $waiting = $this->product('EZ-103');
        $this->application($waiting, ['status' => ZijiaSkuApplication::STATUS_SUBMITTED, 'submitted_at' => now()]);
        $declined = $this->product('EZ-104');
        $this->application($declined, ['status' => ZijiaSkuApplication::STATUS_REJECTED, 'submitted_at' => now()]);
        $error = $this->product('EZ-105');
        $this->application($error, ['status' => ZijiaSkuApplication::STATUS_FAILED]);
        $noAnswer = $this->product('EZ-106');
        $this->application($noAnswer, [
            'status' => ZijiaSkuApplication::STATUS_DRAFT, 'submitted_at' => now()->subHour(), 'last_error' => 'cURL error 28',
        ]);
        // The newest application decides: declined once, sent again and now waiting.
        $resent = $this->product('EZ-107');
        $this->application($resent, ['status' => ZijiaSkuApplication::STATUS_REJECTED, 'submitted_at' => now()->subDay()]);
        $this->application($resent, ['status' => ZijiaSkuApplication::STATUS_SUBMITTED, 'submitted_at' => now()]);

        $states = app(Status::class)->states([
            $trained->id, $gone->id, $none->id, $planned->id, $draft->id, $waiting->id, $declined->id, $error->id,
            $noAnswer->id, $resent->id,
        ]);

        $expected = [
            $trained->id => Status::TRAINED,
            $gone->id => Status::NOT_ON_LIST,
            $none->id => Status::NONE,
            $planned->id => Status::WAITING,
            $draft->id => Status::DRAFT,
            $waiting->id => Status::WAITING,
            $declined->id => Status::DECLINED,
            $error->id => Status::ERROR,
            $noAnswer->id => Status::NO_ANSWER,
            $resent->id => Status::WAITING,
        ];
        ksort($expected);
        ksort($states);
        $this->assertSame($expected, $states);
    }

    public function test_the_freezer_mapping_lists_its_untrained_products_and_flags_picker_options(): void
    {
        $mapping = $this->mapping();
        $trained = $this->product('CC-01', ['barcode' => '9726436016148']);
        $untrained = $this->product('EZ-101');
        $notMapped = $this->product('EZ-102');
        $this->item($mapping, $trained, '11');
        $this->item($mapping, $untrained, '41');
        $this->item($mapping, $untrained, '42');

        $out = app(Status::class)->forMapping($mapping, [$trained->id, $untrained->id, $notMapped->id]);

        $this->assertCount(1, $out['items']);
        $this->assertSame('EZ-101', $out['items'][0]['code']);
        $this->assertSame(['41', '42'], $out['items'][0]['channel_codes']);
        $this->assertSame(Status::NONE, $out['items'][0]['state']);
        $this->assertSame([$untrained->id => Status::NONE, $notMapped->id => Status::NONE], $out['states']);
    }

    public function test_vending_and_chiller_mappings_get_nothing(): void
    {
        foreach ([Vend::MACHINE_TYPE_VENDING_MACHINE, Vend::MACHINE_TYPE_SMART_CHILLER] as $type) {
            $mapping = $this->mapping($type);
            $product = $this->product('X-'.$type);
            $this->item($mapping, $product, '11');

            $this->assertSame(['items' => [], 'states' => []], app(Status::class)->forMapping($mapping, [$product->id]));
        }
    }

    public function test_the_edit_page_carries_it(): void
    {
        $mapping = $this->mapping();
        $this->item($mapping, $this->product('EZ-101'), '41');
        $user = User::factory()->create(['operator_id' => 1]);
        Permission::findOrCreate('read product-mappings', 'web');
        $user->givePermissionTo('read product-mappings');

        $this->actingAs($user)->get("/product-mappings/{$mapping->id}/edit")->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('aiTraining.items.0.code', 'EZ-101')
                ->where('aiTraining.items.0.state', Status::NONE));
    }
}
