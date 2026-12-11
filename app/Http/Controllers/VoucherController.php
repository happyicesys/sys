<?php

namespace App\Http\Controllers;

use App\Http\Resources\OperatorResource;
use App\Http\Resources\ProductResource;
use App\Http\Resources\VendResource;
use App\Http\Resources\VoucherCheckingApiResource;
use App\Http\Resources\VoucherResource;
use App\Models\Operator;
use App\Models\Product;
use App\Models\Vend;
use App\Models\Voucher;
use App\Models\VoucherItem;
use App\Services\VoucherService;
use App\Traits\ExportOptimizationTrait;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Rap2hpoutre\FastExcel\FastExcel;

class VoucherController extends Controller
{
    use ExportOptimizationTrait;

    protected $voucherService;

    public function __construct()
    {
        $this->voucherService = new VoucherService;
    }

    public function index(Request $request)
    {
        $request->merge([
            'numberPerPage' => $request->numberPerPage ? $request->numberPerPage : 100,
            'sortKey' => $request->sortKey ? $request->sortKey : 'created_at',
            'sortBy' => $request->sortBy ? $request->sortBy : false,
        ]);

        return Inertia::render('Voucher/Index', [
            'operatorOptions' => OperatorResource::collection(
                Operator::orderBy('name')->get()
            ),
            'vouchers' => VoucherResource::collection(
                Voucher::query()
                    ->with('voucherItems')
                    ->filterIndex($request)
                    ->paginate($request->numberPerPage === 'All' ? 10000 : $request->numberPerPage)
                    ->withQueryString()
            ),
        ]);
    }

    public function create($batchType, Request $request)
    {
        $isUnique = $batchType == 'unique' ? true : false;

        return Inertia::render('Voucher/Create', [
            'batchType' => $batchType,
            'isUnique' => $isUnique,
            'operatorOptions' => OperatorResource::collection(
                Operator::orderBy('name')->get()
            ),
            'productOptions' => ProductResource::collection(
                Product::orderBy('code')->where('is_inventory', true)->where('is_active', true)->get()
            ),
            'typeOptions' => Voucher::TYPE_MAPPINGS,
            'dcvendMemberTypeMappings' => Voucher::DCVEND_MEMBER_TYPE_MAPPINGS,
            'validDurationMappings' => Voucher::VALID_DURATION_MAPPINGS,
            'validUnitMappings' => Voucher::VALID_UNIT_MAPPINGS,
            'vendOptions' => VendResource::collection(
                Vend::with([
                    'customer:id,code,name,person_id,virtual_customer_code,virtual_customer_prefix,is_active,operator_id',
                ])
                    ->when($request->operator_id, function ($query, $search) {
                        $query->where('operator_id', $search);
                    })
                    ->has('customer')
                    ->where('is_active', true)
                    ->orderBy('code')
                    ->get()
            ),
            'voucherModeMappings' => Voucher::VOUCHER_MODE_MAPPINGS,
            'voucherPlatformMappings' => Voucher::VOUCHER_PLATFORM_MAPPINGS,
        ]);
    }

    public function delete(Request $request, $id)
    {
        $voucher = Voucher::find($id);

        if (! $voucher) {
            return response([
                'status_code' => 404,
                'message' => __('Voucher not found'),
            ], 404);
        }

        if ($voucher->is_dcvend) {
            $this->voucherService->syncDCVendVouchers($voucher, 'delete');
        }

        if ($voucher->voucherItems()->exists()) {
            $voucher->voucherItems()->each(function ($voucherItem) {
                $voucherItem->delete();
            });
        }

        if ($voucher->vends()->exists()) {
            $voucher->vends()->detach();
        }

        $voucher->delete();

        return redirect()->route('vouchers');
    }

    public function edit($id, Request $request)
    {
        $voucher = Voucher::with(['vends', 'voucherItems'])->find($id);

        return Inertia::render('Voucher/Edit', [
            'isUnique' => $voucher->is_batch_code ? false : true,
            'operatorOptions' => OperatorResource::collection(
                Operator::orderBy('name')->get()
            ),
            'productOptions' => ProductResource::collection(
                Product::orderBy('code')->where('is_inventory', true)->where('is_active', true)->get()
            ),
            'typeOptions' => Voucher::TYPE_MAPPINGS,
            'dcvendMemberTypeMappings' => Voucher::DCVEND_MEMBER_TYPE_MAPPINGS,
            'validDurationMappings' => Voucher::VALID_DURATION_MAPPINGS,
            'validUnitMappings' => Voucher::VALID_UNIT_MAPPINGS,
            'vendOptions' => VendResource::collection(
                Vend::with([
                    'customer:id,code,name,person_id,virtual_customer_code,virtual_customer_prefix,is_active,operator_id',
                ])
                    ->when($request->operator_id, function ($query, $search) {
                        $query->where('operator_id', $search);
                    })
                    ->has('customer')
                    ->where('is_active', true)
                    ->orderBy('code')
                    ->get()
            ),
            'voucher' => VoucherResource::make($voucher),
        ]);
    }

