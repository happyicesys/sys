<?php

namespace App\Services\Citybox;

use App\Exceptions\CityboxApiException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Client for the CityBox-Openapi surface (citybox/openapi_2026-08-14.pdf).
 *
 * Auth: every business call carries app_id + timestamp (±3 min) + sign
 * (OpenapiSigner) + access_token; the token comes from get_access_token and
 * is cached for its express_in TTL minus a safety buffer. Envelope:
 * {code, body}; code 200 = success, errors put {success:false, message} in
 * body.
 *
 * Scope: auth, read endpoints, and the two OPS writes (zyy_ls_open_door,
 * device_stock_submit). open_device / pay_callback / refund endpoints /
 * add_yue / transfer are deliberately NOT wired: mode A was decided
 * (2026-08-14) — Citybox's own app sells and collects; mark1 does ops only.
 */
class OpenapiClient
{
    private const TOKEN_CACHE_KEY = 'citybox:openapi:access_token';

    // Refresh this many seconds before their express_in claims expiry, so a
    // token never dies mid-flight between our request and their clock.
    private const TOKEN_TTL_BUFFER = 120;

    // One token fetch at a time. The lock outlives the slowest fetch (3 attempts of the timeout),
    // and a waiter gives up before it.
    private const TOKEN_LOCK_SECONDS = 60;

    private const TOKEN_LOCK_WAIT_SECONDS = 40;

    /**
     * Merchant device list. Filters (all optional): equipment_id (exact),
     * equipment_name (fuzzy), equipment_status (0/1/98/99),
     * equipment_online_status (1/2).
     */
    public function boxList(array $filters = []): array
    {
        return $this->post('api/Openapi/box_list', $filters);
    }

    /** Live on-sale products for one device: qty, price, volume, unit, class, thumbnail. */
    public function deviceProduct(string $deviceId): array
    {
        return $this->post('api/Openapi/device_product', ['device_id' => $deviceId]);
    }

    /** Merchant product catalog; filter by product_id (exact) or product_name (fuzzy). */
    public function productList(array $filters = []): array
    {
        return $this->post('api/Openapi/product_list', $filters);
    }

    /** Restock config (shipping_config) per device — includes per-product `layer`. */
    public function shippingProduct(string $deviceId): array
    {
        return $this->post('api/Openapi/shipping_product', ['device_id' => $deviceId]);
    }

    /** Current device state (e.g. FREE / BUSY / MAINTENANCE ...). */
    public function deviceStatus(string $deviceId): array
    {
        return $this->post('api/Openapi/get_device_status_new', ['device_id' => $deviceId]);
    }

    /** One order, rich detail (status enum, goods, refund block, device block). */
    public function orderDetail(string $orderName, string $openId): array
    {
        return $this->post('api/Openapi/get_order_detail', [
            'order_name' => $orderName,
            'open_id' => $openId,
        ]);
    }

    /** Unpaid orders in a date range (their cap: ≤ ~30 days). Defaults to today. */
    public function orderNotPay(?string $startDate = null, ?string $endDate = null): array
    {
        return $this->post('api/Openapi/order_not_pay', array_filter([
            'start_date' => $startDate,
            'end_date' => $endDate,
        ], fn ($v) => $v !== null));
    }

    /**
     * Orders of one day (2026-10-13 doc): their `date` is the ORDER day, and a past day keeps
     * changing (late pay-later capture, refunds), so callers re-pull a rolling window.
     * Only paid / refund statuses come back (1, 3, 4 seen); unpaid ones are filtered out.
     */
    public function orderList(string $date): array
    {
        return $this->post('api/Openapi/order_list', ['date' => $date]);
    }

    /** Active price groups, flat: one row per group × product (group_id, group_name, price, product_id, img_url). */
    public function priceGroupList(): array
    {
        return $this->post('api/Openapi/price_group_list', []);
    }

    /** {signalStrength:int} for one device. Answered 设备不存在 for every device on 2026-10-13 (asked). */
    public function signalStrength(string $deviceId): array
    {
        return $this->post('api/Openapi/signal_strength', ['device_id' => $deviceId]);
    }

