<?php

namespace App\Services;

use App\Http\Resources\VoucherCheckingApiResource;
use App\Jobs\ReleaseVoucherLock;
use App\Models\Voucher;
use App\Models\VoucherItem;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;

class VoucherService
{
    /**
     * A batch voucher item's code: 8 characters (was 6 until 2026-12-11, when 6 letters or digits became the Cash Back
     * code's shape, CashBackCode), new among vouchers AND batch items.
     */
    public function getVoucherRunningNumber()
    {
        do {
            $randomString = strtoupper(substr(str_shuffle('0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ'), 0, 8));
        } while (Voucher::where('code', $randomString)->exists() || VoucherItem::where('code', $randomString)->exists());

        return $randomString;
    }

    public function lockVoucherCode($model, $vendID)
    {
        if ($model instanceof VoucherItem) {
            $voucherItem = VoucherItem::find($model->id);
            $voucherItem->is_locked = true;
            $voucherItem->locked_at = Carbon::now();
            $voucherItem->locked_by_vend_id = $vendID;
            $voucherItem->save();
        }
    }

    public function syncDCVendVouchers(Voucher $voucher, $action = 'create')
    {
        // action has 3 options, create, update, delete
        $baseUrl = config('app.dcvend_url');

        if (! $baseUrl) {
            return true;
        }

        $endpoint = $baseUrl.'/api/v1/vouchers/sync';

        Http::post($endpoint, [
            'action' => $action,
            'dcvend_member_type' => $voucher->dcvend_member_type,
            'dcvend_qty_per_member' => $voucher->dcvend_qty_per_member,
            'is_dcvend' => $voucher->is_dcvend,
            'is_recurring' => $voucher->is_recurring,
            'valid_duration' => $voucher->valid_duration,
            'valid_unit' => $voucher->valid_unit,
            'voucher' => VoucherCheckingApiResource::make($voucher, null, null),
        ]);

        return true;
    }

    public function syncVoucherItems(Voucher $voucher)
    {
        $voucherItems = [];

        if ($voucher->is_batch_code) {
            for ($i = 0; $i < $voucher->qty; $i++) {
                $voucherItems[] = [
                    'code' => $this->getVoucherRunningNumber(),
                    'member_id' => null,
                    'is_active' => true,
                    'is_redeemed' => false,
                    'redeemed_at' => null,
                    'status' => Voucher::STATUS_ACTIVE,
                    'voucher_id' => $voucher->id,
                ];
            }
        }

        return VoucherItem::insert($voucherItems);
    }

    public function syncVoucherCount($model)
    {
        if ($model instanceof Voucher) {
            $voucher = Voucher::find($model->id);
            $voucher->used_qty += 1;

            // Fully redeemed only once every claimable use is spent: qty 2 = two
            // uses. Was `qty <= used_qty + 1`, which closed it one use early.
            if ($voucher->used_qty >= $voucher->qty) {
                $voucher->status = Voucher::STATUS_REDEEMED;
            }
            $voucher->save();
        }

        if ($model instanceof VoucherItem) {
            $voucherItem = VoucherItem::find($model->id);
            $voucherItem->status = Voucher::STATUS_REDEEMED;
            $voucherItem->is_redeemed = true;
            $voucherItem->redeemed_at = Carbon::now();
            $voucherItem->save();

            $voucher = $voucherItem->voucher;
            $voucher->used_qty += 1;
            $voucher->save();

        }

    }

    public function updateUsedVoucher($voucherCode)
    {
        $voucher = Voucher::where('code', $voucherCode)->first();

        if ($voucher) {
            $this->syncVoucherCount($voucher);

            return;
        }

        $voucherItem = VoucherItem::where('code', $voucherCode)->first();

        if ($voucherItem) {
            // ReleaseVoucherLock::dispatch($voucherItem);
            $this->syncVoucherCount($voucherItem);

            return;
        }
    }
}
