<?php

namespace Tests\Feature;

use App\Models\CardPaymentIntent;
use App\Models\RemoteCardTerminal;
use App\Models\SmartFreezerRecognition;
use App\Models\User;
use App\Models\Vend;
use App\Models\VendTransaction;
use App\Services\CardTerminal\CardPaymentService;
use App\Services\CardTerminal\CardTerminalException;
use App\Services\CardTerminal\Payrallel\PayrallelGateway;
use App\Services\CardTerminal\TerminalTransaction as T;
use Carbon\Carbon;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeRemoteCardTerminalGateway;
use Tests\TestCase;

/**
 * A T05 hold whose door closed with a session ref (freezer app 26+) is charged by the AI
 * verdict, never above the hold (Brian, 2026-10-03). NETS and QR never come here.
 */
class AiGatedCardCaptureTest extends TestCase
{
    use RefreshDatabase;

    private const SESSION = 'SF-50001-1791100000-3';

    private FakeRemoteCardTerminalGateway $gateway;

    private CardPaymentService $service;

    private Vend $vend;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-10-04 12:00:00');
        config(['payrallel.min_query_interval_ms' => 0, 'payrallel.mode' => 'preauth', 'payrallel.ai_capture' => true]);

        $this->gateway = new FakeRemoteCardTerminalGateway;
        $this->app->instance(PayrallelGateway::class, $this->gateway);
        $this->service = $this->app->make(CardPaymentService::class);

        $vend = new Vend;
        $vend->forceFill([
            'code' => 50001, 'machine_type' => Vend::MACHINE_TYPE_SMART_FREEZER,
            'is_active' => 1, 'operator_id' => 1, 'vend_model_id' => 1,
        ])->save();
        $this->vend = $vend->refresh();
        RemoteCardTerminal::create([
            'vend_id' => $this->vend->id, 'provider' => RemoteCardTerminal::PROVIDER_PAYRALLEL,
            'access_token' => 'tok-50001', 'is_active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Runs the minute sweep $times times, a minute apart (one AI charge per intent per sweep). */
    private function sweep(int $times = 1): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->service->reconcile();
            Carbon::setTestNow(Carbon::now()->addMinute());
        }
    }

    /** A 760c hold (2 × product 1 at 300c + 1 × product 2 at 160c), door closed. */
    private function doorClosed(?string $session = self::SESSION): CardPaymentIntent
    {
        $intent = $this->service->authorize($this->vend, 'SF1', 760);
        $this->gateway->answer('50001-SF1', T::APPROVED);

        return $this->service->capture($this->service->refresh($intent), 760, $session);
    }

    private function verdict(string $verdict, array $taken, array $sale = [], array $recognition = []): SmartFreezerRecognition
    {
        $sale = VendTransaction::forceCreate($sale + [
            'order_id' => 'O-'.uniqid(), 'vend_id' => $this->vend->id, 'vend_channel_id' => 0, 'amount' => 760,
            'transaction_datetime' => Carbon::now(), 'gst_vat_rate' => 9, 'is_multiple' => true, 'operator_id' => 1,
            'vend_transaction_json' => ['Type' => 'TRADE', 'SFREF' => self::SESSION, 'TXN_SRC' => 1, 'transf_info' => [
                ['SId' => 11, 'goods_id' => 1, 'Price' => 300],
                ['SId' => 11, 'goods_id' => 1, 'Price' => 300],
                ['SId' => 12, 'goods_id' => 2, 'Price' => 160],
            ]],
        ]);
        $paid = [1 => 2, 2 => 1];
        $lines = [];
        foreach ($paid + $taken as $productId => $_) {
            $lines[] = ['product_id' => $productId, 'code' => null, 'paid' => $paid[$productId] ?? 0,
                'taken' => $taken[$productId] ?? 0, 'delta' => ($taken[$productId] ?? 0) - ($paid[$productId] ?? 0)];
        }

        return SmartFreezerRecognition::query()->create($recognition + [
            'vend_id' => $this->vend->id, 'trade_id' => 'SDK-'.uniqid(), 'session_ref' => self::SESSION,
            'status' => SmartFreezerRecognition::STATUS_COMPLETED, 'vend_transaction_id' => $sale->id,
            'verdict' => $verdict, 'verdict_lines' => $lines, 'completed_at' => Carbon::now(), 'callback_verified' => true,
        ]);
    }

    /** Nothing has been charged on its own; an admin then charges the AI's count. */
    private function personChargesTheAiCount(): CardPaymentIntent
    {
        $this->service->reconcile();
        $intent = CardPaymentIntent::sole();
        $this->assertSame([], $this->gateway->callsOf('capture'), 'a mismatch never charges on its own');
        $this->assertSame([], $this->gateway->callsOf('void'), 'a mismatch never releases on its own');
        $this->assertSame(CardPaymentService::PERSON_AI_MISMATCH, $this->service->personNeededBecause($intent));

        return $this->service->chargeByPerson($intent, $this->service->personSuggestedCents($intent), User::factory()->create());
    }

