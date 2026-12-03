<?php

namespace App\Services\SmartFreezer\Zijia;

use App\Models\Product;
use App\Models\Vend;
use App\Models\ZijiaLibrarySku;
use App\Models\ZijiaSkuApplication;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Fills in `products.barcode` from Zijia's SKU library for products that have none (Brian,
 * 2026-10-05). The AI only looks for products whose barcode mark1 sends in `goodsList`, so a product
 * without one is "Cannot judge" and charges the cart.
 *
 * Portal approvals send no callback and their library entry carries no link to our product (only
 * name, spec, barcode, photos), and the library is shared by all their customers. So a barcode is
 * written ONLY when exactly one library product has exactly our product's name (case and punctuation
 * aside) — a wrong barcode would make the AI name the wrong product and charge wrongly. An existing
 * barcode is never touched. Anything else is left for a person: AI Recognition → SKU Links lists it
 * with its near matches (ZijiaSkuLinks), and the 08:30 health email says so (`lastResults`).
 *
 * Names are compared against ZijiaLibraryMirror's local copy as well as their search, which only
 * finds a substring of the exact text it is sent (2026-11-03). The copy also links a product that is
 * on no freezer yet, so it is on the AI's list from the moment it is mapped.
 *
 * Barcode first, then the name (Brian, 2026-11-29): a product whose barcode was chosen in mark1 and typed in
 * the portal (ZijiaPlannedBarcode) is linked by that exact barcode as soon as their library lists it, whatever
 * the names; the name rule above is the fallback for a product with none, or whose barcode they do not list.
 */
class ZijiaBarcodeSync
{
    private const RESULT_CACHE_KEY = 'zijia-barcode-sync:results';

    private const IMPORT_CACHE_KEY = 'zijia-barcode-sync:import-results';

    /** The barcode chosen in mark1 is not in Zijia's library yet (not approved, or typed differently there). */
    public const OUTCOME_WAITING_FOR_ZIJIA = 'waiting_for_zijia';

    /** Their library lists the chosen barcode, but another mark1 product already carries it. */
    public const OUTCOME_PLANNED_TAKEN = 'planned_taken';

    public function __construct(
        private readonly ZijiaAlgorithmClient $client,
        private readonly ZijiaLibraryImport $import,
        private readonly ZijiaLibraryMirror $mirror,
        private readonly ZijiaSkuApplicationService $applications,
    ) {}

    /**
     * @return array<int, array{product_id: int, name: string, outcome: string, barcode?: string, candidates?: list<string>}>
     */
    public function run(): array
    {
        // A server with no smart freezer (lsh, IDN) has nothing to link and no reason to call Zijia.
        if ($this->freezerProductIds()->isEmpty()) {
            return [];
        }
        try {
            $this->mirror->refresh();
        } catch (Throwable $e) {
            report($e);
        }

        $this->applications->withdrawRejectedMirrors();
        // Listed is not approved for a code of our own application: their callback decides that one.
        $unapproved = ZijiaSkuApplication::unapprovedCodes();

        // Barcode first (Brian, 2026-11-29): a barcode a person chose in mark1 and typed in the portal is the exact
        // key. Then the name, for a product with none or whose barcode their library does not list yet.
        $results = $this->linkPlanned($unapproved);
        $library = ZijiaLibrarySku::query()->whereNull('dismissed_at')->whereNotIn('product_code', $unapproved)->get()->groupBy('name_key');
        $waiting = $this->waitingProductIds();
        foreach ($this->productsWithoutBarcode() as $product) {
            if ($waiting->has($product->id)) {
                // Sent by us under its own product code: that code and their answer decide it, never a name.
                $results[$product->id] ??= ['product_id' => $product->id, 'name' => $product->name, 'outcome' => self::OUTCOME_WAITING_FOR_ZIJIA,
                    'planned' => (string) $waiting[$product->id]];

                continue;
            }
            $byName = $this->syncOne($product, $library, $unapproved);
            $planned = $results[$product->id] ?? null;
            if ($planned !== null && $byName['outcome'] === 'not_in_library') {
                continue; // the barcode's own outcome says more: Zijia has not approved it yet
            }
            $results[$product->id] = $byName + ($planned !== null ? ['planned' => $planned['planned']] : []);
        }
        Cache::put(self::RESULT_CACHE_KEY, $results, now()->addDay());
        $this->linkOffFreezerProducts($library, $waiting);

        return $results;
    }

