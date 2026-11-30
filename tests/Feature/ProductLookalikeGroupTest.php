<?php

namespace Tests\Feature;

use App\Jobs\SuggestLookalikeGroups;
use App\Models\Product;
use App\Models\ProductLookalikeGroup;
use App\Models\ProductMapping;
use App\Models\ProductMappingItem;
use App\Models\User;
use App\Models\ZijiaSkuApplication;
use App\Services\SmartFreezer\LookalikeGroups;
use App\Services\SmartFreezer\LookalikeSuggester;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Look-alike groups (Brian, 2026-11-29): Zijia's modelling team warned that Kit Kat / Pistachio Kunafa eclair (and
 * Citron Yuzu / White Chocolate Velvet) look the same to a freezer camera. Products are grouped on Products →
 * Look-alike Groups; the freezer basket editor warns when two members share a basket or sit in neighbouring baskets.
 */
class ProductLookalikeGroupTest extends TestCase
{
    use RefreshDatabase;

    private function editor(): User
    {
        $user = User::factory()->create();
        foreach (['read products', 'update products', 'read product-mappings'] as $p) {
            Permission::findOrCreate($p, 'web');
            $user->givePermissionTo($p);
        }

        return $user;
    }

    private function eclairs(): array
    {
        return [
            Product::create(['code' => 'E-06', 'name' => 'Kit Kat Eclair', 'is_active' => true]),
            Product::create(['code' => 'E-07', 'name' => 'Pistachio Kunafa Eclair', 'is_active' => true]),
            Product::create(['code' => 'E-05', 'name' => 'Hazelnut Pralines Eclair', 'is_active' => true]),
        ];
    }

    public function test_a_group_holds_any_number_of_products_and_goes_when_emptied(): void
    {
        [$kitkat, $pistachio, $hazelnut] = $this->eclairs();
        $user = $this->editor();

        $this->actingAs($user)->get('/products/lookalike-groups')->assertOk()
            ->assertInertia(fn ($page) => $page->component('Product/LookalikeGroups')->where('groups', [])->where('canEdit', true));

        // A group needs two products.
        $this->actingAs($user)->postJson('/products/lookalike-groups', ['name' => 'Eclair', 'product_ids' => [$kitkat->id]])
            ->assertStatus(422);

        $answer = $this->actingAs($user)->postJson('/products/lookalike-groups', [
            'name' => '  Eclair,   gold box ', 'product_ids' => [$kitkat->id, $pistachio->id],
        ])->assertOk()->json();
        $groupId = $answer['groups'][0]['id'];
        $this->assertSame('Eclair, gold box', ProductLookalikeGroup::find($groupId)->name);

        $answer = $this->actingAs($user)->postJson("/products/lookalike-groups/{$groupId}/members", ['product_ids' => [$hazelnut->id]])
            ->assertOk()->json();
        $this->assertSame(['E-05', 'E-06', 'E-07'], array_column($answer['groups'][0]['products'], 'code'));

        // A taken name is refused, never merged silently.
        $other = Product::create(['code' => 'E-09', 'name' => 'White Chocolate Velvet Eclair', 'is_active' => true]);
        $yuzu = Product::create(['code' => 'E-10', 'name' => 'Citron Yuzu Eclair', 'is_active' => true]);
        $this->actingAs($user)->postJson('/products/lookalike-groups', ['name' => 'Eclair, gold box', 'product_ids' => [$other->id, $yuzu->id]])
            ->assertStatus(422);

        // The search shows where a product sits now, so the page can ask before a move.
        $hit = $this->actingAs($user)->getJson('/products/lookalike-groups/search?q=Kit')->assertOk()->json('products.0');
        $this->assertSame(['E-06', 'Eclair, gold box'], [$hit['code'], $hit['group_name']]);

        // An inactive SKU is found too (a new one is grouped before it goes live), after the active ones.
        Product::create(['code' => 'E-11', 'name' => 'Kit Kat Eclair, new box', 'is_active' => false]);
        $hits = $this->actingAs($user)->getJson('/products/lookalike-groups/search?q=Kit')->assertOk()->json('products');
        $this->assertSame([['E-06', true], ['E-11', false]], array_map(fn ($h) => [$h['code'], $h['is_active']], $hits));

        // Product → Edit shows it read only.
        $this->actingAs($user)->get("/products/{$kitkat->id}/edit")->assertOk()
            ->assertInertia(fn ($page) => $page->where('lookalikeGroup.name', 'Eclair, gold box')->has('lookalikeGroup.others', 2));

        // Moving a member into another group; the last member out deletes the group.
        $this->actingAs($user)->postJson('/products/lookalike-groups', ['name' => 'Velvet', 'product_ids' => [$other->id, $yuzu->id]])->assertOk();
        $velvet = ProductLookalikeGroup::where('name', 'Velvet')->first();
        $this->actingAs($user)->postJson("/products/lookalike-groups/{$velvet->id}/members", ['product_ids' => [$hazelnut->id]])->assertOk();
        $this->assertSame($velvet->id, $hazelnut->fresh()->lookalike_group_id);

        $this->actingAs($user)->deleteJson("/products/lookalike-groups/{$groupId}/members/{$kitkat->id}")->assertOk();
        $this->actingAs($user)->deleteJson("/products/lookalike-groups/{$groupId}/members/{$pistachio->id}")->assertOk();
        $this->assertNull(ProductLookalikeGroup::find($groupId));

        $this->actingAs($user)->deleteJson("/products/lookalike-groups/{$velvet->id}")->assertOk()->assertJsonPath('groups', []);
        $this->assertSame(0, ProductLookalikeGroup::count());
        $this->assertNull($yuzu->fresh()->lookalike_group_id);
    }

