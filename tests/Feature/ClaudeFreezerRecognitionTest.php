<?php

namespace Tests\Feature;

use App\Jobs\RunClaudeFreezerRecognition;
use App\Models\Product;
use App\Models\SmartFreezerClaudeRecognition as ClaudeRow;
use App\Models\SmartFreezerRecognition;
use App\Models\SmartFreezerVideo;
use App\Models\User;
use App\Models\Vend;
use App\Models\VendChannel;
use App\Models\VendTransaction;
use App\Models\ZijiaSkuApplication;
use App\Services\SmartFreezer\Claude\CallUsage;
use App\Services\SmartFreezer\Claude\CameraPosition;
use App\Services\SmartFreezer\Claude\CatalogProduct;
use App\Services\SmartFreezer\Claude\ClaudeAccuracyEvaluation;
use App\Services\SmartFreezer\Claude\ClaudeCostMoney;
use App\Services\SmartFreezer\Claude\ClaudeFreezerCounter;
use App\Services\SmartFreezer\Claude\ClaudeModelChoice;
use App\Services\SmartFreezer\Claude\ClaudeShadowRecognitionService;
use App\Services\SmartFreezer\Claude\ClaudeWorkedExamples;
use App\Services\SmartFreezer\Claude\ClaudeZijiaComparison;
use App\Services\SmartFreezer\Claude\CombinedCount;
use App\Services\SmartFreezer\Claude\CountFailed;
use App\Services\SmartFreezer\Claude\DoorFrame;
use App\Services\SmartFreezer\Claude\DoorFrameSource;
use App\Services\SmartFreezer\Claude\FfmpegDoorFrames;
use App\Services\SmartFreezer\Claude\FreezerCount;
use App\Services\SmartFreezer\Claude\FreezerCounter;
use App\Services\SmartFreezer\Claude\ProductViews;
use App\Services\SmartFreezer\Claude\SectionMap;
use App\Services\SmartFreezer\Claude\WorkedExample;
use App\Services\SmartFreezer\ZijiaVideoCopier;
use Carbon\Carbon;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Permission;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Claude counts each freezer door session beside Zijia (Brian, 2026-11-13), shadow only: one billed call per
 * session, its cost kept, its count judged with Zijia's own rule and compared on AI Recognition — and nothing
 * it says charges, refunds or moves stock.
 */
class ClaudeFreezerRecognitionTest extends TestCase
{
    use RefreshDatabase;

    private const REF = 'SF-50001-1794482528-4';

    private Vend $vend;

    private Product $basque;

    private Product $magnum;

    private FakeFreezerCounter $counter;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-13 12:00:00');
        config([
            'services.anthropic.api_key' => 'test-key',
            'smart_freezer.claude_recognition.enabled' => true,
            'smart_freezer.claude_recognition.vends' => [],
            'smart_freezer.zijia.algorithm.auto_submit' => false,
            'smart_freezer.zijia.video_copy.enabled' => false,
            'smart_freezer.claude_recognition.runs' => 1,
            'smart_freezer.claude_recognition.max_runs' => 1,
        ]);
        $this->vend = Vend::create(['code' => 50001, 'machine_type' => Vend::MACHINE_TYPE_SMART_FREEZER, 'is_active' => 1, 'operator_id' => 1]);
        $this->basque = Product::forceCreate(['code' => 'CC-01', 'name' => 'Basque Cheesecake', 'operator_id' => 1, 'barcode' => '9726436016148']);
        $this->magnum = Product::forceCreate(['code' => 'MG-01', 'name' => 'Magnum Classic', 'operator_id' => 1, 'barcode' => '8888']);
        foreach ([[11, $this->basque], [21, $this->magnum]] as [$code, $product]) {
            VendChannel::create(['vend_id' => $this->vend->id, 'code' => $code, 'qty' => 4, 'capacity' => 5, 'amount' => 240,
                'product_id' => $product->id, 'is_active' => 1, 'error_rate_json' => []]);
        }
        $this->counter = new FakeFreezerCounter;
        $this->app->instance(FreezerCounter::class, $this->counter);
        $this->app->instance(DoorFrameSource::class, new FakeDoorFrames);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function zijia(array $attributes = []): SmartFreezerRecognition
    {
        $recognition = SmartFreezerRecognition::create($attributes + [
            'vend_id' => $this->vend->id, 'trade_id' => self::REF, 'session_ref' => self::REF,
            'status' => SmartFreezerRecognition::STATUS_PENDING,
        ]);
        SmartFreezerVideo::create([
            'supplier' => 'zijia', 'vend_id' => $this->vend->id, 'smart_freezer_recognition_id' => $recognition->id,
            'order_no' => $recognition->trade_id, 'payload' => ['orderNo' => $recognition->trade_id],
            'video_urls' => ["https://oss.example.cn/{$recognition->trade_id}-d1c3-25f-1280x720.mp4"],
        ]);

        return $recognition;
    }

    /** @param  array<int, int>  $units  product id => units paid */
    private function sale(array $units, array $meta = []): VendTransaction
    {
        $transf = [];
        foreach ($units as $productId => $n) {
            for ($i = 0; $i < $n; $i++) {
                $transf[] = ['goods_id' => $productId, 'Price' => 240];
            }
        }

        return VendTransaction::forceCreate([
            'order_id' => 'O-'.uniqid(), 'vend_id' => $this->vend->id, 'vend_channel_id' => 0, 'amount' => 240 * array_sum($units),
            'transaction_datetime' => Carbon::now(), 'gst_vat_rate' => 9, 'operator_id' => 1, 'is_multiple' => false,
            'vend_transaction_json' => ['SFREF' => self::REF, 'transf_info' => $transf],
            'meta_json' => $meta ?: null,
        ]);
    }

    private function service(): ClaudeShadowRecognitionService
    {
        return app(ClaudeShadowRecognitionService::class);
    }

    /** @param  array  $items  count lines, or product id => units taken */
    private function counted(array $items, int $input = 25800, int $output = 1800): FreezerCount
    {
        if ($items !== [] && ! is_array(reset($items))) {
            $items = array_map(fn ($id, $n) => ['product_id' => (int) $id, 'taken' => (int) $n, 'returned' => 0], array_keys($items), $items);
        }

        return new FreezerCount($items, [], 1, 90, false, [], 'took one Basque', ['items' => $items, 'unknown_items' => [], 'notes' => 'took one Basque'],
            new CallUsage('claude-opus-5-5', 'msg_1', 'end_turn', $input, $output, 0, 0));
    }

    public function test_a_session_opened_by_zijia_gets_one_claude_row_and_one_job(): void
    {
        Queue::fake();
        $recognition = $this->zijia();
        $service = app(\App\Services\SmartFreezer\FreezerRecognitionService::class);
        $video = $recognition->videos()->first();
        $push = \App\Services\SmartFreezer\Zijia\ZijiaVideoPush::fromPayload(['orderNo' => self::REF, 'deviceNo' => '861232069528880']);

        $service->open($video, $push, $this->vend);
        $service->open($video, $push, $this->vend);

        $this->assertSame(1, ClaudeRow::count());
        $this->assertSame(ClaudeRow::STATUS_PENDING, ClaudeRow::first()->status);
        Queue::assertPushed(RunClaudeFreezerRecognition::class, 1);
    }

    public function test_claude_is_not_called_when_a_camera_dropped_while_the_door_was_open(): void
    {
        // Brian, 2026-11-29 (#313: US$0.25 for "nothing taken" from 1.9 s of video): the take is not on the video.
        $this->sale([$this->basque->id => 1]);
        $at = Carbon::createFromTimestamp(1794482528 + 20, config('app.timezone'));
        (new \App\Models\FreezerControlCommand)->forceFill([
            'vend_id' => $this->vend->id, 'cmd_id' => 'event-cam3', 'op' => 'camera', 'status' => 'ok',
            'response_msg' => 'camera 3 disconnected (code 0)', 'source' => 'event', 'requested_by_name' => 'Machine',
            'created_at' => $at, 'updated_at' => $at,
        ])->save();
        $recognition = $this->zijia(['status' => SmartFreezerRecognition::STATUS_FAILED, 'order_status' => 401,
            'vend_transaction_id' => VendTransaction::sole()->id]);
        $row = ClaudeRow::create(['smart_freezer_recognition_id' => $recognition->id, 'status' => 'pending']);

        $this->service()->run($row);

        $this->assertSame(ClaudeRow::STATUS_SKIPPED, $row->fresh()->status);
        $this->assertSame(ClaudeShadowRecognitionService::VIDEO_INCOMPLETE, $row->fresh()->status_reason);
        $this->assertSame([], $this->counter->catalogs, 'no call was made');

        // A person's own command still sends it.
        $this->counter->answers[] = $this->counted([]);
        ClaudeRow::whereKey($row->id)->update(['status' => 'pending', 'status_reason' => null]);
        $this->assertSame(ClaudeRow::STATUS_DONE, $this->service()->run($row->fresh(), true)->status);
    }

