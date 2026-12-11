<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Middleware\VerifyDeviceSignature;
use App\Models\Vend;
use App\Services\Screenshot\FreezerMenuScreenshots;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * A smart freezer's picture of its own shop page (app 70+), answering mark1's `MENUSHOT` frame:
 *
 *   POST /api/v1/vends/{code}/menu-screenshot     body = the JPEG bytes, Content-Type image/jpeg
 *   200 {"ok": true}   409 no picture was asked for   422 not a picture / too large / not a freezer
 *
 * Signed by the machine (`device.signed`, the signature covers the whole body), and accepted only while a request is
 * open (FreezerMenuScreenshots::REQUEST_TTL_MINUTES), so a freezer cannot store pictures nobody asked for.
 */
class FreezerMenuScreenshotController extends Controller
{
    public function __invoke(Request $request, FreezerMenuScreenshots $shots): JsonResponse
    {
        /** @var Vend $vend */
        $vend = $request->attributes->get(VerifyDeviceSignature::VEND_ATTRIBUTE);
        if ($vend->machine_type !== Vend::MACHINE_TYPE_SMART_FREEZER) {
            return response()->json(['ok' => false, 'message' => 'Not a smart freezer.'], 422);
        }
        if ($shots->openRequest($vend) === null) {
            return response()->json(['ok' => false, 'message' => 'No menu picture was asked for.'], 409);
        }

        try {
            $shot = $shots->store($vend, (string) $request->getContent());
        } catch (\InvalidArgumentException $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()], 422);
        }

        Log::info('Freezer menu picture delivered', ['vend_code' => $vend->code, 'bytes' => $shot->bytes]);

        return response()->json(['ok' => true]);
    }
}
