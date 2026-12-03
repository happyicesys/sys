<?php

namespace App\Services\SmartFreezer\Zijia;

use App\Models\Product;
use App\Models\Vend;
use App\Models\ZijiaSkuApplication;
use App\Models\ZijiaSkuNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Applies a product-audit push from Zijia (requested 2026-10-05; payload not final) to mark1's
 * product barcodes, which decide what the AI is asked to recognise (`goodsList`).
 *
 * The product is found by the 商品编码 their portal carries = `products.code`, exactly — never by
 * name. Approved: the barcode is filled in if empty; a different existing barcode is left alone
 * and reported (a person decides). Rejected / withdrawn: a barcode equal to theirs is cleared,
 * because sending a barcode they no longer know makes Zijia reject the whole session.
 *
 * Field names are read tolerantly until Zijia fixes the shape; the raw push is always kept.
 */
class ZijiaSkuApprovalService
{
    public function __construct(private readonly ZijiaAlgorithmClient $client) {}

    public const OUTCOME_SET = 'set';

    public const OUTCOME_CLEARED = 'cleared';

    public const OUTCOME_ALREADY = 'already_set';

    public const OUTCOME_CONFLICT = 'conflict';

    public const OUTCOME_NO_PRODUCT = 'no_product';

    public const OUTCOME_AMBIGUOUS = 'ambiguous_code';

    public const OUTCOME_NO_CODE = 'missing_fields';

    public const OUTCOME_UNKNOWN_STATUS = 'unknown_status';

    public const OUTCOME_NOT_OURS = 'not_ours';

    public const OUTCOME_NOT_IN_LIBRARY = 'not_in_library';

    public const OUTCOME_UNREACHABLE = 'library_unreachable';

    /** An unsigned approval of a barcode their library files under another product's name. */
    public const OUTCOME_NAME_DIFFERS = 'library_name_differs';

    /** An unsigned rejection of a barcode their library still lists. */
    public const OUTCOME_STILL_IN_LIBRARY = 'still_in_library';

    /** A §7 callback while `ZIJIA_SKU_CALLBACK_TOKEN` is unset: refused, nothing applied. */
    public const OUTCOME_REFUSED_NO_TOKEN = 'refused_no_token';

    /** Outcomes a person should look at (the 08:30 health email). */
    public const NEEDS_A_PERSON = [self::OUTCOME_CONFLICT, self::OUTCOME_NO_PRODUCT, self::OUTCOME_AMBIGUOUS,
        self::OUTCOME_NO_CODE, self::OUTCOME_UNKNOWN_STATUS, self::OUTCOME_NOT_IN_LIBRARY, self::OUTCOME_UNREACHABLE,
        self::OUTCOME_NAME_DIFFERS, self::OUTCOME_STILL_IN_LIBRARY, self::OUTCOME_REFUSED_NO_TOKEN];

    /**
     * @param  array<string, mixed>  $biz  the push's business content
     * @return array{merchant_goods_code: ?string, product_code: ?string, sku_name: ?string, audit_status: ?string, product_id: ?int, outcome: string}
     */
    public function apply(array $biz): array
    {
        $code = self::first($biz, ['merchantGoodsCode', 'goodsCode', 'merchantCode', 'merchantSkuCode', 'commodityCode']);
        $barcode = self::first($biz, ['productCode', 'barcode', 'barCode', 'identificationId']);
        $status = self::first($biz, ['auditStatus', 'approveStatus', 'status', 'auditState']);
        $fields = ['merchant_goods_code' => $code, 'product_code' => $barcode, 'sku_name' => self::first($biz, ['skuName', 'goodsName', 'name']), 'audit_status' => $status];

        $kind = self::statusKind($status);
        if ($kind === null) {
            return $fields + ['product_id' => null, 'outcome' => self::OUTCOME_UNKNOWN_STATUS];
        }
        if ($code === null || $barcode === null) {
            return $fields + ['product_id' => null, 'outcome' => self::OUTCOME_NO_CODE];
        }

        [$product, $miss] = $this->byCode($code);
        if ($product === null) {
            return $fields + ['product_id' => null, 'outcome' => $miss];
        }

        return $fields + $this->applyTo($product, $kind, $barcode);
    }