    /**
     * One product's keyed-in code, looked up now instead of at the next run (Brian, 2026-12-03: a product created in
     * Zijia's portal has its code typed on Product → Edit). `zijia_name` lets the person see what it was linked to.
     *
     * @return array{outcome: string, barcode?: string, zijia_name: ?string}
     */
    public function pullPlanned(Product $product): array
    {
        $code = trim((string) $product->zijia_planned_barcode);
        $result = $this->linkPlanned(ZijiaSkuApplication::unapprovedCodes(), $product->id)[$product->id] ?? ['outcome' => 'already_set'];
        $name = null;
        if ($result['outcome'] === 'set') {
            $name = ZijiaLibrarySku::query()->where('product_code', $code)->value('sku_name');
            if ($name === null) {
                $page = $this->client->querySkus(1, 20, null, $code);
                $name = collect($page['list'] ?? [])->first(fn ($s) => (string) ($s['productCode'] ?? '') === $code)['skuName'] ?? null;
            }
        }

        return ['zijia_name' => $name] + $result;
    }

    /** Its photos and details, as the half-hourly import would bring them. */
    public function importOne(Product $product): void
    {
        try {
            $this->import->sync($product->fresh());
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Mirrors every smart-freezer product WITH a barcode, and any other whose barcode is in our copy
     * of their library, into mark1 — what it was approved with in vms4, photos included — and picks
     * up changes made there since (ZijiaLibraryImport). The second group has its photos on the
     * Products index before it goes on a freezer. Cheap when nothing changed: one library query per
     * product.
     *
     * @return array<int, array{product_id: int, name: string, outcome: string}>
     */
    public function importApproved(): array
    {
        $results = [];
        $products = Product::withoutGlobalScopes()
            ->where(fn ($q) => $q->whereIn('id', $this->freezerProductIds())
                ->orWhereIn('barcode', ZijiaLibrarySku::query()->select('product_code')))
            ->whereNotNull('barcode')->where('barcode', '!=', '')
            ->orderBy('id')->get(['id', 'code', 'name', 'barcode']);
        foreach ($products as $product) {
            // One product's failure (a photo host, bad data) never stops the others.
            try {
                $outcome = $this->import->sync($product);
            } catch (\Throwable $e) {
                report($e);
                $outcome = 'error: '.mb_substr($e->getMessage(), 0, 120);
            }
            $results[$product->id] = ['product_id' => $product->id, 'name' => $product->name, 'outcome' => $outcome];
        }
        Cache::put(self::IMPORT_CACHE_KEY, $results, now()->addDay());

        return $results;
    }

    /**
     * What the last run found for products still without a barcode, for the health email.
     *
     * @return array<int, array<string, mixed>>
     */
    public function lastResults(): array
    {
        return array_filter((array) Cache::get(self::RESULT_CACHE_KEY, []), fn ($r) => ($r['outcome'] ?? '') !== 'set');
    }

    /**
     * Products whose barcode their library did not list at the last run. Worse than no barcode: an
     * `sn` they do not know makes them reject the whole session.
     *
     * @return list<int>
     */
    public function barcodesNotInLibrary(): array
    {
        return collect((array) Cache::get(self::IMPORT_CACHE_KEY, []))
            ->filter(fn ($r) => ($r['outcome'] ?? '') === ZijiaLibraryImport::OUTCOME_NOT_IN_LIBRARY)
            ->keys()->map(fn ($id) => (int) $id)->values()->all();
    }

    /**
     * @param  Collection<string, Collection<int, ZijiaLibrarySku>>  $library  by name_key
     * @param  list<string>  $unapproved
     * @return array{product_id: int, name: string, outcome: string, barcode?: string, candidates?: list<string>}
     */
    private function syncOne(Product $product, Collection $library, array $unapproved): array
    {
        $base = ['product_id' => $product->id, 'name' => $product->name];
        $want = self::normalise($product->name);
        $codes = collect($library->get($want, []))->pluck('product_code')->map(fn ($c) => (string) $c);

        // Their search also reaches the older library (China packs) the local copy leaves out.
        $page = $this->client->querySkus(1, 50, $product->name);
        if ($page === null && $codes->isEmpty()) {
            return $base + ['outcome' => 'unreachable'];
        }
        $codes = $codes->merge(collect($page['list'] ?? [])
            ->filter(fn ($sku) => self::normalise((string) ($sku['skuName'] ?? '')) === $want)
            ->pluck('productCode')->filter()->map(fn ($c) => (string) $c))
            ->unique()->reject(fn (string $c) => in_array($c, $unapproved, true))->values();

        if ($codes->isEmpty()) {
            return $base + ['outcome' => 'not_in_library'];
        }
        if ($codes->count() > 1) {
            return $base + ['outcome' => 'ambiguous', 'candidates' => $codes->all()];
        }

        if (! $this->writeBarcode($product, $codes->first())) {
            return $base + ['outcome' => 'already_set'];
        }

        return $base + ['outcome' => 'set', 'barcode' => $codes->first()];
    }

    /**
     * Every product, on a freezer or not, whose barcode was chosen in mark1 (ZijiaPlannedBarcode) and that has no
     * barcode yet: linked the moment their library lists that exact barcode — our copy first, then their live search
     * (the copy refreshes only the recent end, incrementally). Never by name, never over another product's barcode.
     *
     * @param  list<string>  $unapproved
     * @return array<int, array{product_id: int, name: string, outcome: string, planned: string, barcode?: string, candidates?: list<string>}>
     */
    private function linkPlanned(array $unapproved, ?int $onlyProductId = null): array
    {
        $results = [];
        $products = Product::withoutGlobalScopes()
            ->whereNotNull('zijia_planned_barcode')->where('zijia_planned_barcode', '!=', '')
            ->when($onlyProductId !== null, fn ($q) => $q->whereKey($onlyProductId))
            ->where(fn ($q) => $q->whereNull('barcode')->orWhere('barcode', ''))
            ->orderBy('id')->get(['id', 'code', 'name', 'barcode', 'zijia_planned_barcode']);
        foreach ($products as $product) {
            $code = trim((string) $product->zijia_planned_barcode);
            $base = ['product_id' => $product->id, 'name' => (string) $product->name, 'planned' => $code];
            if (in_array($code, $unapproved, true)) {
                $results[$product->id] = $base + ['outcome' => self::OUTCOME_WAITING_FOR_ZIJIA];

                continue;
            }
            $listed = ZijiaLibrarySku::query()->where('product_code', $code)->exists();
            if (! $listed) {
                $page = $this->client->querySkus(1, 20, null, $code);
                if ($page === null) {
                    $results[$product->id] = $base + ['outcome' => 'unreachable'];

                    continue;
                }
                $listed = collect($page['list'])->contains(fn ($s) => (string) ($s['productCode'] ?? '') === $code);
            }
            if (! $listed) {
                $results[$product->id] = $base + ['outcome' => self::OUTCOME_WAITING_FOR_ZIJIA];

                continue;
            }
            // The same name under the same code is a replicated product (another operator's copy), which shares it.
            $holder = Product::withoutGlobalScopes()->where('barcode', $code)->where('id', '!=', $product->id)->get(['code', 'name'])
                ->first(fn (Product $p) => self::normalise((string) $p->name) !== self::normalise((string) $product->name));
            if ($holder !== null) {
                $results[$product->id] = $base + ['outcome' => self::OUTCOME_PLANNED_TAKEN, 'candidates' => [(string) $holder->code]];

                continue;
            }
            $results[$product->id] = $this->writeBarcode($product, $code)
                ? $base + ['outcome' => 'set', 'barcode' => $code]
                : $base + ['outcome' => 'already_set'];
        }

        return $results;
    }

    /**
     * An unlinked library entry whose name is exactly one product's, on a freezer or not. Stricter
     * than a freezer product's rule on purpose: the same name under another operator is another
     * product, so a name shared by two products waits until one of them is on a freezer.
     *
     * @param  Collection<string, Collection<int, ZijiaLibrarySku>>  $library  by name_key
     * @param  Collection<int, string>  $waiting  products our own application decides, by id
     */
    private function linkOffFreezerProducts(Collection $library, Collection $waiting): void
    {
        $linked = Product::withoutGlobalScopes()->whereNotNull('barcode')->where('barcode', '!=', '')->pluck('barcode')
            ->map(fn ($c) => trim((string) $c))->flip();
        $single = $library->filter(fn (Collection $entries, $key) => $key !== '' && $entries->count() === 1
            && ! $linked->has($entries->first()->product_code));
        if ($single->isEmpty()) {
            return;
        }

        // A freezer product just had its own, fuller check in syncOne; "ambiguous" there stands.
        $onFreezer = $this->freezerProductIds()->flip();
        $products = Product::withoutGlobalScopes()->whereNotNull('name')->where('name', '!=', '')
            ->get(['id', 'name', 'barcode'])->groupBy(fn (Product $p) => self::normalise((string) $p->name));
        foreach ($single as $key => $entries) {
            $named = $products->get($key);
            if ($named !== null && $named->count() === 1 && blank($named->first()->barcode) && ! $onFreezer->has($named->first()->id)
                && ! $waiting->has($named->first()->id)) {
                $this->writeBarcode($named->first(), $entries->first()->product_code);
            }
        }
    }

    /** False when the product has a barcode by now: a person may have set one since the query started. */
    private function writeBarcode(Product $product, string $barcode): bool
    {
        $updated = Product::withoutGlobalScopes()->whereKey($product->id)
            ->where(fn ($q) => $q->whereNull('barcode')->orWhere('barcode', ''))
            ->update(['barcode' => $barcode, 'updated_at' => now()]);
        if ($updated === 0) {
            return false;
        }

        // Console writes are not audited by UserLogger; record this one by hand so the product's
        // history says who set it.
        DB::table('user_logs')->insert([
            'user_id' => null,
            'user_name' => 'Service provider sync',
            'event' => 'updated',
            'auditable_type' => Product::class,
            'auditable_id' => $product->id,
            'changes' => json_encode(['barcode' => [$product->barcode, $barcode]]),
            'source' => 'zijia-sync',
            'ip' => null,
            'url' => 'smart-freezer:barcode-sync',
            'created_at' => now(),
        ]);
        Log::info('Zijia barcode synced', ['product_id' => $product->id, 'name' => $product->name, 'barcode' => $barcode]);

        return true;
    }

    /** @return Collection<int, string> product id => product code of its application Zijia is reviewing */
    private function waitingProductIds(): Collection
    {
        return ZijiaSkuApplication::query()->where('source', ZijiaSkuApplication::SOURCE_MARK1)
            ->where('status', ZijiaSkuApplication::STATUS_SUBMITTED)
            ->whereNotNull('product_code')->where('product_code', '!=', '')
            ->pluck('product_code', 'product_id');
    }

    /** @return \Illuminate\Support\Collection<int, Product> products on a smart freezer's planogram with no barcode */
    private function productsWithoutBarcode()
    {
        return Product::withoutGlobalScopes()->whereIn('id', $this->freezerProductIds())
            ->where(fn ($q) => $q->whereNull('barcode')->orWhere('barcode', ''))
            ->whereNotNull('name')->where('name', '!=', '')
            ->orderBy('id')
            ->get(['id', 'name', 'barcode']);
    }

    /** @return \Illuminate\Support\Collection<int, int> */
    private function freezerProductIds()
    {
        return DB::table('vend_channels')
            ->join('vends', 'vends.id', '=', 'vend_channels.vend_id')
            ->where('vends.machine_type', Vend::MACHINE_TYPE_SMART_FREEZER)
            ->whereNotNull('vend_channels.product_id')
            ->distinct()
            ->pluck('vend_channels.product_id');
    }

    /** "Basque Cheesecake - Chocolate" and "basque cheesecake chocolate" are the same name. */
    public static function normalise(string $name): string
    {
        return trim((string) preg_replace('/[^a-z0-9\x{4e00}-\x{9fff}]+/u', ' ', mb_strtolower($name)));
    }
}