    public function test_only_update_products_may_group(): void
    {
        [$kitkat, $pistachio] = $this->eclairs();
        $reader = User::factory()->create();
        Permission::findOrCreate('read products', 'web');
        $reader->givePermissionTo('read products');

        $this->actingAs($reader)->get('/products/lookalike-groups')->assertOk()
            ->assertInertia(fn ($page) => $page->where('canEdit', false)->where('canSuggest', false));
        $this->actingAs($reader)->postJson('/products/lookalike-groups', ['name' => 'Eclair', 'product_ids' => [$kitkat->id, $pistachio->id]])
            ->assertForbidden();
        $this->assertSame(0, ProductLookalikeGroup::count());
    }

    public function test_the_tab_lists_freezer_mappings_where_members_sit_too_close(): void
    {
        [$kitkat, $pistachio, $hazelnut] = $this->eclairs();
        $groups = app(LookalikeGroups::class);
        $groups->create('Eclair', [$kitkat->id, $pistachio->id, $hazelnut->id], null);
        $this->withPhoto($kitkat);

        $bad = ProductMapping::create(['name' => 'SF eclairs', 'is_active' => true, 'is_smart' => true, 'machine_type' => 'smart_freezer']);
        ProductMappingItem::create(['product_mapping_id' => $bad->id, 'channel_code' => '11', 'product_id' => $kitkat->id]);
        ProductMappingItem::create(['product_mapping_id' => $bad->id, 'channel_code' => '12', 'product_id' => $pistachio->id]);
        $near = ProductMapping::create(['name' => 'SF apart', 'is_active' => true, 'is_smart' => true, 'machine_type' => 'smart_freezer']);
        ProductMappingItem::create(['product_mapping_id' => $near->id, 'channel_code' => '21', 'product_id' => $kitkat->id]);
        ProductMappingItem::create(['product_mapping_id' => $near->id, 'channel_code' => '51', 'product_id' => $hazelnut->id]);
        $fine = ProductMapping::create(['name' => 'SF fine', 'is_active' => true, 'is_smart' => true, 'machine_type' => 'smart_freezer']);
        ProductMappingItem::create(['product_mapping_id' => $fine->id, 'channel_code' => '11', 'product_id' => $kitkat->id]);
        ProductMappingItem::create(['product_mapping_id' => $fine->id, 'channel_code' => '61', 'product_id' => $pistachio->id]);
        $retired = ProductMapping::create(['name' => 'SF old', 'is_active' => false, 'is_smart' => true, 'machine_type' => 'smart_freezer']);
        ProductMappingItem::create(['product_mapping_id' => $retired->id, 'channel_code' => '11', 'product_id' => $kitkat->id]);
        ProductMappingItem::create(['product_mapping_id' => $retired->id, 'channel_code' => '12', 'product_id' => $pistachio->id]);

        $group = $this->actingAs($this->editor())->get('/products/lookalike-groups')->assertOk()->viewData('page')['props']['groups'][0];

        $this->assertSame('https://space.test/'.$kitkat->id.'/top.png', $group['products'][1]['photo_url'], 'the top-down training photo');
        $this->assertSame([['SF eclairs', 'same_basket'], ['SF apart', 'next_basket']],
            array_map(fn ($c) => [$c['mapping_name'], $c['worst']], $group['clashes']));
        $this->assertSame(['level' => 'same_basket', 'a' => ['code' => '11', 'product' => 'E-06'], 'b' => ['code' => '12', 'product' => 'E-07']],
            $group['clashes'][0]['pairs'][0]);
    }

