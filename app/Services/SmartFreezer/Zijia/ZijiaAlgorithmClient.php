<?php

namespace App\Services\SmartFreezer\Zijia;

use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use JsonException;

/**
 * Zijia's algorithm service (智佳算法服务接口文档 v1.0). The only class that knows its URLs, its
 * envelope and its signature; everything else hands it value objects and gets value objects back.
 *
 * Calls never throw for a business or transport failure — they return an AlgorithmResponse whose
 * `ok()` is false, so the caller records what happened instead of losing it in a stack trace.
 */
class ZijiaAlgorithmClient
{
    public const METHOD_RECOGNISE = 'dynamic.cabinet.add.queue';

    public const METHOD_RESULT = 'cabinet.algorithm.order.result';

    /** §5 商品建模申请: apply for a product to be modelled; the answer comes on its callbackUrl (§7). */
    public const METHOD_SKU_APPLY = 'sys.sku.sync.put';

    private const API_PATH = '/api/algorithm/api';

    private const SKU_QUERY_PATH = '/core/expose/sys_sku/v1/query_list';

    private const MAX_CODE_PAGES = 25;

    private const VERSION = 'v1';

    private const SIGN_TYPE = 'md5';

    private readonly array $config;

    /** @param  array<string, mixed>|null  $config  defaults to `smart_freezer.zijia.algorithm` */
    public function __construct(?array $config = null)
    {
        $this->config = $config ?? (array) config('smart_freezer.zijia.algorithm');
    }

    /** Credentials present — the one precondition for any signed call. */
    public function isConfigured(): bool
    {
        return filled($this->config['app_id'] ?? null) && filled($this->config['app_secret'] ?? null);
    }

    /** @return list<string> */
    public function modelIds(): array
    {
        return array_values((array) ($this->config['model_ids'] ?? []));
    }

    public function notifyUrl(): string
    {
        return (string) ($this->config['notify_url'] ?? '') ?: route('smart-freezer.zijia.algorithm.notify');
    }

    public function signer(): ZijiaSigner
    {
        return new ZijiaSigner((string) ($this->config['app_secret'] ?? ''));
    }

    /** Queue one door session for recognition; the answer arrives later on the notify URL. */
    public function submitRecognition(RecognitionRequest $request): AlgorithmResponse
    {
        return $this->call(self::METHOD_RECOGNISE, $request->bizContent());
    }

    /**
     * Submit a product modelling application (§5). Returns the exact envelope sent (for the
     * application's log) and their answer: `{code, msg, data: {applicationNo, skuId}}`.
     *
     * @param  array<string, mixed>  $sku  the `sku` object of §5.2
     * @return array{0: array<string, string>|null, 1: AlgorithmResponse}
     */
    public function applySku(array $sku): array
    {
        return $this->send(self::METHOD_SKU_APPLY, ['sku' => $sku], max(1, (int) ($this->config['sku_apply_timeout'] ?? 300)));
    }

    /**
     * One page of their SKU library (§8): our own products, named by our appId (required since 2026-12-04; an id they do
     * not know answers an empty list, not an error). `$everyCustomer` leaves it out and searches the whole shared
     * library, for "is this code taken?" only.
     *
     * @return array{list: list<array<string, mixed>>, totalPage: int, currentPage: int, totalCount: int}|null
     */
    public function querySkus(int $page = 1, int $pageSize = 50, ?string $name = null, ?string $productCode = null, bool $everyCustomer = false): ?array
    {
        try {
            $body = Http::timeout($this->timeout())
                ->acceptJson()
                ->post($this->url(self::SKU_QUERY_PATH), array_filter([
                    'appId' => $everyCustomer ? null : (string) ($this->config['app_id'] ?? ''),
                    'current' => max(1, $page),
                    'pageSize' => min(200, max(1, $pageSize)),
                    'skuName' => $name,
                    'productCode' => $productCode,
                ], fn ($v) => $v !== null && $v !== ''))
                ->throw()
                ->json();
        } catch (ConnectionException|RequestException $e) {
            Log::warning('zijia algorithm sku query failed', ['error' => $e->getMessage()]);

            return null;
        }

        return is_array($body) ? [
            'list' => array_values((array) ($body['list'] ?? [])),
            'totalPage' => (int) ($body['totalPage'] ?? 0),
            'currentPage' => (int) ($body['currentPage'] ?? $page),
            'totalCount' => (int) ($body['totalCount'] ?? 0),
        ] : null;
    }