    public function test_door_close_with_a_session_ref_charges_nothing_and_waits_for_the_ai(): void
    {
        $intent = $this->doorClosed();

        $this->assertSame(CardPaymentIntent::STATE_AWAITING_AI, $intent->state);
        $this->assertSame(self::SESSION, $intent->session_ref);
        $this->assertSame([], $this->gateway->callsOf('capture'));

        $this->service->reconcile();
        $this->assertSame(CardPaymentIntent::STATE_AWAITING_AI, $intent->fresh()->state, 'no verdict, no charge');
        $this->assertSame(CardPaymentIntent::STATE_AWAITING_AI, $this->service->capture($intent->fresh(), 760, self::SESSION)->state, 'a retried door-close is a no-op');
    }

    public function test_an_old_app_without_a_session_ref_still_charges_at_once(): void
    {
        $intent = $this->doorClosed(null);

        $this->assertSame(CardPaymentIntent::STATE_CAPTURED, $intent->state);
        $this->assertSame([['capture', '50001-SF1', 760]], $this->gateway->callsOf('capture'));
    }

    public function test_match_charges_the_full_hold(): void
    {
        $this->doorClosed();
        $this->verdict('match', [1 => 2, 2 => 1]);
        $this->service->reconcile();

        $intent = CardPaymentIntent::sole();
        $this->assertSame(CardPaymentIntent::STATE_CAPTURED, $intent->state);
        $this->assertSame(760, $intent->captured_cents);
        $this->assertSame([['capture', '50001-SF1', 760]], $this->gateway->callsOf('capture'));
    }

    /** The freezer app's camera event, 20 s into the session (CameraDropInSession). */
    private function cameraDropped(string $message = 'camera 3 disconnected (code 0)'): void
    {
        $at = Carbon::createFromTimestamp(1791100000 + 20, config('app.timezone'));
        (new \App\Models\FreezerControlCommand)->forceFill([
            'vend_id' => $this->vend->id, 'cmd_id' => 'event-'.uniqid(), 'op' => 'camera', 'status' => 'ok',
            'response_msg' => $message, 'source' => 'event', 'requested_by_name' => 'Machine', 'created_at' => $at, 'updated_at' => $at,
        ])->save();
    }

    public function test_a_match_never_charges_when_a_camera_dropped_while_the_door_was_open(): void
    {
        // Brian, 2026-11-29 (50001 #313): the video stops where the camera dropped, so even a match may have missed
        // what was taken after it. A person keys in the charge, and is asked at once.
        $this->doorClosed();
        $this->cameraDropped();
        $this->assertSame(CardPaymentService::PERSON_VIDEO_INCOMPLETE, $this->service->personNeededBecause(CardPaymentIntent::sole()), 'before any verdict');

        $this->verdict('match', [1 => 2, 2 => 1]);
        $this->sweep(3);

        $intent = CardPaymentIntent::sole();
        $this->assertSame(CardPaymentIntent::STATE_AWAITING_AI, $intent->state);
        $this->assertSame([], $this->gateway->callsOf('capture'));
        $this->assertSame([], $this->gateway->callsOf('void'));
        $this->assertSame(CardPaymentService::PERSON_VIDEO_INCOMPLETE, $this->service->personNeededBecause($intent));
        $this->assertNull($this->service->personSuggestedCents($intent), 'no AI count is offered');

        $charged = $this->service->chargeByPerson($intent, 760, User::factory()->create());
        $this->assertSame(760, $charged->captured_cents);
    }

    public function test_a_long_offline_camera_does_not_stop_a_match(): void
    {
        $this->doorClosed();
        $this->cameraDropped('camera 4 exception (code 4): 需要复位设备');
        $this->verdict('match', [1 => 2, 2 => 1]);
        $this->service->reconcile();

        $this->assertSame(CardPaymentIntent::STATE_CAPTURED, CardPaymentIntent::sole()->state);
    }

    public function test_took_less_waits_then_a_person_charges_the_ai_count(): void
    {
        $this->doorClosed();
        $this->verdict('took_less', [1 => 1, 2 => 1]);
        $this->personChargesTheAiCount();

        $this->assertSame(460, CardPaymentIntent::sole()->captured_cents);
        $this->assertSame([['capture', '50001-SF1', 460]], $this->gateway->callsOf('capture'));
    }