    /**
     * Zijia's product approval callback as documented (算法服务接口文档 §7): plain unsigned JSON
     * `{pass, msg, sku: {productCode, skuName, sysSkuId, applicationNo, attach, …}}`.
     *
     * Unsigned (the controller refuses it unless it carries our `?token=`), and a barcode decides
     * what the AI names and so what a T05 hold is charged — so nothing here trusts the payload alone
     * (audit SF-02, 2026-10-17):
     * - one of OUR applications (its `applicationNo`) names the product; an approval of the very
     *   barcode we submitted is applied, any other barcode must be in their library;
     * - anything else must be confirmed by their public library (§8) before a write: an approval
     *   only when the library files that barcode under this product's name (the 30-minute crawl's
     *   rule — a real barcode of ANOTHER product is never planted), a rejection only when the
     *   library no longer lists the barcode. Otherwise the push waits for a person.
     * The product is found by `sku.attach` / `sku.applicationNo` = products.code (ours when we
     * apply through §5), else by a unique exact name among smart-freezer planogram products
     * (portal applications).
     *
     * @param  array<string, mixed>  $payload
     * @return array{merchant_goods_code: ?string, product_code: ?string, sku_name: ?string, audit_status: ?string, product_id: ?int, outcome: string}
     */
    public function applyApprovalCallback(array $payload): array
    {
        $sku = is_array($payload['sku'] ?? null) ? $payload['sku'] : [];
        $code = self::first($sku, ['attach', 'applicationNo']);
        $barcode = self::first($sku, ['productCode', 'identificationId']);
        $name = self::first($sku, ['skuName']);
        $pass = $payload['pass'] ?? null;
        $kind = match (true) {
            $pass === true, $pass === 'true', $pass === 1, $pass === '1' => 'approved',
            $pass === false, $pass === 'false', $pass === 0, $pass === '0' => 'withdrawn',
            default => null,
        };
        $fields = ['merchant_goods_code' => $code, 'product_code' => $barcode, 'sku_name' => $name,
            'audit_status' => $kind === null ? null : ($kind === 'approved' ? 'pass' : 'reject')];

        if ($kind === null) {
            return $fields + ['product_id' => null, 'outcome' => self::OUTCOME_UNKNOWN_STATUS];
        }
        if ($barcode === null) {
            return $fields + ['product_id' => null, 'outcome' => self::OUTCOME_NO_CODE];
        }

        // One of OUR applications (Product → Edit, Smart Freezer AI Training): its number names the
        // product exactly, and an approval of the very barcode we submitted needs no library check.
        $application = ($no = self::first($sku, ['applicationNo'])) !== null
            ? ZijiaSkuApplication::query()->with('product')->where('application_no', $no)->first()
            : null;
        if ($application !== null && $application->product !== null) {
            // A rejection names only the code first typed (`identificationId`); their reviewer may have corrected it when
            // approving, and that corrected code is the one the product carries.
            $approvedCode = trim((string) $application->product_code);
            if ($kind === 'withdrawn' && $approvedCode !== '' && trim((string) $application->product->barcode) === $approvedCode) {
                $barcode = $approvedCode;
            }
            $trusted = $application->product_code === $barcode;
            if ($kind === 'approved' && ! $trusted && ($miss = $this->libraryMiss($barcode)) !== null) {
                $result = ['product_id' => $application->product_id, 'outcome' => $miss];
            } else {
                $result = ['product_id' => $application->product_id] + $this->applyTo($application->product, $kind, $barcode);
            }
            app(ZijiaSkuApplicationService::class)->recordDecision($application, $payload, $kind === 'approved', $result['outcome']);

            return $fields + $result + ['zijia_sku_application_id' => $application->id];
        }

        [$product, $miss] = $code !== null ? $this->byCode($code) : [null, self::OUTCOME_NO_PRODUCT];
        if ($product === null && $name !== null) {
            [$product, $miss] = $this->byName($name);
        }
        if ($product === null) {
            return $fields + ['product_id' => null, 'outcome' => $miss];
        }
        if ($this->wouldWrite($product, $kind, $barcode) && ($stop = $this->libraryRefuses($product, $kind, $barcode)) !== null) {
            return $fields + ['product_id' => $product->id, 'outcome' => $stop];
        }

        return $fields + $this->applyTo($product, $kind, $barcode);
    }

