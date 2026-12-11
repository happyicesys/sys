<?php

namespace Tests\Feature;

use App\Http\Middleware\VerifyDeviceSignature;
use App\Jobs\Freezer\RequestFreezerMenuScreenshot;
use App\Jobs\PublishMqtt;
use App\Models\FreezerMenuScreenshot;
use App\Models\Operator;
use App\Models\ProductMapping;
use App\Models\User;
use App\Models\Vend;
use App\Services\Screenshot\FreezerMenuScreenshots;
use App\Services\SmartFreezerCatalogPush;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Setting/Edit's picture of a smart freezer's shop page (Brian, 2026-12-11): asked after a mapping push or by "Take
 * again", drawn off screen by freezer app 70+, uploaded signed, one per freezer.
 */
class FreezerMenuScreenshotTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'TESTKEY000000001';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Storage::fake();
        Cache::flush();
        foreach (['read machine-settings', 'update machine-settings'] as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        $this->user = User::factory()->create(['operator_id' => 1]);
        $this->user->givePermissionTo(['read machine-settings', 'update machine-settings']);
    }

    private function freezer(int $code, int $app = 70, array $attributes = []): Vend
    {
        $vend = new Vend;
        $vend->forceFill($attributes + [
            'code' => $code, 'machine_type' => Vend::MACHINE_TYPE_SMART_FREEZER, 'is_active' => 1, 'operator_id' => 1,
            'vend_model_id' => 1, 'private_key' => self::KEY, 'is_testing' => 0, 'apk_version_code' => $app,
        ])->save();

        return $vend;
    }

    private function jpeg(int $width = 64, int $height = 40): string
    {
        $image = imagecreatetruecolor($width, $height);
        ob_start();
        imagejpeg($image, null, 70);

        return (string) ob_get_clean();
    }

    /** The freezer's signed upload of its picture. */
    private function upload(int $code, string $body, string $key = self::KEY): TestResponse
    {
        auth()->guard('web')->logout();
        $path = "/api/v1/vends/{$code}/menu-screenshot";
        $ts = (string) time();

        return $this->call('POST', $path, [], [], [], $this->transformHeadersToServerVars([
            'X-Device-Timestamp' => $ts,
            'X-Device-Signature' => VerifyDeviceSignature::sign($key, 'POST', $path, $ts, $body),
            'Content-Type' => 'image/jpeg',
            'Accept' => 'application/json',
        ]), $body);
    }

    /** The decoded JSON of every MENUSHOT frame queued so far. */
    private function menuShotFrames(): array
    {
        return Queue::pushed(PublishMqtt::class)
            ->map(function (PublishMqtt $job) {
                $wire = (fn () => $this->message ?? $this->payload ?? null)->call($job);

                return json_decode(base64_decode(explode(',', (string) $wire)[2] ?? ''), true);
            })
            ->filter(fn ($frame) => ($frame['Type'] ?? null) === FreezerMenuScreenshots::FRAME_TYPE)
            ->values()
            ->all();
    }

    public function test_take_again_sends_a_signed_menushot_frame_with_the_picture_size(): void
    {
        $vend = $this->freezer(50001);

        $this->actingAs($this->user)->postJson("/vends/{$vend->id}/menu-screenshot")
            ->assertOk()->assertJsonPath('status', 'requested')->assertJsonPath('state', 'waiting');

        $frames = $this->menuShotFrames();
        $this->assertCount(1, $frames);
        $this->assertSame('50001', (string) $frames[0]['mid']);
        $this->assertSame(1280, $frames[0]['maxEdge']);
        $this->assertSame(70, $frames[0]['quality']);

        // A second press inside the cooldown is refused and sends nothing.
        $this->actingAs($this->user)->postJson("/vends/{$vend->id}/menu-screenshot")->assertStatus(429);
        $this->assertCount(1, $this->menuShotFrames());
    }

    public function test_a_freezer_below_app_70_is_never_asked(): void
    {
        $vend = $this->freezer(50002, 69);

        $this->actingAs($this->user)->postJson("/vends/{$vend->id}/menu-screenshot")
            ->assertStatus(422)->assertJsonPath('status', 'unsupported');
        $this->actingAs($this->user)->getJson("/vends/{$vend->id}/menu-screenshot")
            ->assertOk()->assertJsonPath('supported', false)->assertJsonPath('state', 'none');

        app(FreezerMenuScreenshots::class)->scheduleAfterMenuChange($vend);
        Queue::assertNotPushed(RequestFreezerMenuScreenshot::class);
        $this->assertSame([], $this->menuShotFrames());
    }

    public function test_an_upload_lands_only_when_asked_and_replaces_the_previous_picture(): void
    {
        $vend = $this->freezer(50001);

        // Nobody asked: refused, nothing stored.
        $this->upload(50001, $this->jpeg())->assertStatus(409);
        $this->assertSame(0, FreezerMenuScreenshot::count());

        $this->actingAs($this->user)->postJson("/vends/{$vend->id}/menu-screenshot")->assertOk();
        $this->upload(50001, $this->jpeg(80, 50))->assertOk();
        $first = FreezerMenuScreenshot::sole();
        $this->assertSame([80, 50], [$first->width, $first->height]);
        $this->assertSame($this->user->id, $first->requested_by);
        Storage::assertExists($first->path);

        // The request is spent: a second upload needs a new request.
        $this->upload(50001, $this->jpeg())->assertStatus(409);

        Cache::forget(FreezerMenuScreenshots::key('cooldown', $vend->id));
        Carbon::setTestNow(now()->addMinute());
        app(FreezerMenuScreenshots::class)->request($vend, null);
        $this->upload(50001, $this->jpeg(90, 60))->assertOk();

        $second = FreezerMenuScreenshot::sole();
        $this->assertSame(90, $second->width);
        $this->assertNull($second->requested_by);
        Storage::assertMissing($first->path);
        Storage::assertExists($second->path);

        $this->actingAs($this->user)->getJson("/vends/{$vend->id}/menu-screenshot")
            ->assertOk()->assertJsonPath('state', 'ready')->assertJsonPath('auto', true);
        $this->actingAs($this->user)->get("/vends/{$vend->id}/menu-screenshot/image")
            ->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        Carbon::setTestNow();
    }

    public function test_an_upload_must_be_signed_and_a_picture(): void
    {
        $vend = $this->freezer(50001);
        app(FreezerMenuScreenshots::class)->request($vend, null);

        $this->upload(50001, $this->jpeg(), 'WRONGKEY00000000')->assertStatus(401);
        $this->upload(50001, 'not a picture')->assertStatus(422);
        $this->upload(50001, str_repeat('x', FreezerMenuScreenshots::MAX_BYTES + 1))->assertStatus(422);
        $this->assertSame(0, FreezerMenuScreenshot::count());
    }

    public function test_a_request_nobody_answers_reads_no_answer(): void
    {
        $vend = $this->freezer(50001);
        app(FreezerMenuScreenshots::class)->request($vend, null);
        Cache::forget(FreezerMenuScreenshots::key('open', $vend->id));

        $this->actingAs($this->user)->getJson("/vends/{$vend->id}/menu-screenshot")->assertJsonPath('state', 'no_answer');
    }

    public function test_a_mapping_push_asks_once_a_minute_after_the_last_push(): void
    {
        $mapping = ProductMapping::create(['name' => 'Freezer map', 'is_active' => true]);
        $vend = $this->freezer(50001, 70, ['product_mapping_id' => $mapping->id]);
        $push = new SmartFreezerCatalogPush;

        $push->pushForMapping($mapping);
        Carbon::setTestNow(now()->addSeconds(30));
        $push->pushForMapping($mapping);

        Queue::assertPushed(RequestFreezerMenuScreenshot::class, 2);
        $jobs = Queue::pushed(RequestFreezerMenuScreenshot::class)->values();

        // The first job finds the due time moved on by the second push: nothing sent.
        Carbon::setTestNow(now()->addSeconds(31));
        $jobs[0]->handle(app(FreezerMenuScreenshots::class));
        $this->assertSame([], $this->menuShotFrames());

        // The second, a minute after the last push, sends one frame.
        Carbon::setTestNow(now()->addSeconds(30));
        $jobs[1]->handle(app(FreezerMenuScreenshots::class));
        $this->assertCount(1, $this->menuShotFrames());
        Carbon::setTestNow();
    }

    public function test_switching_a_freezer_to_another_mapping_asks_for_a_picture_even_from_a_slim_row(): void
    {
        $old = ProductMapping::create(['name' => 'Old map', 'is_active' => true]);
        $new = ProductMapping::create(['name' => 'New map', 'is_active' => true]);
        $vend = $this->freezer(50001, 70, ['product_mapping_id' => $old->id]);
        $this->freezer(50002, 69, ['product_mapping_id' => $old->id]);

        // Stock In's Implement New Mapping loads the machine with a few columns only, then updates it.
        Vend::withoutGlobalScopes()->select(['id', 'product_mapping_id'])->find($vend->id)
            ->update(['product_mapping_id' => $new->id]);
        Vend::withoutGlobalScopes()->where('code', 50002)->first()->update(['product_mapping_id' => $new->id]);
        // An unrelated save asks for nothing.
        Vend::withoutGlobalScopes()->find($vend->id)->update(['remarks' => 'x']);

        Queue::assertPushed(RequestFreezerMenuScreenshot::class, 1);
        Carbon::setTestNow(now()->addSeconds(61));
        Queue::pushed(RequestFreezerMenuScreenshot::class)->first()->handle(app(FreezerMenuScreenshots::class));
        $this->assertCount(1, $this->menuShotFrames());
        Carbon::setTestNow();
    }

    public function test_another_operators_freezer_is_not_reachable(): void
    {
        Operator::withoutGlobalScopes()->firstOrCreate(['id' => 1], ['code' => 'HIPL', 'name' => 'HIPL', 'is_active' => true]);
        $other = Operator::withoutGlobalScopes()->create(['code' => 'OPB', 'name' => 'Operator B', 'is_active' => true]);
        $vend = $this->freezer(50003, 70, ['operator_id' => $other->id]);
        $mine = Operator::withoutGlobalScopes()->create(['code' => 'OPA', 'name' => 'Operator A', 'is_active' => true]);
        $limited = User::factory()->create(['operator_id' => $mine->id]);
        $limited->givePermissionTo(['read machine-settings', 'update machine-settings']);

        $this->actingAs($limited)->getJson("/vends/{$vend->id}/menu-screenshot")->assertNotFound();
        $this->actingAs($limited)->postJson("/vends/{$vend->id}/menu-screenshot")->assertNotFound();
        $this->assertSame([], $this->menuShotFrames());
    }
}