    /**
     * Door never opened, or opened and nothing left: the same door close and the same empty answer.
     * Brian, 2026-11-21: it waits for a person (a release cannot be undone), who may release it at $0.
     */
    public function test_nothing_taken_waits_for_a_person_who_may_release_the_hold(): void
    {
        $this->doorClosed();
        $this->verdict('took_less', []);
        $this->service->reconcile();

        $intent = CardPaymentIntent::sole();
        $this->assertSame(CardPaymentIntent::STATE_AWAITING_AI, $intent->state);
        $this->assertSame([], $this->gateway->callsOf('capture'));
        $this->assertSame([], $this->gateway->callsOf('void'));
        $this->assertSame(CardPaymentService::PERSON_AI_MISMATCH, $this->service->personNeededBecause($intent));
        $this->assertSame(0, $this->service->personSuggestedCents($intent), 'the AI count comes to $0: a release');

        $intent = $this->service->chargeByPerson($intent, 0, \App\Models\User::factory()->create(['name' => 'Checker']));
        $this->assertSame(CardPaymentIntent::STATE_VOIDED, $intent->state);
        $this->assertCount(1, $this->gateway->callsOf('void'));
        $this->assertSame('Checker', $intent->ai_decision['by_person']['name']);
    }

    public function test_some_taken_never_releases_on_its_own(): void
    {
        $this->doorClosed();
        $this->verdict('took_less', [2 => 1]);
        $this->service->reconcile();

        $this->assertSame([], $this->gateway->callsOf('void'));
        $this->assertSame(CardPaymentService::PERSON_AI_MISMATCH, $this->service->personNeededBecause(CardPaymentIntent::sole()));
    }

    public function test_nothing_taken_on_an_unverified_answer_waits_for_a_person(): void
    {
        $this->doorClosed();
        $this->verdict('took_less', [], [], ['callback_verified' => false]);
        $this->service->reconcile();

        $this->assertSame([], $this->gateway->callsOf('void'));
        $this->assertSame(CardPaymentService::PERSON_AI_UNSURE, $this->service->personNeededBecause(CardPaymentIntent::sole()));
    }

    /** The device never confirmed the door: not one of the outcomes that settle on their own. */
    public function test_an_unconfirmed_hold_waits_for_a_person_instead_of_charging(): void
    {
        $intent = $this->service->authorize($this->vend, 'SF1', 760);
        $this->gateway->answer('50001-SF1', T::APPROVED);
        $this->service->refresh($intent);

        Carbon::setTestNow(Carbon::now()->addMinutes(16));
        $this->service->reconcile();
        $intent = $intent->fresh();
        $this->assertSame(CardPaymentIntent::STATE_AWAITING_AI, $intent->state);
        $this->assertSame([], $this->gateway->callsOf('capture'));
        $this->assertNull($this->service->personNeededBecause($intent), 'the device may still report in');

        Carbon::setTestNow(Carbon::now()->addMinutes(31));
        $this->assertSame(CardPaymentService::PERSON_AI_NO_ANSWER, $this->service->personNeededBecause($intent->fresh()));

        $released = $this->service->chargeByPerson($intent->fresh(), 0, User::factory()->create());
        $this->assertSame(CardPaymentIntent::STATE_VOIDED, $released->state);
        $this->assertSame([], $this->gateway->callsOf('capture'));
    }

    /** Hold 337 (2026-11-22): the 15-minute re-read must not keep restarting the 30 minutes before a person is asked. */
    public function test_rereading_an_unconfirmed_hold_does_not_hide_it_from_a_person(): void
    {
        $intent = $this->service->authorize($this->vend, 'SF1', 1640);
        $this->gateway->answer('50001-SF1', T::APPROVED);
        $this->service->refresh($intent);
        Carbon::setTestNow(Carbon::now()->addMinutes(16));
        $this->service->reconcile(); // never confirmed by the device: awaiting_ai, no door_closed_at
        $this->assertSame(CardPaymentIntent::STATE_AWAITING_AI, $intent->fresh()->state);
        $this->assertNull($intent->fresh()->door_closed_at);

        // Payrallel still says approved on every re-read.
        foreach ([16, 16] as $minutes) {
            Carbon::setTestNow(Carbon::now()->addMinutes($minutes));
            $this->service->reconcile();
        }
        $held = $intent->fresh();
        $this->assertGreaterThanOrEqual(2, (int) $held->query_count, 're-read twice');
        $this->assertSame(CardPaymentService::PERSON_AI_NO_ANSWER, $this->service->personNeededBecause($held));
        $this->assertTrue($this->service->awaitsPerson($held));
    }

