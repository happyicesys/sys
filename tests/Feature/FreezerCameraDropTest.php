<?php

namespace Tests\Feature;

use App\Models\FreezerControlCommand;
use App\Models\Vend;
use App\Services\SmartFreezer\CameraDropInSession;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A camera that drops while a freezer door is open cuts every video of that visit (Brian, 2026-11-29; 50001 #309 and
 * #313: camera 3 fell off USB as the lid lifted, the camera server crashed, and both videos ended before the take).
 * CameraDropInSession finds the freezer app's own camera event inside the session's door window.
 */
class FreezerCameraDropTest extends TestCase
{
    use RefreshDatabase;

    /** 50001's 02:32 session on 2026-11-29: started 02:32:07, door closed 02:32:25, camera 3 dropped 02:32:18. */
    private const REF = 'SF-50001-1795890727-4';

    private Vend $vend;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-29 11:00:00');
        $this->vend = Vend::create(['code' => 50001, 'machine_type' => Vend::MACHINE_TYPE_SMART_FREEZER, 'is_active' => 1, 'operator_id' => 1]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function event(string $message, string $at, ?Vend $vend = null, string $source = FreezerControlCommand::SOURCE_EVENT): void
    {
        $command = new FreezerControlCommand;
        $command->forceFill([
            'vend_id' => ($vend ?? $this->vend)->id, 'cmd_id' => 'event-'.uniqid(), 'op' => CameraDropInSession::OP,
            'status' => 'ok', 'response_msg' => $message, 'source' => $source, 'requested_by_name' => 'Machine',
            'created_at' => Carbon::parse($at), 'updated_at' => Carbon::parse($at),
        ])->save();
    }

    private function find(?string $doorClosedAt = '2026-11-29 02:32:25'): ?array
    {
        return app(CameraDropInSession::class)->find($this->vend->id, self::REF, $doorClosedAt ? Carbon::parse($doorClosedAt) : null);
    }

    public function test_the_app_camera_lines_are_read_and_only_a_long_offline_camera_is_harmless(): void
    {
        $this->assertSame(['camera' => 3, 'kind' => 'disconnected', 'code' => 0], CameraDropInSession::parse('camera 3 disconnected (code 0)'));
        $this->assertTrue(CameraDropInSession::cutsVideo('camera 3 disconnected (code 0)'));
        $this->assertTrue(CameraDropInSession::cutsVideo('camera 5 disconnected (code 7)'));
        $this->assertTrue(CameraDropInSession::cutsVideo('camera 3 exception (code 2): 摄像头打开错误'));
        // 50001's dead camera 4 files this every so often: it was not recording, so nothing is cut.
        $this->assertFalse(CameraDropInSession::cutsVideo('camera 4 exception (code 4): 需要复位设备'));
        $this->assertFalse(CameraDropInSession::cutsVideo('mains lost — running on the box battery'));
        $this->assertFalse(CameraDropInSession::cutsVideo(null));
    }

    public function test_the_session_start_comes_from_the_ref_and_a_door_try_ref_too(): void
    {
        $this->assertSame(1795890727, CameraDropInSession::sessionStart(self::REF));
        $this->assertSame(1795890681, CameraDropInSession::sessionStart('SF-50001-1795890681-3R2'));
        $this->assertNull(CameraDropInSession::sessionStart('SDK-123'));
        $this->assertNull(CameraDropInSession::window('SDK-123', null));
    }

    public function test_313_a_drop_while_the_door_was_open_is_found(): void
    {
        $this->event('camera 3 disconnected (code 0)', '2026-11-29 02:32:18');

        $drop = $this->find();

        $this->assertSame(3, $drop['camera']);
        $this->assertSame('02:32:18', $drop['at']->format('H:i:s'));
        $this->assertSame('camera 3 disconnected (code 0)', $drop['text']);
    }

    public function test_only_this_freezer_and_only_inside_the_door_window_count(): void
    {
        $other = Vend::create(['code' => 50002, 'machine_type' => Vend::MACHINE_TYPE_SMART_FREEZER, 'is_active' => 1, 'operator_id' => 1]);
        $this->event('camera 3 disconnected (code 0)', '2026-11-29 02:32:18', $other);
        $this->event('camera 3 disconnected (code 0)', '2026-11-29 02:31:55');   // before the session (−5 s margin: 02:32:02)
        $this->event('camera 3 disconnected (code 0)', '2026-11-29 02:32:40');   // after the close (+10 s margin: 02:32:35)
        $this->event('camera 4 exception (code 4): 需要复位设备', '2026-11-29 02:32:20');
        $this->event('camera 3 disconnected (code 0)', '2026-11-29 02:32:20', null, FreezerControlCommand::SOURCE_PANEL);

        $this->assertNull($this->find());
    }

    public function test_with_no_door_close_known_the_window_runs_five_minutes_from_the_start(): void
    {
        $this->event('camera 5 disconnected (code 0)', '2026-11-29 02:36:30');
        $this->assertNotNull($this->find(null));

        $this->assertNull(app(CameraDropInSession::class)->find($this->vend->id, 'SF-50001-1795890000-1', null));
    }

    public function test_many_sessions_are_judged_in_one_query(): void
    {
        $this->event('camera 3 disconnected (code 0)', '2026-11-29 02:32:18');

        $found = app(CameraDropInSession::class)->findMany([
            313 => [$this->vend->id, self::REF, Carbon::parse('2026-11-29 02:32:25')],
            317 => [$this->vend->id, 'SF-50001-1795897100-5', Carbon::parse('2026-11-29 04:18:40')],
            1 => [null, self::REF, null],
        ]);

        $this->assertSame([313], array_keys($found));
    }
}