    /**
     * Approvals of our applications under a corrected code their library could not confirm at the time: applied as soon
     * as it can. Run every 5 minutes (`smart-freezer:zijia-receipts`), for a week. Only the last word on an application.
     *
     * @return int how many were applied
     */
    public function retryUnconfirmed(): int
    {
        $applied = 0;
        $kept = ZijiaSkuNotification::query()->whereIn('outcome', [self::OUTCOME_UNREACHABLE, self::OUTCOME_NOT_IN_LIBRARY])
            ->whereNotNull('zijia_sku_application_id')->where('audit_status', 'pass')->where('created_at', '>=', now()->subDays(7))->orderBy('id')->get();
        foreach ($kept as $notification) {
            $application = ZijiaSkuApplication::query()->with('product')->find($notification->zijia_sku_application_id);
            $overtaken = ZijiaSkuNotification::query()->where('zijia_sku_application_id', $notification->zijia_sku_application_id)
                ->where('id', '>', $notification->id)->exists();
            if ($overtaken || $application?->status !== ZijiaSkuApplication::STATUS_APPROVED || filled($application->product?->barcode)
                || $this->libraryMiss((string) $notification->product_code) !== null) {
                continue;
            }
            $decidedAt = $application->decided_at;
            $result = $this->applyApprovalCallback((array) $notification->payload);
            $notification->update($result);
            $application->refresh()->update(['decided_at' => $decidedAt]);
            $applied += $result['outcome'] === self::OUTCOME_SET ? 1 : 0;
        }

        return $applied;
    }

    /** Whether applyTo() would change the product's barcode (fill an empty one, or clear this one). */
    private function wouldWrite(Product $product, string $kind, string $barcode): bool
    {
        $current = $product->barcode === '' ? null : $product->barcode;

        return $kind === 'approved' ? $current === null : $current === $barcode;
    }

    /**
     * Null when Zijia's library backs this unsigned change; else why it is not applied. An approval
     * needs the barcode filed under this product's name, a rejection needs it gone from the library.
     */
    private function libraryRefuses(Product $product, string $kind, string $barcode): ?string
    {
        $entries = $this->libraryEntries($barcode);
        if ($entries === null) {
            return self::OUTCOME_UNREACHABLE;
        }
        if ($kind !== 'approved') {
            return $entries->isEmpty() ? null : self::OUTCOME_STILL_IN_LIBRARY;
        }
        if ($entries->isEmpty()) {
            return self::OUTCOME_NOT_IN_LIBRARY;
        }
        $want = ZijiaBarcodeSync::normalise((string) $product->name);

        return $entries->contains(fn ($s) => ZijiaBarcodeSync::normalise((string) ($s['skuName'] ?? '')) === $want)
            ? null : self::OUTCOME_NAME_DIFFERS;
    }

    /**
     * Their public library's entries for exactly this barcode (§8), or null when it did not answer.
     *
     * @return \Illuminate\Support\Collection<int, array<string, mixed>>|null
     */
    private function libraryEntries(string $barcode)
    {
        $entries = $this->client->entriesByCode($barcode);

        return $entries === null ? null : collect($entries);
    }

    /** Null when Zijia's public library (§8) has this barcode; else why it cannot be applied. */
    private function libraryMiss(string $barcode): ?string
    {
        $entries = $this->libraryEntries($barcode);
        if ($entries === null) {
            return self::OUTCOME_UNREACHABLE;
        }

        return $entries->isNotEmpty() ? null : self::OUTCOME_NOT_IN_LIBRARY;
    }

    /** @return array{product_id: int, outcome: string} */
    private function applyTo(Product $product, string $kind, string $barcode): array
    {
        $current = $product->barcode === '' ? null : $product->barcode;

        if ($kind === 'approved') {
            if ($current === $barcode) {
                return ['product_id' => $product->id, 'outcome' => self::OUTCOME_ALREADY];
            }
            if ($current !== null) {
                Log::warning('Zijia approved a barcode different from the product\'s', ['product_id' => $product->id, 'ours' => $current, 'theirs' => $barcode]);

                return ['product_id' => $product->id, 'outcome' => self::OUTCOME_CONFLICT];
            }
            $this->write($product, $current, $barcode);

            return ['product_id' => $product->id, 'outcome' => self::OUTCOME_SET];
        }

        // Rejected or withdrawn: only a barcode that is theirs is cleared.
        if ($current !== $barcode) {
            return ['product_id' => $product->id, 'outcome' => self::OUTCOME_NOT_OURS];
        }
        $this->write($product, $current, null);
        // Replicated products carry the same code: rejected is rejected for all of them.
        foreach (Product::withoutGlobalScopes()->where('barcode', $barcode)->where('id', '!=', $product->id)->get() as $copy) {
            $this->write($copy, $barcode, null);
        }

        return ['product_id' => $product->id, 'outcome' => self::OUTCOME_CLEARED];
    }

