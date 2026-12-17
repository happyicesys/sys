<?php

namespace App\Services\SmartFreezer\Zijia;

use App\Models\Product;
use App\Models\Scopes\OperatorVendFilterScope;
use App\Models\User;
use App\Models\Vend;
use App\Models\ZijiaLibrarySku;
use App\Models\ZijiaSkuApplication;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Which freezer products reach the AI, and the one way a person links the rest (Brian, 2026-11-03).
 * A product reaches the AI when it is active on the freezer's planogram and has a barcode, the same
 * rule as FreezerRecognitionService::candidateCodes. Every screen, the Operation Dashboard and the
 * 08:30 email read coverage from here.
 */
class ZijiaSkuLinks
{
    public const REASON_POSSIBLE_MATCH = 'possible_match';

    public const REASON_NOT_REGISTERED = 'not_registered';

    public const REASON_BARCODE_UNKNOWN = 'barcode_unknown';

    /** A barcode was chosen in mark1 (ZijiaPlannedBarcode) and their library does not list it yet. */
    public const REASON_WAITING_FOR_ZIJIA = 'waiting_for_provider';

    private const MAX_SUGGESTIONS = 3;

    /** Asked on the product itself: a near-identical name, or a similar one with the same size. */
    private const ASK_SCORE = 85;

    private const ASK_SCORE_SAME_SIZE = 70;

    private const SUGGESTIONS_CACHE_KEY = 'zijia-sku-links:suggestions';

    public function __construct(
        private readonly ZijiaBarcodeSync $sync,
        private readonly ZijiaAlgorithmClient $client,
    ) {}

    /**
     * Per freezer: how many of its active products the AI is asked about, and the ones it is not.
     * A barcode their library no longer lists counts as missing: it gets the whole session refused.
     *
     * @param  list<int>|null  $vendIds  null = every smart freezer
     * @return array<int, array{vend_id: int, code_label: string, total: int, on_list: int, missing: list<array<string, mixed>>}>
     */
    public function coverage(?array $vendIds = null, bool $withSuggestions = true): array
    {
        $rows = DB::table('vend_channels')
            ->join('vends', 'vends.id', '=', 'vend_channels.vend_id')
            ->join('products', 'products.id', '=', 'vend_channels.product_id')
            ->where('vends.machine_type', Vend::MACHINE_TYPE_SMART_FREEZER)
            ->where('vend_channels.is_active', true)
            ->when($vendIds !== null, fn ($q) => $q->whereIn('vends.id', $vendIds))
            ->select(['vends.id AS vend_id', 'vends.code', 'vends.code_prefix', 'products.id AS product_id', 'products.code AS product_code', 'products.name', 'products.barcode', 'products.zijia_planned_barcode'])
            ->distinct()
            ->get();
        if ($rows->isEmpty()) {
            return [];
        }

        $unknown = array_flip($this->sync->barcodesNotInLibrary());
        $library = null;
        $missingByProduct = [];
        $out = [];
        foreach ($rows->groupBy('vend_id') as $vendId => $products) {
            $missing = [];
            foreach ($products as $p) {
                $hasBarcode = filled($p->barcode);
                $planned = $hasBarcode ? null : (trim((string) $p->zijia_planned_barcode) ?: null);
                if ($hasBarcode && ! isset($unknown[(int) $p->product_id])) {
                    continue;
                }
                if (! isset($missingByProduct[$p->product_id])) {
                    // The fuzzy match against the library is skipped where only the codes are shown (audit CORE2-06).
                    if ($withSuggestions && ! $hasBarcode) {
                        $library ??= $this->unlinkedEntries();
                        $suggestions = $this->suggestionsFor((string) $p->name, $library);
                    } else {
                        $suggestions = [];
                    }
                    $missingByProduct[$p->product_id] = [
                        'product_id' => (int) $p->product_id,
                        'code' => $p->product_code,
                        'name' => $p->name,
                        'barcode' => $hasBarcode ? trim((string) $p->barcode) : null,
                        'planned_barcode' => $planned,
                        'reason' => match (true) {
                            $hasBarcode => self::REASON_BARCODE_UNKNOWN,
                            $planned !== null => self::REASON_WAITING_FOR_ZIJIA,
                            $suggestions !== [] => self::REASON_POSSIBLE_MATCH,
                            default => self::REASON_NOT_REGISTERED,
                        },
                        'suggestions' => $suggestions,
                    ];
                }
                $missing[] = $missingByProduct[$p->product_id];
            }
            $first = $products->first();
            $out[(int) $vendId] = [
                'vend_id' => (int) $vendId,
                'code_label' => \App\Support\VendCode::label($first->code_prefix, $first->code),
                'total' => $products->count(),
                'on_list' => $products->count() - count($missing),
                'missing' => $missing,
            ];
        }

        return $out;
    }

