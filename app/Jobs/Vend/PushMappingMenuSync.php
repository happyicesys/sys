<?php

namespace App\Jobs\Vend;

use App\Models\ProductMappingItem;
use App\Models\Vend;
use App\Services\HappyHour\HappyHourEligibility;
use App\Services\Product\MachinePriceDelivery;
use App\Services\Vend\MachineNudgePacer;
use App\Services\VendJobService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Tell every VENDING machine on a product mapping to re-fetch its menu
 * (TYPESYNCAPICHANNELSLOTLIST - the frame "Push Products Info to Machine" sends)
 * after something it shows has changed: a mapping item added / removed / edited,
 * or a product's name, photo, labels or price.
 *
 * Before this, only binding a machine to a mapping pushed. A product added to a
 * channel of a mapping the machine was ALREADY on reached the screen as a photo
 * and a price with no name (4730, 2026-10-07): the APK re-reads its names list
 * only when told to, and nothing told it.
 *
 * Smart freezers are left to SmartFreezerCatalogPush, which ProductMappingController
 * already calls on every planogram write; a PRODUCT change (scheduleForProducts)
 * tells them through nudgeFreezersOn. Chillers have no APK. Vending machines
 * are told here.
 *
 * DEBOUNCED per mapping, like PushApkSettingSync: the mapping editor commits each
 * cell as its own request and the product page saves every field at once, so a
 * burst of edits collapses into one push per machine. The frame carries no data -
 * the machine reads whatever is current when it fetches - and the delay also puts
 * the fetch safely after the request's commit.
 *
 * $textOnly (2026-10-30): the change is words only - a category or label renamed -
 * so a big board on app 315+ gets the HAPPYHOUR frame instead, on which it re-reads
 * the same `/thumbnails` JSON (names, labels, sub-category) without re-downloading
 * every photo over its SIM. Older boards still get the full frame.
 */
