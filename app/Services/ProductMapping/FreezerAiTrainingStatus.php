<?php

namespace App\Services\ProductMapping;

use App\Models\ProductMapping;
use App\Models\ZijiaSkuApplication;
use App\Services\SmartFreezer\Zijia\ZijiaBarcodeSync;
use Illuminate\Support\Facades\DB;

/**
 * Whether the freezer AI can recognise a product, for the Smart Freezer Product Mapping (Brian, 2026-12-07: "if that
 * SKU haven't been trained … haven't submitted the application or cannot be found within the portal … put in a badge
 * or a prompt").
 *
 * Trained = the product has a barcode the service provider's library lists — the same rule as
 * `ZijiaSkuLinks::coverage()`, which every other screen reads, so the mapping never disagrees with SKU Links or the
 * 08:30 email. Anything else gets one state, from the product's newest AI Training application:
 *
 *   not_on_list  barcode set, their library no longer lists it (the whole AI request is refused)
 *   waiting      sent and not decided yet, or a code keyed in from their portal still waiting for their library
 *   no_answer    sent, no answer came back: Send again on Product → Edit
 *   declined     their reviewer declined it
 *   error        they refused it with a reason to fix
 *   draft        photos saved in mark1, never sent
 *   none         no application at all
 *
 * A warning, never a block: ops may map a new SKU before it is trained. Derived on each load, nothing stored.
 */
class FreezerAiTrainingStatus
{
    public const TRAINED = 'trained';

    public const NOT_ON_LIST = 'not_on_list';

    public const WAITING = 'waiting';

    public const NO_ANSWER = 'no_answer';

    public const DECLINED = 'declined';

    public const ERROR = 'error';

    public const DRAFT = 'draft';

    public const NONE = 'none';

    public function __construct(private readonly ZijiaBarcodeSync $sync) {}

    /**
     * The mapped products the AI cannot recognise yet, plus the state of every product in `$optionIds` that is not
     * trained (for the product picker). Empty for anything but a Smart Freezer mapping.
     *
     * @param  iterable<int>  $optionIds
     * @return array{items: list<array{product_id:int, code:?string, name:?string, channel_codes: list<string>, state: string}>,
     *     states: array<int, string>}
     */
    public function forMapping(ProductMapping $mapping, iterable $optionIds = []): array
    {
        if (! $mapping->is_smart || $mapping->isSmartChiller()) {
            return ['items' => [], 'states' => []];
        }

        $rows = DB::table('product_mapping_items as pmi')
            ->join('products as p', 'p.id', '=', 'pmi.product_id')
            ->where('pmi.product_mapping_id', $mapping->id)
            ->orderByRaw('CAST(pmi.channel_code AS UNSIGNED), pmi.channel_code')
            ->get(['pmi.product_id', 'pmi.channel_code', 'p.code', 'p.name']);

        $ids = $rows->pluck('product_id')->map(fn ($id) => (int) $id)
            ->merge(collect($optionIds)->map(fn ($id) => (int) $id))
            ->unique()->values()->all();
        $states = array_filter($this->states($ids), fn (string $s) => $s !== self::TRAINED);

        $items = [];
        foreach ($rows->groupBy('product_id') as $productId => $productRows) {
            if (! isset($states[(int) $productId])) {
                continue;
            }
            $first = $productRows->first();
            $items[] = [
                'product_id' => (int) $productId,
                'code' => $first->code,
                'name' => $first->name,
                'channel_codes' => $productRows->pluck('channel_code')->map(fn ($c) => (string) $c)->values()->all(),
                'state' => $states[(int) $productId],
            ];
        }

        return ['items' => $items, 'states' => $states];
    }

    /**
     * @param  list<int>  $productIds
     * @return array<int, string> product id => state
     */
    public function states(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        $notInLibrary = array_flip($this->sync->barcodesNotInLibrary());
        $states = [];
        $noBarcode = [];
        foreach (array_chunk($productIds, 1000) as $chunk) {
            $products = DB::table('products')->whereIn('id', $chunk)->get(['id', 'barcode', 'zijia_planned_barcode']);
            foreach ($products as $p) {
                if (filled(trim((string) $p->barcode))) {
                    $states[(int) $p->id] = isset($notInLibrary[(int) $p->id]) ? self::NOT_ON_LIST : self::TRAINED;
                } else {
                    $noBarcode[(int) $p->id] = filled(trim((string) $p->zijia_planned_barcode));
                }
            }
        }
        if ($noBarcode === []) {
            return $states;
        }

        // The newest application decides, as on Product → Edit (a vms4 mirror is shown instead of an older draft).
        $newest = [];
        foreach (array_chunk(array_keys($noBarcode), 1000) as $chunk) {
            $ids = ZijiaSkuApplication::query()->whereIn('product_id', $chunk)
                ->groupBy('product_id')->selectRaw('MAX(id) AS id')->pluck('id');
            ZijiaSkuApplication::query()->whereIn('id', $ids)
                ->get(['id', 'product_id', 'status', 'source', 'submitted_at', 'last_error'])
                ->each(function (ZijiaSkuApplication $a) use (&$newest) {
                    $newest[(int) $a->product_id] = $a;
                });
        }

        foreach ($noBarcode as $productId => $hasPlanned) {
            $states[$productId] = $this->stateOf($newest[$productId] ?? null, $hasPlanned);
        }

        return $states;
    }

    private function stateOf(?ZijiaSkuApplication $app, bool $hasPlanned): string
    {
        if ($app === null) {
            return $hasPlanned ? self::WAITING : self::NONE;
        }

        return match ($app->state()) {
            'sending', 'processing', ZijiaSkuApplication::STATUS_SUBMITTED => self::WAITING,
            // Approved with no barcode on the product yet: the callback or the 30-minute sync is about to set it.
            ZijiaSkuApplication::STATUS_APPROVED => self::WAITING,
            'no_answer' => self::NO_ANSWER,
            ZijiaSkuApplication::STATUS_REJECTED => self::DECLINED,
            ZijiaSkuApplication::STATUS_FAILED => self::ERROR,
            default => $hasPlanned ? self::WAITING : self::DRAFT,
        };
    }
}
