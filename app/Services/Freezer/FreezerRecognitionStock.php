<?php

namespace App\Services\Freezer;

use App\Models\Product;
use App\Models\SmartFreezerRecognition;
use App\Models\User;
use App\Models\Vend;
use App\Models\VendChannel;
use App\Models\VendChannelQtyAdjustment;
use App\Services\Stock\ChannelQtyAdjuster;
use App\Services\Stock\QtyAdjustRefused;
use DomainException;

/**
 * The freezer's stock, set from AI Recognition's Adjust Qty pop-up (Brian, 2026-12-01: watching a
 * problem video, staff see the customer give up because the basket is already empty, so the count is
 * wrong and they set it, often to 0, without opening Setting/Edit).
 *
 * The writes go through ChannelQtyAdjuster like Setting/Edit's Stock Qty (same rules, same
 * `vend_channel_qty_adjustments` history, the freezer re-reads `/menu` so its Sold out follows), with
 * source `ai_recognition`.
 *
 * ORDER MATTERS. A saved count moves the ledger by its difference (FreezerStockLedger), and the
 * typical case puts stock BACK: paid for 1, basket empty, took nothing → the count of 0 returns the
 * unit. So a basket set in the pop-up together with a count is applied AFTER the count: the figure the
 * person saw is checked first (nothing else moved it), the count is saved, then each basket takes the
 * person's figure. A basket set on its own (no count to save) is a plain Stock Qty overwrite.
 */
class FreezerRecognitionStock
{
    /** How many past overwrites each basket shows. */
    private const HISTORY = 3;

    public function __construct(private readonly ChannelQtyAdjuster $adjuster) {}

    /** @return array{refusal: ?string, vend_label: ?string, baskets: list<array<string, mixed>>} */
    public function panel(SmartFreezerRecognition $recognition): array
    {
        $vend = $this->vendOf($recognition);
        $refusal = $vend === null ? __('This sale has no machine.') : $this->refusal($vend);
        if ($vend === null || $refusal !== null) {
            return ['refusal' => $refusal, 'vend_label' => $vend?->code ? (string) $vend->code : null, 'baskets' => []];
        }

        $channels = VendChannel::where('vend_id', $vend->id)->where('is_active', true)->whereNotNull('product_id')
            ->orderBy('code')->orderBy('suffix')
            ->get(['id', 'vend_id', 'code', 'suffix', 'product_id', 'qty', 'capacity']);
        $products = Product::withoutGlobalScopes()->with('thumbnail')->whereIn('id', $channels->pluck('product_id')->unique())
            ->get(['id', 'name', 'code'])->keyBy('id');
        $history = VendChannelQtyAdjustment::whereIn('vend_channel_id', $channels->pluck('id'))->with('user:id,name')
            ->orderByDesc('id')->get()->groupBy('vend_channel_id');

        return [
            'refusal' => null,
            'vend_label' => (string) $vend->code,
            'baskets' => $channels->map(fn (VendChannel $c) => [
                'channel_id' => $c->id,
                'label' => $c->label,
                'product_id' => (int) $c->product_id,
                'name' => (string) ($products->get($c->product_id)?->name ?? 'Item'),
                'code' => $products->get($c->product_id)?->code,
                'photo' => $products->get($c->product_id)?->thumbnail?->full_url,
                'qty' => (int) $c->qty,
                'capacity' => (int) $c->capacity,
                'history' => $history->get($c->id, collect())->take(self::HISTORY)->map(fn (VendChannelQtyAdjustment $a) => [
                    'who' => $a->user?->name,
                    'at' => $a->created_at?->toIso8601String(),
                    'from' => $a->qty_before,
                    'to' => $a->qty_after,
                    'source' => $a->source,
                ])->values()->all(),
            ])->values()->all(),
            'max_qty' => ChannelQtyAdjuster::MAX_QTY,
        ];
    }

    /** One basket set on its own, checked against the figure the person saw. */
    public function setOne(SmartFreezerRecognition $recognition, int $channelId, int $qty, int $expectedQty, User $by): VendChannelQtyAdjustment
    {
        $vend = $this->usableVend($recognition);

        return $this->adjuster->adjust($vend, $channelId, $qty, $expectedQty, $by, VendChannelQtyAdjustment::SOURCE_AI_RECOGNITION);
    }

    /**
     * Before the count is saved: every basket still holds what the person saw, so nothing is charged
     * or moved on a stale page.
     *
     * @param  list<array{channel_id: int, qty: int, expected_qty: int}>  $baskets
     *
     * @throws DomainException
     */
    public function assertUnmoved(SmartFreezerRecognition $recognition, array $baskets): void
    {
        if ($baskets === []) {
            return;
        }
        try {
            $vend = $this->usableVend($recognition);
        } catch (QtyAdjustRefused $e) {
            throw new DomainException($e->getMessage());
        }
        $rows = VendChannel::where('vend_id', $vend->id)->where('is_active', true)->whereNotNull('product_id')
            ->whereIn('id', array_column($baskets, 'channel_id'))->get(['id', 'code', 'suffix', 'qty'])->keyBy('id');
        foreach ($baskets as $basket) {
            $row = $rows[$basket['channel_id']] ?? null;
            if ($row === null) {
                throw new DomainException(__('A basket in the stock list is no longer on the machine. Reload the page.'));
            }
            if ((int) $row->qty !== (int) $basket['expected_qty']) {
                throw new DomainException(__('Basket :basket now holds :now, not :seen — a sale or a stock-in happened since the page loaded. Check the stock and try again.', [
                    'basket' => $row->label, 'now' => (int) $row->qty, 'seen' => (int) $basket['expected_qty'],
                ]));
            }
        }
    }

    /**
     * After the count is saved: each basket takes the person's figure.
     *
     * @param  list<array{channel_id: int, qty: int, expected_qty: int}>  $baskets
     * @return array{set: list<VendChannelQtyAdjustment>, failed: list<string>}
     */
    public function applyAfterCount(SmartFreezerRecognition $recognition, array $baskets, User $by): array
    {
        $set = [];
        $failed = [];
        if ($baskets === []) {
            return ['set' => $set, 'failed' => $failed];
        }
        $vend = $this->vendOf($recognition);
        foreach ($baskets as $basket) {
            try {
                $log = $this->adjuster->setAfterCount($vend, (int) $basket['channel_id'], (int) $basket['qty'], $by, VendChannelQtyAdjustment::SOURCE_AI_RECOGNITION);
                if ($log !== null) {
                    $set[] = $log;
                }
            } catch (QtyAdjustRefused $e) {
                $failed[] = $e->getMessage();
            }
        }

        return ['set' => $set, 'failed' => $failed];
    }

    private function refusal(Vend $vend): ?string
    {
        return $vend->isSmartFreezer() ? null : __('Only a Smart Freezer\'s stock is set here.');
    }

    private function usableVend(SmartFreezerRecognition $recognition): Vend
    {
        $vend = $this->vendOf($recognition);
        if ($vend === null || ($reason = $this->refusal($vend)) !== null) {
            throw new QtyAdjustRefused($reason ?? __('This sale has no machine.'));
        }

        return $vend;
    }

    private function vendOf(SmartFreezerRecognition $recognition): ?Vend
    {
        return $recognition->vend_id ? Vend::withoutGlobalScopes()->find($recognition->vend_id) : null;
    }
}