    public function exportExcelVoucherCodes(Request $request)
    {
        $voucher = Voucher::find($request->id);

        if ($voucher && $voucher->voucherItems()->exists()) {
            // Use cursor for memory-efficient iteration
            $query = VoucherItem::query()->where('voucher_id', $voucher->id);

            return (new FastExcel($this->exportWithCursor($query)))->download(
                $this->formatExportFilename('Voucher_Codes', 'xlsx'),
                function ($voucherItem) {
                    return [
                        'Code' => $voucherItem->code,
                        'Status' => ucfirst(Voucher::STATUS_MAPPINGS[$voucherItem->status] ?? ''),
                        'Redeemed At' => $voucherItem->redeemed_at ? Carbon::parse($voucherItem->redeemed_at)->toDateTimeString() : '',
                    ];
                }
            );
        }
    }

    public function getDCVends()
    {
        $vouchers = Voucher::where('is_dcvend', true)
            ->with('voucherItems')
            ->get();

        return VoucherCheckingApiResource::collection($vouchers);
    }

    public function getVoucherDetails(Request $request)
    {
        // return $request->all();
        $codes = $request->codes;
        $dcvendUserID = $request->dcvend_user_id ?? null;
        $vendCode = $request->vend_code;

        if (! $codes) {
            return [];
        }

        // Batch load all vouchers and voucher items at once
        $vouchers = Voucher::with('voucherItems')
            ->whereIn('code', $codes)
            ->get()
            ->keyBy('code');

        $voucherItems = VoucherItem::with('voucher')
            ->whereIn('code', $codes)
            ->get()
            ->keyBy('code');

        $results = [];
        foreach ($codes as $codeIndex => $code) {
            $voucher = $vouchers->get($code) ?? $voucherItems->get($code);

            if ($voucher) {
                $results[$codeIndex] = VoucherCheckingApiResource::make($voucher, $vendCode, $dcvendUserID);
            }
        }

        return $results;
    }

