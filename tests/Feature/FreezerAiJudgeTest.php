<?php

namespace Tests\Feature;

use App\Jobs\FallBackToZijiaRecognition;
use App\Jobs\SubmitFreezerRecognition;
use App\Models\CardPaymentIntent;
use App\Models\Product;
use App\Models\RemoteCardTerminal;
use App\Models\SmartFreezerRecognition;
use App\Models\Vend;
use App\Models\VendTransaction;
use App\Services\CardTerminal\CardPaymentService;
use App\Services\CardTerminal\Payrallel\PayrallelGateway;
use App\Services\CardTerminal\TerminalTransaction as T;
use App\Services\Mqtt\MqttPublisher;
use App\Services\SmartFreezer\FreezerRecognitionService;
use App\Services\SmartFreezer\OwnAi\OwnAiJudge;
use App\Services\SmartFreezer\OwnAi\OwnAiLink;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeRemoteCardTerminalGateway;
use Tests\TestCase;

/**
 * Route A (Brian, 2026-11-19: "skip their AI recognition … because it will cost us, while the MacBook AI it won't"):
 * on a machine whose Zijia AI switch is off (op `zijiaai`, app 64+) our own AI's first SIGNED answer is the session's deciding verdict — the
 * T05 hold is charged or released from it exactly as from Zijia's — and Zijia is asked beside it (shadow) or only when
 * no Mac answered in time (fallback). Off, nothing changes.
 */
class FreezerAiJudgeTest extends TestCase
{
    use RefreshDatabase;

    private const SESSION = 'SF-50001-1795000000-3';

    private const SECRET = 'test-result-secret';

    private Vend $vend;

    private FakeRemoteCardTerminalGateway $gateway;

    private CardPaymentService $payments;

    private Product $basque;

    private Product $magnum;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-19 12:00:00');
        config([
            'smart_freezer.own_ai.enabled' => true,
            'smart_freezer.own_ai.vends' => [],
            'smart_freezer.own_ai.judge.zijia_shadow' => true,
            'smart_freezer.own_ai.judge.fallback_minutes' => 10,
            'smart_freezer.own_ai.judge.min_confidence' => 90,
            'smart_freezer.own_ai.judge.result_secret' => self::SECRET,
            'smart_freezer.zijia.algorithm.auto_submit' => true,
            'smart_freezer.claude_recognition.enabled' => false,
            'payrallel.min_query_interval_ms' => 0, 'payrallel.mode' => 'preauth', 'payrallel.ai_capture' => true,
        ]);
        $vend = new Vend;
        $vend->forceFill(['code' => 50001, 'machine_type' => Vend::MACHINE_TYPE_SMART_FREEZER, 'is_active' => 1,
            'operator_id' => 1, 'vend_model_id' => 1])->save();
        $this->vend = $vend->refresh();
        $this->zijiaAi(false);
        $this->basque = Product::forceCreate(['code' => 'CC-01', 'name' => 'Basque Cheesecake', 'operator_id' => 1, 'barcode' => '9726436016148']);
        $this->magnum = Product::forceCreate(['code' => 'MG-01', 'name' => 'Magnum Classic', 'operator_id' => 1, 'barcode' => '']);