    /** Brian, 2026-11-22 (hold 337): a hold released at Payrallel closes here too, so the page stops asking a person. */
    public function test_a_waiting_hold_released_at_payrallel_closes_here_on_the_next_recheck(): void
    {
        $intent = $this->service->authorize($this->vend, 'SF1', 1640);
        $this->gateway->answer('50001-SF1', T::APPROVED);
        $this->service->refresh($intent);
        Carbon::setTestNow(Carbon::now()->addMinutes(16));
        $this->service->reconcile();
        $this->assertSame(CardPaymentIntent::STATE_AWAITING_AI, $intent->fresh()->state, 'still held at Payrallel');

        // Released in Payrallel's portal (or expired at the bank): within HELD_RECHECK_MINUTES it is closed here.
        $this->gateway->answers['50001-SF1'] = [new T(T::VOIDED, 'voided', 'TXN-50001-SF1', 'master')];
        Carbon::setTestNow(Carbon::now()->addMinutes(5));
        $this->service->reconcile();
        $this->assertSame(CardPaymentIntent::STATE_AWAITING_AI, $intent->fresh()->state, 'not re-read before 15 min');
        Carbon::setTestNow(Carbon::now()->addMinutes(11));
        $this->service->reconcile();
        $closed = $intent->fresh();
        $this->assertSame(CardPaymentIntent::STATE_VOIDED, $closed->state);
        $this->assertStringContainsString('released at Payrallel', (string) $closed->last_error);
        $this->assertSame([], $this->gateway->callsOf('capture'));
        $this->assertSame([], $this->gateway->callsOf('void'), 'nothing sent: it was already released there');
    }

    public function test_a_hold_charged_outside_connectvend_is_flagged_not_closed(): void
    {
        $intent = $this->service->authorize($this->vend, 'SF1', 1640);
        $this->gateway->answer('50001-SF1', T::APPROVED);
        $this->service->refresh($intent);
        Carbon::setTestNow(Carbon::now()->addMinutes(16));
        $this->service->reconcile();
        $this->gateway->answers['50001-SF1'] = [new T(T::PROCESSING, 'captured', 'TXN-50001-SF1', 'master')];
        Carbon::setTestNow(Carbon::now()->addMinutes(16));
        $this->service->reconcile();
        $held = $intent->fresh();
        $this->assertSame(CardPaymentIntent::STATE_AWAITING_AI, $held->state, 'the amount is not known here: a person decides');
        $this->assertStringContainsString('charged at Payrallel outside ConnectVend', (string) $held->last_error);
    }

    public function test_a_late_door_close_names_the_session_of_an_unconfirmed_hold(): void
    {
        $intent = $this->service->authorize($this->vend, 'SF1', 760);
        $this->gateway->answer('50001-SF1', T::APPROVED);
        $this->service->refresh($intent);
        Carbon::setTestNow(Carbon::now()->addMinutes(16));
        $this->service->reconcile();

        $late = $this->service->capture($intent->fresh(), 760, self::SESSION);
        $this->assertSame(self::SESSION, $late->session_ref);
        $this->assertSame(CardPaymentIntent::STATE_AWAITING_AI, $late->state);

        $this->verdict('match', [1 => 2, 2 => 1]);
        $this->service->reconcile();
        $this->assertSame([['capture', '50001-SF1', 760]], $this->gateway->callsOf('capture'));
    }

    public function test_took_more_waits_then_is_one_capture_above_the_hold(): void
    {
        DB::table('vend_channels')->insert(['vend_id' => $this->vend->id, 'code' => 31, 'product_id' => 3, 'amount' => 200]);
        $this->doorClosed();
        $recognition = $this->verdict('took_more', [1 => 2, 2 => 1, 3 => 1]);
        $this->personChargesTheAiCount();

        $intent = CardPaymentIntent::sole();
        $this->assertSame(CardPaymentIntent::STATE_CAPTURED, $intent->state);
        $this->assertSame([['capture', '50001-SF1', 960]], $this->gateway->callsOf('capture'), 'one capture, Payrallel increments the hold');
        $this->assertSame(960, $intent->captured_cents);
        $this->assertNull($intent->owed_cents);
        $this->assertSame($recognition->id, $intent->ai_decision['recognition_id']);
        $this->assertStringContainsString('the AI count differs', $intent->ai_decision['reason']);
    }

    public function test_a_person_may_charge_another_amount_than_the_ai_count(): void
    {
        $this->doorClosed();
        $this->verdict('took_less', [1 => 1, 2 => 1]);
        $this->service->reconcile();

        $intent = $this->service->chargeByPerson(CardPaymentIntent::sole(), 760, User::factory()->create());

        $this->assertSame(760, $intent->captured_cents);
        $this->assertNull($intent->ai_decision['basket'], 'the basket follows only the AI count');
    }

    public function test_a_later_match_is_charged_while_a_person_has_not_acted_yet(): void
    {
        $this->doorClosed();
        $recognition = $this->verdict('took_less', [1 => 1, 2 => 1]);
        $this->service->reconcile();
        $this->assertSame([], $this->gateway->callsOf('capture'));

        $recognition->update(['verdict' => 'match']);
        $this->service->reconcile();

        $this->assertSame(760, CardPaymentIntent::sole()->captured_cents);
    }