    public function test_our_own_ai_never_decides_whether_claude_runs(): void
    {
        // Brian, 2026-11-21 (reversing 11-19): our AI is still learning and runs alongside on its own. Whenever Zijia cannot
        // settle a session Claude counts, whatever ours said, and Claude never waits for ours (#222: Zijia failed, ours
        // matched the paid order wrongly, and Claude was skipped).
        config(['smart_freezer.claude_recognition.only_when_needed' => true, 'queue.default' => 'redis',
            'smart_freezer.own_ai.enabled' => true, 'smart_freezer.own_ai.vends' => [], 'smart_freezer.own_ai.worker_priority' => ['mini', 'm1']]);
        Queue::fake();
        $this->sale([$this->basque->id => 1]);
        $link = app(\App\Services\SmartFreezer\OwnAi\OwnAiLink::class);
        $ours = fn (SmartFreezerRecognition $r, array $items, bool $auto = true) => $link->receive('freezer-ai/results/mini',
            json_encode(['session' => $r->id, 'items' => $items, 'confidence' => 90, 'auto' => $auto]));

        // Zijia could not settle it and ours matched the paid order, sure of it: Claude counts anyway.
        $a = $this->zijia(['trade_id' => 'SDK-a', 'verdict' => 'took_less']);
        $ours($a, [(string) $this->basque->id => 1]);
        $rowA = ClaudeRow::create(['smart_freezer_recognition_id' => $a->id, 'status' => 'pending']);
        $this->counter->answers[] = $this->counted([]);
        (new RunClaudeFreezerRecognition($rowA->id))->handle($this->service());
        $this->assertSame(ClaudeRow::STATUS_DONE, $rowA->fresh()->status);

        // Zijia failed outright and ours has not answered: Claude does not wait for ours.
        $b = $this->zijia(['trade_id' => 'SDK-b', 'verdict' => 'unrecognised']);
        $rowB = ClaudeRow::create(['smart_freezer_recognition_id' => $b->id, 'status' => 'pending']);
        $this->counter->answers[] = $this->counted([]);
        (new RunClaudeFreezerRecognition($rowB->id))->handle($this->service());
        $this->assertSame(ClaudeRow::STATUS_DONE, $rowB->fresh()->status);

        // A row skipped under the old rule still reads as settled by our AI on the page.
        $c = $this->zijia(['trade_id' => 'SDK-c', 'verdict' => 'took_less']);
        $rowC = ClaudeRow::create(['smart_freezer_recognition_id' => $c->id, 'status' => ClaudeRow::STATUS_SKIPPED,
            'status_reason' => ClaudeShadowRecognitionService::OWN_AI_MATCHED]);
        $this->assertSame(CombinedCount::SETTLE, ClaudeShadowRecognitionService::combined($rowC, $c, ['claude' => null, 'zijia' => null])['outcome']);
    }

    public function test_only_when_needed_claude_waits_for_zijia_and_skips_a_session_zijia_matched(): void
    {
        config(['smart_freezer.claude_recognition.only_when_needed' => true, 'queue.default' => 'redis']);
        Queue::fake();
        $recognition = $this->zijia();
        $row = ClaudeRow::create(['smart_freezer_recognition_id' => $recognition->id, 'status' => 'pending']);

        // Zijia has not judged yet: no call, the job looks again in a minute.
        (new RunClaudeFreezerRecognition($row->id))->handle($this->service());
        $this->assertSame([], $this->counter->catalogs);
        $this->assertSame(ClaudeRow::STATUS_PENDING, $row->fresh()->status);
        Queue::assertPushed(RunClaudeFreezerRecognition::class, 1);

        // Zijia matched the paid order: the "together" rule settles it whatever Claude says, so no call.
        $recognition->update(['verdict' => 'match']);
        (new RunClaudeFreezerRecognition($row->id))->handle($this->service());
        $this->assertSame([], $this->counter->catalogs);
        $this->assertSame([ClaudeRow::STATUS_SKIPPED, ClaudeShadowRecognitionService::ZIJIA_MATCHED], [$row->fresh()->status, $row->fresh()->status_reason]);
        $this->assertSame(CombinedCount::SETTLE, ClaudeShadowRecognitionService::combined($row->fresh(), $recognition, ['claude' => null, 'zijia' => null])['outcome']);

        // Zijia differs from the order: Claude counts.
        $other = $this->zijia(['trade_id' => 'SF-50001-1794482600-5', 'session_ref' => 'SF-50001-1794482600-5', 'verdict' => 'took_less']);
        $otherRow = ClaudeRow::create(['smart_freezer_recognition_id' => $other->id, 'status' => 'pending']);
        $this->counter->answers[] = $this->counted([]);
        (new RunClaudeFreezerRecognition($otherRow->id))->handle($this->service());
        $this->assertSame(ClaudeRow::STATUS_DONE, $otherRow->fresh()->status);

        // Zijia never answered within the wait: Claude counts anyway.
        $late = $this->zijia(['trade_id' => 'SF-50001-1794482700-6', 'session_ref' => 'SF-50001-1794482700-6']);
        $lateRow = ClaudeRow::create(['smart_freezer_recognition_id' => $late->id, 'status' => 'pending']);
        $lateRow->forceFill(['created_at' => now()->subMinutes(31)])->save();
        $this->counter->answers[] = $this->counted([]);
        (new RunClaudeFreezerRecognition($lateRow->id))->handle($this->service());
        $this->assertSame(ClaudeRow::STATUS_DONE, $lateRow->fresh()->status);
    }

    public function test_nothing_is_opened_while_it_is_switched_off_without_a_key_or_on_an_unlisted_machine(): void
    {
        Queue::fake();
        $recognition = $this->zijia();

        foreach ([
            ['smart_freezer.claude_recognition.enabled' => false],
            ['services.anthropic.api_key' => ''],
            ['smart_freezer.claude_recognition.vends' => ['50002']],
        ] as $off) {
            $this->counter->configured = ($off['services.anthropic.api_key'] ?? 'x') !== '';
            config(array_merge(['smart_freezer.claude_recognition.enabled' => true, 'smart_freezer.claude_recognition.vends' => []], $off));
            $this->service()->schedule($recognition->fresh('vend'));
        }

        $this->assertSame(0, ClaudeRow::count());
        Queue::assertNothingPushed();
    }

    public function test_a_count_is_stored_with_its_cost_and_judged_with_zijias_rule(): void
    {
        $recognition = $this->zijia();
        $this->sale([$this->basque->id => 1]);
        $row = ClaudeRow::create(['smart_freezer_recognition_id' => $recognition->id, 'status' => ClaudeRow::STATUS_PENDING]);
        $this->counter->answers[] = $this->counted([['product_id' => $this->basque->id, 'taken' => 2, 'returned' => 1]]);

        $row = $this->service()->run($row);

        $this->assertSame(ClaudeRow::STATUS_DONE, $row->status);
        $this->assertEquals([$this->basque->id => 1], $row->items, 'taken 2, put 1 back: one left the cabinet');
        $this->assertSame('match', $row->verdict);
        // 25,800 in × $4 + 1,800 out × $20 per million = $0.1392.
        $this->assertSame(139_200, $row->cost_usd_micros);
        $this->assertSame('S$0.18', $row->costText(), 'US$0.1392 at 1.29');
        $this->assertSame([3, 3, 4, 4], array_column($row->frames['sent'], 'camera'));
        $this->assertSame([$this->basque->id, $this->magnum->id], $row->frames['catalog']);
        $this->assertSame(['Basque Cheesecake', 'Magnum Classic'], array_map(fn (CatalogProduct $p) => $p->name, $this->counter->catalogs[0]));
        $this->assertSame([['11'], ['21']], array_map(fn (CatalogProduct $p) => $p->sections, $this->counter->catalogs[0]));
    }

    public function test_it_never_touches_the_sale_the_zijia_row_or_the_stock(): void
    {
        $recognition = $this->zijia(['status' => SmartFreezerRecognition::STATUS_COMPLETED, 'verdict' => 'match', 'items' => ['9726436016148' => 1]]);
        $sale = $this->sale([$this->basque->id => 1]);
        $before = [$sale->fresh()->toArray(), $recognition->fresh()->toArray(), VendChannel::orderBy('id')->pluck('qty')->all()];
        $row = ClaudeRow::create(['smart_freezer_recognition_id' => $recognition->id, 'status' => ClaudeRow::STATUS_PENDING]);
        $this->counter->answers[] = $this->counted([['product_id' => $this->magnum->id, 'taken' => 3, 'returned' => 0]]);

        $this->assertSame('mixed', $this->service()->run($row)->verdict);

        $this->assertEquals($before, [$sale->fresh()->toArray(), $recognition->fresh()->toArray(), VendChannel::orderBy('id')->pluck('qty')->all()]);
    }

    public function test_a_row_is_sent_once_even_when_run_twice(): void
    {
        $recognition = $this->zijia();
        $row = ClaudeRow::create(['smart_freezer_recognition_id' => $recognition->id, 'status' => ClaudeRow::STATUS_PENDING]);
        $this->counter->answers[] = $this->counted([]);

        $this->service()->run($row);
        $this->service()->run(ClaudeRow::find($row->id));
        (new RunClaudeFreezerRecognition($row->id))->handle($this->service());

        $this->assertCount(1, $this->counter->catalogs);
    }

