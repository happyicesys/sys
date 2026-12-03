<?php

namespace App\Services\Product;

use App\Enums\WarehouseQtySource;
use App\Models\Product;
use App\Models\UnitCost;
use App\Models\User;
use App\Services\Products\WelcomeSketch\ProductWelcomeSketchService;
use App\Services\SmartFreezer\Zijia\ZijiaSkuApplicationService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Product → Edit "Replicate" (Brian, 2026-12-03): the same SKU for another operator, as its OWN product.
 * Everything that is kept per product — warehouse ledger, unit cost, selling prices, Available tick, pick
 * limit — is then that operator's own, with no rule to share or split.
 *
 *  - The code must be new in the whole table: CMS quantities, CMS invoices and Zijia all find a product by it.
 *  - Copied: the product's details, photo, labels, UOMs, selling prices, (optional) unit cost, the Smart Freezer
 *    AI Training form and photos, the Zijia product code with its approval (Brian, 2026-12-03: it is the same
 *    physical SKU, so the AI knows both by one code) and the freezer welcome sketches. Nothing is sent to Zijia.
 *  - Not copied, because it belongs to the original: stock, remarks, Available tick, pick limit, sales figures,
 *    CMS link and look-alike link.
 */
class ProductReplicator
{
    private const NOT_COPIED = [
        'code', 'operator_id', 'warehouse_qty_source', 'cms_refer_id',
        'lookalike_group_id',
        'remarks', 'remarks_updated_at', 'remarks_updated_by',
        'is_available', 'is_available_updated_at', 'is_available_updated_by',
        'avg_seven_days_count', 'max_ops_job_pick_limit_json', 'is_parent_sku_since',
    ];

    public function __construct(private ZijiaSkuApplicationService $applications, private ProductWelcomeSketchService $sketches) {}

    /** @throws ValidationException */
    public function replicate(Product $product, string $code, int $operatorId, WarehouseQtySource $source, bool $withUnitCost, ?int $userId): Product
    {
        $code = trim($code);

        if ($product->is_parent_sku) {
            throw ValidationException::withMessages(['code' => __('A blind SKU cannot be replicated.')]);
        }
        if ($product->isCityboxOwned()) {
            throw ValidationException::withMessages(['code' => __('A CityBox product cannot be replicated: its code and price come from CityBox.')]);
        }

        // products.code has no unique index (old duplicates), so two people pressing Save with the same code
        // are kept apart by a lock.
        return Cache::lock('product-code:'.mb_strtolower($code), 30)->block(10, function () use ($product, $code, $operatorId, $source, $withUnitCost, $userId) {
            if ($this->codeTaken($code)) {
                throw ValidationException::withMessages(['code' => __('Product code :code is already used. Try :next.', [
                    'code' => $code, 'next' => $this->nextFree($code),
                ])]);
            }

            return DB::transaction(function () use ($product, $code, $operatorId, $source, $withUnitCost, $userId) {
                // Read again: the caller's row may carry page-only attributes.
                $copy = Product::withoutGlobalScopes()->findOrFail($product->id)->replicate(self::NOT_COPIED);
                $copy->code = $code;
                $copy->operator_id = $operatorId;
                $copy->warehouse_qty_source = $source->value;
                $copy->save();

                // Rows hold full file URLs, so the copy's photo is its own row on the same file: a new photo on
                // either product replaces only its row.
                foreach ($product->attachments()->get() as $attachment) {
                    $copy->attachments()->save($attachment->replicate(['modelable_id', 'modelable_type']));
                }
                foreach ($product->tagBindings()->get() as $binding) {
                    $copy->tagBindings()->create(['tag_id' => $binding->tag_id]);
                }
                foreach ($product->productUoms()->get() as $uom) {
                    $row = $uom->replicate();
                    $row->product_id = $copy->id;
                    $row->save();
                }
                foreach ($product->sellingPrices()->get() as $price) {
                    $row = $price->replicate();
                    $row->product_id = $copy->id;
                    $row->created_by = $userId;
                    $row->previous_amount = null; // the copy's first price (SellingPriceHistory)
                    $row->save();
                }
                if ($withUnitCost) {
                    // Today's cost and any dated ahead; past ones belong to the original's sales.
                    UnitCost::where('product_id', $product->id)->whereNull('product_mapping_id')
                        ->where(fn ($q) => $q->where('is_current', true)->orWhere('date_from', '>', now()))
                        ->get()->each(function (UnitCost $cost) use ($copy) {
                            $row = $cost->replicate();
                            $row->product_id = $copy->id;
                            $row->save();
                        });
                }

                $this->applications->copyDraft($product, $copy, $userId ? User::withoutGlobalScopes()->find($userId) : null);
                $this->sketches->copyTo($product, $copy);

                return $copy;
            });
        });
    }

    /** @return array<int, int>|null operator ids a person may replicate for; null = any */
    public function allowedOperators(): ?array
    {
        $viewer = \App\Models\Scopes\OperatorVendFilterScope::viewerOperatorId();

        return $viewer === null ? null : [$viewer];
    }

    private function codeTaken(string $code): bool
    {
        return Product::withoutGlobalScopes()->where('code', $code)->exists();
    }

    private function nextFree(string $code): string
    {
        for ($n = 2; $this->codeTaken("{$code}-{$n}"); $n++);

        return "{$code}-{$n}";
    }
}