    public function test_a_testing_mode_sale_charges_every_unit_at_twenty_cents_an_extra_of_another_product_included(): void
    {
        // Product 3 sells at 200c on the shelf; a Testing Mode basket must not be charged that.
        DB::table('vend_channels')->insert(['vend_id' => $this->vend->id, 'code' => 31, 'product_id' => 3, 'amount' => 200]);
        $intent = $this->service->authorize($this->vend, 'SF1', 60);
        $this->gateway->answer('50001-SF1', T::APPROVED);
        $this->service->capture($this->service->refresh($intent), 60, self::SESSION);
        $this->verdict('took_more', [1 => 2, 2 => 1, 3 => 1], [
            'amount' => 60,
            'vend_transaction_json' => ['Type' => 'TRADE', 'SFREF' => self::SESSION, 'TXN_SRC' => 1, 'TEST' => 1, 'transf_info' => [
                ['SId' => 11, 'goods_id' => 1, 'Price' => 20],
                ['SId' => 11, 'goods_id' => 1, 'Price' => 20],
                ['SId' => 12, 'goods_id' => 2, 'Price' => 20],
            ]],
        ]);
        $this->personChargesTheAiCount();

        $this->assertSame([['capture', '50001-SF1', 80]], $this->gateway->callsOf('capture'), '4 units at 20c');
        $this->assertSame(80, CardPaymentIntent::sole()->captured_cents);
    }

    public function test_a_refused_increment_captures_the_hold_and_records_the_rest_owed(): void
    {
        $this->doorClosed();
        $this->verdict('took_more', [1 => 5, 2 => 1]); // 1660c on a 760c hold
        $this->gateway->refuseAbove = 760;
        $this->personChargesTheAiCount();

        $intent = CardPaymentIntent::sole();
        $this->assertSame(CardPaymentIntent::STATE_CAPTURED, $intent->state);
        $this->assertSame([1660, 760], array_column($this->gateway->callsOf('capture'), 2));
        $this->assertSame(760, $intent->captured_cents);
        $this->assertSame(900, $intent->owed_cents);
        $this->assertArrayHasKey('increment_refused', $intent->ai_decision);
    }

    /** CARD-08: a rate limit or a dropped connection is not Payrallel declining the increase. */
    public function test_a_transient_refusal_of_the_increase_is_retried_at_the_full_amount(): void
    {
        $this->doorClosed();
        $this->verdict('took_more', [1 => 5, 2 => 1]); // 1660c on a 760c hold
        $this->gateway->failCapture = CardTerminalException::refused('Payrallel capture refused (HTTP 429): too many requests', 429);
        $this->personChargesTheAiCount();

        $intent = CardPaymentIntent::sole();
        $this->assertSame(CardPaymentIntent::STATE_AWAITING_AI, $intent->state);
        $this->assertSame(1660, $intent->ai_decision['capture_cents'], 'the judged amount is kept');
        $this->assertArrayNotHasKey('increment_refused', $intent->ai_decision);
        $this->assertNull($intent->owed_cents);
        $this->assertNotNull($intent->last_queried_at);

        $this->gateway->failCapture = CardTerminalException::notSent('Payrallel unreachable (capture): cURL error 7: could not connect');
        Carbon::setTestNow(Carbon::now()->addMinutes(11));
        $this->service->reconcile();
        $this->assertSame(1660, CardPaymentIntent::sole()->ai_decision['capture_cents']);

        $this->gateway->failCapture = null;
        Carbon::setTestNow(Carbon::now()->addMinutes(11));
        $this->service->reconcile();
        $intent = CardPaymentIntent::sole();
        $this->assertSame(CardPaymentIntent::STATE_CAPTURED, $intent->state);
        $this->assertSame(1660, $intent->captured_cents);
        $this->assertSame([1660, 1660, 1660], array_column($this->gateway->callsOf('capture'), 2));
    }

    /** Brian, 2026-11-03: 50001's 19:42 session was captured at 1130c on an 880c cart this way. */
    public function test_cannot_judge_is_never_charged_on_its_own_and_a_person_keys_it_in(): void
    {
        $this->doorClosed();
        $this->verdict('incomplete', [], [], ['verdict_lines' => [
            ['product_id' => 1, 'code' => '111', 'paid' => 2, 'taken' => 1, 'delta' => -1],
            ['product_id' => 2, 'code' => null, 'paid' => 1, 'taken' => 0, 'delta' => -1],
        ]]);

        Carbon::setTestNow(Carbon::now()->addHours(200));
        $this->sweep();

        $intent = CardPaymentIntent::sole();
        $this->assertSame(CardPaymentIntent::STATE_AWAITING_AI, $intent->state);
        $this->assertSame([], $this->gateway->callsOf('capture'));
        $this->assertArrayNotHasKey('action', (array) $intent->ai_decision, 'nothing decided, so a person still can');
        $this->assertSame(CardPaymentService::PERSON_AI_UNSURE, $this->service->personNeededBecause($intent));

        $intent = $this->service->chargeByPerson($intent, 460, User::factory()->create(['name' => 'brian']));

        $this->assertSame(CardPaymentIntent::STATE_CAPTURED, $intent->state);
        $this->assertSame([['capture', '50001-SF1', 460]], $this->gateway->callsOf('capture'));
        $this->assertStringContainsString('the AI could not judge', $intent->ai_decision['reason']);
    }

