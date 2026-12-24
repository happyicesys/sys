<?php

use App\Http\Controllers\Api\Client\ClientController;
use App\Http\Controllers\Api\V1\VendDataController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\DeliveryPlatformController;
use App\Http\Controllers\HidCardController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\VendController;
use App\Http\Controllers\VoucherController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:api')->get('/user', function (Request $request) {
    return $request->user();
});

Route::prefix('v1')->group(function () {
    Route::prefix('client')
        ->middleware(['throttle:client'])
        ->middleware('auth:api')
        ->group(function () {
            Route::post('/transactions', [ClientController::class, 'getTransactions']);
            Route::post('/channel-stock-level', [ClientController::class, 'getChannels']);
        }
        );

    // Legacy support for existing endpoint
    Route::prefix('client')->group(function () {
        Route::post('/dcvends', [VendController::class, 'getAllDCVends']);
    }
    );

    Route::post('/vend-data', [VendDataController::class, 'create']);
    Route::post('/payment-gateway-status/{company?}', [PaymentController::class, 'createPaymentGatewayLog']);
    Route::get('/binded-vends', [VendDataController::class, 'getBindedVends']);
    // Optional tail = a menu variant (`payment_methods.menu_variant`): /SG/omise/mindef lists the
    // normal SG Omise menu plus the methods kept for that variant. Machines pick it via mqtt-config's
    // payment_gateway_menu_url; the plain URL is unchanged.
    Route::get('/payment-merchants/{countryCode}/{paymentGatewayName}/{menuVariant?}', [PaymentController::class, 'getPaymentMerchantsApi'])
        ->where('menuVariant', '[A-Za-z0-9_-]{1,32}');
    Route::post('/vends/{id}/upload-log', [VendDataController::class, 'uploadLog'])->middleware('throttle:machine-log-upload');
    // Device -> mark1 screen capture upload. Unauthenticated like every other
    // endpoint in this group (the APK holds no credential); the single-use
    // token minted by VendScreenshotController::request() is the control.
    Route::post('/vends/{code}/screenshot', [\App\Http\Controllers\VendScreenshotController::class, 'upload']);
    // Device -> mark1 full-log upload for a smart freezer's `logs` command; the pending
    // cmdId is the credential (FreezerControlService::storeLogUpload).
    Route::post('/vends/{code}/logs', [\App\Http\Controllers\FreezerControlController::class, 'upload']);
    Route::post('/vends/{code}/photos', [\App\Http\Controllers\FreezerControlController::class, 'uploadPhoto']);
    Route::post('/content/vends/{code}', [VendDataController::class, 'getVendMediaContent']);

    // Device -> mark1 upload of our own door-session recording (smart freezer camera 5). Signed by
    // the machine: the signature covers the path (session + camera) and the whole mp4 body.
    Route::get('/vends/{code}/clips/settings', [\App\Http\Controllers\Api\V1\FreezerClipController::class, 'settings'])
        ->middleware(['throttle:device-card', 'device.signed']);
    Route::post('/vends/{code}/clips/{sessionRef}/{camera}', [\App\Http\Controllers\Api\V1\FreezerClipController::class, 'store'])
        ->where(['sessionRef' => 'SF-[0-9]+-[0-9]+-[0-9]+', 'camera' => '[0-9]'])
        ->middleware(['throttle:device-card', 'device.signed']);

    // Device -> mark1: a smart freezer's picture of its own shop page (app 70+), answering a MENUSHOT frame. Signed by
    // the machine (the signature covers the JPEG body); accepted only while mark1 has asked (FreezerMenuScreenshots).
    Route::post('/vends/{code}/menu-screenshot', \App\Http\Controllers\Api\V1\FreezerMenuScreenshotController::class)
        ->middleware(['throttle:device-card', 'device.signed']);

    // Device -> mark1: which technician-pad code the freezer holds, answered with the one it should hold (app 64+).
    // Signed by the machine, held version in the body (the signature covers the body, not a query string).
    Route::post('/vends/{code}/passcode', \App\Http\Controllers\Api\V1\FreezerPasscodeController::class)
        ->middleware(['throttle:device-card', 'device.signed']);

    // Device -> mark1: a smart freezer's PayNow order paid but never fulfilled (door never opened) —
    // FreezerUnfulfilledRefund checks the claim and refunds through Omise. Signed by the machine.
    Route::post('/vends/{code}/orders/{orderId}/unfulfilled', [\App\Http\Controllers\Api\V1\FreezerOrderController::class, 'unfulfilled'])
        ->where(['orderId' => '[A-Za-z0-9_-]{1,64}'])
        ->middleware(['throttle:device-card', 'device.signed']);

    // Device -> mark1: a paid freezer session that ended in an error, with its cart. A record only: no sale, no
    // stock, no money. Signed by the machine.
    Route::post('/vends/{code}/sessions/{sessionRef}/failed', [\App\Http\Controllers\Api\V1\FreezerOrderController::class, 'failedSession'])
        ->where(['sessionRef' => 'SF-[0-9]+-[0-9]+-[0-9]+'])
        ->middleware(['throttle:device-card', 'device.signed']);

    // Device -> mark1: next-visit vouchers on the big board (app 329+). A mobile number is the only key a
    // voucher has, so every call is signed by the machine and lookups are throttled per machine.
    Route::prefix('/vends/{code}')
        ->middleware(['vending.signed', 'throttle:prepaid-voucher'])
        ->controller(\App\Http\Controllers\Api\V1\PrepaidVoucherMachineController::class)
        ->group(function () {
            Route::get('/prepaid-voucher', 'config');
            Route::post('/prepaid-vouchers/lookup', 'lookup');
            Route::post('/prepaid-vouchers/{id}/reserve', 'reserve')->whereNumber('id');
            Route::post('/prepaid-vouchers/{id}/release', 'release')->whereNumber('id');
        });

    // Device -> mark1: Cash Back on the big board (CASH_BACK_PLAN_2026-12-08.md). A code is the machine code + its sale
    // second, so every call is signed and limited per machine and per address, and wrong codes lock the field.
    Route::prefix('/vends/{code}')
        ->middleware(['vending.signed', 'throttle:cash-back'])
        ->controller(\App\Http\Controllers\Api\V1\CashBackMachineController::class)
        ->group(function () {
            Route::get('/cash-back', 'config');
            Route::post('/cash-backs/lookup', 'lookup');
            Route::post('/cash-backs/{id}/reserve', 'reserve')->whereNumber('id');
            Route::post('/cash-backs/{id}/release', 'release')->whereNumber('id');
        });

    // The same four calls for a smart freezer (app 71+, Brian 2026-12-16), signed the freezer's way (device.signed).
    Route::prefix('/vends/{code}/freezer')
        ->middleware(['device.signed', 'throttle:cash-back'])
        ->controller(\App\Http\Controllers\Api\V1\CashBackMachineController::class)
        ->group(function () {
            Route::get('/cash-back', 'config');
            Route::post('/cash-backs/lookup', 'lookup');
            Route::post('/cash-backs/{id}/reserve', 'reserve')->whereNumber('id');
            Route::post('/cash-backs/{id}/release', 'release')->whereNumber('id');
        });

    // Device -> mark1 card rail for a machine on a remote (cloud) terminal — the smart
    // freezer's Payrallel rail. Moves money, so every call is signed by the machine.
    Route::prefix('/vends/{code}/card')
        ->middleware(['throttle:device-card', 'device.signed'])
        ->controller(\App\Http\Controllers\Api\V1\FreezerCardController::class)
        ->group(function () {
            Route::get('/terminal', 'terminal');
            Route::post('/events', 'events');
            Route::post('/authorize', 'authorizePayment');
            Route::get('/{reference}', 'show');
            Route::post('/{reference}/cancel', 'cancel');
            Route::post('/{reference}/capture', 'capture');
            Route::post('/{reference}/void', 'void');
        });

});

