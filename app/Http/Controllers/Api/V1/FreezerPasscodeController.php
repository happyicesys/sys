<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Middleware\VerifyDeviceSignature;
use App\Models\Vend;
use App\Services\Freezer\FreezerPasscodes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A smart freezer's technician-pad code check-in (app 64+):
 *
 *   POST /api/v1/vends/{code}/passcode   {"held": "<version>"|null}
 *   200  {"version": "<version>"|null, "code": "4821"}     code only when the freezer does not hold that version
 *
 * `version` null = no code is set for its operator: the freezer keeps what it has. The freezer checks in again right
 * after saving a new code, and that second check-in is what the Operator page counts as received.
 */
class FreezerPasscodeController extends Controller
{
    public function __invoke(Request $request, FreezerPasscodes $passcodes): JsonResponse
    {
        /** @var Vend $vend */
        $vend = $request->attributes->get(VerifyDeviceSignature::VEND_ATTRIBUTE);
        $held = $request->validate(['held' => ['nullable', 'string', 'regex:/\A[0-9A-Za-z]{26}\z/']])['held'] ?? null;

        return response()->json($passcodes->checkIn($vend, $held))->header('Cache-Control', 'no-store');
    }
}