    public function test_the_daily_limit_stops_automatic_calls_but_not_a_person(): void
    {
        config(['smart_freezer.claude_recognition.daily_limit' => 1]);
        $first = $this->zijia();
        ClaudeRow::create(['smart_freezer_recognition_id' => $first->id, 'status' => ClaudeRow::STATUS_DONE, 'started_at' => Carbon::now()]);
        $second = $this->zijia(['trade_id' => 'SF-50001-1794482580-5', 'session_ref' => 'SF-50001-1794482580-5']);
        $row = ClaudeRow::create(['smart_freezer_recognition_id' => $second->id, 'status' => ClaudeRow::STATUS_PENDING]);

        $row = $this->service()->run($row);
        $this->assertSame(ClaudeRow::STATUS_SKIPPED, $row->status);
        $this->assertSame('daily limit of Claude calls reached', $row->status_reason);
        $this->assertSame([], $this->counter->catalogs);

        $row->update(['status' => ClaudeRow::STATUS_PENDING]);
        $this->counter->answers[] = $this->counted([]);
        $this->assertSame(ClaudeRow::STATUS_DONE, $this->service()->run($row, byPerson: true)->status);
    }

    public function test_the_monthly_budget_stops_every_call_even_a_persons(): void
    {
        config(['smart_freezer.claude_recognition.monthly_budget_usd' => 0.2]);
        $first = $this->zijia();
        ClaudeRow::create(['smart_freezer_recognition_id' => $first->id, 'status' => ClaudeRow::STATUS_DONE,
            'started_at' => Carbon::now(), 'cost_usd_micros' => 200_000]);
        ClaudeRow::create(['smart_freezer_recognition_id' => $this->zijia(['trade_id' => 'T-old', 'session_ref' => null])->id,
            'status' => ClaudeRow::STATUS_DONE, 'started_at' => Carbon::now()->subMonth(), 'cost_usd_micros' => 9_000_000]);
        $row = ClaudeRow::create(['smart_freezer_recognition_id' => $this->zijia(['trade_id' => 'SF-50001-1794482580-5', 'session_ref' => 'SF-50001-1794482580-5'])->id,
            'status' => ClaudeRow::STATUS_PENDING]);

        $row = $this->service()->run($row, byPerson: true);

        $this->assertSame(ClaudeRow::STATUS_SKIPPED, $row->status);
        $this->assertSame('monthly Claude budget of US$0.2 reached', $row->status_reason);
        $this->assertSame([], $this->counter->catalogs);
        $this->assertSame(200_000, $this->service()->spentThisMonthUsdMicros(), 'last month does not count');
    }

    public function test_a_door_try_that_did_not_open_is_not_sent(): void
    {
        $recognition = $this->zijia(['status' => SmartFreezerRecognition::STATUS_SKIPPED, 'status_reason' => 'another try opened']);
        $row = ClaudeRow::create(['smart_freezer_recognition_id' => $recognition->id, 'status' => ClaudeRow::STATUS_PENDING]);

        $this->assertSame(ClaudeRow::STATUS_SKIPPED, $this->service()->run($row)->status);
        $this->assertSame([], $this->counter->catalogs);
    }

    public function test_a_declined_call_is_failed_and_its_cost_still_kept(): void
    {
        $recognition = $this->zijia();
        $row = ClaudeRow::create(['smart_freezer_recognition_id' => $recognition->id, 'status' => ClaudeRow::STATUS_PENDING]);
        $this->counter->answers[] = new CountFailed('Claude declined this session', new CallUsage('claude-opus-5-5', 'msg_2', 'refusal', 20000, 100, 0, 0));

        $row = $this->service()->run($row);

        $this->assertSame(ClaudeRow::STATUS_FAILED, $row->status);
        $this->assertSame('Claude declined this session', $row->status_reason);
        $this->assertSame(82_000, $row->cost_usd_micros);
    }

    public function test_a_sale_landing_later_is_judged_by_the_sweep(): void
    {
        $recognition = $this->zijia();
        $row = ClaudeRow::create(['smart_freezer_recognition_id' => $recognition->id, 'status' => ClaudeRow::STATUS_PENDING]);
        $this->counter->answers[] = $this->counted([]);
        $row = $this->service()->run($row);
        $this->assertNull($row->verdict);
        $this->assertSame('sale not found yet for '.self::REF, $row->status_reason);

        $this->sale([$this->basque->id => 1]);
        $this->artisan('smart-freezer:claude-recognition', ['--evaluate' => true])->assertSuccessful();

        $this->assertSame('took_less', $row->fresh()->verdict);
    }