    public function search(Request $request)
    {
        $code = $request->code;
        $codeArr = [];
        $dcvendUserID = $request->dcvend_user_id ?? null;
        $vendCode = $request->vend_code;
        $vend = Vend::bareCode($vendCode)->first();

        if (! $code || ! $vend) {
            return response([
                'status_code' => 400,
                'message' => 'Parameters missing or invalid machine',
            ], 400);
        }

        if (is_array($code)) {
            $codeArr = $code;
        } else {
            if ($code == 'freecornetto') {
                return response([
                    'status_code' => 200,
                    'message' => 'Voucher successfully redeemed',
                    'voucher' => [
                        'id' => 30,
                        'code' => 'freecornetto',
                        'type' => 'item',
                        'channels' => ['14', '15', '16', '22'],
                        'date_from' => Carbon::today()->subDays(5)->format('Y-m-d'),
                        'date_to' => Carbon::today()->addDays(1)->format('Y-m-d'),
                        'name' => 'Free Cornetto with order over $10',
                        'desc' => '',
                        'status' => 'active',
                        'min_value' => 1000,
                        'max_promo_value' => null,
                        'qty' => 1,
                        'value' => null,
                        'matrix' => [],
                    ],
                ], 200);
            }

            $codeArr = [$code];
        }

        if (count($codeArr) === 1) {
            $isSameCode = false;

            // Combined query: check both Voucher and VoucherItem in one go
            $voucher = Voucher::with(['vends', 'voucherItems'])
                ->whereIn('code', $codeArr)
                ->first();

            if (! $voucher) {
                $voucher = VoucherItem::with(['voucher.vends', 'voucher'])
                    ->whereIn('code', $codeArr)
                    ->first();
                $isSameCode = false;
            } else {
                $isSameCode = true;
            }

            if (! $voucher) {
                return response([
                    'status_code' => 400,
                    'message' => 'Voucher not found',
                ], 400);
            }

            // Check operator match
            // dd($voucher->operator_id, $vend->operator_id, $vend->customer->operator_id);
            $voucherOperatorId = $isSameCode ? $voucher->operator_id : ($voucher->voucher->operator_id ?? null);
            if ($voucherOperatorId && $voucherOperatorId != $vend->operator_id) {
                return response([
                    'status_code' => 400,
                    'message' => 'Voucher not valid for this machine (operator mismatch)',
                ], 400);
            }

            // Check vend-machine restriction
            $allowedVends = $isSameCode
                ? $voucher->vends
                : ($voucher->voucher->vends ?? collect());

            if ($allowedVends->isNotEmpty()) {
                $isAllowedVend = $allowedVends->contains(function ($allowedVend) use ($vend) {
                    return $allowedVend->id == $vend->id;
                });

                if (! $isAllowedVend) {
                    return response([
                        'status_code' => 400,
                        'message' => 'Voucher not valid for this machine (machine mismatch)',
                    ], 400);
                }
            }

            $resource = new VoucherCheckingApiResource($voucher, $vendCode, $dcvendUserID);
            $data = $resource->toArray($request);

            $status = $voucher->status ?? ($voucher->voucher->status ?? null);

            if ($status == Voucher::STATUS_ACTIVE) {
                return response([
                    'status_code' => 200,
                    'message' => 'Voucher successfully redeemed',
                    'voucher' => $data,
                ], 200);
            }

            if ($status == Voucher::STATUS_REDEEMED) {
                return response([
                    'status_code' => 400,
                    'message' => 'Voucher already redeemed',
                    'voucher' => $data,
                ], 400);
            }

            if ($status == Voucher::STATUS_EXPIRED) {
                return response([
                    'status_code' => 400,
                    'message' => 'Voucher expired',
                    'voucher' => $data,
                ], 400);
            }
        } else {
            $vouchers = Voucher::with(['vends', 'voucherItems'])
                ->whereIn('code', $codeArr)
                ->get();
            $voucherItems = VoucherItem::with(['voucher.vends', 'voucher'])
                ->whereIn('code', $codeArr)
                ->get();

            $merged = collect()->merge($vouchers)->merge($voucherItems);

            $resources = $merged
                ->filter(function ($voucher) use ($vend) {
                    $operatorId = $voucher->operator_id ?? ($voucher->voucher->operator_id ?? null);
                    $vendList = $voucher->vends ?? ($voucher->voucher->vends ?? collect());

                    // Operator check
                    if ($operatorId && $operatorId != $vend->operator_id) {
                        return false;
                    }

                    // Vend-machine check
                    if ($vendList->isNotEmpty()) {
                        return $vendList->contains(function ($v) use ($vend) {
                            return $v->id == $vend->id;
                        });
                    }

                    return true;
                })
                ->map(function ($voucher) use ($vendCode, $dcvendUserID, $request) {
                    return (new VoucherCheckingApiResource($voucher, $vendCode, $dcvendUserID))->toArray($request);
                });

            $hasInvalid = $resources->contains(function ($voucher) {
                return in_array($voucher['status'], ['redeemed', 'expired']);
            });

            $hasEmptyChannels = $resources->contains(function ($voucher) {
                return empty($voucher['channels']);
            });

            if ($hasEmptyChannels) {
                return response([
                    'status_code' => 400,
                    'message' => 'Some products not available for this machine, please try at other machine',
                ], 400);
            }

            if ($hasInvalid) {
                return response([
                    'status_code' => 400,
                    'message' => 'Voucher already expired or redeemed',
                    'vouchers' => $resources,
                ], 400);
            }

            if ($resources->isNotEmpty()) {
                return response([
                    'status_code' => 200,
                    'message' => 'Vouchers successfully redeemed',
                    'vouchers' => $resources,
                ], 200);
            }
        }
    }