    public function test_an_unrecognised_verdict_waits_for_a_person(): void
    {
        $this->doorClosed();
        $this->verdict('unrecognised', [1 => 2, 2 => 1]);
        $this->service->reconcile();

        $intent = CardPaymentIntent::sole();
        $this->assertSame([], $this->gateway->callsOf('capture'));
        $this->assertSame(CardPaymentService::PERSON_AI_UNSURE, $this->service->personNeededBecause($intent));
    }

    public function test_a_session_the_ai_never_answered_is_never_charged_on_its_own(): void
    {
        config(['payrallel.ai_person_after_minutes' => 30]);
        $this->doorClosed();

        Carbon::setTestNow(Carbon::now()->addMinutes(29));
        $this->service->reconcile();
        $this->assertNull($this->service->personNeededBecause(CardPaymentIntent::sole()), 'the AI still has time to answer');

        Carbon::setTestNow(Carbon::now()->addDays(10)); // well past the old 72 h backstop
        $this->service->reconcile();
        $intent = CardPaymentIntent::sole();
        $this->assertSame(CardPaymentIntent::STATE_AWAITING_AI, $intent->state);
        $this->assertSame([], $this->gateway->callsOf('capture'));
        $this->assertSame(CardPaymentService::PERSON_AI_NO_ANSWER, $this->service->personNeededBecause($intent));
    }

    public function test_a_person_keys_in_the_charge_for_a_session_the_ai_never_answered(): void
    {
        $this->doorClosed();
        Carbon::setTestNow(Carbon::now()->addHour());

        $intent = $this->service->chargeByPerson(CardPaymentIntent::sole(), 300, User::factory()->create(['name' => 'brian']));

        $this->assertSame(CardPaymentIntent::STATE_CAPTURED, $intent->state);
        $this->assertSame([['capture', '50001-SF1', 300]], $this->gateway->callsOf('capture'));
        $this->assertStringContainsString('the AI never answered', $intent->ai_decision['reason']);
    }

    /** The AI answered the session (a callback came) but gave no verdict — e.g. orderStatus 501. */
    private function answeredWithoutVerdict(): SmartFreezerRecognition
    {
        return SmartFreezerRecognition::query()->create([
            'vend_id' => $this->vend->id, 'trade_id' => 'SDK-'.uniqid(), 'session_ref' => self::SESSION,
            'status' => SmartFreezerRecognition::STATUS_FAILED, 'order_status' => 501,
            'completed_at' => Carbon::now(), 'callback_verified' => true,
        ]);
    }

    public function test_an_ai_answer_without_a_verdict_is_never_charged_on_its_own(): void
    {
        $this->doorClosed();
        $this->answeredWithoutVerdict();

        Carbon::setTestNow(Carbon::now()->addHours(200));
        $this->service->reconcile();

        $intent = CardPaymentIntent::sole();
        $this->assertSame(CardPaymentIntent::STATE_AWAITING_AI, $intent->state);
        $this->assertSame([], $this->gateway->callsOf('capture'));
        $this->assertSame(CardPaymentService::PERSON_AI_NO_VERDICT, $this->service->personNeededBecause($intent), 'at once: no grace once the AI answered');
    }

    public function test_a_person_keys_in_the_charge_for_a_hold_the_ai_could_not_decide(): void
    {
        $this->doorClosed();
        $this->answeredWithoutVerdict();
        $by = User::factory()->create(['name' => 'brian']);

        $intent = $this->service->chargeByPerson(CardPaymentIntent::sole(), 460, $by);

        $this->assertSame(CardPaymentIntent::STATE_CAPTURED, $intent->state);
        $this->assertSame(460, $intent->captured_cents);
        $this->assertSame([['capture', '50001-SF1', 460]], $this->gateway->callsOf('capture'));
        $this->assertSame(['user_id' => $by->id, 'name' => 'brian'], $intent->ai_decision['by_person']);
        $this->assertFalse($this->service->awaitsPerson($intent));

        $this->expectException(DomainException::class);
        $this->service->chargeByPerson($intent, 460, $by); // never twice
    }

