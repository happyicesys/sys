<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use App\Models\ZijiaSkuApplication;
use App\Models\ZijiaSkuNotification;
use App\Services\SmartFreezer\Zijia\ZijiaSigner;
use App\Services\SmartFreezer\Zijia\ZijiaSkuApplicationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Product → Edit → Smart Freezer AI Training (2026-10-06): a product's modelling application to
 * Zijia (§5 sys.sku.sync.put), their approval callback (§7), and the log of every exchange.
 */
class ZijiaAiTrainingTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'app-secret-under-test';

    private User $user;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('filesystems.default'), ['url' => 'https://space.test']);
        // The product thumbnail a draft starts from is fetched and squared on the first save.
        Http::preventStrayRequests();
        $thumb = imagecreatetruecolor(300, 200);
        ob_start();
        imagejpeg($thumb);
        Http::fake(['cdn.test/*' => Http::response((string) ob_get_clean(), 200, ['Content-Type' => 'image/jpeg'])]);
        config(['smart_freezer.zijia.algorithm' => [
            'base_url' => 'https://algo.test', 'app_id' => '1789379222883159', 'app_secret' => self::SECRET,
            'model_ids' => [], 'notify_url' => null, 'auto_submit' => false, 'timeout' => 5,
            'callback_verification' => 'enforce', 'timezone' => 'Asia/Shanghai',
        ], 'smart_freezer.zijia.sku_callback_token' => 'sku-token']);

        $this->user = User::factory()->create(['name' => 'Ops One', 'operator_id' => 1]);
        foreach (['read products', 'update products'] as $p) {
            $this->user->givePermissionTo(Permission::findOrCreate($p, 'web'));
        }
        $this->product = Product::forceCreate([
            'code' => 'CC-02', 'name' => 'Basque Cheesecake - Chocolate', 'operator_id' => 1,
            'measurement_value' => 120, 'measurement_unit' => 'g',
        ]);
        $this->product->thumbnail()->create(['type' => 1, 'full_url' => 'https://cdn.test/sys/products/choc.png', 'local_url' => 'x']);
    }

    private function save(array $data): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->user)->post("/products/{$this->product->id}/ai-training", $data);
    }

    private function fullDraft(): ZijiaSkuApplication
    {
        $this->save([
            'sku_name' => 'Basque Cheesecake - Chocolate', 'spec' => '120克',
            'photos' => ['high' => [UploadedFile::fake()->image('top1.jpg', 40, 30), UploadedFile::fake()->image('top2.jpg', 30, 40)]],
        ])->assertSessionHasNoErrors();

        // A draft from a product that already has a code; nobody types one (Brian, 2026-12-03).
        return tap(ZijiaSkuApplication::sole())->update(['product_code' => '0726436016209']);
    }

    public function test_a_product_code_posted_with_a_draft_is_ignored(): void
    {
        $app = $this->fullDraft();
        $this->save(['product_code' => '999999'])->assertSessionHasNoErrors();
        $this->assertSame('0726436016209', $app->fresh()->product_code);
    }

    public function test_the_section_starts_from_what_mark1_knows_about_the_product(): void
    {
        $this->actingAs($this->user)->get("/products/{$this->product->id}/edit")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('aiTraining.application', null)
                ->where('aiTraining.defaults.sku_name', 'Basque Cheesecake - Chocolate')
                ->where('aiTraining.defaults.spec', '120克')
                // Never the product thumbnail (Brian, 2026-12-08): the first top-view photo is the package photo.
                ->where('aiTraining.defaults.package_image_url', null)
                ->where('aiTraining.defaults.brand_name', '其他/其他')
                ->where('aiTraining.defaults.category', 99)
                ->where('aiTraining.defaults.package_type', 99)
                ->has('aiTraining.categoryOptions')
                ->has('aiTraining.packageTypeOptions'));
    }

    public function test_a_draft_saves_fields_and_photos_and_logs_both(): void
    {
        $app = $this->fullDraft();

        $this->assertSame(ZijiaSkuApplication::STATUS_DRAFT, $app->status);
        $this->assertSame('0726436016209', $app->product_code);
        $this->assertCount(2, $app->model_pics['high']);
        // No photos.squared: the draft no longer starts from the product thumbnail, and uploads are squared as saved.
        $this->assertSame(['draft.created', 'draft.saved'], $app->events()->reorder('id')->pluck('event')->all());
        $this->assertNull($this->product->fresh()->barcode, 'the barcode waits for Zijia\'s approval');

        // Removing a photo is logged too.
        $this->save(['remove' => [$app->model_pics['high'][0]]])->assertSessionHasNoErrors();
        $this->assertCount(1, $app->fresh()->model_pics['high']);
    }

    public function test_a_field_their_document_requires_stops_the_submit(): void
    {
        $this->save(['sku_name' => 'Basque Cheesecake - Chocolate'])->assertSessionHasNoErrors();
        $this->actingAs($this->user)->get("/products/{$this->product->id}/edit")
            ->assertInertia(fn (AssertableInertia $page) => $page->where('aiTraining.application.missing',
                fn ($missing) => collect($missing)->has('model_pics.high') && ! collect($missing)->has('package_type')));

        Http::fake();
        $this->actingAs($this->user)->post("/products/{$this->product->id}/ai-training/submit")->assertSessionHasErrors('application');
        $this->assertSame('draft', ZijiaSkuApplication::sole()->state());
        Http::assertNothingSent();
    }

    public function test_submit_sends_a_signed_application_with_our_code_and_callback_and_logs_the_exchange(): void
    {
        $app = $this->fullDraft();
        Http::fake(['algo.test/api/algorithm/api' => Http::response(['code' => 0, 'msg' => '提交审核成功', 'data' => ['applicationNo' => '', 'skuId' => 'SKU-77']])]);

        $this->actingAs($this->user)->post("/products/{$this->product->id}/ai-training/submit")->assertSessionHasNoErrors();

        Http::assertSent(function (HttpRequest $r) use ($app) {
            $envelope = json_decode($r->body(), true);
            $sku = json_decode($envelope['bizContent'], true)['sku'];

            return $envelope['method'] === 'sys.sku.sync.put'
                && (new ZijiaSigner(self::SECRET))->verify($envelope)
                && $sku['applicationNo'] === $app->application_no
                && $sku['attach'] === 'CC-02'
                && $sku['productCode'] === '0726436016209'
                && $sku['brandName'] === '其他/其他' && $sku['category'] === 99 && $sku['packageType'] === 99
                && str_ends_with($sku['callbackUrl'], '/api/smart-freezer/zijia/sku/notify?token=sku-token')
                // The first top-view photo is the package photo, never the product thumbnail (Brian, 2026-12-08).
                && $sku['packageImageUrl'] === $sku['skuModelPic']['high'][0]
                && ! str_contains($r->body(), 'products/choc.png')
                && count($sku['skuModelPic']['high']) === 2;
        });
        $app->refresh();
        $this->assertSame(ZijiaSkuApplication::STATUS_SUBMITTED, $app->status);
        $this->assertSame('SKU-77', $app->zijia_sku_id);
        $this->assertSame($this->user->id, $app->submitted_by);
        $sent = $app->events()->where('event', 'submit.sent')->sole();
        $this->assertSame('sys.sku.sync.put', $sent->detail['envelope']['method'], 'the exact envelope is kept');
        $this->assertSame('Ops One', $sent->user_name);
        $this->assertTrue($app->events()->where('event', 'submit.accepted')->exists());

        // Locked while Zijia reviews it.
        $this->save(['sku_name' => 'changed'])->assertSessionHasErrors('application');
    }

    /** Brian, 2026-12-07: Brand, Category and Package type are not asked; every application says Other. */
    public function test_the_product_thumbnail_is_never_sent_only_the_photos_of_the_real_pack(): void
    {
        // A draft saved before 2026-12-08 started from the product thumbnail.
        $app = $this->fullDraft();
        $app->update(['package_image_url' => 'https://cdn.test/sys/products/choc.png']);
        Http::fake(['algo.test/api/algorithm/api' => Http::response(['code' => 0, 'msg' => 'ok', 'data' => ['skuId' => 'SKU-78']])]);

        $this->actingAs($this->user)->post("/products/{$this->product->id}/ai-training/submit")->assertSessionHasNoErrors();

        Http::assertSent(function (HttpRequest $r) {
            $sku = json_decode(json_decode($r->body(), true)['bizContent'], true)['sku'];

            return $sku['packageImageUrl'] === $sku['skuModelPic']['high'][0] && ! str_contains($r->body(), 'products/choc.png');
        });
        $app->refresh();
        $this->assertSame($app->model_pics['high'][0], $app->package_image_url);
        $this->assertSame(2, $app->events()->where('event', 'submit.sending')->sole()->detail['photos'], 'two photos, the package one counted once');
    }

    public function test_the_package_photo_follows_the_first_top_photo_as_photos_are_removed(): void
    {
        // Removing the first top photo makes the next one the package photo; none left = nothing to send as it.
        $draft = $this->fullDraft();
        $this->assertSame($draft->model_pics['high'][0], $draft->package_image_url);
        $this->save(['remove' => [$draft->model_pics['high'][0]]])->assertSessionHasNoErrors();
        $this->assertSame($draft->fresh()->model_pics['high'][0], $draft->fresh()->package_image_url);
        $this->save(['remove' => $draft->fresh()->model_pics['high']])->assertSessionHasNoErrors();
        $this->assertNull($draft->fresh()->package_image_url);
    }

    public function test_brand_category_and_package_type_are_always_other(): void
    {
        $app = $this->fullDraft();
        // A value posted from an old open page is ignored.
        $this->save(['brand_name' => 'Walls', 'category' => 4, 'package_type' => 3])->assertSessionHasNoErrors();
        $this->assertSame(['其他/其他', 99, 99], [$app->fresh()->brand_name, $app->fresh()->category, $app->fresh()->package_type]);

        // A draft saved before the rule, with no package type, still submits, as Other.
        $app->update(['brand_name' => 'Walls', 'category' => 4, 'package_type' => null]);
        Http::fake(['algo.test/api/algorithm/api' => Http::response(['code' => 0, 'msg' => '提交审核成功', 'data' => ['applicationNo' => '', 'skuId' => 'SKU-78']])]);

        $this->actingAs($this->user)->post("/products/{$this->product->id}/ai-training/submit")->assertSessionHasNoErrors();

        Http::assertSent(function (HttpRequest $r) {
            $sku = json_decode(json_decode($r->body(), true)['bizContent'], true)['sku'];

            return $sku['brandName'] === '其他/其他' && $sku['category'] === 99 && $sku['packageType'] === 99;
        });
        $this->assertSame(['其他/其他', 99, 99, ZijiaSkuApplication::STATUS_SUBMITTED],
            [$app->fresh()->brand_name, $app->fresh()->category, $app->fresh()->package_type, $app->fresh()->status]);
    }

    /** The service provider's rule (2026-12-09): Brand + Name + Spec, staff type the plain name; no definite spec = 1 g. */
    public function test_the_spec_is_added_to_the_name_at_send_unless_the_name_has_it(): void
    {
        $this->assertSame('Rokka Cone 77g', ZijiaSkuApplicationService::nameToSend('Rokka Cone', '77克'));
        $this->assertSame('Rokka Cone 77 G', ZijiaSkuApplicationService::nameToSend('Rokka Cone 77 G', '77克'));
        $this->assertSame('Rokka Cone 77克', ZijiaSkuApplicationService::nameToSend('Rokka Cone 77克', '77克'));
        $this->assertSame('Rokka Cone 1.5L', ZijiaSkuApplicationService::nameToSend('Rokka Cone', '1.5升'));
        $this->assertSame('Pack of 15g bites 5g', ZijiaSkuApplicationService::nameToSend('Pack of 15g bites', '5g'), '5g is not in 15g');
        $this->assertSame('Oreo Cheese Cake', ZijiaSkuApplicationService::nameToSend('Oreo Cheese Cake', '1克'), 'the 1 g of an unknown spec stays out');
        $this->assertSame('Oreo Cheese Cake', ZijiaSkuApplicationService::nameToSend('Oreo Cheese Cake', null));
        // The brand (the product's operator code) goes in front, unless the name already starts with it.
        $this->assertSame('HIPL Rokka Cone 77g', ZijiaSkuApplicationService::nameToSend('Rokka Cone', '77克', 'HIPL'));
        $this->assertSame('hipl Rokka Cone 77g', ZijiaSkuApplicationService::nameToSend('hipl Rokka Cone', '77克', 'HIPL'));
        $this->assertSame('HIPL HIPLUS Bar', ZijiaSkuApplicationService::nameToSend('HIPLUS Bar', null, 'HIPL'), 'HIPLUS is not the brand HIPL');

        // The draft keeps the plain name; the send carries brand + spec, and the application keeps what was sent.
        \App\Models\Operator::query()->withoutGlobalScopes()->forceCreate(['id' => $this->product->operator_id, 'code' => 'HIPL', 'name' => 'Happy Ice']);
        $this->actingAs($this->user)->get("/products/{$this->product->id}/edit")
            ->assertInertia(fn (AssertableInertia $page) => $page->where('aiTraining.brand', 'HIPL'));
        $app = $this->fullDraft();
        Http::fake(['algo.test/api/algorithm/api' => Http::response(['code' => 0, 'msg' => '提交审核成功', 'data' => ['applicationNo' => '', 'skuId' => 'SKU-79']])]);
        $this->actingAs($this->user)->post("/products/{$this->product->id}/ai-training/submit")->assertSessionHasNoErrors();

        Http::assertSent(fn (HttpRequest $r) => json_decode(json_decode($r->body(), true)['bizContent'], true)['sku']['skuName'] === 'HIPL Basque Cheesecake - Chocolate 120g');
        $this->assertSame('HIPL Basque Cheesecake - Chocolate 120g', $app->fresh()->sku_name);
    }

    public function test_a_blank_spec_is_sent_as_one_gram_and_kept_out_of_the_name(): void
    {
        $app = $this->fullDraft();
        $app->update(['spec' => null, 'sku_name' => 'Oreo Cheese Cake']);
        Http::fake(['algo.test/api/algorithm/api' => Http::response(['code' => 0, 'msg' => '提交审核成功', 'data' => ['applicationNo' => '', 'skuId' => 'SKU-80']])]);
        $this->actingAs($this->user)->post("/products/{$this->product->id}/ai-training/submit")->assertSessionHasNoErrors();

        Http::assertSent(function (HttpRequest $r) {
            $sku = json_decode(json_decode($r->body(), true)['bizContent'], true)['sku'];

            return $sku['spec'] === '1克' && $sku['skuName'] === 'Oreo Cheese Cake';
        });
        $this->assertSame(['1克', 'Oreo Cheese Cake'], [$app->fresh()->spec, $app->fresh()->sku_name]);
    }

    /** Audit SF-02: Zijia's answer would be refused without our token, so nothing is sent without one. */
    public function test_submit_is_refused_while_no_callback_token_is_set(): void
    {
        config(['smart_freezer.zijia.sku_callback_token' => null]);
        $app = $this->fullDraft();
        Http::fake(['algo.test/api/algorithm/api' => Http::response(['code' => 0, 'msg' => '提交审核成功'])]);

        $this->actingAs($this->user)->post("/products/{$this->product->id}/ai-training/submit")
            ->assertSessionHasErrors('application');

        $this->assertSame(ZijiaSkuApplication::STATUS_DRAFT, $app->fresh()->status);
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'algorithm/api'));
    }

    public function test_a_refused_submission_is_failed_with_their_answer(): void
    {
        $app = $this->fullDraft();
        Http::fake(['algo.test/*' => Http::response(['code' => 500, 'msg' => '商品条形码已存在'])]);

        $this->actingAs($this->user)->post("/products/{$this->product->id}/ai-training/submit");

        $app->refresh();
        $this->assertSame(ZijiaSkuApplication::STATUS_FAILED, $app->status);
        $this->assertStringContainsString('商品条形码已存在', $app->last_error);
        $this->assertSame('error', $app->events()->where('event', 'submit.refused')->sole()->level);
    }

    /** 2026-12-02: their service took over 20 s; staff were told to start a second application for one they may hold. */
    public function test_no_answer_keeps_the_same_application_to_send_again(): void
    {
        $app = $this->fullDraft();
        $answers = [null, ['code' => 0, 'msg' => '提交审核成功', 'data' => ['skuId' => 'SKU-77']]];
        Http::fake(['algo.test/core/*' => Http::response(['list' => [], 'totalCount' => 0, 'totalPage' => 0, 'currentPage' => 1]), 'algo.test/api/algorithm/api' => function () use (&$answers) {
            $answer = array_shift($answers);

            return $answer ? Http::response($answer) : throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: Operation timed out');
        }]);
        $submit = fn () => $this->actingAs($this->user)->post("/products/{$this->product->id}/ai-training/submit");

        $submit()->assertSessionHas('error');
        $app->refresh();
        $this->assertSame(ZijiaSkuApplication::STATUS_DRAFT, $app->status);
        $this->assertStringContainsString('timed out', $app->last_error);
        $this->assertTrue($app->events()->where('event', 'submit.no_answer')->exists());
        $this->assertFalse($app->events()->where('event', 'submit.refused')->exists());

        $submit()->assertSessionHasNoErrors();
        $again = ZijiaSkuApplication::sole();
        $this->assertSame($app->application_no, $again->application_no);
        $this->assertSame(ZijiaSkuApplication::STATUS_SUBMITTED, $again->status);
        $this->assertNull($again->last_error);
    }

    public function test_submit_hands_the_send_to_the_queue_and_it_is_sent_once(): void
    {
        $app = $this->fullDraft();
        \Illuminate\Support\Facades\Queue::fake();
        Http::fake(['algo.test/api/algorithm/api' => Http::response(['code' => 0, 'msg' => 'ok'])]);
        $submit = fn () => $this->actingAs($this->user)->post("/products/{$this->product->id}/ai-training/submit");

        $submit()->assertSessionHas('success');
        Http::assertNothingSent();
        $this->assertSame('sending', $app->fresh()->state());
        $submit()->assertSessionHasErrors('application');
        $this->save(['sku_name' => 'Changed'])->assertSessionHasErrors('application');
        $job = \Illuminate\Support\Facades\Queue::pushed(\App\Jobs\SubmitZijiaSkuApplication::class)->sole();

        app()->call([$job, 'handle']);
        app()->call([$job, 'handle']); // handed out again after retry_after
        Http::assertSentCount(1);
        $this->assertSame(ZijiaSkuApplication::STATUS_SUBMITTED, $app->fresh()->status);
    }

    /** Brian, 2026-12-03: a 504 is Zijia still working; sending again meanwhile could make a second one there. */
    public function test_a_gateway_timeout_is_processing_until_their_library_is_checked_ten_minutes_later(): void
    {
        $app = $this->fullDraft();
        \Illuminate\Support\Facades\Queue::fake();
        $library = [];
        $up = true;
        Http::fake(['algo.test/api/algorithm/api' => Http::response('<html>504</html>', 504),
            'algo.test/core/*' => function () use (&$library, &$up) {
                return $up ? Http::response(['list' => $library, 'totalCount' => count($library), 'totalPage' => 1, 'currentPage' => 1]) : Http::response('', 500);
            }]);
        $submit = fn () => $this->actingAs($this->user)->post("/products/{$this->product->id}/ai-training/submit");
        $submit();
        app()->call([\Illuminate\Support\Facades\Queue::pushed(\App\Jobs\SubmitZijiaSkuApplication::class)->sole(), 'handle']);

        $this->assertSame('processing', $app->fresh()->state());
        $submit()->assertSessionHasErrors('application');
        $this->save(['sku_name' => 'Changed'])->assertSessionHasErrors('application');
        $check = \Illuminate\Support\Facades\Queue::pushed(\App\Jobs\CheckZijiaSkuReceipt::class)->sole();
        $this->assertEqualsWithDelta(600, now()->diffInSeconds($check->delay), 5);

        // A send since is not this check's to judge.
        app()->call([new \App\Jobs\CheckZijiaSkuReceipt($app->id, now()->subHour()), 'handle']);
        $this->assertSame('processing', $app->fresh()->state());

        $up = false; // their library does not answer: absence is not proven
        app()->call([$check, 'handle']);
        $this->assertSame('processing', $app->fresh()->state());

        $up = true;
        app()->call([$check, 'handle']);
        $this->assertSame('no_answer', $app->fresh()->state());
        $this->assertTrue($app->events()->where('event', 'library.not_found')->exists());

        $app->update(['last_error' => ZijiaSkuApplication::PROCESSING]);
        $app->refresh();
        $library = [['productCode' => $app->product_code, 'skuName' => $app->sku_name, 'sysSkuId' => '9']];
        app()->call([$check, 'handle']);
        $this->assertSame('submitted', $app->fresh()->state());
    }

    public function test_processing_ends_by_itself_when_the_check_never_runs(): void
    {
        $app = $this->fullDraft();
        $app->update(['submitted_at' => now(), 'last_error' => ZijiaSkuApplication::PROCESSING]);
        $this->assertSame('processing', $app->fresh()->state());
        $this->travel(16)->minutes();
        $this->assertSame('no_answer', $app->fresh()->state());
    }

    /** Brian, 2026-12-03: no second application for a SKU until they decide the first. */
    public function test_a_sku_with_the_service_provider_takes_no_new_application(): void
    {
        $app = $this->submitted();
        $this->save(['start_new' => 1])->assertSessionHasErrors('application');
        $app->update(['status' => ZijiaSkuApplication::STATUS_DRAFT, 'submitted_at' => now(), 'last_error' => ZijiaSkuApplication::PROCESSING]);
        $this->save(['start_new' => 1])->assertSessionHasErrors('application');
        $this->assertSame(1, ZijiaSkuApplication::query()->count());

        // A draft beside it (made before this rule), and a replica whose planned code is under review.
        $draft = $app->replicate()->fill(['application_no' => '999', 'submitted_at' => null, 'last_error' => null, 'product_code' => null]);
        $draft->save();
        $submit = fn () => app(\App\Services\SmartFreezer\Zijia\ZijiaSkuApplicationService::class)->queueSubmit($draft->fresh(), $this->user);
        $refused = function () use ($submit) {
            try {
                $submit();
            } catch (\Illuminate\Validation\ValidationException $e) {
                return str_contains($e->getMessage(), 'already with the service provider');
            }

            return false;
        };
        $this->assertTrue($refused());
        $other = Product::withoutGlobalScopes()->find($this->product->id)->replicate()->fill(['code' => 'REPLICA-1']);
        $other->zijia_planned_barcode = $app->product_code;
        $other->save();
        $draft->update(['product_id' => $other->id]);
        $this->assertTrue($refused());

        $app->update(['status' => ZijiaSkuApplication::STATUS_REJECTED]);
        \Illuminate\Support\Facades\Queue::fake();
        $this->assertFalse($refused());
    }

    public function test_a_send_whose_worker_died_becomes_a_no_answer(): void
    {
        $app = $this->fullDraft();
        \Illuminate\Support\Facades\Queue::fake();
        $this->actingAs($this->user)->post("/products/{$this->product->id}/ai-training/submit");
        $this->travel(11)->minutes();
        $this->assertSame('no_answer', $app->fresh()->state());
    }

    public function test_an_approval_after_no_answer_still_finds_the_application(): void
    {
        $app = $this->fullDraft();
        Http::fake(['algo.test/api/algorithm/api' => fn () => throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: Operation timed out')]);
        $this->actingAs($this->user)->post("/products/{$this->product->id}/ai-training/submit");

        $this->postJson('/api/smart-freezer/zijia/sku/notify?token=sku-token', ['pass' => true, 'sku' => [
            'applicationNo' => $app->application_no, 'productCode' => '0726436016209', 'skuName' => 'Basque Cheesecake - Chocolate',
        ]])->assertOk();

        $this->assertSame(ZijiaSkuApplication::STATUS_APPROVED, $app->fresh()->status);
        $this->assertSame('0726436016209', $this->product->fresh()->barcode);
    }

    /** Brian, 2026-12-02: "we don't block anything by ourselves" — Zijia judges the barcode, ours refused anything under four. */
    public function test_any_barcode_is_sent_for_zijia_to_judge(): void
    {
        $app = $this->fullDraft();
        $app->update(['product_code' => '1']);
        Http::fake(['algo.test/api/algorithm/api' => Http::response(['code' => 0, 'msg' => '提交审核成功'])]);
        $this->actingAs($this->user)->post("/products/{$this->product->id}/ai-training/submit")->assertSessionHasNoErrors();

        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'algo.test')
            && json_decode(json_decode($r->body(), true)['bizContent'], true)['sku']['productCode'] === '1');
        $this->assertSame(ZijiaSkuApplication::STATUS_SUBMITTED, $app->fresh()->status);
    }

    public function test_a_refusal_without_a_message_shows_their_whole_answer(): void
    {
        $app = $this->fullDraft();
        Http::fake(['algo.test/*' => Http::response(['code' => 503, 'error' => 'bad barcode'])]);

        $this->actingAs($this->user)->post("/products/{$this->product->id}/ai-training/submit");

        $this->assertStringContainsString('bad barcode', $app->fresh()->last_error);
    }

    private function submitted(): ZijiaSkuApplication
    {
        $app = $this->fullDraft();
        Http::fake(['algo.test/api/algorithm/api' => Http::response(['code' => 0, 'msg' => '提交审核成功', 'data' => ['skuId' => 'SKU-77']])]);
        $this->actingAs($this->user)->post("/products/{$this->product->id}/ai-training/submit");

        return $app->fresh();
    }

    public function test_their_approval_callback_closes_our_application_and_sets_the_barcode(): void
    {
        $app = $this->submitted();
        $this->travelTo('2026-12-04 09:15:30');

        $this->postJson('/api/smart-freezer/zijia/sku/notify?token=sku-token', ['pass' => true, 'msg' => null, 'sku' => [
            'applicationNo' => $app->application_no, 'productCode' => '0726436016209', 'skuName' => 'Basque Cheesecake - Chocolate',
            'sysSkuId' => 1791006205910842, 'attach' => 'CC-02',
        ]])->assertOk()->assertJson(['status' => 200, 'body' => 'SUCCESS']);

        $app->refresh();
        $this->assertSame(ZijiaSkuApplication::STATUS_APPROVED, $app->status);
        $this->assertSame('1791006205910842', $app->sys_sku_id);
        $this->assertSame('2026-12-04 09:15:30', $app->decided_at->format('Y-m-d H:i:s'), 'when they approved is kept');
        $this->assertSame('261204 09:15 am', app(\App\Services\Product\ProductAiPhotos::class)->forProducts(collect([$this->product->fresh()]))[$this->product->id]['freezer']['approved_at']);
        $this->assertSame('0726436016209', $this->product->fresh()->barcode);
        $this->assertSame(['callback.approved', 'barcode.set'], $app->events()->reorder('id')->whereIn('event', ['callback.approved', 'barcode.set'])->pluck('event')->all());
        $this->assertSame($app->id, ZijiaSkuNotification::sole()->zijia_sku_application_id);
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'query_list'));
    }

    public function test_a_rejection_keeps_their_reason_and_a_new_application_copies_it(): void
    {
        $app = $this->submitted();

        $this->postJson('/api/smart-freezer/zijia/sku/notify?token=sku-token', ['pass' => false, 'msg' => '申请被拒绝,拒绝原因: 图片不清晰', 'sku' => [
            'applicationNo' => $app->application_no, 'productCode' => '0726436016209',
        ]])->assertOk();

        $app->refresh();
        $this->assertSame(ZijiaSkuApplication::STATUS_REJECTED, $app->status);
        $this->assertSame('申请被拒绝,拒绝原因: 图片不清晰', $app->decision_msg);
        $this->assertNull($this->product->fresh()->barcode);

        $this->save(['start_new' => 1])->assertSessionHasNoErrors();
        $new = ZijiaSkuApplication::query()->latest('id')->first();
        $this->assertNotSame($app->id, $new->id);
        $this->assertNotSame($app->application_no, $new->application_no);
        $this->assertSame(ZijiaSkuApplication::STATUS_DRAFT, $new->status);
        $this->assertSame('0726436016209', $new->product_code);
        $this->assertCount(2, $new->model_pics['high'], 'photos carried over');
    }

    public function test_only_users_who_may_update_products_can_train(): void
    {
        $viewer = User::factory()->create(['operator_id' => 1]);
        $viewer->givePermissionTo(Permission::findOrCreate('read products', 'web'));

        $this->actingAs($viewer)->post("/products/{$this->product->id}/ai-training", ['sku_name' => 'x'])->assertForbidden();
        $this->assertSame(0, ZijiaSkuApplication::count());
    }

    /** Their library, as the query API answers (every recent entry is `status` 0, approved ones included). */
    private function fakeLibrary(string $name): void
    {
        Http::fake(['algo.test/*' => fn (HttpRequest $r) => str_ends_with($r->url(), '/api/algorithm/api')
            ? throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: Operation timed out')
            : Http::response(['list' => [['skuName' => $name, 'productCode' => '0726436016209', 'sysSkuId' => 1796222762851804, 'status' => 0, 'updatedTime' => '2026-12-02 22:46:02']],
                'totalPage' => 1, 'currentPage' => 1, 'totalCount' => 1])]);
    }

    private function sentWithoutAnswer(): ZijiaSkuApplication
    {
        \Illuminate\Support\Facades\Queue::fake([\App\Jobs\CheckZijiaSkuReceipt::class]);
        $app = $this->fullDraft();
        $this->actingAs($this->user)->post("/products/{$this->product->id}/ai-training/submit");
        $this->travel(3)->minutes(); // the receipt check leaves a send under way alone

        return $app->fresh();
    }

    public function test_an_unanswered_application_in_their_library_is_received_not_approved(): void
    {
        $this->fakeLibrary('basque cheesecake chocolate 120g');
        $app = $this->sentWithoutAnswer();

        $this->artisan('smart-freezer:zijia-receipts')->assertSuccessful();

        $app->refresh();
        $this->assertSame(ZijiaSkuApplication::STATUS_SUBMITTED, $app->status);
        $this->assertSame('1796222762851804', $app->sys_sku_id);
        $this->assertNull($app->last_error);
        $this->assertTrue($app->events()->where('event', 'library.received')->exists());
        $this->assertNull($this->product->fresh()->barcode);
    }

    public function test_another_customers_entry_under_the_same_code_is_not_ours(): void
    {
        $this->fakeLibrary('红球');
        $app = $this->sentWithoutAnswer();

        $this->artisan('smart-freezer:zijia-receipts')->assertSuccessful();

        $this->assertSame(ZijiaSkuApplication::STATUS_DRAFT, $app->fresh()->status);
    }

    public function test_listed_is_not_approved_for_our_own_application(): void
    {
        $this->fakeLibrary('Basque Cheesecake - Chocolate');
        $this->putOnFreezer();
        $this->sentWithoutAnswer();

        $this->artisan('smart-freezer:zijia-barcode-sync')->assertSuccessful();
        $this->assertNull($this->product->fresh()->barcode, 'sent, undecided');

        ZijiaSkuApplication::query()->update(['status' => ZijiaSkuApplication::STATUS_REJECTED]);
        $this->save(['start_new' => 1])->assertSessionHasNoErrors();
        $this->artisan('smart-freezer:zijia-barcode-sync')->assertSuccessful();
        $this->assertNull($this->product->fresh()->barcode, 'rejected, and a new unsent draft changes nothing');

        ZijiaSkuApplication::query()->oldest('id')->first()->update(['status' => ZijiaSkuApplication::STATUS_APPROVED]);
        $this->artisan('smart-freezer:zijia-barcode-sync')->assertSuccessful();
        $this->assertSame('0726436016209', $this->product->fresh()->barcode, 'approved by them');
    }

    public function test_a_rejected_application_takes_its_approved_mirror_along_until_the_barcode_is_back(): void
    {
        $this->fakeLibrary('Basque Cheesecake - Chocolate');
        $this->putOnFreezer();
        $app = $this->sentWithoutAnswer();
        $app->update(['status' => ZijiaSkuApplication::STATUS_REJECTED, 'decision_msg' => '条码错误']);
        $mirror = ZijiaSkuApplication::query()->create(['product_id' => $this->product->id, 'application_no' => 'vms4-1796222762851804',
            'status' => ZijiaSkuApplication::STATUS_APPROVED, 'source' => ZijiaSkuApplication::SOURCE_VMS4, 'sku_name' => 'x', 'product_code' => '0726436016209']);

        $this->artisan('smart-freezer:zijia-barcode-sync')->assertSuccessful();
        $this->assertSame(ZijiaSkuApplication::STATUS_REJECTED, $mirror->fresh()->status);
        $this->assertSame('条码错误', $mirror->fresh()->decision_msg);

        Product::withoutGlobalScopes()->whereKey($this->product->id)->update(['barcode' => '0726436016209']); // a person's decision
        $this->artisan('smart-freezer:zijia-barcode-sync')->assertSuccessful();
        $this->assertSame(ZijiaSkuApplication::STATUS_APPROVED, $mirror->fresh()->status);
    }

    /** Brian, 2026-12-03: no code typed = one made from the time it is sent, the reference both systems share. */
    public function test_an_application_sent_without_a_product_code_gets_a_unique_timestamp(): void
    {
        $this->travelTo('2026-12-03 15:30:10');
        $app = $this->fullDraft();
        $app->update(['product_code' => null]);
        ZijiaSkuApplication::query()->create(['product_id' => 999, 'application_no' => '1', 'status' => ZijiaSkuApplication::STATUS_SUBMITTED, 'product_code' => '20261203153010']);
        Http::fake(['algo.test/core/*' => Http::response(['list' => [], 'totalCount' => 0, 'totalPage' => 0, 'currentPage' => 1]), 'algo.test/api/algorithm/api' => Http::sequence()->pushFailedConnection()->push(['code' => 0, 'msg' => 'ok'])]);

        $this->actingAs($this->user)->post("/products/{$this->product->id}/ai-training/submit")->assertSessionHasNoErrors();
        $this->assertSame('20261203153011', $app->fresh()->product_code, 'taken to the second: the next one');

        $this->travel(5)->minutes();
        $this->actingAs($this->user)->post("/products/{$this->product->id}/ai-training/submit")->assertSessionHasNoErrors();
        $this->assertSame('20261203153011', $app->fresh()->product_code, 'a resend keeps its code');
        $this->assertSame(ZijiaSkuApplication::STATUS_SUBMITTED, $app->fresh()->status);
        $this->assertSame(1, $app->events()->where('event', 'code.generated')->count());
    }

    public function test_a_product_zijia_is_reviewing_is_never_linked_by_its_name(): void
    {
        $this->fakeLibrary('Basque Cheesecake - Chocolate'); // their entry: our name
        $this->putOnFreezer();
        $app = $this->sentWithoutAnswer();
        $app->update(['status' => ZijiaSkuApplication::STATUS_SUBMITTED, 'product_code' => '20261203153011']); // sent under another code

        $this->artisan('smart-freezer:zijia-barcode-sync')->assertSuccessful();
        $this->assertNull($this->product->fresh()->barcode);

        $app->update(['status' => ZijiaSkuApplication::STATUS_FAILED]);
        $this->artisan('smart-freezer:zijia-barcode-sync')->assertSuccessful();
        $this->assertSame('0726436016209', $this->product->fresh()->barcode, 'no application of ours: by name');
    }

    /** Brian, 2026-12-03: nothing said to fix = simply sent again, under the same number. */
    public function test_a_refusal_without_any_reason_may_be_sent_again_as_it_is(): void
    {
        $app = $this->fullDraft();
        Http::fake(['algo.test/core/*' => Http::response(['list' => [], 'totalCount' => 0, 'totalPage' => 0, 'currentPage' => 1]),
            'algo.test/api/algorithm/api' => Http::sequence()->push(['code' => 500, 'msg' => null])->push(['code' => 0, 'msg' => 'ok'])]);
        $submit = fn () => $this->actingAs($this->user)->post("/products/{$this->product->id}/ai-training/submit")->assertSessionHasNoErrors();

        $submit();
        $this->assertSame('no_answer', $app->fresh()->state());
        $submit();
        $this->assertSame('submitted', $app->fresh()->state());
        $this->assertSame(1, ZijiaSkuApplication::query()->count(), 'the same application');
    }

    public function test_a_send_they_already_hold_is_not_sent_twice(): void
    {
        $this->fakeLibrary('Basque Cheesecake - Chocolate 120g');
        $app = $this->sentWithoutAnswer();
        $this->travel(16)->minutes();
        $sent = fn () => $app->events()->where('event', 'submit.sent')->count();
        $before = $sent();
        $this->actingAs($this->user)->post("/products/{$this->product->id}/ai-training/submit")->assertSessionHasNoErrors();

        $this->assertSame('submitted', $app->fresh()->state());
        $this->assertSame($before, $sent());
    }

    public function test_a_draft_overtaken_by_the_portal_is_not_the_one_shown(): void
    {
        $this->fullDraft();
        Product::withoutGlobalScopes()->whereKey($this->product->id)->update(['barcode' => '8859003200342']);
        ZijiaSkuApplication::query()->create(['product_id' => $this->product->id, 'application_no' => 'vms4-1', 'status' => 'approved', 'source' => 'vms4', 'sku_name' => 'x', 'product_code' => '8859003200342']);

        $this->actingAs($this->user)->get("/products/{$this->product->id}/edit")->assertInertia(fn (AssertableInertia $page) => $page
            ->where('aiTraining.application.source', 'vms4')->where('aiTraining.application.status', 'approved'));
        $this->actingAs($this->user)->post("/products/{$this->product->id}/ai-training/submit")->assertSessionHasErrors('application');
    }

    public function test_a_code_their_reviewer_corrected_is_the_one_approved(): void
    {
        $app = $this->submitted();
        Http::fake(['algo.test/core/*' => Http::response(['list' => [['productCode' => '8881300895037', 'skuName' => 'x']], 'totalCount' => 1, 'totalPage' => 1, 'currentPage' => 1])]);
        $this->postJson('/api/smart-freezer/zijia/sku/notify?token=sku-token', ['pass' => true, 'sku' => [
            'applicationNo' => $app->application_no, 'productCode' => '8881300895037', 'sysSkuId' => 1]])->assertOk();

        $this->assertSame('8881300895037', $this->product->fresh()->barcode);
        $this->assertSame('8881300895037', $app->fresh()->product_code);
        $this->assertTrue(app(\App\Services\Product\ProductAiPhotos::class)->forProducts(collect([$this->product->fresh()]))[$this->product->id]['freezer']['approved']);
    }

    /** Their rejection names only the code first typed; the product carries the corrected one. */
    public function test_a_rejection_after_a_corrected_code_takes_the_product_off_the_list(): void
    {
        $app = $this->submitted();
        Http::fake(['algo.test/core/*' => Http::response(['list' => [['productCode' => '8881300895037', 'skuName' => 'x']], 'totalCount' => 1, 'totalPage' => 1, 'currentPage' => 1])]);
        $notify = fn (bool $pass, array $sku) => $this->postJson('/api/smart-freezer/zijia/sku/notify?token=sku-token', ['pass' => $pass, 'sku' => $sku + ['applicationNo' => $app->application_no]])->assertOk();
        $notify(true, ['productCode' => '8881300895037']);
        $notify(false, ['identificationId' => '0726436016209']);

        $this->assertNull($this->product->fresh()->barcode);
        $this->assertSame('rejected', $app->fresh()->status);
    }

    public function test_an_approval_their_library_could_not_confirm_is_applied_once_it_can(): void
    {
        $app = $this->submitted();
        $up = false;
        Http::fake(['algo.test/core/*' => function () use (&$up) {
            return $up ? Http::response(['list' => [['productCode' => '8881300895037', 'skuName' => 'x']], 'totalCount' => 1, 'totalPage' => 1, 'currentPage' => 1]) : Http::response('', 500);
        }]);
        $this->postJson('/api/smart-freezer/zijia/sku/notify?token=sku-token', ['pass' => true, 'sku' => ['applicationNo' => $app->application_no, 'productCode' => '8881300895037']])->assertOk();
        $this->assertNull($this->product->fresh()->barcode);
        $this->artisan('smart-freezer:zijia-receipts')->assertSuccessful();
        $this->assertNull($this->product->fresh()->barcode);

        $up = true;
        $this->artisan('smart-freezer:zijia-receipts')->assertSuccessful();
        $this->assertSame('8881300895037', $this->product->fresh()->barcode);
        $this->assertSame('set', ZijiaSkuNotification::sole()->outcome);
        $this->assertSame('8881300895037', $app->fresh()->product_code);
    }

    public function test_a_code_behind_a_page_of_longer_ones_is_found(): void
    {
        Http::fake(['algo.test/core/*' => fn (HttpRequest $r) => Http::response(['list' => [['productCode' => $r->data()['current'] === 2 ? '1' : '12']], 'totalCount' => 201, 'totalPage' => 2, 'currentPage' => $r->data()['current']])]);
        $this->assertCount(1, app(\App\Services\SmartFreezer\Zijia\ZijiaAlgorithmClient::class)->entriesByCode('1'));
    }

    public function test_every_step_of_a_send_and_its_callback_is_kept(): void
    {
        $app = $this->submitted();
        $this->assertSame(['submit.queued', 'submit.sending', 'submit.sent', 'submit.accepted'], $app->events()->reorder('id')->where('event', 'like', 'submit.%')->pluck('event')->all());
        $this->assertArrayHasKey('seconds', $app->events()->where('event', 'submit.sent')->sole()->detail);

        $this->mock(\App\Services\SmartFreezer\Zijia\ZijiaSkuApprovalService::class)->shouldReceive('applyApprovalCallback')->andThrow(new \RuntimeException('broke'));
        $this->postJson('/api/smart-freezer/zijia/sku/notify?token=sku-token', ['pass' => true, 'sku' => ['applicationNo' => $app->application_no]])
            ->assertOk()->assertJson(['status' => 500]);
        $kept = ZijiaSkuNotification::sole();
        $this->assertSame('error', $kept->outcome);
        $this->assertStringContainsString($app->application_no, $kept->raw_body);
    }

    public function test_a_send_that_was_cut_off_can_be_sent_again(): void
    {
        \Illuminate\Support\Facades\Queue::fake([\App\Jobs\CheckZijiaSkuReceipt::class]);
        $app = $this->fullDraft();
        $this->mock(\App\Services\SmartFreezer\Zijia\ZijiaAlgorithmClient::class, function ($m) {
            $m->shouldReceive('isConfigured')->andReturn(true);
            $m->shouldReceive('applySku')->andThrow(new \RuntimeException('worker killed'));
            $m->shouldReceive('querySkus')->andReturn(null);
        });
        $this->actingAs($this->user)->post("/products/{$this->product->id}/ai-training/submit")->assertSessionHasNoErrors();
        $this->assertSame('processing', $app->fresh()->state());
        $this->assertStringContainsString('worker killed', json_encode($app->events()->where('event', 'submit.no_answer')->sole()->detail));
    }

    private function putOnFreezer(): void
    {
        $vend = new \App\Models\Vend;
        $vend->forceFill(['code' => 50001, 'machine_type' => \App\Models\Vend::MACHINE_TYPE_SMART_FREEZER, 'is_active' => 1, 'operator_id' => 1, 'vend_model_id' => 1])->save();
        \Illuminate\Support\Facades\DB::table('vend_channels')->insert(['vend_id' => $vend->id, 'code' => 11, 'product_id' => $this->product->id, 'amount' => 100]);
    }
}
