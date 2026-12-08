<?php

namespace App\Models;

use App\Support\FreezerBasket;
use App\Support\FreezerBasketLayout;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ProductMappingItem extends Model
{
    use HasFactory;

    /** Freezer baskets that hold half a SKU's listed capacity (Brian, 2026-11-04). */
    public const FREEZER_HALF_BASKETS = [1, 4];

    protected $fillable = [
        'channel_code',
        'product_id',
        'product_mapping_id',
        'selling_price_id',
        'sequence',
        'server_amount',
        'capacity_override',
    ];

    /**
     * The capacity this item gives its SKU on a SKU-stocked machine (Brian,
     * 2026-09-22): the mapping's "Real Capacity" override (capacity_override) when set, else the
     * product's default for this slot (see productDefaultCapacity).
     * 0 = unmeasured, which the dashboards read as "-". Meaningless for a
     * vending mapping — a vending slot's capacity is the board's.
     */
    public function effectiveCapacity(string $machineType): int
    {
        if ($this->capacity_override !== null) {
            return (int) $this->capacity_override;
        }

        return self::productDefaultCapacity(
            $this->relationLoaded('product') ? $this->product : $this->product()->first(Product::CAPACITY_COLUMNS),
            $machineType,
            $this->channel_code,
            $machineType === Vend::MACHINE_TYPE_SMART_FREEZER ? FreezerBasketLayout::forMapping($this->productMapping) : null
        );
    }

    /**
     * The SKU's own default capacity for this kind of machine — the "Default"
     * column on ProductMapping → Edit, set on Product → Edit. 0 = unmeasured,
     * which the dashboards read as "-". One definition, shared by the effective
     * capacity above and by the controller's override normalisation.
     *
     * A freezer SKU has one figure per basket width (Daniel, 2026-12-07): pieces per slot when its
     * basket holds up to 3 physical slots (freezer_slot_qty), 4 (freezer_slot_qty_4) or 5
     * (freezer_slot_qty_5). A 4 or 5 left blank uses the 3 figure; 0 there = "No", too wide, capacity 0. In freezer baskets 1 and 4 the
     * default is half that number, and a SKU that shares its slot with another holds half again
     * (Brian, 2026-12-03: 10 → 5). Rounded down to whole pieces, and never below 1 for a measured product.
     */
    public static function productDefaultCapacity(?Product $product, string $machineType, string|int|null $channelCode = null, ?FreezerBasketLayout $layout = null): int
    {
        $capacity = (int) match ($machineType) {
            Vend::MACHINE_TYPE_SMART_CHILLER => $product?->chiller_slot_qty,
            Vend::MACHINE_TYPE_SMART_FREEZER => $product?->freezerSlotQtyFor(
                $layout && FreezerBasket::of($channelCode) !== null ? count($layout->slots(FreezerBasket::of($channelCode))) : 1
            ),
            default => 0,
        };

        if ($capacity <= 0 || $machineType !== Vend::MACHINE_TYPE_SMART_FREEZER) {
            return $capacity;
        }
        $parts = (self::isFreezerHalfBasket($channelCode) ? 2 : 1) * ($layout?->sharedBy($channelCode) ?? 1);

        return max(1, intdiv($capacity, $parts));
    }

    private static function isFreezerHalfBasket(string|int|null $channelCode): bool
    {
        return in_array(FreezerBasket::of($channelCode), self::FREEZER_HALF_BASKETS, true);
    }

    protected function serverAmount(): Attribute
    {
        return Attribute::make(
            get: fn ($value) => $value / 100,
            set: fn ($value) => $value * 100,
        );
    }

    // relationships
    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function productMapping()
    {
        return $this->belongsTo(ProductMapping::class);
    }

    public function sellingPrice()
    {
        return $this->belongsTo(SellingPrice::class);
    }
}
