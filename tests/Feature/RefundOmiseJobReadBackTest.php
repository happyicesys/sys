<?php

namespace Tests\Feature;

use App\Jobs\RefundOmiseJob;
use App\Models\OperatorPaymentGateway;
use App\Models\PaymentGatewayLog;
use App\Services\ErrorService;
use App\Support\AutoRefundSource;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * RefundOmiseJob asks Omise for the charge before refunding. An attempt whose
 * refund landed at Omise but whose answer was lost (timeout) must not refund
 * again on retry: the charge already shows the money back, so the job records
 * it and sends nothing.
 */
class RefundOmiseJobReadBackTest extends TestCase
{
    use RefreshDatabase;

    private const ORDER = '26120610000002129';

    private const CHARGE = 'chrg_test_readback';

    private function seedApprovedLog(): PaymentGatewayLog
    {
        $gateway = OperatorPaymentGateway::create([
            'operator_id' => 1,
            'payment_gateway_id' => 1,
            'key1' => 'pkey_test_x',
            'key2' => 'skey_test_x',
        ]);

        return PaymentGatewayLog::create([
            'order_id' => self::ORDER,
            'ref_id' => self::CHARGE,
            'vend_id' => null,
            'vend_code' => '2129',
            'operator_payment_gateway_id' => $gateway->id,
            'payment_gateway_id' => 1,
            'amount' => 3.5,
            'method' => 'paynow',
            'status' => PaymentGatewayLog::STATUS_APPROVE,
            'approved_at' => Carbon::parse('2026-12-06 10:00:00'),
        ]);
    }

    private function charge(int $refunded): array
    {
        return ['object' => 'charge', 'id' => self::CHARGE, 'amount' => 350, 'currency' => 'SGD', 'status' => 'successful', 'refunded_amount' => $refunded, 'metadata' => ['order_id' => self::ORDER]];
    }

    private function refundCalls(): int
    {
        return Http::recorded(fn (Request $r) => $r->method() === 'POST' && str_contains($r->url(), '/refunds'))->count();
    }

    public function test_a_charge_not_yet_refunded_is_refunded_once(): void
    {
        $log = $this->seedApprovedLog();
        Http::fake([
            'api.omise.co/charges/'.self::CHARGE.'/refunds' => Http::response(['object' => 'refund', 'id' => 'rfnd_test_1', 'amount' => 350, 'charge' => self::CHARGE]),
            'api.omise.co/charges/'.self::CHARGE => Http::response($this->charge(0)),
        ]);

        (new RefundOmiseJob(self::ORDER, AutoRefundSource::OMISE_NO_DISPENSE))->handle(app(ErrorService::class));

        $this->assertSame(1, $this->refundCalls());
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r['amount'] == 350);
        $this->assertSame(PaymentGatewayLog::STATUS_REFUND, (int) $log->fresh()->status);
    }

    public function test_a_retry_after_a_lost_answer_does_not_refund_twice(): void
    {
        $log = $this->seedApprovedLog();
        $refunded = 0;
        $posts = 0;
        Http::fake(function (Request $r) use (&$refunded, &$posts) {
            if ($r->method() === 'POST') {
                $posts++;
                // Omise refunds, then the answer is lost on the way back.
                $refunded = 350;
                throw new ConnectionException('timed out');
            }

            return Http::response($this->charge($refunded));
        });

        $job = new RefundOmiseJob(self::ORDER, AutoRefundSource::OMISE_NO_DISPENSE);
        try {
            $job->handle(app(ErrorService::class));
            $this->fail('the lost answer must fail the attempt');
        } catch (ConnectionException) {
        }
        $this->assertSame(PaymentGatewayLog::STATUS_APPROVE, (int) $log->fresh()->status, 'never claim a refund before Omise shows it');

        $job->handle(app(ErrorService::class)); // the retry

        $this->assertSame(1, $posts, 'one refund POST across both attempts');
        $this->assertSame(PaymentGatewayLog::STATUS_REFUND, (int) $log->fresh()->status);
    }

    public function test_an_unreadable_charge_sends_no_refund(): void
    {
        $log = $this->seedApprovedLog();
        Http::fake(['api.omise.co/*' => Http::response(['object' => 'error'], 503)]);

        try {
            (new RefundOmiseJob(self::ORDER, AutoRefundSource::OMISE_NO_DISPENSE))->handle(app(ErrorService::class));
            $this->fail('an unreadable charge must fail the attempt so it is retried');
        } catch (\RuntimeException) {
        }

        $this->assertSame(0, $this->refundCalls());
        $this->assertSame(PaymentGatewayLog::STATUS_APPROVE, (int) $log->fresh()->status);
    }
}