class PushMappingMenuSync implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Window in which further edits join this push instead of queuing another. */
    public const DEBOUNCE_SECONDS = 10;

    /** Guard TTL - a safety net only; the job clears the key when it runs. */
    private const GUARD_TTL_SECONDS = 120;

    public function __construct(
        protected int $productMappingId,
        protected bool $serverPriceOnly = false,
        protected bool $textOnly = false,
    ) {}

    public static function cacheKey(int $productMappingId, bool $serverPriceOnly = false, bool $textOnly = false): string
    {
        return 'mapping-menu-push:'.$productMappingId.($serverPriceOnly ? ':server-price' : '').($textOnly ? ':text' : '');
    }

    /**
     * Queue a push for this mapping unless one is already pending.
     *
     * $serverPriceOnly: the change is a selling price, which only machines that
     * follow the Site's pricing display - the rest sell at the board price.
     */
    public static function schedule(?int $productMappingId, bool $serverPriceOnly = false, bool $textOnly = false): void
    {
        if (! $productMappingId) {
            return;
        }

        // Cache::add is atomic: only the first caller in the window wins.
        if (Cache::add(self::cacheKey($productMappingId, $serverPriceOnly, $textOnly), true, self::GUARD_TTL_SECONDS)) {
            self::dispatch($productMappingId, $serverPriceOnly, $textOnly)
                ->delay(now()->addSeconds(self::DEBOUNCE_SECONDS))
                ->onQueue('default');
        }
    }

    /**
     * A product changed: push every mapping it sits on.
     */
    public static function scheduleForProduct(?int $productId, bool $serverPriceOnly = false, bool $textOnly = false): void
    {
        if (! $productId) {
            return;
        }

        self::scheduleForProducts([$productId], $serverPriceOnly, $textOnly);
    }

    /**
     * Several products changed at once (a category or label renamed): push every mapping any of them sits on.
     *
     * @param  iterable<int>  $productIds
     */
    public static function scheduleForProducts(iterable $productIds, bool $serverPriceOnly = false, bool $textOnly = false): void
    {
        $productIds = collect($productIds)->filter()->map(fn ($id) => (int) $id)->unique()->values();
        if ($productIds->isEmpty()) {
            return;
        }

        $mappingIds = $productIds->chunk(1000)->flatMap(fn ($chunk) => ProductMappingItem::whereIn('product_id', $chunk->all())
            ->distinct()
            ->pluck('product_mapping_id'))->unique();

        foreach ($mappingIds as $mappingId) {
            self::schedule((int) $mappingId, $serverPriceOnly, $textOnly);
        }

        self::nudgeFreezersOn($mappingIds);
    }

    /**
     * A product changed (price, name, photo, labels): every active Smart Freezer on a mapping that carries it re-reads
     * `/menu` (Brian, 2026-12-05). SmartFreezerCatalogPush covers planogram writes only, so a price added on Product →
     * Edit left 50002's tiles "Unavailable" until the freezer restarted. Paced as MENU_AUTO (NudgeFreezerMenu), held
     * DEBOUNCE_SECONDS so the product page's field saves become one re-read; never fails the save.
     */
    private static function nudgeFreezersOn(iterable $mappingIds): void
    {
        $mappingIds = collect($mappingIds)->map(fn ($id) => (int) $id)->filter()->values();
        if ($mappingIds->isEmpty()) {
            return;
        }

        try {
            $vendIds = Vend::withoutGlobalScopes()
                ->whereIn('product_mapping_id', $mappingIds->all())
                ->where('machine_type', Vend::MACHINE_TYPE_SMART_FREEZER)
                ->where('is_active', true)
                ->pluck('id');
            if ($vendIds->isNotEmpty()) {
                app(MachineNudgePacer::class)->schedule($vendIds, MachineNudgePacer::MENU_AUTO, self::DEBOUNCE_SECONDS);
                // The shop page changed (price, name, photo): a new picture of it for Setting/Edit (app 70+).
                $shots = app(\App\Services\Screenshot\FreezerMenuScreenshots::class);
                Vend::withoutGlobalScopes()->whereIn('id', $vendIds->all())
                    ->get(['id', 'code', 'machine_type', 'apk_version_code', 'is_active'])
                    ->each(fn (Vend $vend) => $shots->scheduleAfterMenuChange($vend));
            }
        } catch (\Throwable $e) {
            Log::warning('PushMappingMenuSync freezer nudge failed', ['error' => $e->getMessage()]);
        }
    }

    public function handle(VendJobService $vendJobService): void
    {
        // Released first, so an edit made while this job runs schedules the
        // next push instead of being swallowed by a stale guard.
        Cache::forget(self::cacheKey($this->productMappingId, $this->serverPriceOnly, $this->textOnly));

        // withoutGlobalScopes: a queue worker has no authenticated user, and the
        // push must reach every operator's machine on this mapping.
        $vends = Vend::withoutGlobalScopes()
            ->where('product_mapping_id', $this->productMappingId)
            // machine_type is set on every row in prod (2026-10-07), and every
            // "Smart Vend" model row is a smart_freezer - this one test is enough.
            ->where('machine_type', Vend::MACHINE_TYPE_VENDING_MACHINE)
            ->where(fn ($q) => $q->where('is_active', true)->orWhere('is_testing', true))
            ->when($this->serverPriceOnly, fn ($q) => $q->where('is_using_server_price', true))
            ->get(['id', 'code', 'private_key', 'machine_type', 'is_active', 'apk_ver_json', 'apk_version_code', 'apk_checked_in_at']);

        // Paced, never the whole mapping in one second (MachineNudgePacer; outage 2026-11-26).
        $light = [];
        $full = [];
        foreach ($vends as $vend) {
            try {
                // A price is words-and-numbers too (2026-11-11): the light re-read carries `server_price` and the
                // board applies it from the JSON alone, so an RP edit no longer re-downloads every photo over the SIM.
                if (($this->textOnly || $this->serverPriceOnly) && HappyHourEligibility::supportsVending($vend)) {
                    $light[] = $vend->id;
                } else {
                    $full[] = $vend->id;
                }
                if ($this->serverPriceOnly) {
                    MachinePriceDelivery::recordPush($vend->id);
                }
            } catch (\Throwable $e) {
                // One unreachable machine must not stop the rest.
                Log::warning('PushMappingMenuSync failed for vend', [
                    'product_mapping_id' => $this->productMappingId,
                    'vend_code' => $vend->code,
                    'error' => $e->getMessage(),
                ]);
            }
        }
        $pacer = app(MachineNudgePacer::class);
        $pacer->schedule($light, MachineNudgePacer::MENU_LIGHT);
        $pacer->schedule($full, MachineNudgePacer::MENU);

        // A price changed: every machine page on this mapping shows it under Ref Price, which is a snapshot of the
        // channels (vends.vend_channels_json), board-price machines included. Rebuild them now rather than at each
        // machine's next CHANNEL frame, which left 10033's page on the old figures (2026-11-11).
        if ($this->serverPriceOnly) {
            Vend::withoutGlobalScopes()
                ->where('product_mapping_id', $this->productMappingId)
                ->where('machine_type', Vend::MACHINE_TYPE_VENDING_MACHINE)
                ->where(fn ($q) => $q->where('is_active', true)->orWhere('is_testing', true))
                ->pluck('id')
                ->each(fn ($vendId) => SaveVendChannelsJson::dispatch((int) $vendId)->onQueue('low'));
        }
    }
}
