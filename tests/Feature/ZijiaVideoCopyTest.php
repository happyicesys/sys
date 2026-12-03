<?php

namespace Tests\Feature;

use App\Models\SmartFreezerRecognition;
use App\Models\SmartFreezerVideo;
use App\Models\SmartFreezerVideoCopy;
use App\Models\User;
use App\Models\Vend;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Our own copy of each Zijia door-session video (Brian, 2026-11-09): copied private into our disk when
 * the push arrives, and played on AI Recognition when their link no longer answers.
 */
class ZijiaVideoCopyTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://jishi1.oss-cn-hangzhou.aliyuncs.com/boxapp/861232069528880/order/SF-50001-1794196595-2/SF-50001-1794196595-2-d1c3-25f-1280x720.mp4';

    private const VIDEO_BYTES = 'mp4-bytes-of-a-door-session';

    private Vend $vend;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('filesystems.default'));
        config([
            'smart_freezer.zijia.video_webhook_token' => 'push-token',
            'smart_freezer.zijia.algorithm.auto_submit' => false,
            'smart_freezer.zijia.video_copy.enabled' => true,
            'smart_freezer.zijia.video_copy.hosts' => ['.aliyuncs.com'],
            // Camera 5 has its own tests below; the rest count one file per push.
            'smart_freezer.zijia.video_copy.extra_cameras' => [],
        ]);
        $this->vend = Vend::create(['code' => 50001, 'machine_type' => Vend::MACHINE_TYPE_SMART_FREEZER, 'is_active' => 1, 'operator_id' => 1]);
    }

    /** What their storage answers now; one fake for the whole test, since a second Http::fake does not replace the first. */
    private int $theirStatus = 200;

    private string $theirType = 'video/mp4';

    private function fakeTheirs(): void
    {
        Http::fake(['jishi1.oss-cn-hangzhou.aliyuncs.com/*' => fn () => Http::response(
            $this->theirStatus === 200 ? self::VIDEO_BYTES : '', $this->theirStatus, ['Content-Type' => $this->theirType],
        )]);
    }

    private function push(string $url = self::URL): void
    {
        $this->postJson('/api/smart-freezer/zijia/videos?token=push-token', [
            'imei' => '861232069528880',
            'orderNo' => 'SF-50001-1794196595-2',
            'videos' => [['camera' => 3, 'url' => $url]],
        ])->assertOk();
    }

    private function viewer(int $operatorId = 1): User
    {
        Permission::findOrCreate('read ai-recognition', 'web');
        $user = User::factory()->create(['operator_id' => $operatorId]);
        $user->givePermissionTo('read ai-recognition');

        return $user;
    }

    public function test_a_push_is_copied_private_into_our_disk(): void
    {
        $this->fakeTheirs();
        $this->push();

        $copy = SmartFreezerVideoCopy::sole();
        $this->assertSame(SmartFreezerVideoCopy::STATUS_COPIED, $copy->status);
        $this->assertSame(strlen(self::VIDEO_BYTES), $copy->bytes);
        $this->assertSame(hash('sha256', self::VIDEO_BYTES), $copy->sha256);
        $this->assertStringStartsWith("freezer-videos/{$this->vend->id}/door/", $copy->path);
        Storage::assertExists($copy->path);
        $this->assertSame(self::VIDEO_BYTES, Storage::get($copy->path));
        $this->assertSame('private', Storage::getVisibility($copy->path));
    }

    public function test_a_video_mark1_found_early_is_copied_too(): void
    {
        $this->fakeTheirs();
        SmartFreezerVideo::create([
            'supplier' => 'zijia', 'vend_id' => $this->vend->id, 'order_no' => 'SF-50001-1794196595-2',
            'video_urls' => [self::URL], 'payload' => ['source' => SmartFreezerVideo::SOURCE_EARLY_FETCH],
        ]);

        $this->assertSame(SmartFreezerVideoCopy::STATUS_COPIED, SmartFreezerVideoCopy::sole()->status);
    }

    public function test_the_same_file_pushed_twice_is_copied_once(): void
    {
        $this->fakeTheirs();
        $this->push();
        $this->push();

        $this->assertSame(1, SmartFreezerVideoCopy::count());
        Http::assertSentCount(1);
    }

    public function test_a_link_outside_their_storage_is_never_fetched(): void
    {
        Http::fake();
        $this->push('https://internal.example.test/secret.mp4');
        $this->push('http://jishi1.oss-cn-hangzhou.aliyuncs.com/plain-http.mp4');

        Http::assertNothingSent();
        $this->assertSame(2, SmartFreezerVideoCopy::where('status', SmartFreezerVideoCopy::STATUS_FAILED)->count());
        $this->assertSame('host not allowed for copying', SmartFreezerVideoCopy::first()->error);
    }

    public function test_a_file_that_is_not_a_video_or_too_large_is_refused(): void
    {
        $this->theirType = 'text/html';
        $this->fakeTheirs();
        $this->push();
        $this->assertSame(SmartFreezerVideoCopy::STATUS_FAILED, SmartFreezerVideoCopy::sole()->status);
        $this->assertStringContainsString('not a video', SmartFreezerVideoCopy::sole()->error);

        config(['smart_freezer.zijia.video_copy.max_bytes' => 5]);
        $this->theirType = 'video/mp4';
        $this->artisan('smart-freezer:copy-zijia-videos', ['--apply' => true])->assertSuccessful();
        $this->assertStringContainsString('too large', SmartFreezerVideoCopy::sole()->error);
        $this->assertSame([], Storage::allFiles());
    }

    public function test_our_copy_plays_first_and_their_link_only_for_our_staff(): void
    {
        $this->fakeTheirs();
        $this->push();
        $video = SmartFreezerVideo::sole();
        $staff = $this->viewer();

        $response = $this->actingAs($staff)->get("/freezer-provider-videos/{$video->id}/0")->assertRedirect();
        $this->assertStringContainsString('freezer-videos/', $response->headers->get('Location'));
        $this->assertDoesNotMatchRegularExpression('/jishi|zijia/i', $response->headers->get('Location'));

        // No copy: our staff get their link while it answers, an operator never does.
        Storage::delete(SmartFreezerVideoCopy::sole()->path);
        $this->actingAs($staff)->get("/freezer-provider-videos/{$video->id}/0")->assertRedirect(self::URL);
        $this->vend->forceFill(['operator_id' => 99])->saveQuietly();
        $this->actingAs($this->viewer(operatorId: 99))->get("/freezer-provider-videos/{$video->id}/0")->assertNotFound();

        // Gone everywhere: a plain 404.
        Cache::flush();
        $this->theirStatus = 404;
        $this->actingAs($staff)->get("/freezer-provider-videos/{$video->id}/0")->assertNotFound();
    }

    public function test_old_supplier_folders_are_copied_out_and_the_row_follows(): void
    {
        $this->fakeTheirs();
        $this->push();
        $copy = SmartFreezerVideoCopy::sole();
        $new = $copy->path;
        $old = str_replace('/door/', '/zijia/', $new);
        Storage::move($new, $old);
        $copy->update(['path' => $old]);

        $this->artisan('smart-freezer:rename-supplier-paths')->assertSuccessful();
        $this->assertSame($old, $copy->fresh()->path, 'dry run changes nothing');

        $this->artisan('smart-freezer:rename-supplier-paths', ['--apply' => true])->assertSuccessful();
        $this->assertSame($new, $copy->fresh()->path);
        Storage::assertExists([$new, $old]);
        $this->assertSame('private', Storage::getVisibility($new));
    }

    public function test_another_operator_cannot_play_it(): void
    {
        $this->fakeTheirs();
        $this->push();
        $video = SmartFreezerVideo::sole();

        $this->actingAs($this->viewer(operatorId: 99))->get("/freezer-provider-videos/{$video->id}/0")->assertNotFound();
    }

    public function test_the_backfill_copies_what_we_do_not_hold(): void
    {
        config(['smart_freezer.zijia.video_copy.enabled' => false]);
        $this->fakeTheirs();
        $this->push();
        $this->assertSame(0, SmartFreezerVideoCopy::count());

        $this->artisan('smart-freezer:copy-zijia-videos')->expectsOutputToContain('1 file(s) to copy')->assertSuccessful();
        $this->assertSame(0, SmartFreezerVideoCopy::count());

        $this->artisan('smart-freezer:copy-zijia-videos', ['--apply' => true])->expectsOutputToContain('copied 1')->assertSuccessful();
        $this->assertSame(SmartFreezerVideoCopy::STATUS_COPIED, SmartFreezerVideoCopy::sole()->status);
        Http::assertSent(fn (Request $request) => $request->url() === self::URL);
    }

    private function useRealVideo(): void
    {
        $bin = trim((string) shell_exec('command -v ffprobe'));
        if ($bin === '') {
            $this->markTestSkipped('ffprobe is not installed here');
        }
        config(['smart_freezer.clips.ffprobe_bin' => $bin]);
        Http::fake(['jishi1.oss-cn-hangzhou.aliyuncs.com/*' => fn () => Http::response(
            file_get_contents(base_path('tests/Fixtures/door-2_5s.mp4')), 200, ['Content-Type' => 'video/mp4'],
        )]);
    }

    public function test_the_copy_records_how_long_the_video_runs_and_the_row_shows_it(): void
    {
        $this->useRealVideo();
        $this->push();

        $ms = SmartFreezerVideoCopy::sole()->duration_ms;
        $this->assertNotNull($ms);
        $this->assertEqualsWithDelta(2500, $ms, 200);

        $row = $this->actingAs($this->viewer())->get('/ai-recognition?date_from=&date_to=')->assertOk()
            ->viewData('page')['props']['recognitions']['data'][0];
        $this->assertSame(3, $row['video_links'][basename(self::URL)]['seconds']);
        $this->assertArrayNotHasKey('pushes', $row);
    }

    public function test_a_file_ffprobe_cannot_read_is_copied_with_no_length(): void
    {
        $this->fakeTheirs();
        $this->push();

        $this->assertSame(SmartFreezerVideoCopy::STATUS_COPIED, SmartFreezerVideoCopy::sole()->status);
        $this->assertNull(SmartFreezerVideoCopy::sole()->duration_ms);
    }

    public function test_the_backfill_measures_copies_made_before_lengths_were_kept(): void
    {
        $this->useRealVideo();
        $this->push();
        SmartFreezerVideoCopy::query()->update(['duration_ms' => null]);

        $this->artisan('smart-freezer:copy-zijia-videos')->expectsOutputToContain('1 copied file(s) with no length yet')->assertSuccessful();
        $this->assertNull(SmartFreezerVideoCopy::sole()->duration_ms);

        $this->artisan('smart-freezer:copy-zijia-videos', ['--apply' => true])->expectsOutputToContain('measured 1')->assertSuccessful();
        $this->assertEqualsWithDelta(2500, SmartFreezerVideoCopy::sole()->duration_ms, 200);
    }

    public function test_the_ai_recognition_row_links_through_mark1_with_no_length_until_measured(): void
    {
        $this->fakeTheirs();
        $this->push();
        $recognition = SmartFreezerRecognition::sole();
        $video = SmartFreezerVideo::sole();

        $row = $this->actingAs($this->viewer())->get('/ai-recognition?date_from=&date_to=')->assertOk()
            ->viewData('page')['props']['recognitions']['data'][0];
        $this->assertSame($recognition->id, $row['id']);
        $this->assertSame([basename(self::URL)], $row['videos']);
        $this->assertSame(route('freezer-provider-videos.show', ['video' => $video->id, 'index' => 0]), $row['video_links'][basename(self::URL)]['href']);
        $this->assertNull($row['video_links'][basename(self::URL)]['seconds']);
    }

    private const CAM5_URL = 'https://jishi1.oss-cn-hangzhou.aliyuncs.com/boxapp/861232069528880/order/SF-50001-1794196595-2/SF-50001-1794196595-2-d1c5-25f-1280x720.mp4';

    /** Their storage, per camera: camera 5's file there or not. */
    private function fakeCameras(bool $cam5There = true): void
    {
        Http::fake(['jishi1.oss-cn-hangzhou.aliyuncs.com/*' => fn (Request $r) => str_contains($r->url(), '-d1c5-') && ! $this->cam5There
            ? Http::response('', 404)
            : Http::response(self::VIDEO_BYTES, 200, ['Content-Type' => 'video/mp4'])]);
        $this->cam5There = $cam5There;
    }

    private bool $cam5There = true;

    public function test_the_extra_camera_link_is_the_pushed_one_with_the_camera_swapped(): void
    {
        config(['smart_freezer.zijia.video_copy.extra_cameras' => [5]]);
        $base = 'https://jishi1.oss-cn-hangzhou.aliyuncs.com/boxapp/1/order/SF-1-2-3/SF-1-2-3-d1c';
        $video = new SmartFreezerVideo(['video_urls' => [$base.'3-25f-1280x720.mp4?door=unopened', $base.'4-25f-1280x720.mp4', 'https://x.test/other.mp4', null]]);

        $this->assertSame([$base.'5-25f-1280x720.mp4'], \App\Services\SmartFreezer\ZijiaVideoCopier::extraUrls($video));

        config(['smart_freezer.zijia.video_copy.extra_cameras' => []]);
        $this->assertSame([], \App\Services\SmartFreezer\ZijiaVideoCopier::extraUrls($video));
    }

    public function test_camera_5_is_copied_and_listed_but_never_sent_to_an_ai(): void
    {
        config(['smart_freezer.zijia.video_copy.extra_cameras' => [5]]);
        $this->fakeCameras();
        $this->push();
        $video = SmartFreezerVideo::sole();

        $this->assertSame([self::URL], $video->fresh()->video_urls);
        $cam5 = SmartFreezerVideoCopy::where('url_hash', SmartFreezerVideoCopy::hashOf(self::CAM5_URL))->sole();
        $this->assertSame(SmartFreezerVideoCopy::STATUS_COPIED, $cam5->status);
        Storage::assertExists($cam5->path);
        $this->assertSame('private', Storage::getVisibility($cam5->path));

        $row = $this->actingAs($viewer = $this->viewer())->get('/ai-recognition?date_from=&date_to=')->assertOk()
            ->viewData('page')['props']['recognitions']['data'][0];
        $this->assertSame([basename(self::URL)], $row['videos']);
        $this->assertSame([[
            'name' => basename(self::CAM5_URL),
            'href' => route('freezer-provider-videos.show', ['video' => $video->id, 'index' => 1]),
            'seconds' => null,
        ]], $row['extra_videos']);

        $this->actingAs($viewer)->get("/freezer-provider-videos/{$video->id}/1")->assertRedirect();
        $this->actingAs($viewer)->get("/freezer-provider-videos/{$video->id}/2")->assertNotFound();
        $this->actingAs($this->viewer(operatorId: 99))->get("/freezer-provider-videos/{$video->id}/1")->assertNotFound();
    }

    public function test_a_camera_5_file_not_there_never_fails_the_copy_and_the_next_push_takes_it(): void
    {
        config(['smart_freezer.zijia.video_copy.extra_cameras' => [5]]);
        $this->fakeCameras(cam5There: false);
        $this->push();

        $this->assertSame(SmartFreezerVideoCopy::STATUS_COPIED, SmartFreezerVideoCopy::where('url_hash', SmartFreezerVideoCopy::hashOf(self::URL))->sole()->status);
        $cam5 = SmartFreezerVideoCopy::where('url_hash', SmartFreezerVideoCopy::hashOf(self::CAM5_URL))->sole();
        $this->assertSame(SmartFreezerVideoCopy::STATUS_FAILED, $cam5->status);
        $row = $this->actingAs($this->viewer())->get('/ai-recognition?date_from=&date_to=')->assertOk()
            ->viewData('page')['props']['recognitions']['data'][0];
        $this->assertSame([], $row['extra_videos']);

        // Their own push for the same order, once the file is up.
        $this->cam5There = true;
        $this->push();
        $this->assertSame(SmartFreezerVideoCopy::STATUS_COPIED, $cam5->fresh()->status);
        $this->assertSame(2, SmartFreezerVideoCopy::count());
    }

    public function test_the_backfill_copies_camera_5_too(): void
    {
        config(['smart_freezer.zijia.video_copy.enabled' => false, 'smart_freezer.zijia.video_copy.extra_cameras' => [5]]);
        $this->fakeCameras();
        $this->push();

        $this->artisan('smart-freezer:copy-zijia-videos')->expectsOutputToContain('2 file(s) to copy')->assertSuccessful();
        $this->artisan('smart-freezer:copy-zijia-videos', ['--apply' => true])->expectsOutputToContain('copied 2')->assertSuccessful();
        $this->assertSame(SmartFreezerVideoCopy::STATUS_COPIED, SmartFreezerVideoCopy::where('url_hash', SmartFreezerVideoCopy::hashOf(self::CAM5_URL))->sole()->status);
    }
}