    public function store(Request $request)
    {
        $request->merge([
            'product_json' => $request->products ? $request->products : null,
            'is_dcvend' => $request->is_dcvend == 'true' ? true : false,
            'is_random_channel_sequence' => $request->boolean('is_random_channel_sequence'),
            'is_recurring' => $request->is_recurring == 'true' ? true : false,
            'min_value' => $request->min_value ? $request->min_value : null,
            'max_promo_value' => $request->max_promo_value ? $request->max_promo_value : null,
        ]);

        if ($request->is_batch_code) {
            $validatedRequest = $request->validate([
                'code' => ['nullable', 'string', 'max:255', function ($attribute, $value, $fail) {
                    // 6 letters or digits can read as a Cash Back code (CashBackCode, Brian 2026-12-11): the board asks Cash Back first.
                    if (\App\Services\CashBack\CashBackCode::isVoucherClash((string) $value)) {
                        $fail(__('6 letters or digits are kept for Cash Back codes. Use 5, or 7 or more.'));
                    }
                }],
                'date_from' => 'required|date',
                'date_to' => 'required|date',
                'dcvend_member_type' => 'nullable|string|max:255',
                'dcvend_qty_per_member' => 'nullable|integer',
                'desc' => 'nullable|string|max:255',
                'is_batch_code' => 'nullable|boolean',
                'is_dcvend' => 'nullable',
                'is_recurring' => 'nullable',
                'max_promo_value' => 'nullable|numeric',
                'max_redemption_count' => 'nullable|integer',
                'min_value' => 'nullable|numeric',
                'name' => 'required|string|max:255',
                'operator_id' => 'nullable',
                'product_json' => 'nullable',
                'qty' => 'required|integer|min:1',
                'response_json' => 'nullable|json',
                'type' => 'required|string|max:255',
                'valid_duration' => 'nullable|integer',
                'valid_unit' => 'nullable|string|max:255',
                'value' => 'nullable|numeric|min:0',
                'vends' => 'nullable|array',
            ]);
        } else {
            $validatedRequest = $request->validate([
                'code' => ['required', 'string', 'max:255', 'unique:App\Models\Voucher,code', function ($attribute, $value, $fail) {
                    // 6 letters or digits can read as a Cash Back code (CashBackCode, Brian 2026-12-11): the board asks Cash Back first.
                    if (\App\Services\CashBack\CashBackCode::isVoucherClash((string) $value)) {
                        $fail(__('6 letters or digits are kept for Cash Back codes. Use 5, or 7 or more.'));
                    }
                }],
                'date_from' => 'required|date',
                'date_to' => 'required|date',
                'dcvend_member_type' => 'nullable|string|max:255',
                'dcvend_qty_per_member' => 'nullable|integer',
                'desc' => 'nullable|string|max:255',
                'is_batch_code' => 'nullable|boolean',
                'is_random_channel_sequence' => 'nullable|boolean',
                'is_dcvend' => 'nullable',
                'is_recurring' => 'nullable',
                'max_promo_value' => 'nullable|numeric',
                'max_redemption_count' => 'nullable|integer',
                'min_value' => 'nullable|numeric',
                'name' => 'required|string|max:255',
                'operator_id' => 'nullable',
                'product_json' => 'nullable',
                'qty' => 'required|integer|min:1',
                'response_json' => 'nullable|json',
                'type' => 'required|string|max:255',
                'valid_duration' => 'nullable|integer',
                'valid_unit' => 'nullable|string|max:255',
                'value' => 'nullable|numeric|min:0',
                'vends' => 'nullable|array',
            ]);
        }

        // dd($validatedRequest, $request->all());

        $voucher = Voucher::create($validatedRequest);

        $this->voucherService->syncVoucherItems($voucher);

        if ($request->vends) {
            $voucher->vends()->sync($request->vends);
        }

        if ($voucher->is_dcvend) {
            $this->voucherService->syncDCVendVouchers($voucher, 'create');
        }

        return redirect()->route('vouchers');
    }

    public function update(Request $request, $id)
    {
        $voucher = Voucher::find($id);

        if (! $voucher) {
            return response([
                'status_code' => 404,
                'message' => __('Voucher not found'),
            ], 404);
        }

        $request->merge([
            'is_dcvend' => $request->is_dcvend == 'true' ? true : false,
            'is_random_channel_sequence' => $request->boolean('is_random_channel_sequence'),
            'is_recurring' => $request->is_recurring == 'true' ? true : false,
        ]);

        $validatedRequest = $request->validate([
            'dcvend_member_type' => 'nullable|string|max:255',
            'dcvend_qty_per_member' => 'nullable|integer',
            'desc' => 'nullable|string|max:255',
            'is_random_channel_sequence' => 'nullable|boolean',
            'name' => 'required|string|max:255',
            'qty' => 'required|integer|min:1',
            'response_json' => 'nullable|json',
        ]);

        $voucher->update($validatedRequest);

        // $this->voucherService->syncVoucherItems($voucher);

        return redirect()->route('vouchers.edit', ['id' => $voucher->id])->with('success', __('Voucher updated successfully'));
    }
}
