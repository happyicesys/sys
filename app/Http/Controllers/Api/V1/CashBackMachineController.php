<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Middleware\VerifyDeviceSignature;
use App\Models\Vend;
use App\Services\CashBack\CashBackProgram;
use App\Services\CashBack\CashBackRedeemer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The machines' Cash Back API (CASH_BACK_PLAN_2026-12-08.md §3), every call signed by the machine: the big board
 * (vending.signed, /vends/{code}/…) and the smart freezer (device.signed, /vends/{code}/freezer/…, app 71+):
 * the settings it earns with, and the three redemption steps — look a code up, hold it, let it go. Error codes are for
 * the machine's screens, not for people: not_found / too_soon / expired / used / in_use / locked / not_available.
 */
class CashBackMachineController extends Controller
{
    public function __construct(
        private readonly CashBackProgram $program,
        private readonly CashBackRedeemer $redeemer,
    ) {}

    public function config(Request $request): JsonResponse
    {
        return response()->json($this->program->machineConfig($this->vend($request)));
    }

    public function lookup(Request $request): JsonResponse
    {
        $vend = $this->vend($request);

        return $this->answer($vend, $this->redeemer->lookup($vend, (string) $request->input('code', '')), 422);
    }

    public function reserve(Request $request, string $code, int $id): JsonResponse
    {
        $vend = $this->vend($request);
        $held = $this->redeemer->reserve($vend, (string) $request->input('code', ''), $id);
        $response = $this->answer($vend, $held, 409);
        if (($held['result'] ?? null) === CashBackRedeemer::FOUND) {
            $data = $response->getData(true);
            $data['token'] = $held['cash_back']->reserved_token;
            $data['reserved_until'] = $held['cash_back']->reserved_until?->toIso8601String();
            $response->setData($data);
        }

        return $response;
    }

    public function release(Request $request, string $code, int $id): JsonResponse
    {
        return response()->json(['ok' => $this->redeemer->release($this->vend($request), $id, (string) $request->input('token', ''))]);
    }

    /** @param  array{result: string, cash_back?: mixed, usable_from?: mixed, locked_until?: mixed}  $r */
    private function answer(Vend $vend, array $r, int $failStatus): JsonResponse
    {
        $tz = $this->program->timezone($vend);
        if ($r['result'] === CashBackRedeemer::FOUND) {
            return response()->json(['ok' => true, 'cash_back' => $this->redeemer->payload($r['cash_back'], $tz)]);
        }
        $body = ['ok' => false, 'error' => $r['result']];
        if (isset($r['usable_from'])) {
            $body['usable_from'] = $r['usable_from']->copy()->setTimezone($tz)->format('Y-m-d H:i:s');
        }
        if (isset($r['locked_until'])) {
            $body['locked_until'] = $r['locked_until']->copy()->setTimezone($tz)->format('Y-m-d H:i:s');
        }
        if ($r['result'] === CashBackRedeemer::EXPIRED && isset($r['cash_back'])) {
            $body['expired_on'] = $r['cash_back']->expires_at->copy()->setTimezone($tz)->format('Y-m-d');
        }

        return response()->json($body, $r['result'] === CashBackRedeemer::LOCKED ? 429 : $failStatus);
    }

    private function vend(Request $request): Vend
    {
        /** @var Vend $vend */
        $vend = $request->attributes->get(VerifyDeviceSignature::VEND_ATTRIBUTE);
        // Each path serves its own kind of machine (Brian 2026-12-16): freezers share one fleet signing key, so the
        // freezer path must never answer for a vending machine, nor a vending path for a freezer.
        $freezerPath = str_ends_with((string) $request->route()?->getPrefix(), '/freezer');
        abort_if($freezerPath !== $vend->isSmartFreezer(), 404);

        return $vend;
    }
}
