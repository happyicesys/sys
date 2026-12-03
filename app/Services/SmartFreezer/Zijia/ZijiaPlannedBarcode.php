<?php

namespace App\Services\SmartFreezer\Zijia;

use App\Models\Product;
use App\Models\ZijiaLibrarySku;
use App\Models\ZijiaSkuApplication;
use DomainException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * Barcode first in mark1 (Brian, 2026-11-29). Zijia's library carries no link to our product: its entries have a
 * name and a barcode, never the 商品编码 staff type in their portal, so the 30-minute sync could only match names,
 * and "Italian Coffee Tiramisu Eclair" never met their "Italian Tiramisu Eclair". Now a person picks the barcode in
 * mark1 (`products.zijia_planned_barcode`, Product → Edit), types that exact barcode as 商品条形码 in the portal, and
 * the sync copies it into `products.barcode` once their library lists it (ZijiaBarcodeSync::linkPlanned). A product
 * with a planned barcode is linked by that barcode only, never by name.
 *
 * It stays out of `products.barcode` until then: any barcode there goes into the AI's goodsList, and one their
 * library does not know makes Zijia reject the whole sale.
 */
class ZijiaPlannedBarcode
{
    /**
     * Stricter than an AI Training application, whose barcode is Zijia's to accept or refuse: this code is linked the moment their shared
     * library lists it, whoever's it is, and its short codes are other customers' products ("1" is a red ball).
     */
    public const FORMAT = '/^[A-Za-z0-9-]{4,64}$/';

    /** Codes tried per day before giving up: {Ymd}01 … {Ymd}99. */
    private const MAX_PER_DAY = 99;

    public function __construct(private readonly ZijiaAlgorithmClient $client) {}

    /**
     * A new barcode for the product: today's date + a two-digit number ("2026112901"), the form staff already used in
     * the portal. Skips any code mark1 knows (a product's barcode or planned barcode, an application, our copy of their
     * library) and any their live library lists, so it can only ever come back as ours.
     *
     * @throws DomainException with the sentence to show
     */
    public function generate(Product $product): string
    {
        $this->assertPlannable($product);

        return $this->exclusively(function () use ($product) {
            $prefix = now()->format('Ymd');
            for ($n = 1; $n <= self::MAX_PER_DAY; $n++) {
                $code = $prefix.str_pad((string) $n, 2, '0', STR_PAD_LEFT);
                if ($this->knownToMark1($code)) {
                    continue;
                }
                $listed = $this->listedByZijia($code);
                if ($listed === null) {
                    throw new DomainException(__('The service provider\'s library did not answer. Nothing was changed; try again.'));
                }
                if ($listed) {
                    continue;
                }
                $this->store($product, $code);

                return $code;
            }

            throw new DomainException(__('No free barcode left for today. Type one instead.'));
        });
    }

    /**
     * The product code of an application sent without one (Brian, 2026-12-03): the time it is sent, to the second,
     * moved on while mark1 already knows it. Saved on the application inside the lock, so no two ever share one.
     *
     * @throws DomainException with the sentence to show
     */
    public function assignTo(ZijiaSkuApplication $app): void
    {
        $this->exclusively(function () use ($app) {
            $at = now();
            while ($this->knownToMark1($code = $at->format('YmdHis'))) {
                $at = $at->copy()->addSecond();
            }
            $app->update(['product_code' => $code]);
        });
    }

    /**
     * A person's own barcode (the EAN-13 printed on the pack, or a code already registered in the portal), or null to
     * clear it. Refused when another product holds it as its barcode or planned barcode.
     *
     * @throws DomainException with the sentence to show
     */
    public function set(Product $product, ?string $code): void
    {
        $code = $code === null ? null : trim($code);
        if ($code === null || $code === '') {
            $this->store($product, null);

            return;
        }
        $this->assertPlannable($product);
        if (! preg_match(self::FORMAT, $code)) {
            throw new DomainException(__('Barcode must be 4 to 64 letters, digits or dashes.'));
        }

        $this->exclusively(function () use ($product, $code) {
            $holder = Product::withoutGlobalScopes()->where('id', '!=', $product->id)
                ->where(fn ($q) => $q->where('barcode', $code)->orWhere('zijia_planned_barcode', $code))
                ->first(['id', 'code']);
            if ($holder !== null) {
                throw new DomainException(__('Code :barcode is already on product :product.', ['barcode' => $code, 'product' => $holder->code]));
            }
            $this->store($product, $code);
        });
    }

    /** The Product → Edit box. */
    public function pageData(Product $product): array
    {
        return [
            'planned_barcode' => $product->zijia_planned_barcode ?: null,
            'planned_at' => $product->zijia_planned_barcode_at?->format('ymd h:i a'),
        ];
    }

    private function assertPlannable(Product $product): void
    {
        if (filled($product->barcode)) {
            throw new DomainException(__(':product already has barcode :barcode.', ['product' => $product->code, 'barcode' => $product->barcode]));
        }
    }

    private function knownToMark1(string $code): bool
    {
        return Product::withoutGlobalScopes()->where(fn ($q) => $q->where('barcode', $code)->orWhere('zijia_planned_barcode', $code))->exists()
            || ZijiaSkuApplication::query()->where('product_code', $code)->exists()
            || ZijiaLibrarySku::query()->where('product_code', $code)->exists();
    }

    /** True / false, or null when their library did not answer. */
    private function listedByZijia(string $code): ?bool
    {
        $page = $this->client->querySkus(1, 20, null, $code);
        if ($page === null) {
            return null;
        }

        return collect($page['list'])->contains(fn ($s) => (string) ($s['productCode'] ?? '') === $code);
    }

    /** Saved through the model, so UserLogger records who set it. */
    private function store(Product $product, ?string $code): void
    {
        if ($product->zijia_planned_barcode === $code) {
            return;
        }
        $product->zijia_planned_barcode = $code;
        $product->zijia_planned_barcode_at = $code === null ? null : now();
        $product->save();
    }

    /** Two people generating at once would both find the same free number. */
    private function exclusively(callable $work): mixed
    {
        try {
            return Cache::lock('zijia-planned-barcode', 30)->block(10, $work);
        } catch (LockTimeoutException) {
            throw new DomainException(__('Someone else is linking this code right now. Try again in a moment.'));
        }
    }
}