    /**
     * Our entries in their library (or every customer's) carrying exactly this code, or null when it did not answer in full. Their search is a
     * prefix match (§8.2), so a short code's own entry may sit behind hundreds that merely start with it.
     *
     * @return list<array<string, mixed>>|null
     */
    public function entriesByCode(string $code, bool $everyCustomer = false): ?array
    {
        $found = [];
        for ($page = 1; $page <= self::MAX_CODE_PAGES; $page++) {
            $body = $this->querySkus($page, 200, null, $code, $everyCustomer);
            if ($body === null) {
                return null;
            }
            foreach ($body['list'] as $entry) {
                if ((string) ($entry['productCode'] ?? '') === $code) {
                    $found[] = $entry;
                }
            }
            if ($found !== [] || $page >= $body['totalPage']) {
                return $found;
            }
        }

        // More pages than we read: absence is not proven.
        return null;
    }

    /**
     * Every product of ours in their library, or null when it was not read whole: no appId, no answer, an empty list (an
     * appId they do not know looks like that) or a count that moved between pages. So what it lacks, they do not list.
     *
     * @return list<array<string, mixed>>|null
     */
    public function ownLibrary(): ?array
    {
        if (blank($this->config['app_id'] ?? null)) {
            return null;
        }
        $entries = [];
        $page = 1;
        do {
            $body = $this->querySkus($page, 200);
            if ($body === null) {
                return null;
            }
            array_push($entries, ...$body['list']);
        } while ($body['list'] !== [] && $page++ < $body['totalPage']);

        return $entries !== [] && count($entries) === $body['totalCount'] ? $entries : null;
    }

    /**
     * The signed envelope for a method + business content (§3.1). Public so a test — or a support
     * conversation with Zijia — can see exactly what would be sent.
     *
     * @return array<string, string>
     */
    public function envelope(string $method, array $bizContent, ?Carbon $at = null): array
    {
        try {
            $biz = json_encode($bizContent, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (JsonException $e) {
            throw new \InvalidArgumentException('bizContent is not encodable: '.$e->getMessage(), 0, $e);
        }

        $params = [
            'appId' => (string) $this->config['app_id'],
            'version' => self::VERSION,
            'signType' => self::SIGN_TYPE,
            'timestamp' => ($at ?? Carbon::now())->copy()->setTimezone($this->config['timezone'] ?? 'Asia/Shanghai')->format('Y-m-d H:i:s'),
            'method' => $method,
            'bizContent' => $biz,
        ];
        $params['sign'] = $this->signer()->sign($params);

        return $params;
    }

    private function call(string $method, array $bizContent): AlgorithmResponse
    {
        return $this->send($method, $bizContent)[1];
    }

    /** @return array{0: array<string, string>|null, 1: AlgorithmResponse} the envelope sent (null if none) and the answer */
    private function send(string $method, array $bizContent, ?int $timeout = null): array
    {
        if (! $this->isConfigured()) {
            return [null, AlgorithmResponse::transportFailure('algorithm service not configured')];
        }

        $envelope = $this->envelope($method, $bizContent);
        try {
            $response = Http::timeout($timeout ?? $this->timeout())
                ->acceptJson()
                ->withBody(json_encode($envelope, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'application/json')
                ->post($this->url(self::API_PATH));
        } catch (ConnectionException $e) {
            Log::warning('zijia algorithm call failed', ['method' => $method, 'error' => $e->getMessage()]);

            return [$envelope, AlgorithmResponse::transportFailure($e->getMessage())];
        }

        // They answer text/plain JSON even on errors, so read the body rather than trust the header.
        $body = json_decode($response->body(), true);
        if (! is_array($body)) {
            return [$envelope, AlgorithmResponse::transportFailure("HTTP {$response->status()}: unreadable reply ".mb_substr(trim(strip_tags($response->body())), 0, 300))];
        }

        $result = AlgorithmResponse::fromBody($body);
        Log::info('zijia algorithm call', [
            'method' => $method, 'code' => $result->code, 'msg' => $result->message, 'request_id' => $result->requestId,
        ]);

        return [$envelope, $result];
    }

    private function url(string $path): string
    {
        return rtrim((string) ($this->config['base_url'] ?? ''), '/').$path;
    }

    private function timeout(): int
    {
        return max(1, (int) ($this->config['timeout'] ?? 20));
    }
}