    public function test_the_counter_sends_frames_and_photos_but_never_what_was_paid_and_reads_the_bill(): void
    {
        $history = new \ArrayObject;
        $stack = HandlerStack::create(new MockHandler([new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => 'msg_9', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
            'content' => [
                ['type' => 'thinking', 'thinking' => '', 'signature' => 'sig'],
                ['type' => 'text', 'text' => json_encode([
                    'items' => [['product_id' => 7, 'taken' => 1, 'returned' => 0], ['product_id' => 999, 'taken' => 1, 'returned' => 0]],
                    'unknown_items' => [['description' => 'a blue cup', 'taken' => 1]],
                    'people_seen' => 2, 'confidence' => 140, 'needs_review' => true, 'reasons' => ['two_people', 'made_up'], 'notes' => 'Two hands.',
                ])],
            ],
            'stop_reason' => 'end_turn', 'stop_sequence' => null,
            'usage' => ['input_tokens' => 25800, 'output_tokens' => 1800, 'cache_creation_input_tokens' => 0, 'cache_read_input_tokens' => 0],
        ]))]));
        $stack->push(Middleware::history($history));
        $counter = new ClaudeFreezerCounter(new GuzzleClient(['handler' => $stack]));

        $count = $counter->count(
            [new DoorFrame(3, 0, 11000, 'jpeg-a'), new DoorFrame(4, 5400, 11000, 'jpeg-b')],
            [new CatalogProduct(7, 'Basque Cheesecake', 'CC-01', ['11'], 'photo'), new CatalogProduct(8, 'Magnum Classic', null, ['21'], null)],
            self::REF.' on machine 50001',
        );

        $body = json_decode((string) $history[0]['request']->getBody(), true);
        $this->assertSame('claude-opus-5-5', $body['model']);
        $this->assertSame('default', $body['fallbacks']);
        $this->assertSame('high', $body['output_config']['effort']);
        $this->assertSame('json_schema', $body['output_config']['format']['type']);
        $images = array_values(array_filter($body['messages'][0]['content'], fn ($b) => $b['type'] === 'image'));
        $this->assertCount(3, $images, 'one product photo and two frames');
        $text = implode("\n", array_column(array_filter($body['messages'][0]['content'], fn ($b) => $b['type'] === 'text'), 'text'));
        $this->assertStringContainsString('Product id 7: Basque Cheesecake (item code CC-01), in section 11.', $text);
        $this->assertStringContainsString('Camera 4 at 5.4 s:', $text);
        $this->assertStringNotContainsStringIgnoringCase('paid', $text, 'Claude counts blind');

        $this->assertSame([['product_id' => 7, 'taken' => 1, 'returned' => 0]], $count->items);
        $this->assertSame(['product id 999 (not on this freezer)', 'a blue cup'], array_column($count->unknownItems, 'description'));
        $this->assertSame(100, $count->confidence);
        $this->assertSame(['two_people'], $count->reasons);
        $this->assertSame(139_200, $count->usage->costUsdMicros());
    }

    public function test_a_cut_off_answer_fails_with_its_bill(): void
    {
        $stack = HandlerStack::create(new MockHandler([new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => 'msg_3', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5',
            'content' => [['type' => 'text', 'text' => '{"items":[']],
            'stop_reason' => 'max_tokens', 'stop_sequence' => null,
            'usage' => ['input_tokens' => 1000, 'output_tokens' => 16000],
        ]))]));

        try {
            (new ClaudeFreezerCounter(new GuzzleClient(['handler' => $stack])))->count([new DoorFrame(3, 0, 1000, 'x')], [], 'S');
            $this->fail('expected a failed count');
        } catch (CountFailed $e) {
            $this->assertSame('claude-sonnet-5-5', $e->usage->model, 'the model that answered is the one priced');
            $this->assertSame(1000 * 2 + 16000 * 10, $e->usage->costUsdMicros());
        }
    }

    public function test_the_camera_is_read_from_the_file_name_and_frames_spread_over_the_video(): void
    {
        $this->assertSame(3, FfmpegDoorFrames::cameraOf('https://x/boxapp/1/order/SF-1/SF-1-d1c3-25f-1280x720.mp4?a=1'));
        $this->assertSame(5, FfmpegDoorFrames::cameraOf('https://x/SF-1-d1c5-25f-1280x720.mp4'));
        $this->assertNull(FfmpegDoorFrames::cameraOf('https://x/clip.mp4'));
        $this->assertSame([0, 3600, 7200, 10800], FfmpegDoorFrames::moments(11000, 4));
        // First and last kept for the baskets before and after; the rest go where the hand moves.
        $this->assertSame([0, 2000, 3000, 4000, 5000, 6000, 8680], FfmpegDoorFrames::moments(8880, 7, [2000, 6000]));
        $this->assertSame([0, 4440, 8680], FfmpegDoorFrames::moments(8880, 3, [4440, 4440]));
    }

    public function test_the_frame_budget_is_per_session_and_split_over_the_cameras_with_video(): void
    {
        $this->assertSame(30, FfmpegDoorFrames::framesPerCamera(30, 1));
        $this->assertSame(15, FfmpegDoorFrames::framesPerCamera(30, 2));
        $this->assertSame(2, FfmpegDoorFrames::framesPerCamera(3, 2), 'never fewer than before and after');
        $this->assertSame(0, FfmpegDoorFrames::framesPerCamera(30, 0));
    }

    public function test_worked_examples_carry_the_confirmed_count_and_never_the_session_itself(): void
    {
        // #A: a person adjusted it; #B: Zijia's count stands; #C: the session being counted.
        $saleA = $this->sale([$this->basque->id => 1], ['correction' => ['basket' => [$this->magnum->id => 2]]]);
        $a = $this->zijia(['trade_id' => 'SF-50001-1794400000-1', 'session_ref' => 'SF-50001-1794400000-1', 'status' => 'completed',
            'verdict' => 'took_more', 'vend_transaction_id' => $saleA->id, 'verdict_lines' => [['product_id' => $this->magnum->id, 'paid' => 0, 'taken' => 1]]]);
        $b = $this->zijia(['trade_id' => 'SF-50001-1794400001-2', 'session_ref' => 'SF-50001-1794400001-2', 'status' => 'completed',
            'verdict' => 'match', 'verdict_lines' => [['product_id' => $this->basque->id, 'paid' => 1, 'taken' => 1]]]);
        $c = $this->zijia(['status' => 'completed']);
        config(['smart_freezer.claude_recognition.examples' => [$c->id, $b->id, $a->id], 'smart_freezer.claude_recognition.max_examples' => 2]);

        $this->assertSame([[$this->magnum->id => 2], 'person'], ClaudeWorkedExamples::confirmedCount($a), "a person's Adjust Qty is the answer");
        $this->assertSame([[$this->basque->id => 1], 'zijia'], ClaudeWorkedExamples::confirmedCount($b));

        $examples = app(ClaudeWorkedExamples::class)->for($c);
        $this->assertSame([$b->id, $a->id], array_map(fn ($e) => $e->recognitionId, $examples), 'the session is never its own example');
        $this->assertSame('2 × Magnum Classic (product id '.$this->magnum->id.')', $examples[1]->answerText());

        $this->counter->answers[] = $this->counted([$this->basque->id => 1]);
        $row = $this->service()->run(ClaudeRow::create(['smart_freezer_recognition_id' => $c->id, 'status' => 'pending']));
        $this->assertSame([$b->id, $a->id], $row->frames['examples']);
        $this->assertCount(2, $this->counter->examples[0]);
    }

    public function test_a_session_is_counted_twice_and_a_third_time_only_when_the_two_disagree(): void
    {
        config(['smart_freezer.claude_recognition.runs' => 2, 'smart_freezer.claude_recognition.max_runs' => 3]);
        $sale = $this->sale([$this->magnum->id => 2]);

        // Agree at once: two calls, sure, both billed.
        $agree = $this->zijia(['vend_transaction_id' => $sale->id]);
        $this->counter->answers = [$this->counted([$this->magnum->id => 2], 20000, 2000), $this->counted([$this->magnum->id => 2], 20000, 2000)];
        $row = $this->service()->run(ClaudeRow::create(['smart_freezer_recognition_id' => $agree->id, 'status' => 'pending']));
        $this->assertSame([$this->magnum->id => 2], $row->items);
        $this->assertSame(2, $row->answer['agreed']);
        $this->assertCount(2, $row->answer['runs']);
        $this->assertSame(40000, $row->input_tokens, 'the bill is both runs');
        $this->assertSame([true, true], $this->counter->cacheAll, 'the whole request is cached for the repeat');
        $this->assertSame('match', $row->verdict);

        // Disagree: a third run decides; 2 of 3 win.
        $ref = 'SF-50001-1794482999-7';
        $split = $this->zijia(['trade_id' => $ref, 'session_ref' => $ref]);
        $this->counter->answers = [$this->counted([$this->magnum->id => 1]), $this->counted([$this->magnum->id => 2]), $this->counted([$this->magnum->id => 2])];
        $row = $this->service()->run(ClaudeRow::create(['smart_freezer_recognition_id' => $split->id, 'status' => 'pending']));
        $this->assertSame([$this->magnum->id => 2], $row->items);
        $this->assertSame(2, $row->answer['agreed']);
        $this->assertCount(3, $row->answer['runs']);

        // All three differ: no majority, a person is asked.
        $ref = 'SF-50001-1794483000-8';
        $none = $this->zijia(['trade_id' => $ref, 'session_ref' => $ref]);
        $this->counter->answers = [$this->counted([$this->magnum->id => 1]), $this->counted([$this->magnum->id => 2]), $this->counted([$this->basque->id => 1])];
        $row = $this->service()->run(ClaudeRow::create(['smart_freezer_recognition_id' => $none->id, 'status' => 'pending']));
        $this->assertSame(0, $row->answer['agreed']);
        $this->assertTrue($row->needs_review);
        $this->assertLessThanOrEqual(40, $row->confidence);
    }

    public function test_a_past_session_is_counted_against_the_products_it_had_then(): void
    {
        // Taken off the freezer since: only Zijia's request of that day still names it.
        $old = Product::forceCreate(['code' => 'U-99', 'name' => 'Cornetto Old Flavour', 'operator_id' => 1, 'barcode' => '7777']);
        $payload = ['goodsList' => [['sn' => '7777', 'positions' => []], ['sn' => '9726436016148', 'positions' => []]]];

        $past = $this->zijia(['trade_id' => 'SF-50001-1793000000-1', 'session_ref' => 'SF-50001-1793000000-1', 'request_payload' => $payload]);
        $past->forceFill(['created_at' => Carbon::now()->subDays(10)])->save();
        DB::table('ops_job_item_channels')->insert([
            ['vend_code' => '50001', 'product_id' => $old->id, 'vend_channel_code' => '61', 'created_at' => Carbon::now()->subDays(30), 'updated_at' => Carbon::now()->subDays(30)],
            ['vend_code' => '50001', 'product_id' => $old->id, 'vend_channel_code' => '63', 'created_at' => Carbon::now()->subDays(12), 'updated_at' => Carbon::now()->subDays(12)],
            ['vend_code' => '50001', 'product_id' => $old->id, 'vend_channel_code' => '11', 'created_at' => Carbon::now()->subDays(2), 'updated_at' => Carbon::now()->subDays(2)],
        ]);
        $this->counter->answers[] = $this->counted([$old->id => 1]);
        $this->service()->run(ClaudeRow::create(['smart_freezer_recognition_id' => $past->id, 'status' => 'pending']));
        $this->assertEqualsCanonicalizing([$old->id, $this->basque->id], array_map(fn (CatalogProduct $p) => $p->id, $this->counter->catalogs[0]),
            "then: what Zijia was sent, not today's planogram");
        $this->assertSame(['63'], collect($this->counter->catalogs[0])->firstWhere('id', $old->id)->sections, 'its section then, from the refill before it');

        $now = $this->zijia(['request_payload' => $payload]);
        $this->counter->answers[] = $this->counted([$this->basque->id => 1]);
        $this->service()->run(ClaudeRow::create(['smart_freezer_recognition_id' => $now->id, 'status' => 'pending']));
        $this->assertEqualsCanonicalizing([$old->id, $this->basque->id, $this->magnum->id], array_map(fn (CatalogProduct $p) => $p->id, $this->counter->catalogs[1]),
            "a live session also keeps today's planogram");
    }

    public function test_the_counter_sends_examples_first_as_one_cached_block_then_the_close_ups(): void
    {
        $history = new \ArrayObject;
        $stack = HandlerStack::create(new MockHandler([new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => 'msg_10', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
            'content' => [['type' => 'text', 'text' => json_encode(['items' => [], 'unknown_items' => [], 'people_seen' => 0,
                'confidence' => 90, 'needs_review' => false, 'reasons' => [], 'notes' => 'Nothing taken.'])]],
            'stop_reason' => 'end_turn', 'stop_sequence' => null,
            'usage' => ['input_tokens' => 9000, 'output_tokens' => 500, 'cache_creation_input_tokens' => 12000, 'cache_read_input_tokens' => 0],
        ]))]));
        $stack->push(Middleware::history($history));
        $example = new WorkedExample(77, 'SF-50001-1794400000-1 on machine 50001',
            [new DoorFrame(3, 0, 5000, 'ex-a'), new DoorFrame(3, 0, 5000, 'ex-before', DoorFrame::KIND_BEFORE)],
            [$this->magnum->id => 2], [$this->magnum->id => 'Magnum Classic'], 'person');

        (new ClaudeFreezerCounter(new GuzzleClient(['handler' => $stack])))->count(
            [new DoorFrame(3, 0, 9000, 'f'), new DoorFrame(3, 0, 9000, 'b', DoorFrame::KIND_BEFORE), new DoorFrame(3, 8800, 9000, 'a', DoorFrame::KIND_AFTER),
                new DoorFrame(3, 2400, 9000, 's', DoorFrame::KIND_SHEET, ['to_ms' => 5067, 'step_ms' => 333, 'cols' => 3, 'rows' => 3])],
            [new CatalogProduct(7, 'Basque Cheesecake', 'CC-01', ['11'], 'photo')],
            self::REF.' on machine 50001',
            [$example],
        );

        $content = json_decode((string) $history[0]['request']->getBody(), true)['messages'][0]['content'];
        $cached = array_keys(array_filter($content, fn ($b) => isset($b['cache_control'])));
        $this->assertCount(1, $cached, 'one cache breakpoint');
        $this->assertSame('Example 1 confirmed count: 2 × Magnum Classic (product id '.$this->magnum->id.').', $content[$cached[0]]['text'], 'it closes the examples');
        $text = implode("\n", array_column(array_filter($content, fn ($b) => $b['type'] === 'text'), 'text'));
        $this->assertLessThan(strpos($text, 'Product id 7'), strpos($text, 'Example 1'), 'examples come before the session');
        $this->assertStringContainsString('Camera 3 close-up of the baskets BEFORE, at 0.0 s', $text);
        $this->assertStringContainsString('Camera 3 close-up of the baskets AFTER, at 8.8 s', $text);
        $this->assertStringContainsString('Camera 3 contact sheet: 9 small pictures 0.33 s apart, from 2.4 s to 5.1 s', $text);
        $this->assertStringNotContainsStringIgnoringCase('paid', $text, 'still blind');
        $this->assertStringContainsString('Do not stop at the first unit you see', ClaudeFreezerCounter::systemPrompt());
        $this->assertStringContainsString('anything that left the freezer through the lid opening', ClaudeFreezerCounter::systemPrompt());
    }

    public function test_the_section_map_puts_each_section_where_it_sits_split_as_the_catalog_says(): void
    {
        $catalog = [new CatalogProduct(1, 'A', null, ['21', '22'], null), new CatalogProduct(2, 'B', null, ['41'], null),
            new CatalogProduct(3, 'C', null, ['101A', '7'], null)];
        $this->assertSame([2 => 2, 4 => 1], SectionMap::divisions($catalog), 'a basket\'s split is its highest section; other codes ignored');

        $labels = SectionMap::labels([2 => [0.5, 0.7, 0.55], 4 => [0.2, 0.4, 0.66]], [2 => 2, 4 => 1, 6 => 3]);
        $this->assertSame(['21', '22', '41'], array_column($labels, 'code'), 'a basket with no measured place gets no label');
        $this->assertEqualsWithDelta(0.65, $labels[0]['x'], 1e-9, 'section 1 at the right end');
        $this->assertEqualsWithDelta(0.55, $labels[1]['x'], 1e-9);
        $this->assertEqualsWithDelta(0.30, $labels[2]['x'], 1e-9, 'one section fills its basket');

        $positions = [['since' => '2026-11-03 00:00:00', 'camera' => 3, 'id' => 'now', 'rotate' => 0],
            ['since' => '2026-10-01 00:00:00', 'camera' => 3, 'id' => 'old', 'rotate' => 180], ['since' => null, 'camera' => 4, 'id' => 'cam4']];
        $this->assertSame('now', CameraPosition::pick($positions, '2026-11-13 12:00:00', 3)['id']);
        $this->assertSame('old', CameraPosition::pick($positions, '2026-10-20 12:00:00', 3)['id'], 'the camera position at the time');
        $this->assertNull(CameraPosition::pick($positions, '2026-09-20 12:00:00', 3), 'before any measured position: none');
        $this->assertSame('cam4', CameraPosition::pick($positions, '2026-09-20 12:00:00', 4)['id'], 'since null = from the start');
        $this->assertSame('hflip,vflip,', CameraPosition::uprightFilter(CameraPosition::pick($positions, '2026-10-20 12:00:00', 3)), 'upside down is turned upright');
        $this->assertSame('', CameraPosition::uprightFilter(CameraPosition::pick($positions, '2026-11-13 12:00:00', 3)));
        $this->assertSame('', CameraPosition::uprightFilter(null));
        $this->assertNotNull(CameraPosition::for('50001', '2026-10-20 12:00:00', 3), '50001 is configured');
        $this->assertSame(180, CameraPosition::for('50001', '2026-11-02 16:57:00', 3)['rotate'], '50001 filmed upside down until 2026-11-02');
        $this->assertSame(0, CameraPosition::for('50001', '2026-11-13 12:00:00', 3)['rotate']);
        $this->assertSame(180, CameraPosition::for('50001', '2026-10-09 12:00:00', 3)['rotate'], 'still turned upright');
        $this->assertArrayNotHasKey('baskets', CameraPosition::for('50001', '2026-10-09 12:00:00', 3), 'but no map: other stock then');
    }

    public function test_a_session_gets_its_section_map_first_when_switched_on(): void
    {
        if (! function_exists('imagettftext') || collect((array) config('smart_freezer.claude_recognition.section_map.fonts'))->first(fn ($f) => is_file($f)) === null) {
            $this->markTestSkipped('no GD FreeType or no font here');
        }
        $image = imagecreatetruecolor(1568, 540);
        ob_start();
        imagejpeg($image);
        $before = (string) ob_get_clean();
        $this->app->instance(DoorFrameSource::class, new class($before) implements DoorFrameSource
        {
            public function __construct(private string $before) {}

            public function framesFor(SmartFreezerRecognition $recognition, ?int $framesPerSession = null, bool $sheets = true): array
            {
                return ['frames' => [new DoorFrame(3, 0, 9000, 'a'), new DoorFrame(3, 0, 9000, $this->before, DoorFrame::KIND_BEFORE)], 'notes' => []];
            }
        });

        // Off: nothing added.
        $this->counter->answers[] = $this->counted([]);
        $this->service()->run(ClaudeRow::create(['smart_freezer_recognition_id' => $this->zijia()->id, 'status' => 'pending']));
        $this->assertSame([DoorFrame::KIND_FRAME, DoorFrame::KIND_BEFORE], array_map(fn (DoorFrame $f) => $f->kind, $this->counter->frames[0]));

        config(['smart_freezer.claude_recognition.section_map.enabled' => true]);
        $this->counter->answers[] = $this->counted([]);
        $row = $this->service()->run(ClaudeRow::create(['smart_freezer_recognition_id' => $this->zijia(['trade_id' => 'SF-50001-1794600000-1', 'session_ref' => 'SF-50001-1794600000-1'])->id, 'status' => 'pending']));
        $sent = $this->counter->frames[1];
        $this->assertSame(DoorFrame::KIND_MAP, $sent[0]->kind, 'the map comes first');
        $this->assertSame(2, $sent[0]->sheet['sections'], 'sections 11 and 21 of this freezer\'s planogram');
        $this->assertNotFalse(@imagecreatefromstring($sent[0]->jpeg));
        $this->assertSame('map', $row->frames['sent'][0]['kind']);

        // A session from before any measured camera position gets none.
        config(['smart_freezer.claude_recognition.camera_positions.50001' => [['since' => '2026-11-03 00:00:00', 'camera' => 3, 'rotate' => 0,
            'baskets' => config('smart_freezer.claude_recognition.camera_positions.50001.0.baskets')]]]);
        $this->counter->answers[] = $this->counted([]);
        $old = $this->zijia(['trade_id' => 'SF-50001-1790000000-1', 'session_ref' => 'SF-50001-1790000000-1']);
        $old->forceFill(['created_at' => '2026-10-01 10:00:00'])->save();
        $this->service()->run(ClaudeRow::create(['smart_freezer_recognition_id' => $old->id, 'status' => 'pending']));
        $this->assertNotSame(DoorFrame::KIND_MAP, $this->counter->frames[2][0]->kind);
    }

    public function test_the_counter_names_the_section_map_and_lets_a_packs_look_beat_its_section(): void
    {
        $history = new \ArrayObject;
        $stack = HandlerStack::create(new MockHandler([new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => 'msg_11', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
            'content' => [['type' => 'text', 'text' => json_encode(['items' => [], 'unknown_items' => [], 'people_seen' => 0,
                'confidence' => 70, 'needs_review' => true, 'reasons' => ['misplaced_product'], 'notes' => 'A Magnum sat in 11.'])]],
            'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 9000, 'output_tokens' => 500],
        ]))]));
        $stack->push(Middleware::history($history));

        $count = (new ClaudeFreezerCounter(new GuzzleClient(['handler' => $stack])))->count(
            [new DoorFrame(3, 0, 9000, 'm', DoorFrame::KIND_MAP, ['sections' => 2]), new DoorFrame(3, 0, 9000, 'f')],
            [new CatalogProduct(7, 'Basque Cheesecake', 'CC-01', ['11'], null)], self::REF.' on machine 50001',
        );

        $content = json_decode((string) $history[0]['request']->getBody(), true)['messages'][0]['content'];
        $text = implode("\n", array_column(array_filter($content, fn ($b) => $b['type'] === 'text'), 'text'));
        $this->assertStringContainsString("SECTION MAP: camera 3's BEFORE close-up", $text);
        $this->assertLessThan(strpos($text, 'Camera 3 (Real-Front View'), strpos($text, 'SECTION MAP'));
        $this->assertStringContainsString("A pack's own look decides what it is", ClaudeFreezerCounter::systemPrompt());
        $this->assertSame(['misplaced_product'], $count->reasons);
    }

    public function test_a_product_trained_on_several_angles_is_shown_as_one_strip_of_them(): void
    {
        config(['smart_freezer.claude_recognition.reference_photos.enabled' => true, 'cache.default' => 'array']);
        $png = function (string $hex): string {
            $image = imagecreatetruecolor(400, 300);
            imagefill($image, 0, 0, (int) hexdec($hex));
            ob_start();
            imagepng($image);

            return (string) ob_get_clean();
        };
        Http::fake(['https://spaces.test/pack.jpg' => Http::response($png('ff0000')), 'https://spaces.test/m1.png' => Http::response($png('00ff00')),
            'https://spaces.test/m2.png' => Http::response($png('0000ff')), 'https://spaces.test/gone.png' => Http::response('', 404)]);
        ZijiaSkuApplication::forceCreate(['product_id' => $this->magnum->id, 'application_no' => '900001', 'status' => 'approved', 'source' => 'vms4',
            'package_image_url' => 'https://spaces.test/pack.jpg',
            'model_pics' => ['low' => [], 'high' => ['https://spaces.test/m1.png', 'https://spaces.test/pack.jpg', 'https://spaces.test/m2.png', 'https://spaces.test/gone.png'], 'horizontal' => []]]);
        ZijiaSkuApplication::forceCreate(['product_id' => $this->basque->id, 'application_no' => '900002', 'status' => 'rejected', 'source' => 'mark1',
            'package_image_url' => 'https://spaces.test/pack.jpg', 'model_pics' => ['high' => ['https://spaces.test/m1.png']]]);

        $strips = ProductViews::strips([$this->magnum->id, $this->basque->id]);

        $this->assertSame([$this->magnum->id], array_keys($strips), 'only an approved application');
        $this->assertSame(3, $strips[$this->magnum->id]['views'], 'pack shot + two model photos, each once; an unreadable one skipped');
        $size = getimagesizefromstring($strips[$this->magnum->id]['jpeg']);
        $this->assertSame([540, 180], [$size[0], $size[1]], 'square tiles side by side');

        Http::fake(fn () => throw new \RuntimeException('not fetched again'));
        $this->assertSame(3, ProductViews::strips([$this->magnum->id])[$this->magnum->id]['views'], 'built once, then cached');

        config(['smart_freezer.claude_recognition.reference_photos.enabled' => false]);
        $this->assertSame([], ProductViews::strips([$this->magnum->id]));
    }

    public function test_real_frames_come_from_cameras_3_and_4_only(): void
    {
        $ffmpeg = trim((string) shell_exec('command -v ffmpeg'));
        $ffprobe = trim((string) shell_exec('command -v ffprobe'));
        if ($ffmpeg === '' || $ffprobe === '') {
            $this->markTestSkipped('ffmpeg is not installed here');
        }
        config(['smart_freezer.claude_recognition.ffmpeg_bin' => $ffmpeg, 'smart_freezer.clips.ffprobe_bin' => $ffprobe,
            'smart_freezer.claude_recognition.frames_per_session' => 6, 'smart_freezer.zijia.video_copy.hosts' => ['oss.example.cn']]);
        $video = tempnam(sys_get_temp_dir(), 'sfvid').'.mp4';
        (new Process([$ffmpeg, '-v', 'error', '-f', 'lavfi', '-i', 'testsrc=duration=2:size=1280x720:rate=25', '-pix_fmt', 'yuv420p', '-y', $video]))->mustRun();
        $bytes = file_get_contents($video);
        @unlink($video);
        \Illuminate\Support\Facades\Http::fake(['https://oss.example.cn/*' => \Illuminate\Support\Facades\Http::response($bytes, 200, ['Content-Type' => 'video/mp4'])]);

        $recognition = SmartFreezerRecognition::create(['vend_id' => $this->vend->id, 'trade_id' => self::REF, 'session_ref' => self::REF, 'status' => 'pending']);
        SmartFreezerVideo::create(['supplier' => 'zijia', 'vend_id' => $this->vend->id, 'smart_freezer_recognition_id' => $recognition->id,
            'order_no' => self::REF, 'payload' => ['orderNo' => self::REF], 'raw_body' => '{}',
            'video_urls' => ['https://oss.example.cn/'.self::REF.'-d1c3-25f-1280x720.mp4', 'https://oss.example.cn/'.self::REF.'-d1c5-25f-1280x720.mp4']]);

        $got = (new FfmpegDoorFrames(app(ZijiaVideoCopier::class)))->framesFor($recognition->fresh('videos'));

        // The session's whole budget goes to camera 3, the only AI camera with a video here, then its two close-ups.
        $kinds = array_map(fn (DoorFrame $f) => $f->kind, $got['frames']);
        $this->assertSame(array_fill(0, count($kinds), 3), array_map(fn (DoorFrame $f) => $f->camera, $got['frames']));
        $this->assertSame(['frame', 'frame', 'frame', 'frame', 'frame', 'frame', 'before', 'after'], array_slice($kinds, 0, 8));
        $this->assertNotEmpty(array_slice($kinds, 8), 'contact sheets come last');
        $this->assertSame(['sheet', 'exit'], array_values(array_unique(array_slice($kinds, 8))), 'basket sheets, then the lid-opening sheets');
        $exit = collect($got['frames'])->firstWhere('kind', 'exit');
        $this->assertSame([3, 4, 125], [$exit->sheet['cols'], $exit->sheet['rows'], $exit->sheet['step_ms']], '8 a second');
        $sheet = $got['frames'][8];
        $this->assertSame([3, 3], [$sheet->sheet['cols'], $sheet->sheet['rows']]);
        $this->assertSame(1566, getimagesizefromstring($sheet->jpeg)[0], 'three 522 px tiles across');
        $closeUp = getimagesizefromstring($got['frames'][6]->jpeg);
        $this->assertSame(1568, $closeUp[0], 'the basket close-up is enlarged, not shrunk');
        $this->assertSame([0, 1800], [$got['frames'][6]->atMs, $got['frames'][7]->atMs], 'before = the start, after = the end');
        $this->assertSame([820, 576], array_slice(getimagesizefromstring($got['frames'][0]->jpeg), 0, 2), 'camera 3 loses its fisheye corners');
        $this->assertStringContainsString('camera 5', implode(' ', $got['notes']));
    }

    public function test_claude_zijia_and_a_person_are_compared_session_by_session(): void
    {
        $agree = $this->zijia(['status' => 'completed', 'verdict' => 'match', 'verdict_lines' => [['product_id' => $this->basque->id, 'paid' => 1, 'taken' => 1]]]);
        ClaudeRow::create(['smart_freezer_recognition_id' => $agree->id, 'status' => 'done', 'items' => [$this->basque->id => 1], 'verdict' => 'match', 'cost_usd_micros' => 140_000]);

        $ref = 'SF-50001-1794482580-5';
        $sale = VendTransaction::forceCreate(['order_id' => 'O-2', 'vend_id' => $this->vend->id, 'vend_channel_id' => 0, 'amount' => 240,
            'transaction_datetime' => Carbon::now(), 'gst_vat_rate' => 9, 'operator_id' => 1,
            'vend_transaction_json' => ['SFREF' => $ref], 'meta_json' => ['correction' => ['basket' => [$this->magnum->id => 2]]]]);
        $differ = $this->zijia(['trade_id' => $ref, 'session_ref' => $ref, 'status' => 'completed', 'verdict' => 'took_less', 'vend_transaction_id' => $sale->id,
            'verdict_lines' => [['product_id' => $this->magnum->id, 'paid' => 2, 'taken' => 1]]]);
        ClaudeRow::create(['smart_freezer_recognition_id' => $differ->id, 'status' => 'done', 'items' => [$this->magnum->id => 2], 'verdict' => 'match',
            'vend_transaction_id' => $sale->id, 'cost_usd_micros' => 160_000]);

        $s = ClaudeZijiaComparison::summarise(ClaudeRow::with('recognition')->get());

        $this->assertSame(2, $s['claude_match_paid']);
        $this->assertSame(1, $s['zijia_match_paid']);
        $this->assertSame([1, 2], [$s['agree'], $s['both_answered']]);
        $this->assertSame([1, 1, 0, 1], [$s['person_counted'], $s['claude_right'], $s['zijia_right'], $s['zijia_person_counted']]);
        $this->assertSame('S$0.39', $s['cost_text'], 'US$0.30 at 1.29');
        $this->assertSame('S$0.19', $s['cost_per_session_text']);
    }

    public function test_zijia_counts_and_claude_names_settle_together_only_when_both_agree_with_the_order(): void
    {
        // #154 (2026-11-15): 6 Butterscotch cones in two grabs. Zijia counted 6 but called one Black Currant; Claude named
        // Butterscotch but counted 4. Together they agree with the receipt, which is what Brian saw on the video.
        $this->assertSame(CombinedCount::SETTLE, CombinedCount::judge([879 => 6], [878 => 1, 879 => 5], [879 => 4])['outcome']);
        $this->assertSame(CombinedCount::SETTLE, CombinedCount::judge([1 => 1, 2 => 1], [1 => 1, 2 => 1], [1 => 1])['outcome'], 'Zijia matched');

        $person = fn (...$args) => CombinedCount::judge(...$args)['outcome'];
        $this->assertSame(CombinedCount::PERSON, $person([879 => 6], [879 => 5], [879 => 4]), 'Zijia short of the order');
        $this->assertSame(CombinedCount::PERSON, $person([879 => 6], [878 => 1, 879 => 5], [878 => 1, 879 => 3]), 'Claude saw another flavour');
        // #150: six different products, Zijia's total right but its split wrong, Claude one short: nobody confirmed the split.
        $this->assertSame(CombinedCount::PERSON, $person([435 => 1, 447 => 1, 465 => 1, 738 => 1, 758 => 1, 882 => 1],
            [465 => 2, 435 => 1, 447 => 1, 758 => 1, 738 => 1], [435 => 1, 447 => 1, 465 => 1, 738 => 1, 758 => 1]));
        $this->assertSame(CombinedCount::SETTLE, $person([1 => 2, 2 => 1], [1 => 1, 2 => 2], [1 => 2, 2 => 1]), 'Claude confirmed the split');
        // #79: Claude exact (2 Cornetto Royale + 1 Solero), Zijia one short: a person agreed with Claude.
        $this->assertSame(CombinedCount::SETTLE, $person([435 => 2, 447 => 1], [435 => 1, 447 => 1], [435 => 2, 447 => 1]));
        $this->assertSame(CombinedCount::PERSON, $person([435 => 2, 447 => 1], [435 => 3, 447 => 1], [435 => 2, 447 => 1]), 'Zijia saw more than paid');
        // #123: a real swap. Zijia and Claude both saw the other product, so a person decides.
        $this->assertSame(CombinedCount::PERSON, $person([738 => 1], [447 => 1], [447 => 1]));
        $this->assertSame(CombinedCount::PERSON, $person([879 => 2], [879 => 2], [879 => 2], [['kind' => 'hidden_item']]), 'anything unusual');
        $this->assertSame(CombinedCount::PERSON, $person([879 => 2], [879 => 2], [879 => 2], [], 1), 'something not on the freezer');
        $this->assertSame(CombinedCount::PERSON, $person([879 => 2], [879 => 2], [879 => 2], [], 0, 1), 'a put-back');
        $this->assertNull(CombinedCount::judge([879 => 2], null, [879 => 2]));
        $this->assertNull(CombinedCount::judge([879 => 2], [879 => 2], null));
    }

    public function test_claude_reports_unusual_behaviour_and_it_always_asks_for_a_person(): void
    {
        $stack = HandlerStack::create(new MockHandler([new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => 'msg_12', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
            'content' => [['type' => 'text', 'text' => json_encode(['items' => [['product_id' => 7, 'taken' => 2, 'returned' => 0]], 'unknown_items' => [],
                'people_seen' => 1, 'confidence' => 80, 'needs_review' => false, 'reasons' => [], 'notes' => 'Two cheesecakes.',
                'unusual' => [['kind' => 'hidden_item', 'at_seconds' => 6.54, 'description' => 'A second pack held under the first.'],
                    ['kind' => 'made_up', 'at_seconds' => 1, 'description' => 'x']]])]],
            'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 9000, 'output_tokens' => 500],
        ]))]));

        $count = (new ClaudeFreezerCounter(new GuzzleClient(['handler' => $stack])))->count(
            [new DoorFrame(3, 0, 9000, 'f')], [new CatalogProduct(7, 'Basque Cheesecake', 'CC-01', ['11'], null)], self::REF,
        );

        $this->assertTrue($count->needsReview, 'it said sure, but it saw a hidden pack');
        $this->assertSame(['hidden_item'], $count->reasons);
        $this->assertSame([['kind' => 'hidden_item', 'at_seconds' => 6.5, 'description' => 'A second pack held under the first.']], $count->answer['unusual']);
        $this->assertContains('unusual', ClaudeFreezerCounter::schema()['required']);
        $this->assertStringContainsString('hidden_item: a second pack carried out behind', ClaudeFreezerCounter::systemPrompt());
    }

    public function test_the_page_shows_what_claude_found_unusual_and_what_both_together_would_do(): void
    {
        Permission::findOrCreate('read ai-recognition', 'web');
        $user = User::factory()->create(['operator_id' => 1]);
        $user->givePermissionTo('read ai-recognition');
        $recognition = $this->zijia(['status' => 'completed', 'verdict' => 'mixed', 'verdict_lines' => [
            ['product_id' => $this->magnum->id, 'paid' => 0, 'taken' => 1], ['product_id' => $this->basque->id, 'paid' => 3, 'taken' => 2]]]);
        ClaudeRow::create(['smart_freezer_recognition_id' => $recognition->id, 'status' => 'done', 'items' => [$this->basque->id => 1],
            'verdict' => 'took_less', 'confidence' => 45, 'needs_review' => true, 'cost_usd_micros' => 139_200,
            'answer' => ['notes' => 'Two grabs.', 'unknown_items' => [], 'unusual' => []]]);

        $this->actingAs($user)->get('/ai-recognition')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('recognitions.data.0.claude.combined.outcome', CombinedCount::SETTLE)
                ->where('recognitions.data.0.claude.unusual', []));
        // The dashboard box is HappyIce AI vs Zijia now (2026-11-19); the Claude-only figures stay in the command's report.
        $summary = ClaudeZijiaComparison::summarise(ClaudeRow::with('recognition')->get());
        $this->assertSame([1, 1, 0], [$summary['combined_judged'], $summary['combined_settle'], $summary['combined_settle_checked']]);

        ClaudeRow::query()->update(['answer' => ['notes' => 'x', 'unknown_items' => [], 'unusual' => [['kind' => 'put_back', 'at_seconds' => 4.0, 'description' => 'Put one back.']]]]);
        $this->actingAs($user)->get('/ai-recognition')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('recognitions.data.0.claude.combined.outcome', CombinedCount::PERSON)
                ->where('recognitions.data.0.claude.unusual.0.kind', 'put_back'));
        $this->assertSame(1, ClaudeZijiaComparison::summarise(ClaudeRow::with('recognition')->get())['claude_unusual']);
    }

    public function test_ai_recognition_shows_claude_beside_zijia(): void
    {
        Permission::findOrCreate('read ai-recognition', 'web');
        $user = User::factory()->create(['operator_id' => 1]);
        $user->givePermissionTo('read ai-recognition');
        $recognition = $this->zijia(['status' => 'completed', 'verdict' => 'match', 'verdict_lines' => [['product_id' => $this->basque->id, 'paid' => 1, 'taken' => 1]]]);
        ClaudeRow::create(['smart_freezer_recognition_id' => $recognition->id, 'status' => 'done', 'items' => [$this->basque->id => 1],
            'verdict' => 'match', 'confidence' => 88, 'needs_review' => false, 'cost_usd_micros' => 139_200, 'answer' => ['notes' => 'One Basque.', 'unknown_items' => []]]);

        $this->actingAs($user)->get('/ai-recognition')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('recognitions.data.0.claude.status', 'done')
                ->where('recognitions.data.0.claude.items.0.name', 'Basque Cheesecake')
                ->where('recognitions.data.0.claude.same_as_provider', true)
                ->where('recognitions.data.0.claude.cost_text', 'S$0.18')
                // Claude counted where no Mac did: HappyIce AI's answer is Claude's (2026-11-19)
                ->where('dashboard.happyice.by_claude', 1)
                ->where('dashboard.happyice.by_mac', 0)
                ->where('dashboard.happyice.agree', 1)
                ->where('dashboard.happyice.ours_match_paid', 1)
                ->where('dashboard.happyice.cost_text', 'S$0.18'));
    }

    public function test_an_admin_picks_the_model_others_only_see_it_and_the_pick_is_what_is_sent(): void
    {
        Permission::findOrCreate('read ai-recognition', 'web');
        Permission::findOrCreate('update ai-recognition', 'web');
        $admin = User::factory()->create(['operator_id' => 1, 'name' => 'Brian']);
        $admin->givePermissionTo('read ai-recognition', 'update ai-recognition');
        $viewer = User::factory()->create(['operator_id' => 1]);
        $viewer->givePermissionTo('read ai-recognition');

        $this->actingAs($viewer)->post('/ai-recognition/claude-model', ['model' => 'claude-haiku-5-5'])->assertForbidden();
        $this->actingAs($admin)->post('/ai-recognition/claude-model', ['model' => 'gpt-5'])->assertSessionHasErrors('model');
        $this->assertSame('claude-opus-5-5', ClaudeModelChoice::current(), 'nothing picked = the config default');

        $this->actingAs($admin)->post('/ai-recognition/claude-model', ['model' => 'claude-haiku-5-5'])->assertSessionHasNoErrors();

        $this->assertSame('claude-haiku-5-5', ClaudeModelChoice::current());
        $this->assertSame('claude-haiku-5-5', (new ClaudeFreezerCounter)->model());
        $this->actingAs($viewer)->get('/ai-recognition')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('claudeModel.current', 'claude-haiku-5-5')
                ->where('claudeModel.can_change', false)
                ->where('claudeModel.enabled', true)
                ->where('claudeModel.set_by', 'Brian')
                ->where('claudeModel.options.1.id', 'claude-opus-5-5')
                ->where('claudeModel.options.1.estimate', 'S$0.18'));
    }

    public function test_haiku_is_sent_without_the_fallback_it_does_not_take(): void
    {
        ClaudeModelChoice::pick('claude-haiku-5-5', User::factory()->create(['operator_id' => 1]));
        $history = new \ArrayObject;
        $stack = HandlerStack::create(new MockHandler([new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => 'msg_h', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-5-5',
            'content' => [['type' => 'text', 'text' => '{"items":[],"unknown_items":[],"people_seen":1,"confidence":80,"needs_review":false,"reasons":[],"notes":""}']],
            'stop_reason' => 'end_turn', 'stop_sequence' => null, 'usage' => ['input_tokens' => 25000, 'output_tokens' => 2000],
        ]))]));
        $stack->push(Middleware::history($history));

        $count = (new ClaudeFreezerCounter(new GuzzleClient(['handler' => $stack])))->count([new DoorFrame(3, 0, 1000, 'x')], [], 'S');

        $body = json_decode((string) $history[0]['request']->getBody(), true);
        $this->assertSame('claude-haiku-5-5', $body['model']);
        $this->assertArrayNotHasKey('fallbacks', $body);
        $this->assertStringNotContainsString('server-side-fallback', $history[0]['request']->getHeaderLine('anthropic-beta'));
        $this->assertSame(3_500, $count->usage->costUsdMicros(), '25,000 in × $0.10 + 2,000 out × $0.50 per million');
    }

    public function test_costs_show_in_the_sites_own_money(): void
    {
        \Illuminate\Support\Facades\Cache::forget('claude-freezer-ai-currency');
        $idr = \Illuminate\Support\Facades\DB::table('countries')->insertGetId(['name' => 'Indonesia', 'code' => 'ID', 'currency_name' => 'IDR',
            'currency_symbol' => 'Rp', 'is_currency_exponent_hidden' => 1, 'phone_code' => 62]);
        \Illuminate\Support\Facades\DB::table('operators')->insert(['code' => 'IDN', 'name' => 'IDN', 'is_active' => 1, 'country_id' => $idr,
            'created_at' => now(), 'updated_at' => now()]);

        $this->assertSame('IDR', ClaudeCostMoney::currency(), 'every operator here is Indonesian');
        $this->assertSame('Rp 2,533', ClaudeCostMoney::text(139_200), 'US$0.1392 at 18,200');

        config(['smart_freezer.claude_recognition.currency' => 'SGD']);
        $this->assertSame('S$0.18', ClaudeCostMoney::text(139_200));
        $this->assertSame('S$0.005', ClaudeCostMoney::text(3_500), 'a tiny cost keeps a third decimal');

        config(['smart_freezer.claude_recognition.currency' => 'MYR']);
        $this->assertSame('RM0.57', ClaudeCostMoney::text(139_200));

        config(['smart_freezer.claude_recognition.currency' => 'THB']);
        $this->assertSame('US$0.14', ClaudeCostMoney::text(139_200), 'no rate on file: US dollars');
        $this->assertNull(ClaudeCostMoney::text(null));
    }

    /** @param  array<int, int>|null  $correction  a person's Adjust Qty basket */
    private function judgedSession(string $ref, ?string $zijiaVerdict, array $zijiaTaken, ?array $correction, ?array $claude, int $micros, string $status = 'done'): void
    {
        $sale = VendTransaction::forceCreate(['order_id' => 'O-'.$ref, 'vend_id' => $this->vend->id, 'vend_channel_id' => 0, 'amount' => 240,
            'transaction_datetime' => Carbon::now(), 'gst_vat_rate' => 9, 'operator_id' => 1, 'vend_transaction_json' => ['SFREF' => $ref],
            'meta_json' => $correction === null ? null : ['correction' => ['basket' => $correction]]]);
        $zijia = $this->zijia(['trade_id' => $ref, 'session_ref' => $ref, 'status' => 'completed', 'verdict' => $zijiaVerdict, 'vend_transaction_id' => $sale->id,
            'verdict_lines' => collect($zijiaTaken)->map(fn ($n, $id) => ['product_id' => $id, 'paid' => 1, 'taken' => $n])->values()->all()]);
        ClaudeRow::create(['smart_freezer_recognition_id' => $zijia->id, 'vend_id' => $this->vend->id, 'session_ref' => $ref, 'status' => $status,
            'items' => $claude, 'vend_transaction_id' => $sale->id, 'model' => 'claude-opus-5-5', 'cost_usd_micros' => $micros]);
    }

    public function test_a_persons_amended_count_is_the_final_and_a_correct_result_is_priced(): void
    {
        $b = $this->basque->id;
        $m = $this->magnum->id;
        // Amended by a person: Claude saw it right, Zijia did not.
        $this->judgedSession('SF-50001-1794000001-1', 'took_less', [$b => 0], [$b => 1], [$b => 1], 140_000);
        // Zijia matched paid, nobody amended: Claude agrees once, disagrees once.
        $this->judgedSession('SF-50001-1794000002-2', 'match', [$m => 1], null, [$m => 1], 140_000);
        $this->judgedSession('SF-50001-1794000003-3', 'match', [$m => 2], null, [$m => 1], 140_000);
        // No final result: Zijia unsure, nobody amended.
        $this->judgedSession('SF-50001-1794000004-4', 'mixed', [$b => 1], null, [$b => 2], 140_000);
        // A billed call that failed still costs.
        $this->judgedSession('SF-50001-1794000005-5', 'match', [$b => 1], null, null, 40_000, 'failed');

        $s = ClaudeAccuracyEvaluation::evaluate(ClaudeRow::with('recognition')->orderBy('id')->get())['summary'];

        $this->assertSame([1, 1, 100.0], [$s['claude_right_person'], $s['person_sessions'], $s['claude_right_person_pct']]);
        $this->assertSame([0, 1, 0.0], [$s['zijia_right_person'], $s['zijia_person_sessions'], $s['zijia_right_person_pct']]);
        $this->assertSame([1, 2], [$s['claude_right_accepted'], $s['accepted_sessions']]);
        $this->assertSame([2, 3, 66.7], [$s['claude_right'], $s['judged_sessions'], $s['claude_right_pct']]);
        $this->assertSame(1, $s['unknown_sessions']);
        $this->assertSame([600_000, 5, 120_000], [$s['cost_usd_micros'], $s['calls'], $s['cost_per_call_usd_micros']]);
        $this->assertSame(300_000, $s['cost_per_correct_usd_micros'], 'US$0.60 spent for two right answers');
        $lines = ClaudeAccuracyEvaluation::reportLines(ClaudeAccuracyEvaluation::evaluate(ClaudeRow::with('recognition')->get()));
        $this->assertStringContainsString('US$0.3000 (S$0.39) per correct result', implode("\n", $lines));
    }

    public function test_the_evaluation_seeder_sends_nothing_until_switched_on_and_never_counts_a_session_twice(): void
    {
        $this->zijia();
        config(['smart_freezer.claude_recognition.enabled' => false]);
        $this->seed(\Database\Seeders\ClaudeFreezerEvaluationSeeder::class);
        $this->assertSame(0, ClaudeRow::count());

        config(['smart_freezer.claude_recognition.enabled' => true]);
        $this->counter->answers[] = $this->counted([['product_id' => $this->basque->id, 'taken' => 1, 'returned' => 0]]);
        $this->seed(\Database\Seeders\ClaudeFreezerEvaluationSeeder::class);
        $this->seed(\Database\Seeders\ClaudeFreezerEvaluationSeeder::class);

        $this->assertSame(1, ClaudeRow::count());
        $this->assertSame(ClaudeRow::STATUS_DONE, ClaudeRow::first()->status);
        $this->assertCount(1, $this->counter->catalogs, 'one billed call for one session');
        $this->assertNotEmpty(glob(storage_path('app/claude-eval/eval-*.csv')));
    }
}