    /**
     * Before/after restock photos of one visit (补货照片提交, deliver_pic_submit, 2026-10-15): the
     * door-open msg_id plus both photo URLs in ONE call; CityBox writes a deliver_record. Their
     * refusals (查无此msg_id, 没有此设备权限, 提交失败 …) come back as code 400 and throw.
     */
    public function deliverPicSubmit(string $deviceId, string $msgId, string $beforeUrl, string $afterUrl): array
    {
        $body = $this->post('api/Openapi/deliver_pic_submit', [
            'device_id' => $deviceId,
            'msg_id' => $msgId,
            'first_deliver_online_pic' => $beforeUrl,
            'deliver_online_pic' => $afterUrl,
        ]);
        if (! ($body['status'] ?? false)) {
            throw new CityboxApiException('Citybox restock photo submit failed: '.($body['message'] ?? 'unknown'));
        }

        return $body;
    }

    // ── ops write endpoints ────────────────────────────────────────────────

    /**
     * Restock door-open (补货临时开门). This is the OPS open — NOT open_device,
     * which starts a consumer pay-later session and is off-limits to us.
     * Returns body incl. `msg_id` (needed by deviceStockSubmit), `open_log_id`,
     * `status` ("succ" on success).
     *
     * @param  string  $openId  who is opening (≤30 chars) — we pass the mark1
     *                          user id so their logs attribute the open to a person
     */
    public function zyyLsOpenDoor(string $deviceId, string $openId): array
    {
        $body = $this->post('api/Openapi/zyy_ls_open_door', [
            'device_id' => $deviceId,
            'open_id' => mb_substr($openId, 0, 30),
        ]);

        if (($body['status'] ?? null) !== 'succ') {
            throw new CityboxApiException(
                'Citybox door-open refused: '.($body['message'] ?? $body['code'] ?? 'unknown'),
            );
        }

        return $body;
    }