Route::prefix('delivery')->group(function () {
    Route::prefix('grab')->middleware(['grab.callback-errors', 'delivery.authprobe', 'grab.webhook'])->group(function () {
        Route::get('/merchant/menu', [DeliveryPlatformController::class, 'getGrabMenu']);
        Route::post('/order/create', [DeliveryPlatformController::class, 'createGrabOrder']);
        Route::put('/order/update', [DeliveryPlatformController::class, 'updateGrabOrder']);
        Route::post('/sync-menu-webhook', [DeliveryPlatformController::class, 'syncGrabMenuWebhook']);
    }
    );
    Route::post('/order/search/{dispenseSearch?}', [DeliveryPlatformController::class, 'searchGrabOrder'])->middleware('throttle:grab-order-lookup');
    Route::post('/order/complaint', [DeliveryPlatformController::class, 'submitGrabOrderComplaint']);
});

Route::prefix('hid-cards')->group(function () {
    Route::post('/search', [HidCardController::class, 'search'])->middleware('throttle:machine-code-check');
});

Route::prefix('vouchers')->group(function () {
    Route::get('/dcvend', [VoucherController::class, 'getDCVends'])->middleware('dcvend.server');
    Route::post('/search', [VoucherController::class, 'search'])->middleware('throttle:machine-code-check');
    Route::post('/details', [VoucherController::class, 'getVoucherDetails'])->middleware('throttle:machine-code-check');
});