    /**
     * Library entries that look ours and no product carries, each with the products it may be. What
     * a person reviews, so a registered SKU cannot stay unlinked unnoticed.
     *
     * @return list<array<string, mixed>>
     */
    public function unlinkedLibrary(bool $dismissed = false): array
    {
        $entries = $this->unlinkedEntries($dismissed);
        if ($entries->isEmpty()) {
            return [];
        }
        // Only active products are offered to link (Brian, 2026-12-17: no inactive product in any picker).
        $products = Product::withoutGlobalScopes()->where('is_active', true)->whereNotNull('name')->where('name', '!=', '')
            ->where(fn ($q) => $q->whereNull('barcode')->orWhere('barcode', ''))
            ->get(['id', 'code', 'name']);

        return $entries->map(function (ZijiaLibrarySku $entry) use ($products) {
            $matches = $products
                ->map(fn (Product $p) => ['product_id' => $p->id, 'code' => $p->code, 'name' => $p->name, 'score' => ZijiaSkuMatcher::score((string) $p->name, (string) $entry->sku_name)])
                ->filter(fn (array $m) => $m['score'] >= ZijiaSkuMatcher::MIN_SCORE)
                ->sortByDesc('score')->take(self::MAX_SUGGESTIONS)->values()->all();

            return self::present($entry) + ['matches' => $matches];
        })->sortBy(fn (array $e) => [$e['matches'] === [], $e['name']])->values()->all();
    }

    /**
     * A person's link. Checked against their live library first: a code they do not list would make
     * them refuse every session of every freezer carrying the product. An existing barcode is never
     * replaced here, and a code stays on one product, as the verdict maps a code back to one product.
     *
     * @throws DomainException with the sentence to show
     */
    public function link(Product $product, ZijiaLibrarySku $entry): void
    {
        // One link per code at a time: two people linking the same code to two products would both
        // pass the "no product holds it" check across the HTTP call below (audit SF2-09).
        try {
            Cache::lock('zijia-sku-link:'.$entry->product_code, 30)->block(10, function () use ($product, $entry) {
                $product->refresh();
                $this->linkUnlocked($product, $entry);
            });
        } catch (LockTimeoutException) {
            throw new DomainException(__('Someone else is linking this code right now. Try again in a moment.'));
        }
    }

    private function linkUnlocked(Product $product, ZijiaLibrarySku $entry): void
    {
        if (filled($product->barcode)) {
            throw new DomainException(__(':product already has barcode :barcode.', ['product' => $product->code, 'barcode' => $product->barcode]));
        }
        $code = (string) $entry->product_code;
        $holder = Product::withoutGlobalScopes()->where('barcode', $code)->first(['id', 'code']);
        if ($holder !== null) {
            throw new DomainException(__('Code :barcode is already on product :product.', ['barcode' => $code, 'product' => $holder->code]));
        }
        $entries = $this->client->entriesByCode($code);
        if ($entries === null) {
            throw new DomainException(__('The service provider\'s library did not answer. Nothing was changed; try again.'));
        }
        if ($entries === []) {
            throw new DomainException(__('The service provider\'s library no longer lists :barcode. Nothing was changed.', ['barcode' => $code]));
        }

        // Saved through the model so UserLogger records who linked it.
        $product->barcode = $code;
        $product->save();
    }