        $this->app->instance(MqttPublisher::class, new MqttPublisher(['persistent_codes' => []], [], 'mqtt_vends', null, fn () => null));
        $this->gateway = new FakeRemoteCardTerminalGateway;
        $this->app->instance(PayrallelGateway::class, $this->gateway);
        $this->payments = $this->app->make(CardPaymentService::class);
        RemoteCardTerminal::create(['vend_id' => $this->vend->id, 'provider' => RemoteCardTerminal::PROVIDER_PAYRALLEL,
            'access_token' => 'tok-50001', 'is_active' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** A session ours decides, with its card sale: 2 × Basque at 300c + 1 × Magnum at 160c = 760c. */
    private function doorSession(): SmartFreezerRecognition
    {
        VendTransaction::forceCreate([
            'order_id' => 'O-1', 'vend_id' => $this->vend->id, 'vend_channel_id' => 0, 'amount' => 760,
            'transaction_datetime' => Carbon::now(), 'gst_vat_rate' => 9, 'is_multiple' => true, 'operator_id' => 1,
            'vend_transaction_json' => ['Type' => 'TRADE', 'SFREF' => self::SESSION, 'TXN_SRC' => 1, 'transf_info' => [
                ['SId' => 11, 'goods_id' => $this->basque->id, 'Price' => 300],
                ['SId' => 11, 'goods_id' => $this->basque->id, 'Price' => 300],
                ['SId' => 12, 'goods_id' => $this->magnum->id, 'Price' => 160],
            ]],
        ]);
        $r = SmartFreezerRecognition::create(['vend_id' => $this->vend->id, 'trade_id' => self::SESSION,
            'session_ref' => self::SESSION, 'status' => SmartFreezerRecognition::STATUS_PENDING]);
        Queue::fake();
        $this->judge()->atOpen($r->load('vend'));

        return $r->fresh();
    }

    private function holdClosed(): CardPaymentIntent
    {
        $intent = $this->payments->authorize($this->vend, 'SF1', 760);
        $this->gateway->answer('50001-SF1', T::APPROVED);

        return $this->payments->capture($this->payments->refresh($intent), 760, self::SESSION);
    }

    /** One Mac answer over the link, signed with $secret (null = unsigned). */
    private function answer(SmartFreezerRecognition $r, array $items, int $confidence = 95, bool $auto = true, string $worker = 'm1', ?string $secret = self::SECRET): void
    {
        $data = ['v' => 1, 'session' => $r->id, 'items' => $items, 'confidence' => $confidence, 'auto' => $auto, 'model' => 'v6'];
        if ($secret !== null) {
            $data['sig'] = hash_hmac('sha256', OwnAiJudge::signingText($r->id, $items, $confidence, $auto), $secret);
        }
        $ack = $this->app->make(OwnAiLink::class)->receive("freezer-ai/results/{$worker}", json_encode($data));
        $this->assertTrue(json_decode($ack[1], true)['ok']);
    }

    /** The freezer's own Zijia AI switch, as its last status snapshot reports it (app 64+); null = never reported. */
    private function zijiaAi(?bool $on): void
    {
        $status = $on === null ? ['ts' => 1] : ['ts' => 1, 'zijiaAi' => $on];
        DB::table('vends')->where('id', $this->vend->id)->update(['freezer_control_status_json' => json_encode($status)]);
        $this->vend->refresh();
    }

    public function test_a_freezer_that_never_reported_the_switch_is_judged_by_zijia(): void
    {
        $this->zijiaAi(null);   // an app before 64
        $r = $this->doorSession();

        $this->assertNull($r->judged_by);
        Queue::assertNotPushed(FallBackToZijiaRecognition::class);
    }

    private function judge(): OwnAiJudge
    {
        return $this->app->make(OwnAiJudge::class);
    }

    /** The text the Mac signs is the same, byte for byte, as freezer-ai link.py `signing_text`. */
    public function test_the_signed_text_matches_the_mac(): void
    {
        $this->assertSame('v1|191|3:2,12:1|87|1', OwnAiJudge::signingText(191, ['12' => 1, '3' => 2], 87, true));
        $this->assertSame('v1|5|||0', OwnAiJudge::signingText(5, [], null, false));
        // python: signed({'session':191,'items':{'12':1,'3':2},'confidence':87,'auto':True}, 'k')['sig']
        $this->assertSame('49e4d2a20951a2871ca26365edfd15e19c1307b14507fa2e0e268688bd27e921',
            hash_hmac('sha256', OwnAiJudge::signingText(191, ['12' => 1, '3' => 2], 87, true), 'k'));
    }

    public function test_a_signed_sure_match_decides_and_charges_the_hold(): void
    {
        $r = $this->doorSession();
        $this->assertSame(SmartFreezerRecognition::JUDGED_BY_OWN_AI, $r->judged_by);
        $this->holdClosed();
        $this->answer($r, [(string) $this->basque->id => 2, (string) $this->magnum->id => 1]);

        $r->refresh();
        $this->assertSame('match', $r->verdict);
        $this->assertTrue($r->callback_verified);
        $this->assertNull($r->judge_note);
        $this->assertNotNull($r->vend_transaction_id);
        $this->assertSame(SmartFreezerRecognition::STATUS_PENDING, $r->status, 'status stays Zijia\'s call');
        $codes = collect($r->verdict_lines)->pluck('code', 'product_id')->all();
        $this->assertSame('9726436016148', $codes[$this->basque->id], 'a line carries the product\'s barcode');
        $this->assertNull($codes[$this->magnum->id], 'no barcode: still nameable by our AI');

        $this->payments->reconcile();
        $intent = CardPaymentIntent::sole();
        $this->assertSame(CardPaymentIntent::STATE_CAPTURED, $intent->state);
        $this->assertSame(760, $intent->captured_cents);
    }

    public function test_nothing_taken_waits_for_a_person_with_a_release_suggested(): void
    {
        // Brian, 2026-11-21: nothing taken is released by a person, never on its own, whichever AI said it.
        $r = $this->doorSession();
        $this->holdClosed();
        $this->answer($r, []);
        $this->payments->reconcile();

        $this->assertSame('took_less', $r->fresh()->verdict);
        $intent = CardPaymentIntent::sole();
        $this->assertSame(CardPaymentIntent::STATE_AWAITING_AI, $intent->state);
        $this->assertSame([], $this->gateway->callsOf('void'));
        $this->assertSame(CardPaymentService::PERSON_AI_MISMATCH, $this->payments->personNeededBecause($intent));
        $this->assertSame(0, $this->payments->personSuggestedCents($intent));
    }

    public function test_a_confident_match_never_charges_when_a_camera_dropped_while_the_door_was_open(): void
    {
        // Brian, 2026-11-29 (#313: our AI said nothing taken, sure 97%, from 1.9 s of video cut by a camera drop).
        $r = $this->doorSession();
        $at = Carbon::createFromTimestamp(1795000000 + 20, config('app.timezone'));
        (new \App\Models\FreezerControlCommand)->forceFill([
            'vend_id' => $this->vend->id, 'cmd_id' => 'event-cam3', 'op' => 'camera', 'status' => 'ok',
            'response_msg' => 'camera 3 disconnected (code 0)', 'source' => 'event', 'requested_by_name' => 'Machine',
            'created_at' => $at, 'updated_at' => $at,
        ])->save();
        $this->holdClosed();
        $this->answer($r, [(string) $this->basque->id => 2, (string) $this->magnum->id => 1], confidence: 99);
        $this->payments->reconcile();

        $this->assertSame('match', $r->fresh()->verdict);
        $intent = CardPaymentIntent::sole();
        $this->assertSame(CardPaymentIntent::STATE_AWAITING_AI, $intent->state);
        $this->assertSame([], $this->gateway->callsOf('capture'));
        $this->assertSame(CardPaymentService::PERSON_VIDEO_INCOMPLETE, $this->payments->personNeededBecause($intent));
    }

    /** The broker login is the fleet's: an unsigned or wrongly signed answer is shown, never acted on. */
    public function test_an_unsigned_answer_waits_for_a_person(): void
    {
        $r = $this->doorSession();
        $this->holdClosed();
        $this->answer($r, [(string) $this->basque->id => 2, (string) $this->magnum->id => 1], secret: 'someone-else');
        $this->payments->reconcile();

        $r->refresh();
        $this->assertSame('match', $r->verdict);
        $this->assertFalse($r->callback_verified);
        $this->assertSame('HappyIce AI answer is not signed', $r->judge_note);
        $this->assertSame([], $this->gateway->callsOf('capture'));
        $this->assertSame(CardPaymentService::PERSON_AI_UNSURE, $this->payments->personNeededBecause(CardPaymentIntent::sole()));
    }

    public function test_without_a_secret_nothing_can_decide_money(): void
    {
        config(['smart_freezer.own_ai.judge.result_secret' => null]);
        $r = $this->doorSession();
        $this->answer($r, [(string) $this->basque->id => 2, (string) $this->magnum->id => 1], secret: '');

        $this->assertSame('HappyIce AI answer is not signed', $r->fresh()->judge_note);
    }

    public function test_an_unsure_answer_or_one_asking_for_a_person_waits_for_a_person(): void
    {
        $r = $this->doorSession();
        $this->holdClosed();
        $this->answer($r, [(string) $this->basque->id => 2, (string) $this->magnum->id => 1], confidence: 80);
        $this->payments->reconcile();

        $this->assertSame('HappyIce AI is 80% sure, below 90%', $r->fresh()->judge_note);
        $this->assertSame([], $this->gateway->callsOf('capture'));
        $this->assertSame([], $this->gateway->callsOf('void'));

        $this->assertNotNull($this->judge()->personBecause(new \App\Models\SmartFreezerOwnAiRecognition([
            'signature_ok' => true, 'auto_accept' => false, 'confidence' => 99, 'why_person' => 'hand hid the basket',
        ])));
    }

    public function test_the_first_answer_decides_and_a_later_one_never_changes_it(): void
    {
        $r = $this->doorSession();
        $this->answer($r, [(string) $this->basque->id => 2, (string) $this->magnum->id => 1]);
        $first = $r->fresh()->own_ai_recognition_id;
        $this->answer($r, [(string) $this->basque->id => 1], worker: 'mini');
        $this->answer($r, [(string) $this->basque->id => 1]);

        $r->refresh();
        $this->assertSame('match', $r->verdict);
        $this->assertSame($first, $r->own_ai_recognition_id);
    }

    public function test_an_id_that_is_no_product_is_unrecognised(): void
    {
        $r = $this->doorSession();
        $this->answer($r, [(string) $this->basque->id => 2, (string) $this->magnum->id => 1, '987654' => 1]);

        $this->assertSame('unrecognised', $r->fresh()->verdict);
    }

    /** Zijia's answer, asked beside it (the trial), is kept as `zijia_verdict` and never replaces ours. */
    public function test_zijias_shadow_answer_is_kept_beside_ours(): void
    {
        $r = $this->doorSession();
        $this->answer($r, [(string) $this->basque->id => 2, (string) $this->magnum->id => 1]);
        $r->update(['status' => SmartFreezerRecognition::STATUS_COMPLETED, 'items' => ['9726436016148' => 1]]);
        $this->app->make(FreezerRecognitionService::class)->evaluate($r->fresh());

        $r->refresh();
        $this->assertSame('match', $r->verdict);
        $this->assertSame('incomplete', $r->zijia_verdict, 'the Magnum has no barcode, so Zijia could not judge it');
        $this->assertSame('incomplete', $r->zijiaVerdict());
    }

    public function test_at_open_the_shadow_decides_whether_zijia_is_asked_and_the_fallback_is_queued_once(): void
    {
        $r = $this->doorSession();
        Queue::assertPushed(FallBackToZijiaRecognition::class, 1);
        $this->assertTrue($this->judge()->atOpen($r), 'shadow on: Zijia is asked beside it');
        Queue::assertPushed(FallBackToZijiaRecognition::class, 1);

        config(['smart_freezer.own_ai.judge.zijia_shadow' => false]);
        $this->assertFalse($this->judge()->atOpen($r), 'shadow off: Zijia is not asked');
    }

    public function test_an_answer_that_beat_the_open_still_decides(): void
    {
        $this->zijiaAi(true);
        $r = $this->doorSession();
        $this->answer($r, [(string) $this->basque->id => 2, (string) $this->magnum->id => 1]);
        $this->assertNull($r->fresh()->verdict);

        $this->zijiaAi(false);
        $this->judge()->atOpen($r->fresh()->load('vend'));
        $this->assertSame('match', $r->fresh()->verdict);
    }

    public function test_off_by_default_nothing_changes(): void
    {
        $this->zijiaAi(true);
        $r = $this->doorSession();
        $this->assertNull($r->judged_by);
        Queue::assertNotPushed(FallBackToZijiaRecognition::class);
        $this->answer($r, [(string) $this->basque->id => 2, (string) $this->magnum->id => 1]);

        $this->assertNull($r->fresh()->verdict, 'shadow only');
    }

    public function test_no_mac_answer_in_time_falls_back_to_zijia(): void
    {
        $r = $this->doorSession();
        (new FallBackToZijiaRecognition($r->id))->handle($this->judge());

        $r->refresh();
        $this->assertSame(SmartFreezerRecognition::JUDGED_BY_ZIJIA_FALLBACK, $r->judged_by);
        Queue::assertPushed(SubmitFreezerRecognition::class);

        // A Mac answering after that stays shadow.
        $this->answer($r, [(string) $this->basque->id => 2, (string) $this->magnum->id => 1]);
        $this->assertNull($r->fresh()->verdict);
    }

    public function test_a_fallback_promotes_zijias_shadow_answer_already_in(): void
    {
        $r = $this->doorSession();
        $r->update(['status' => SmartFreezerRecognition::STATUS_COMPLETED, 'items' => ['9726436016148' => 2]]);
        $this->app->make(FreezerRecognitionService::class)->evaluate($r->fresh());
        $this->assertNull($r->fresh()->verdict);

        Carbon::setTestNow(now()->addMinutes(13));
        $this->assertSame(1, $this->judge()->fallBackOverdue());
        $r->refresh();
        $this->assertSame(SmartFreezerRecognition::JUDGED_BY_ZIJIA_FALLBACK, $r->judged_by);
        $this->assertSame('incomplete', $r->verdict);
    }

    public function test_an_answered_session_never_falls_back(): void
    {
        $r = $this->doorSession();
        $this->answer($r, [(string) $this->basque->id => 2, (string) $this->magnum->id => 1]);
        Carbon::setTestNow(now()->addMinutes(30));

        $this->assertSame(0, $this->judge()->fallBackOverdue());
        $this->assertSame(SmartFreezerRecognition::JUDGED_BY_OWN_AI, $r->fresh()->judged_by);
    }
}