// Internal api
Route::prefix('customers')->group(function () {
    Route::get('/search/{search?}', [CustomerController::class, 'search']);
});

Route::prefix('vends')->group(function () {
    Route::get('/search/{code?}', [VendController::class, 'searchVendCode']);
    Route::get('/search/operator/{code?}', [VendController::class, 'searchVendCodeWithOperator']);
    Route::get('/{vendCode}/vend-channels/{vendChanelCode}/thumbnail', [VendController::class, 'getVendChannelThumnail']);
    Route::get('/{vendCode}/thumbnails', [VendController::class, 'getVendAllChannelThumbnails']);
    Route::get('/{vendCode}/menu', [VendController::class, 'getVendMenu']);
    Route::get('/{vendCode}/parameters/{apkver?}', [VendController::class, 'getVendParameters']);
    Route::get('/{vendCode}/banner-video', [VendController::class, 'getVendBannerVideo']);
    Route::get('/{vendCode}/banner-image', [VendController::class, 'getVendBannerImage']);
    Route::get('/{vendCode}/campaign-video', [VendController::class, 'getVendCampaignVideo']);
    Route::get('/{vendCode}/campaign-image', [VendController::class, 'getVendCampaignImage']);
});
// CityBox-Openapi webhook receivers (Smart Chiller project only). Public by
// design — Citybox's servers POST here; authenticity comes from the MD5
// signature over the raw form params, verified inside the ingest service.
// Throttled well above their retry cadence but low enough to blunt abuse.
Route::prefix('citybox')->middleware('throttle:120,1')->group(function () {
    Route::post('/order-push', [\App\Http\Controllers\Citybox\CityboxWebhookController::class, 'orderPush']);
    Route::post('/refund-push', [\App\Http\Controllers\Citybox\CityboxWebhookController::class, 'refundPush']);
    Route::post('/close-push', [\App\Http\Controllers\Citybox\CityboxWebhookController::class, 'closePush']);
});

// Smart-freezer supplier (Zijia) pushes door-session camera video URLs.
// Static shared token (config smart_freezer.zijia), inert until it is set.
// Their algorithm service answers each recognition on /algorithm/notify, and product audits on
// /sku/notify, both authenticated by the envelope's MD5 signature (config smart_freezer.zijia.algorithm).
Route::prefix('smart-freezer/zijia')->middleware('throttle:120,1')->group(function () {
    Route::post('/videos', [\App\Http\Controllers\SmartFreezer\ZijiaVideoWebhookController::class, 'store']);
    Route::post('/algorithm/notify', [\App\Http\Controllers\SmartFreezer\ZijiaAlgorithmNotifyController::class, 'store'])
        ->name('smart-freezer.zijia.algorithm.notify');
    // A product approved / rejected / withdrawn in their portal (signed like the result callback).
    Route::post('/sku/notify', [\App\Http\Controllers\SmartFreezer\ZijiaSkuNotifyController::class, 'store'])
        ->name('smart-freezer.zijia.sku.notify');
});

// RFC 7591 Dynamic Client Registration for the MCP connector (Claude calls
// this unauthenticated when adding the connector). Public clients only, PKCE
// enforced, redirect hosts allow-listed — see McpOAuthController::register.
Route::post('/oauth/register', [\App\Http\Controllers\McpOAuthController::class, 'register'])
    ->middleware('throttle:10,1');
Route::options('/oauth/register', [\App\Http\Controllers\McpOAuthController::class, 'preflight']);