    /**
     * "Is this yours?" (Brian, 2026-12-03): a product created in Zijia's portal whose code nobody keyed in here. Run
     * after each half-hourly sync. Only a pair that is each other's best match is asked about, so a sibling flavour is
     * never offered a SKU that is plainly another product's. A suggestion only: a person links it.
     *
     * @return int how many products have one
     */
    public function refreshSuggestions(): int
    {
        $entries = $this->unlinkedEntries();
        $reviewing = ZijiaSkuApplication::query()->where('source', ZijiaSkuApplication::SOURCE_MARK1)
            ->where('status', ZijiaSkuApplication::STATUS_SUBMITTED)->pluck('product_id');
        $products = $entries->isEmpty() ? collect() : Product::withoutGlobalScopes()->where('is_active', true)
            ->whereNotNull('name')->where('name', '!=', '')
            ->where(fn ($q) => $q->whereNull('barcode')->orWhere('barcode', ''))
            ->whereNotIn('id', $reviewing)->get(['id', 'name', 'measurement_value', 'measurement_unit']);

        $pairs = [];
        $bestOfEntry = [];
        $bestOfProduct = [];
        foreach ($entries as $entry) {
            foreach ($products as $product) {
                $score = ZijiaSkuMatcher::score((string) $product->name, (string) $entry->sku_name);
                $same = ZijiaSkuMatcher::sameSize($product->measurement_value, $product->measurement_unit, $entry->spec);
                $bestOfEntry[$entry->id] = max($bestOfEntry[$entry->id] ?? 0, $score);
                $bestOfProduct[$product->id] = max($bestOfProduct[$product->id] ?? 0, $score);
                if ($score >= self::ASK_SCORE || ($score >= self::ASK_SCORE_SAME_SIZE && $same === true)) {
                    $pairs[] = [$product->id, $entry, $score, $same];
                }
            }
        }

        $out = [];
        foreach ($pairs as [$productId, $entry, $score, $same]) {
            if ($score === $bestOfEntry[$entry->id] && $score === $bestOfProduct[$productId]) {
                $out[$productId][] = self::present($entry) + ['score' => $score, 'same_size' => $same];
            }
        }
        Cache::put(self::SUGGESTIONS_CACHE_KEY, $out, now()->addDay());

        return count($out);
    }

    /**
     * The last run's suggestions still open: the product has no code and nobody linked or dismissed the SKU since.
     *
     * @param  list<int>  $productIds  of products without a code
     * @return array<int, list<array<string, mixed>>> by product id
     */
    public function suggestionsForProducts(array $productIds): array
    {
        $cached = array_intersect_key((array) Cache::get(self::SUGGESTIONS_CACHE_KEY, []), array_flip($productIds));
        if ($cached === []) {
            return [];
        }
        $open = ZijiaLibrarySku::query()->unlinked()->whereNull('dismissed_at')
            ->whereIn('id', collect($cached)->flatten(1)->pluck('id'))->pluck('id')->flip();

        return array_filter(array_map(fn (array $list) => array_values(array_filter($list, fn (array $s) => $open->has($s['id']))), $cached));
    }

    public function dismiss(ZijiaLibrarySku $entry, User $by, ?CarbonInterface $at = null): void
    {
        $entry->update(['dismissed_at' => $at ?? now(), 'dismissed_by' => $by->id]);
    }

    public function restore(ZijiaLibrarySku $entry): void
    {
        $entry->update(['dismissed_at' => null, 'dismissed_by' => null]);
    }

    /** @return list<int> the freezers an operator-restricted viewer may see, null when unrestricted */
    public static function viewerVendIds(): ?array
    {
        $operatorId = OperatorVendFilterScope::viewerOperatorId();
        if ($operatorId === null) {
            return null;
        }

        return Vend::withoutGlobalScopes()->where('operator_id', $operatorId)
            ->where('machine_type', Vend::MACHINE_TYPE_SMART_FREEZER)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /** @return Collection<int, ZijiaLibrarySku> */
    private function unlinkedEntries(bool $dismissed = false): Collection
    {
        return ZijiaLibrarySku::query()->unlinked()
            ->whereNotIn('product_code', ZijiaSkuApplication::unapprovedCodes())
            ->when($dismissed, fn ($q) => $q->whereNotNull('dismissed_at'), fn ($q) => $q->whereNull('dismissed_at'))
            ->orderBy('sku_name')->get()
            ->filter(fn (ZijiaLibrarySku $e) => $e->looksOurs())->values();
    }

    /**
     * @param  Collection<int, ZijiaLibrarySku>  $library
     * @return list<array<string, mixed>>
     */
    private function suggestionsFor(string $name, Collection $library): array
    {
        return $library
            ->map(fn (ZijiaLibrarySku $e) => self::present($e) + ['score' => ZijiaSkuMatcher::score($name, (string) $e->sku_name)])
            ->filter(fn (array $e) => $e['score'] >= ZijiaSkuMatcher::MIN_SCORE)
            ->sortByDesc('score')->take(self::MAX_SUGGESTIONS)->values()->all();
    }

    /** @return array<string, mixed> */
    private static function present(ZijiaLibrarySku $entry): array
    {
        return [
            'id' => $entry->id,
            'name' => $entry->sku_name,
            'product_code' => $entry->product_code,
            'spec' => $entry->spec,
            'updated_at' => $entry->library_updated_at?->format('Y-m-d H:i'),
        ];
    }
}