    /**
     * The one product with this code; a code shared by several resolves only to the one on a smart
     * freezer's planogram (prod: U-79, 000).
     *
     * @return array{0: ?Product, 1: string} the product, or null and why
     */
    private function byCode(string $code): array
    {
        $products = Product::withoutGlobalScopes()->where('code', $code)->get(['id', 'code', 'name', 'barcode']);
        if ($products->count() > 1) {
            $onFreezer = $products->whereIn('id', $this->freezerProductIds())->values();
            if ($onFreezer->count() !== 1) {
                return [null, self::OUTCOME_AMBIGUOUS];
            }
            $products = $onFreezer;
        }

        return $products->isEmpty() ? [null, self::OUTCOME_NO_PRODUCT] : [$products->first(), ''];
    }

    /**
     * The one smart-freezer planogram product with exactly this name (case and punctuation aside),
     * the same rule as the 30-minute crawl.
     *
     * @return array{0: ?Product, 1: string}
     */
    private function byName(string $name): array
    {
        $want = ZijiaBarcodeSync::normalise($name);
        $matches = Product::withoutGlobalScopes()->whereIn('id', $this->freezerProductIds())
            ->get(['id', 'code', 'name', 'barcode'])
            ->filter(fn (Product $p) => ZijiaBarcodeSync::normalise((string) $p->name) === $want)
            ->values();

        return match ($matches->count()) {
            1 => [$matches->first(), ''],
            0 => [null, self::OUTCOME_NO_PRODUCT],
            default => [null, self::OUTCOME_AMBIGUOUS],
        };
    }

    /** @return \Illuminate\Support\Collection<int, int> */
    private function freezerProductIds()
    {
        return DB::table('vend_channels')->join('vends', 'vends.id', '=', 'vend_channels.vend_id')
            ->where('vends.machine_type', Vend::MACHINE_TYPE_SMART_FREEZER)
            ->whereNotNull('vend_channels.product_id')
            ->distinct()->pluck('vend_channels.product_id');
    }

    private function write(Product $product, ?string $from, ?string $to): void
    {
        Product::withoutGlobalScopes()->whereKey($product->id)->update(['barcode' => $to, 'updated_at' => now()]);
        // A webhook has no web user; record the change by hand so the product's history says who.
        DB::table('user_logs')->insert([
            'user_id' => null,
            'user_name' => 'Service provider approval',
            'event' => 'updated',
            'auditable_type' => Product::class,
            'auditable_id' => $product->id,
            'changes' => json_encode(['barcode' => [$from, $to]]),
            'source' => 'zijia-sku-notify',
            'ip' => request()?->ip(),
            'url' => 'api/smart-freezer/zijia/sku/notify',
            'created_at' => now(),
        ]);
        Log::info('Zijia product audit applied', ['product_id' => $product->id, 'barcode' => [$from, $to]]);
    }

    /** approved | withdrawn (rejected / revoked) | null when the word is unknown. */
    public static function statusKind(?string $status): ?string
    {
        $s = mb_strtolower(trim((string) $status));

        return match (true) {
            in_array($s, ['approved', 'approve', 'pass', 'passed', 'success', '通过', '已通过', '审核通过'], true) => 'approved',
            in_array($s, ['rejected', 'reject', 'refused', 'revoked', 'revoke', 'cancelled', 'canceled', 'withdrawn',
                '驳回', '已驳回', '撤销', '已撤销', '审核驳回'], true) => 'withdrawn',
            default => null,
        };
    }

    /** @param  list<string>  $keys */
    private static function first(array $biz, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (isset($biz[$key]) && is_scalar($biz[$key]) && trim((string) $biz[$key]) !== '') {
                return trim((string) $biz[$key]);
            }
        }

        return null;
    }
}