    public function test_a_person_keying_in_zero_releases_the_hold(): void
    {
        $this->doorClosed();
        $this->answeredWithoutVerdict();

        $intent = $this->service->chargeByPerson(CardPaymentIntent::sole(), 0, User::factory()->create());

        $this->assertSame(CardPaymentIntent::STATE_VOIDED, $intent->state);
        $this->assertSame([], $this->gateway->callsOf('capture'));
    }

    public function test_a_person_charge_above_the_hold_falls_back_to_the_hold_when_payrallel_refuses(): void
    {
        $this->doorClosed();
        $this->answeredWithoutVerdict();
        $this->gateway->refuseAbove = 760;

        $intent = $this->service->chargeByPerson(CardPaymentIntent::sole(), 1000, User::factory()->create());

        $this->assertSame(CardPaymentIntent::STATE_CAPTURED, $intent->state);
        $this->assertSame([1000, 760], array_column($this->gateway->callsOf('capture'), 2));
        $this->assertSame(760, $intent->captured_cents);
        $this->assertSame(240, $intent->owed_cents);
    }

    public function test_a_person_cannot_charge_a_hold_the_ai_may_still_answer_or_has_judged(): void
    {
        $this->doorClosed();
        $by = User::factory()->create();

        try {
            $this->service->chargeByPerson(CardPaymentIntent::sole(), 500, $by);
            $this->fail('the door just closed: the AI still has time to answer');
        } catch (DomainException) {
        }

        Carbon::setTestNow(Carbon::now()->addHour());
        $this->verdict('match', [1 => 2, 2 => 1]);
        $this->assertFalse($this->service->awaitsPerson(CardPaymentIntent::sole()));
        $this->expectException(DomainException::class);
        $this->service->chargeByPerson(CardPaymentIntent::sole(), 500, $by);
    }

    public function test_a_refused_charge_keeps_its_decision_and_retries_later(): void
    {
        $this->doorClosed();
        $this->verdict('took_less', [1 => 1]);
        $this->gateway->failCapture = CardTerminalException::notSent('provider refused');
        $this->personChargesTheAiCount();

        $intent = CardPaymentIntent::sole();
        $this->assertSame(CardPaymentIntent::STATE_AWAITING_AI, $intent->state);
        $this->assertSame(300, $intent->ai_decision['capture_cents']);

        // The recognition changing now does not change the decision: the person's charge is final.
        SmartFreezerRecognition::query()->update(['verdict' => 'match']);
        $this->gateway->failCapture = null;
        $this->service->reconcile();
        $this->assertSame(CardPaymentIntent::STATE_AWAITING_AI, $intent->fresh()->state, 'retry waits its window');

        Carbon::setTestNow(Carbon::now()->addMinutes(11));
        $this->service->reconcile();
        $this->assertSame(300, $intent->fresh()->captured_cents);
    }

    public function test_a_capture_that_may_have_gone_through_is_never_resent_until_a_person_says(): void
    {
        $this->doorClosed();
        $this->verdict('took_more', [1 => 5, 2 => 1]); // 1660c
        $this->gateway->failCapture = new CardTerminalException('timeout'); // may have reached Payrallel
        $this->personChargesTheAiCount();

        $intent = CardPaymentIntent::sole();
        $this->assertSame(1660, $intent->ai_decision['uncertain']);
        $this->assertStringContainsString('not resent', $intent->last_error);

        $this->gateway->failCapture = null;
        Carbon::setTestNow(Carbon::now()->addHours(2));
        $this->sweep();
        $this->assertCount(1, $this->gateway->callsOf('capture'), 'flagged: nothing more is sent');

        $this->artisan('card-payments:resolve-ai-charge', ['reference' => 'SF1', '--charged' => true])->assertSuccessful();
        $intent->refresh();
        $this->assertSame(CardPaymentIntent::STATE_CAPTURED, $intent->state);
        $this->assertSame(1660, $intent->captured_cents);
        $this->assertCount(1, $this->gateway->callsOf('capture'));
    }

    public function test_a_flagged_charge_the_person_says_did_not_go_through_is_sent_again(): void
    {
        $this->doorClosed();
        $this->verdict('match', [1 => 2, 2 => 1]);
        $this->gateway->failCapture = new CardTerminalException('HTTP 502');
        $this->service->reconcile();
        $this->assertSame(760, CardPaymentIntent::sole()->ai_decision['uncertain']);

        $this->gateway->failCapture = null;
        $this->artisan('card-payments:resolve-ai-charge', ['reference' => 'SF1', '--not-charged' => true])->assertSuccessful();

        $this->assertSame(CardPaymentIntent::STATE_CAPTURED, CardPaymentIntent::sole()->state);
        $this->assertCount(2, $this->gateway->callsOf('capture'));
    }

