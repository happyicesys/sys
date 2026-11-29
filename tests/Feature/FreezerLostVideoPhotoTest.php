<?php

namespace Tests\Feature;

use App\Jobs\TakeLostVideoPhoto;
use App\Models\FreezerControlCommand;
use App\Models\SmartFreezerRecognition;
use App\Models\Vend;
use App\Services\SmartFreezer\CameraDropInSession;
use App\Services\SmartFreezer\LostVideoPhoto;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * A sale whose video is lost gets a camera-3 photo right after the lid closed (Brian, 2026-11-29, #321 on 50001: camera 3
 * dropped at 21:13:58, the video ends before the take; a photo of camera 3 an hour later showed the Samanco pack gone).
 * Our own AI compares that photo with the scene before the sale instead of waiting for the next customer.
 */
class FreezerLostVideoPhotoTest extends TestCase
{
    use RefreshDatabase;

    /** #321: session started 21:13:40, door closed ~21:14:08, camera 3 dropped 21:13:58. */
    private const REF = 'SF-50001-1795958020-7';

    private Vend $vend;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-29 21:14:30');
        Queue::fake();
        Cache::flush();
        $this->vend = Vend::create(['code' => 50001, 'machine_type' => Vend::MACHINE_TYPE_SMART_FREEZER, 'is_active' => 1, 'operator_id' => 1, 'apk_version_code' => 63]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function recognition(string $ref = self::REF, array $extra = []): SmartFreezerRecognition
    {
        return SmartFreezerRecognition::create(array_merge([
            'vend_id' => $this->vend->id, 'trade_id' => $ref, 'session_ref' => $ref,
            'status' => SmartFreezerRecognition::STATUS_SUBMITTED,
        ], $extra));
    }

    private function cameraDrop(string $at = '2026-11-29 21:13:58'): void
    {
        $c = new FreezerControlCommand;
        $c->forceFill([
            'vend_id' => $this->vend->id, 'cmd_id' => 'event-'.uniqid(), 'op' => CameraDropInSession::OP, 'status' => 'ok',
            'response_msg' => 'camera 3 disconnected (code 0)', 'source' => FreezerControlCommand::SOURCE_EVENT,
            'requested_by_name' => 'Machine', 'created_at' => Carbon::parse($at), 'updated_at' => Carbon::parse($at),
        ])->save();
    }

    private function step(SmartFreezerRecognition $r): ?int
    {
        return app(LostVideoPhoto::class)->step($r->id);
    }

    private function ourPhotos(SmartFreezerRecognition $r)
    {
        return FreezerControlCommand::where('op', 'photo')->where('requested_by_name', LostVideoPhoto::requestedBy($r->id))->get();
    }

    public function test_321_a_camera_drop_queues_one_photo_per_session(): void
    {
        $this->cameraDrop();
        $r = $this->recognition();

        app(LostVideoPhoto::class)->consider($r);
        app(LostVideoPhoto::class)->consider($r);   // Zijia's own push opens the same session again ~6 min later

        Queue::assertPushed(TakeLostVideoPhoto::class, 1);
        Queue::assertPushed(TakeLostVideoPhoto::class, fn ($job) => $job->recognitionId === $r->id);
    }

    public function test_zijia_401_alone_also_counts_as_a_lost_video(): void
    {
        $r = $this->recognition(extra: ['order_status' => 401, 'status' => SmartFreezerRecognition::STATUS_FAILED]);

        app(LostVideoPhoto::class)->consider($r);

        Queue::assertPushed(TakeLostVideoPhoto::class, 1);
    }

    public function test_a_whole_video_a_skipped_door_try_or_a_switched_off_config_take_no_photo(): void
    {
        app(LostVideoPhoto::class)->consider($this->recognition());   // no drop, no 401

        $this->cameraDrop();
        app(LostVideoPhoto::class)->consider($this->recognition(self::REF.'R2', ['status' => SmartFreezerRecognition::STATUS_SKIPPED]));

        config(['smart_freezer.lost_video_photo.enabled' => false]);
        Cache::flush();
        app(LostVideoPhoto::class)->consider(SmartFreezerRecognition::where('session_ref', self::REF)->first());

        Queue::assertNotPushed(TakeLostVideoPhoto::class);
    }

    public function test_the_job_sends_a_camera_3_photo_named_after_the_sale_then_stops_once_it_arrived(): void
    {
        $this->cameraDrop();
        $r = $this->recognition();

        $this->assertSame(LostVideoPhoto::CHECK_AFTER_SECONDS, $this->step($r));
        $sent = $this->ourPhotos($r);
        $this->assertCount(1, $sent);
        $this->assertSame(['cameraId' => 3], $sent[0]->args);
        $this->assertSame('HappyIce AI: after lost video #'.$r->id, $sent[0]->requested_by_name);

        // still waiting for the machine's answer: look again later, send nothing new
        $this->assertSame(LostVideoPhoto::BUSY_WAIT_SECONDS, $this->step($r));
        $this->assertCount(1, $this->ourPhotos($r));

        $sent[0]->update(['status' => 'ok', 'attachment_path' => 'freezer-photos/1/x-cam3.jpg', 'responded_at' => now()]);
        $this->assertNull($this->step($r));
        $this->assertCount(1, $this->ourPhotos($r));
    }

    public function test_a_camera_that_does_not_answer_is_asked_again_up_to_three_times(): void
    {
        $this->cameraDrop();
        $r = $this->recognition();

        for ($i = 0; $i < 3; $i++) {
            $this->assertSame(LostVideoPhoto::CHECK_AFTER_SECONDS, $this->step($r));
            $this->ourPhotos($r)->last()->update(['status' => 'indeterminate', 'response_msg' => 'camera 3 did not answer']);
        }

        $this->assertNull($this->step($r));
        $this->assertCount(3, $this->ourPhotos($r));
    }

    public function test_it_waits_for_another_command_and_never_photographs_a_newer_customer(): void
    {
        $this->cameraDrop();
        $r = $this->recognition();
        FreezerControlCommand::create([
            'vend_id' => $this->vend->id, 'cmd_id' => 'other-1', 'op' => 'diag', 'status' => FreezerControlCommand::STATUS_PENDING,
            'source' => 'mark1', 'expires_at' => now()->addSeconds(30),
        ]);

        $this->assertSame(LostVideoPhoto::BUSY_WAIT_SECONDS, $this->step($r));
        $this->assertCount(0, $this->ourPhotos($r));

        FreezerControlCommand::where('cmd_id', 'other-1')->update(['status' => 'ok']);
        $this->recognition('SF-50001-1795958090-8');   // the next customer opened the freezer at 21:14:50

        $this->assertNull($this->step($r));
        $this->assertCount(0, $this->ourPhotos($r));
    }

    public function test_a_session_over_an_hour_old_gets_no_photo(): void
    {
        $this->cameraDrop();
        $r = $this->recognition();
        Carbon::setTestNow('2026-11-29 22:20:00');

        $this->assertNull($this->step($r));
        $this->assertCount(0, $this->ourPhotos($r));
    }
}
