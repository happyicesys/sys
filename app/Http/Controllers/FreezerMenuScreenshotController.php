<?php

namespace App\Http\Controllers;

use App\Models\Vend;
use App\Services\Screenshot\FreezerMenuScreenshots;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * Setting/Edit "Menu on the freezer": the newest picture of a smart freezer's shop page (FreezerMenuScreenshots).
 * Reached through the operator-scoped `{vend}` binding; the picture is private and streamed here, never linked.
 */
class FreezerMenuScreenshotController extends Controller
{
    public function show(Vend $vend, FreezerMenuScreenshots $shots): JsonResponse
    {
        return response()->json($shots->summary($vend))->header('Cache-Control', 'no-store');
    }

    /** "Take again": ask the freezer now. */
    public function request(Request $request, Vend $vend, FreezerMenuScreenshots $shots): JsonResponse
    {
        $result = $shots->request($vend, $request->user()?->id);
        if ($result === FreezerMenuScreenshots::UNSUPPORTED) {
            return response()->json(['status' => $result, 'message' => FreezerMenuScreenshots::reason($vend)], 422);
        }
        if ($result === FreezerMenuScreenshots::COOLDOWN) {
            return response()->json(['status' => $result, 'message' => __('Give the machine a few seconds before asking again.')], 429);
        }

        return response()->json(['status' => $result] + $shots->summary($vend));
    }

    public function image(Vend $vend, FreezerMenuScreenshots $shots)
    {
        $shot = $shots->latest($vend);
        abort_unless($shot !== null, 404);
        $disk = Storage::disk();
        abort_unless($disk->exists($shot->path), 404, __('This picture is no longer held.'));

        return $disk->response($shot->path, 'freezer-'.$vend->codeLabel().'-menu.'.pathinfo($shot->path, PATHINFO_EXTENSION), [
            'Content-Type' => $shot->mime,
            'Cache-Control' => 'private, max-age=0, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ], 'inline');
    }
}