class FakeFreezerCounter implements FreezerCounter
{
    public bool $configured = true;

    /** @var list<FreezerCount|CountFailed> */
    public array $answers = [];

    /** @var list<list<CatalogProduct>> */
    public array $catalogs = [];

    /** @var list<list<\App\Services\SmartFreezer\Claude\WorkedExample>> */
    public array $examples = [];

    /** @var list<bool> */
    public array $cacheAll = [];

    /** @var list<list<DoorFrame>> */
    public array $frames = [];

    public function isConfigured(): bool
    {
        return $this->configured;
    }

    public function model(): string
    {
        return 'claude-opus-5-5';
    }

    public function count(array $frames, array $catalog, string $sessionLabel, array $examples = [], bool $cacheAll = false): FreezerCount
    {
        $this->catalogs[] = $catalog;
        $this->frames[] = $frames;
        $this->examples[] = $examples;
        $this->cacheAll[] = $cacheAll;
        $answer = array_shift($this->answers) ?? throw new \LogicException('no answer queued');
        if ($answer instanceof CountFailed) {
            throw $answer;
        }

        return $answer;
    }
}

class FakeDoorFrames implements DoorFrameSource
{
    public function framesFor(SmartFreezerRecognition $recognition, ?int $framesPerSession = null, bool $sheets = true): array
    {
        return ['frames' => [new DoorFrame(3, 0, 9000, 'a'), new DoorFrame(3, 8800, 9000, 'b'), new DoorFrame(4, 0, 9000, 'c'), new DoorFrame(4, 8800, 9000, 'd')], 'notes' => []];
    }
}