    /**
     * Stocktake submit (盘点提交库存) — OVERWRITES the device's stock with the
     * counted absolute quantities (confirmed by Citybox: 修改设备里的库存).
     * Requires the msg_id from a prior zyyLsOpenDoor on the same device.
     * Only supported on 重力/视觉柜 (all 10 SG units are visual-*).
     *
     * @param  array<int,array{product_id:int|string,reality_stock:int,overdue_type?:int,non_type?:int}>  $rows
     */
    public function deviceStockSubmit(string $deviceId, string $msgId, array $rows): array
    {
        $body = $this->post('api/Openapi/device_stock_submit', [
            'device_id' => $deviceId,
            'msg_id' => $msgId,
            // Their doc: `data` is a JSON STRING, not nested form fields.
            'data' => json_encode(array_values($rows), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);

        if (! ($body['status'] ?? false)) {
            throw new CityboxApiException(
                'Citybox stock submit failed: '.($body['message'] ?? 'unknown'),
            );
        }

        return $body;
    }

    /**
     * Sign + POST one business method with a cached access_token; return `body` or throw.
     *
     * A refused token is replaced and the call sent once more. That is safe for the writes too (door
     * open, stock submit): CityBox refuses at the token check, before it does anything.
     */
    private function post(string $path, array $params): array
    {
        $config = $this->requireConfig();
        $token = $this->accessToken();

        try {
            return $this->send($path, ['access_token' => $token] + $params, $config);
        } catch (CityboxApiException $e) {
            if (! $this->isTokenRefusal($e)) {
                throw $e;
            }

            Log::warning('Citybox openapi refused our access_token; retrying with a new one', ['path' => $path]);

            return $this->send($path, ['access_token' => $this->newToken($token)] + $params, $config);
        }
    }

    /** Their answer to a token they no longer accept: code 400 "access_token不正确". */
    private function isTokenRefusal(CityboxApiException $e): bool
    {
        return $e->apiCode !== 0 && str_contains($e->getMessage(), 'access_token');
    }

    /** Cached token, fetched via get_access_token when absent. */
    public function accessToken(): string
    {
        return $this->cachedToken() ?? $this->newToken();
    }

    private function cachedToken(): ?string
    {
        $cached = Cache::get(self::TOKEN_CACHE_KEY);

        return is_string($cached) && $cached !== '' ? $cached : null;
    }

    /**
     * Fetch and cache a token, one process at a time. A new token appears to cancel the one before
     * it, so two jobs fetching together could leave the dead one cached: every call refused for
     * ~2 h (2026-12-04 07:00:03, two tokens in one second in CityBox's log). Whoever waited uses
     * the token just fetched, unless it is the very one CityBox refused.
     *
     * NOT Cache::remember(): remember() fixes the TTL BEFORE the callback runs, which would cache
     * the first token under a guessed TTL even when their express_in says it dies sooner. Fetch
     * first, then cache under the TTL the response reported (minus a buffer so a token never
     * expires between our send and their clock).
     */
    private function newToken(?string $refused = null): string
    {
        try {
            return Cache::lock(self::TOKEN_CACHE_KEY.':lock', self::TOKEN_LOCK_SECONDS)
                ->block(self::TOKEN_LOCK_WAIT_SECONDS, function () use ($refused) {
                    $cached = $this->cachedToken();
                    if ($cached !== null && $cached !== $refused) {
                        return $cached;
                    }

                    $body = $this->send('api/Openapi/get_access_token', [], $this->requireConfig());

                    $token = $body['access_token'] ?? null;
                    if (! is_string($token) || $token === '') {
                        throw new CityboxApiException('Citybox openapi returned no access_token');
                    }

                    $ttl = max(60, (int) ($body['express_in'] ?? 3600) - self::TOKEN_TTL_BUFFER);
                    Cache::put(self::TOKEN_CACHE_KEY, $token, $ttl);

                    return $token;
                });
        } catch (LockTimeoutException $e) {
            throw new CityboxApiException('Citybox openapi token is still being fetched by another job', 0, $e);
        }
    }

    /** The raw signed POST shared by token fetch and business calls. */
    private function send(string $path, array $params, array $config): array
    {
        $params['app_id'] = $config['app_id'];
        $params['timestamp'] = now()->timestamp;
        $params['sign'] = OpenapiSigner::sign($params, $config['secret']);

        // Their API blips for ~10-30 s a few times a day (observed 2026-08-19:
        // cURL 28 on shipping_product / product_list, fine seconds later).
        // Retry ONLY connection/timeout errors — never a 4xx/5xx body, which
        // is a real answer — with a short backoff, so an hourly catalog sync
        // or a 3-min poll doesn't fail on a transient. Bounded: 3 attempts.
        try {
            $response = Http::asForm()
                ->timeout((int) $config['timeout'])
                ->retry(
                    times: (int) ($config['retries'] ?? 3),
                    sleepMilliseconds: 750,
                    when: fn ($e) => $e instanceof \Illuminate\Http\Client\ConnectionException,
                    throw: false,
                )
                ->post(rtrim($config['base_url'], '/').'/'.$path, $params);
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            // Retries exhausted — surface as OUR exception type so every caller
            // (poll job, controller, command) handles one class, never raw Guzzle.
            throw new CityboxApiException("Citybox openapi {$path} unreachable after retries: ".$e->getMessage(), 0, $e);
        }

        if ($response->failed()) {
            throw new CityboxApiException("Citybox openapi {$path} HTTP {$response->status()}");
        }

        $envelope = $response->json() ?? [];
        $code = (int) ($envelope['code'] ?? 0);
        $body = $envelope['body'] ?? [];

        if ($code !== 200) {
            throw new CityboxApiException(
                "Citybox openapi {$path} failed: code {$code} — ".($body['message'] ?? ''),
                $code,
            );
        }

        return is_array($body) ? $body : [];
    }

    /** @return array{base_url:string,app_id:string,secret:string,timeout:int} */
    private function requireConfig(): array
    {
        if (! config('citybox.openapi.enabled')) {
            throw new CityboxApiException('Citybox openapi is disabled (CITYBOX_OPENAPI_ENABLED)');
        }

        $config = config('citybox.openapi');
        if (empty($config['base_url']) || empty($config['app_id']) || empty($config['secret'])) {
            throw new CityboxApiException(
                'Citybox openapi is not configured — set CITYBOX_OPENAPI_APP_ID and CITYBOX_OPENAPI_SECRET'
            );
        }

        return $config;
    }
}