    public function test_a_run_that_died_mid_charge_is_flagged_not_resent(): void
    {
        $intent = $this->doorClosed();
        $intent->update(['ai_decision' => ['cart_cents' => 760, 'action' => 'capture', 'capture_cents' => 760, 'inflight' => 760]]);

        $this->service->reconcile();

        $this->assertSame(760, $intent->fresh()->ai_decision['uncertain']);
        $this->assertSame([], $this->gateway->callsOf('capture'));
    }

    /** @return array<string, array{0: array, 1: array, 2: int}> */
    public static function untrustedResults(): array
    {
        $qr = ['vend_transaction_json' => ['Type' => 'TRADE', 'SFREF' => self::SESSION, 'TXN_SRC' => 0, 'transf_info' => [['goods_id' => 1, 'Price' => 300]]]];

        return [
            'unverified callback' => [[], ['callback_verified' => false], 1],
            'a QR sale' => [$qr, [], 1],
            'another amount' => [['amount' => 900], [], 1],
            'two results' => [[], [], 2],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('untrustedResults')]
    public function test_a_result_that_is_not_clearly_about_this_card_sale_waits_for_a_person(array $sale, array $recognition, int $copies): void
    {
        $this->doorClosed();
        for ($i = 0; $i < $copies; $i++) {
            $this->verdict('took_less', [], $sale, $recognition); // a trusted "nothing taken" would suggest a release
        }
        $this->service->reconcile();

        $intent = CardPaymentIntent::sole();
        $this->assertSame(CardPaymentIntent::STATE_AWAITING_AI, $intent->state);
        $this->assertSame([], $this->gateway->callsOf('capture'));
        $this->assertSame([], $this->gateway->callsOf('void'));
        $this->assertSame(CardPaymentService::PERSON_AI_UNSURE, $this->service->personNeededBecause($intent));
    }

    public function test_a_zero_priced_line_never_releases_a_hold_on_goods_taken(): void
    {
        $this->doorClosed();
        $this->verdict('took_less', [1 => 1], ['vend_transaction_json' => ['Type' => 'TRADE', 'SFREF' => self::SESSION, 'TXN_SRC' => 1,
            'transf_info' => [['goods_id' => 1, 'Price' => 0], ['goods_id' => 1, 'Price' => 0], ['goods_id' => 2, 'Price' => 160]]]]);
        $this->service->reconcile();

        $intent = CardPaymentIntent::sole();
        $this->assertSame(CardPaymentIntent::STATE_AWAITING_AI, $intent->state, 'no shelf price either: a person decides');
        $this->assertSame([], $this->gateway->callsOf('void'));
        $this->assertSame(CardPaymentService::PERSON_AI_UNSURE, $this->service->personNeededBecause($intent));
    }

    public function test_a_hold_is_charged_on_the_token_it_was_made_with_after_a_t05_swap(): void
    {
        $this->doorClosed();
        RemoteCardTerminal::sole()->update(['access_token' => 'tok-NEW-T05']);
        $this->verdict('match', [1 => 2, 2 => 1]);
        $this->service->reconcile();

        $this->assertSame(['tok-50001'], $this->gateway->tokens);
        $this->assertSame('tok-NEW-T05', RemoteCardTerminal::sole()->access_token, 'the swap itself is untouched');
    }

    public function test_one_broken_intent_never_stops_the_sweep_for_the_others(): void
    {
        $broken = $this->doorClosed();
        $broken->forceFill(['ai_decision' => ['cart_cents' => 760, 'action' => 'capture', 'capture_cents' => 760]])->save();
        $this->gateway->explodeFor = ['50001-SF1'];

        $other = $this->service->authorize($this->vend, 'SF2', 760);
        $this->gateway->answer('50001-SF2', T::APPROVED);
        $other = $this->service->capture($this->service->refresh($other), 760, 'SF-50001-1791100000-9');
        SmartFreezerRecognition::query()->create([
            'vend_id' => $this->vend->id, 'trade_id' => 'SDK-other', 'session_ref' => 'SF-50001-1791100000-9',
            'status' => SmartFreezerRecognition::STATUS_COMPLETED, 'verdict' => 'match', 'verdict_lines' => [],
            'callback_verified' => true, 'vend_transaction_id' => $this->verdict('match', [])->vend_transaction_id,
        ]);

        $this->service->reconcile();

        $this->assertSame(CardPaymentIntent::STATE_AWAITING_AI, $broken->fresh()->state);
        $this->assertSame(CardPaymentIntent::STATE_CAPTURED, $other->fresh()->state);
    }

    public function test_the_device_cannot_void_once_the_door_closed(): void
    {
        $intent = $this->doorClosed();

        $this->expectException(DomainException::class);
        $this->service->void($intent);
    }

    public function test_switched_off_it_charges_at_door_close_as_before(): void
    {
        config(['payrallel.ai_capture' => false]);

        $this->assertSame(CardPaymentIntent::STATE_CAPTURED, $this->doorClosed()->state);
    }
}