    public function test_conflicts_red_in_one_basket_amber_next_door_nothing_far_away(): void
    {
        [$kitkat, $pistachio, $hazelnut] = $this->eclairs();
        $groups = app(LookalikeGroups::class);
        $groups->create('Eclair', [$kitkat->id, $pistachio->id, $hazelnut->id], null);
        $other = Product::create(['code' => 'U-01', 'name' => 'Cornetto', 'is_active' => true]);

        // 1-2-3 down the left, 4-5-6 down the right.
        $this->assertSame(LookalikeGroups::SAME_BASKET, LookalikeGroups::level(1, 1));
        $this->assertSame(LookalikeGroups::NEXT_BASKET, LookalikeGroups::level(2, 5));
        $this->assertSame(LookalikeGroups::NEXT_BASKET, LookalikeGroups::level(3, 2));
        $this->assertNull(LookalikeGroups::level(1, 6));
        $this->assertNull(LookalikeGroups::level(1, 5));

        $items = [
            ['channel_code' => '11', 'product_id' => $kitkat->id],
            ['channel_code' => '12', 'product_id' => $pistachio->id], // same basket as Kit Kat
            ['channel_code' => '21', 'product_id' => $other->id],
            ['channel_code' => '41', 'product_id' => $hazelnut->id],  // next to basket 1
            ['channel_code' => '61', 'product_id' => $kitkat->id],    // the same SKU twice is no conflict
        ];
        $found = array_map(fn ($c) => [$c['level'], $c['a']['code'], $c['b']['code']], $groups->conflicts($items));

        $this->assertSame([
            ['same_basket', '11', '12'],
            ['next_basket', '11', '41'],
            ['next_basket', '12', '41'],
        ], $found);
    }

    public function test_the_freezer_basket_editor_gets_the_groups_a_vending_mapping_does_not(): void
    {
        [$kitkat, $pistachio] = $this->eclairs();
        $groups = app(LookalikeGroups::class);
        $groups->create('Eclair', [$kitkat->id, $pistachio->id], null);
        $user = $this->editor();

        $freezer = ProductMapping::create(['name' => 'SF eclairs', 'is_active' => true, 'is_smart' => true, 'machine_type' => 'smart_freezer']);
        ProductMappingItem::create(['product_mapping_id' => $freezer->id, 'channel_code' => '11', 'product_id' => $kitkat->id]);
        $vending = ProductMapping::create(['name' => 'VM', 'is_active' => true, 'is_smart' => false, 'machine_type' => 'vending_machine']);

        $this->actingAs($user)->get("/product-mappings/{$freezer->id}/edit")->assertOk()
            ->assertInertia(fn ($page) => $page->where('lookalikeGroups.0.name', 'Eclair')->has('lookalikeGroups.0.products', 2));
        $this->actingAs($user)->get("/product-mappings/{$vending->id}/edit")->assertOk()
            ->assertInertia(fn ($page) => $page->where('lookalikeGroups', []));
    }

    private function withPhoto(Product $product): void
    {
        ZijiaSkuApplication::create([
            'product_id' => $product->id, 'application_no' => 'A'.$product->id, 'status' => ZijiaSkuApplication::STATUS_APPROVED,
            'source' => 'vms4', 'sku_name' => $product->name,
            'package_image_url' => "https://space.test/{$product->id}/pack.png",
            'model_pics' => ['high' => ["https://space.test/{$product->id}/top.png"], 'low' => [], 'horizontal' => []],
        ]);
    }

    private static function png(): string
    {
        $im = imagecreatetruecolor(1200, 800);
        imagefill($im, 0, 0, imagecolorallocate($im, 200, 160, 40));
        ob_start();
        imagepng($im);

        return ob_get_clean();
    }

    /** @return array{0: LookalikeSuggester, 1: \ArrayObject} */
    private function claude(array $answer): array
    {
        config(['services.anthropic.api_key' => 'test-key']);
        Http::fake(['space.test/*' => Http::response(self::png(), 200, ['Content-Type' => 'image/png'])]);
        $history = new \ArrayObject;
        $stack = HandlerStack::create(new MockHandler([new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
            'content' => [['type' => 'thinking', 'thinking' => '', 'signature' => 'sig'], ['type' => 'text', 'text' => json_encode($answer)]],
            'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 9000, 'output_tokens' => 300],
        ]))]));
        $stack->push(Middleware::history($history));

        return [new LookalikeSuggester(app(LookalikeGroups::class), new GuzzleClient(['handler' => $stack])), $history];
    }

    public function test_claude_sees_one_small_top_down_photo_per_product_and_only_suggests_what_is_new(): void
    {
        [$kitkat, $pistachio, $hazelnut] = $this->eclairs();
        $noPhoto = Product::create(['code' => 'E-99', 'name' => 'No photo yet', 'is_active' => true]);
        foreach ([$kitkat, $pistachio, $hazelnut] as $p) {
            $this->withPhoto($p);
        }
        // Hazelnut is not live yet: a new SKU is still compared (Zijia had flagged inactive eclairs).
        $hazelnut->update(['is_active' => false]);
        $groups = app(LookalikeGroups::class);
        $saved = $groups->create('Eclair, gold box', [$kitkat->id, $pistachio->id], null);

        [$suggester, $history] = $this->claude(['groups' => [
            // Repeats the saved group: dropped.
            ['name' => 'Eclair, gold box', 'codes' => ['E-06', 'E-07'], 'reason' => 'Same gold tray.'],
            // Adds Hazelnut to the saved group.
            ['name' => 'Eclair, gold box', 'codes' => ['E-06', 'E-07', 'E-05'], 'reason' => 'Same gold tray.'],
            // Unknown code and a group of one: dropped.
            ['name' => 'Ghost', 'codes' => ['E-05', 'ZZ-1'], 'reason' => 'x'],
        ]]);

        $suggested = $suggester->suggest();

        $this->assertCount(1, $suggested);
        $this->assertSame($saved->id, $suggested[0]['existing_group_id']);
        $this->assertSame(['E-05', 'E-06', 'E-07'], array_column($suggested[0]['products'], 'code'));

        $body = json_decode((string) $history[0]['request']->getBody(), true);
        $this->assertSame('claude-opus-5-5', $body['model']);
        $this->assertSame('default', $body['fallbacks']);
        $this->assertSame('json_schema', $body['output_config']['format']['type']);
        $content = $body['messages'][0]['content'];
        $this->assertStringContainsString('"Eclair, gold box": E-06, E-07', $content[0]['text']);
        $images = array_values(array_filter($content, fn ($b) => $b['type'] === 'image'));
        $this->assertCount(3, $images, 'one photo per product with a training photo; none for E-99');
        $size = getimagesizefromstring(base64_decode($images[0]['source']['data']));
        $this->assertSame(256, max($size[0], $size[1]), 'shrunk to what the freezer camera sees');
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/top.png'));
        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/pack.png'));
        $this->assertNotNull($noPhoto->id);
    }

    public function test_suggest_is_queued_admin_only_and_apply_saves_what_the_person_saw(): void
    {
        [$kitkat, $pistachio, $hazelnut] = $this->eclairs();
        config(['services.anthropic.api_key' => 'test-key']);
        Queue::fake();
        Cache::forget(SuggestLookalikeGroups::CACHE_KEY);

        $editor = $this->editor();
        $this->actingAs($editor)->postJson('/products/lookalike-groups/suggest')->assertForbidden();

        Permission::findOrCreate('admin-access products', 'web');
        $editor->givePermissionTo('admin-access products');
        $this->actingAs($editor)->postJson('/products/lookalike-groups/suggest')->assertOk()->assertJsonPath('status', 'running');
        $this->actingAs($editor)->postJson('/products/lookalike-groups/suggest')->assertOk();
        Queue::assertPushed(SuggestLookalikeGroups::class, 1); // a second press while running starts nothing

        $answer = $this->actingAs($editor)->postJson('/products/lookalike-groups/apply', [
            'name' => 'Eclair, gold box', 'product_ids' => [$kitkat->id, $pistachio->id, $hazelnut->id],
        ])->assertOk()->json();
        $this->assertSame(['E-05', 'E-06', 'E-07'], array_column($answer['groups'][0]['products'], 'code'));

        // The same name again makes a second group, never a silent merge.
        $other = Product::create(['code' => 'E-09', 'name' => 'White Chocolate Velvet Eclair', 'is_active' => true]);
        $yuzu = Product::create(['code' => 'E-10', 'name' => 'Citron Yuzu Eclair', 'is_active' => true]);
        $this->actingAs($editor)->postJson('/products/lookalike-groups/apply', [
            'name' => 'Eclair, gold box', 'product_ids' => [$other->id, $yuzu->id],
        ])->assertOk();
        $this->assertTrue(ProductLookalikeGroup::where('name', 'Eclair, gold box (2)')->exists());
    }
}
