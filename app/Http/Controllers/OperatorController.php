<?php

namespace App\Http\Controllers;

use App\Http\Resources\CountryResource;
use App\Http\Resources\DeliveryPlatformResource;
use App\Http\Resources\OperatorResource;
use App\Http\Resources\PaymentGatewayResource;
use App\Http\Resources\ProductResource;
use App\Http\Resources\UserResource;
use App\Http\Resources\VendResource;
use App\Jobs\Vend\PushPaymentMenu;
use App\Models\AlertEmailItem;
use App\Models\CashBackCampaign;
use App\Models\Country;
use App\Models\Customer;
use App\Models\DeliveryPlatform;
use App\Models\DeliveryPlatformOperator;
use App\Models\Operator;
use App\Models\OperatorPaymentGateway;
use App\Models\OperatorVend;
use App\Models\PaymentGateway;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Scopes\OperatorActiveScope;
use App\Models\Scopes\ProductAccessProductScope;
use App\Models\Setting;
use App\Models\User;
use App\Models\Vend;
use App\Services\CashBack\CashBackProgram;
use App\Services\Freezer\FreezerPasscodes;
use App\Services\Payment\OperatorPaymentMenu;
use App\Services\Vend\MachineNudgePacer;
use App\Support\OperatorScope;
use App\Support\ProductAccess;
use App\Support\ProductOwners;
use App\Support\SiteSearch;
use App\Support\VendCode;
use App\Traits\HasFilter;
use DateTimeZone;
use DB;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Intervention\Image\Encoders\AutoEncoder;
use Intervention\Image\Laravel\Facades\Image;

class OperatorController extends Controller
{
    use HasFilter;

    public function __construct()
    {
        $this->middleware(['permission:read operators']);
        $this->middleware(['permission:create operators'])->only(['create', 'store']);
        $this->middleware(['permission:admin-access operators'])->only(['toggleActivateDeactivate']);
    }

    public function index(Request $request)
    {
        $timezones = DateTimeZone::listIdentifiers();
        $numberPerPage = $request->numberPerPage ? $request->numberPerPage : 100;
        $sortKey = $request->sortKey ? $request->sortKey : 'name';
        $sortBy = $request->sortBy ? $request->sortBy : true;

        $authUser = auth()->user();
        $authOperatorId = $authUser->operator_id;
        $isOperatorRestricted = $authOperatorId && $authOperatorId != 1;

        // Status filter: 'active' (default) | 'inactive' | 'all'
        $status = $request->status ?: 'active';

        return Inertia::render('Operator/Index', [
            // 'countries' => CountryResource::collection(Country::orderBy('sequence')->orderBy('name')->get()),
            // 'deliveryPlatformOperatorTypes' => [
            //     DeliveryPlatformOperator::TYPE_SANDBOX,
            //     DeliveryPlatformOperator::TYPE_PRODUCTION
            // ],
            'operators' => OperatorResource::collection(
                // Bypass only the active scope so we can surface inactive/all rows
                // when requested; keep OperatorFilterScope (per-operator restriction).
                Operator::withoutGlobalScope(OperatorActiveScope::class)
                    ->with([
                        'address:id,postcode',
                        // 'deliveryPlatformOperators.deliveryPlatform',
                        'country:id,name,code,currency_name,currency_symbol',
                        'vends:id,code,code_prefix,customer_id,is_active',
                        'vends.customer:id,code,name,person_id,virtual_customer_code,virtual_customer_prefix',
                    ])
                    ->when($status === 'active', function ($query) {
                        $query->where('is_active', true);
                    })
                    ->when($status === 'inactive', function ($query) {
                        $query->where('is_active', false);
                    })
                    ->when($request->name, function ($query, $search) {
                        $query->where('name', 'LIKE', "%{$search}%");
                    })
                    ->when($isOperatorRestricted, function ($query) use ($authOperatorId) {
                        $query->where('id', $authOperatorId);
                    })
                    ->when($sortKey, function ($query, $search) use ($sortBy) {
                        $query->orderBy($search, filter_var($sortBy, FILTER_VALIDATE_BOOLEAN) ? 'asc' : 'desc');
                    })
                    ->paginate($numberPerPage === 'All' ? 10000 : $numberPerPage)
                    ->withQueryString()
            ),
            'status' => $status,
            // 'operatorPaymentGatewayTypes' => [
            //     OperatorPaymentGateway::TYPE_SANDBOX,
            //     OperatorPaymentGateway::TYPE_PRODUCTION
            // ],
            // 'timezones' => $timezones,
            // 'countryDeliveryPlatforms' =>
            //     DeliveryPlatformResource::collection(
            //         DeliveryPlatform::with(['country'])
            //         ->when($request->country_id, function($query, $search) {
            //             $query->where('country_id', $search);
            //         })
            //         ->orderBy('name')
            //         ->get()
            //     )
            // ,
            // 'countryPaymentGateways' =>
            //     PaymentGatewayResource::collection(
            //         PaymentGateway::with(['country'])
            //         ->when($request->country_id, function($query, $search) {
            //             $query->where('country_id', $search);
            //         })
            //         ->orderBy('name')
            //         ->get()
            //     )
            // ,
            // 'unbindedVends' => fn () =>
            //     VendResource::collection(
            //         Vend::with([
            //             'customer:id,code,name'
            //         ])->whereNotIn('id', function($query) use ($request) {
            //             $query->select('vend_id')

            //                 ->where('operator_id', $request->operator_id);
            //         })
            //         ->orderBy('code')
            //         ->get()
            //     )
            // ,
            // 'operator' => fn() => OperatorResource::make(
            //     Operator::with([
            //         'address',
            //         'address.country',
            //         'country',
            //         'deliveryPlatformOperators.deliveryPlatform',
            //         'operatorPaymentGateways.paymentGateway',
            //         'vends',
            //         'vends.customer',
            //     ])
            //     ->when($request->name, function($query, $search) {
            //         $query->where('name', 'LIKE', "%{$search}%");
            //     })
            //     ->when($request->id, function($query, $search) {
            //         $query->where('id', $search);
            //     })
            //     ->first()
            // )
        ]);
    }

    public function create(Request $request)
    {
        $timezones = DateTimeZone::listIdentifiers();

        return Inertia::render('Operator/Create', [
            'countries' => CountryResource::collection(
                Country::query()
                    ->orderBy('sequence')
                    ->orderBy('name')
                    ->get()
            ),
            'timezones' => $timezones,
        ]);
    }

    public function edit(Request $request, $id)
    {
        $authUser = auth()->user();
        if ($authUser->operator_id && $authUser->operator_id != 1 && $authUser->operator_id != $id) {
            abort(403);
        }

        $request->merge(['is_active_vend' => isset($request->is_active_vend) ? $request->is_active_vend : 'true']);

        $operator = Operator::withoutGlobalScope(OperatorActiveScope::class)
            ->with([
                // withoutGlobalScope: see UserController@edit. A truncated bound
                // list here would be sync()ed back and would shrink the CEILING for
                // every user under this operator.
                'accessProducts' => fn ($query) => $query
                    ->withoutGlobalScope(ProductAccessProductScope::class)
                    ->select('products.id', 'products.code', 'products.name'),
                'address',
                'address.country',
                'country',
                'vends' => function ($query) use ($request) {
                    $query
                        ->when($request->is_active_vend, function ($query, $search) {
                            if ($search != 'all') {
                                $query->where('is_active', filter_var($search, FILTER_VALIDATE_BOOLEAN));
                            }
                        })
                        ->when($request->vend_code, function ($query, $search) {
                            VendCode::whereSearch($query, (string) $search, contains: true);
                        });
                    $query->select('id', 'code', 'code_prefix', 'name', 'customer_id', 'operator_id');
                },
                'vends.customer' => function ($query) use ($request) {
                    $query
                        ->when($request->prefix_code, function ($query, $search) {
                            $query->where(function ($query) use ($search) {
                                $query->where('virtual_customer_prefix', 'LIKE', '%'.$search.'%')
                                    ->orWhere('virtual_customer_code', 'LIKE', '%'.$search.'%');
                            });
                        })
                        ->when($request->name, function ($query, $search) {
                            SiteSearch::for($search)->applyTo($query);
                        });
                    $query->select('id', 'code', 'name', 'virtual_customer_code', 'virtual_customer_prefix', 'operator_id', 'person_id', 'is_active');
                },
                'deliveryPlatformOperators.deliveryPlatform',
                'operatorCallbacks',
                'operatorPaymentGateways.paymentGateway',
                'logo',
            ])
            ->find($id);
        $timezones = DateTimeZone::listIdentifiers();
        $setting = Setting::query()->first();
        $logoOverrideOperatorIds = collect($setting?->allow_overwrite_logo_operator_ids_array ?? [])
            ->map(fn ($value) => (int) $value)
            ->filter()
            ->unique()
            ->values()
            ->all();
        $operatorCanOverrideLogo = $operator ? in_array($operator->id, $logoOverrideOperatorIds, true) : false;

        return Inertia::render('Operator/Edit', [
            'countries' => CountryResource::collection(
                Country::query()
                    ->orderBy('sequence')
                    ->orderBy('name')
                    ->get()
            ),
            'countryDeliveryPlatforms' => DeliveryPlatformResource::collection(
                DeliveryPlatform::with(['country'])
                    ->when($request->country_id, function ($query, $search) {
                        $query->where('country_id', $search);
                    })
                    ->orderBy('name')
                    ->get()
            ),
            'countryPaymentGateways' => PaymentGatewayResource::collection(
                PaymentGateway::with(['country'])
                    ->orderBy('name')
                    ->get()
            ),
            'deliveryPlatformOperatorTypes' => [
                DeliveryPlatformOperator::TYPE_SANDBOX,
                DeliveryPlatformOperator::TYPE_PRODUCTION,
            ],
            'emailUserOptions' => UserResource::collection(
                User::query()
                    ->select('id', 'name', 'email', 'operator_id', 'is_active')
                    ->where('is_active', true)
                    ->where(function ($query) {
                        $operatorId = auth()->user()->operator_id;
                        $isHappyIce = $operatorId == 1;
                        if (! $isHappyIce && $operatorId) {
                            // Include users from current operator OR superuser group (operator_id = 1)
                            $query->where(function ($q) use ($operatorId) {
                                $q->whereHas('operator', function ($oq) use ($operatorId) {
                                    $oq->where('id', $operatorId);
                                })
                                    ->orWhere('operator_id', 1);
                            });
                        }
                        // If superuser, show all active users by default
                    })
                    ->orderBy('name')
                    ->get()
                    ->map(function ($user) {
                        $user->email = $user->email ?: 'no email';

                        return $user;
                    })
            ),
            'operatorPaymentGatewayTypes' => [
                OperatorPaymentGateway::TYPE_SANDBOX,
                OperatorPaymentGateway::TYPE_PRODUCTION,
            ],
            'operator' => OperatorResource::make(
                $operator
            ),
            'operatorCanOverrideLogo' => $operatorCanOverrideLogo,
            'cashBack' => fn () => $operator && $request->user()->can('read cash-backs') ? $this->cashBackState($operator) : null,
            'hasSmartFreezer' => $operator !== null && app(FreezerPasscodes::class)->operatorHasFreezer((int) $operator->id),
            'paymentMenus' => fn () => $operator ? app(OperatorPaymentMenu::class)->tableFor($operator) : [],
            'paymentMenuMachines' => fn () => $operator ? app(OperatorPaymentMenu::class)->machinesFor($operator) : [],
            'machineQrOff' => fn () => $operator ? app(OperatorPaymentMenu::class)->machineQrOff((int) $operator->id) : false,
            'machineControls' => fn () => $operator ? app(OperatorPaymentMenu::class)->machineControls((int) $operator->id) : ['hid' => null, 'cart_limit' => null],
            'machineControlsMinApk' => (int) config('payment.machine_controls_min_vending_apk', 334),
            'timezones' => $timezones,
            // withoutGlobalScope(ProductAccessProductScope): an admin who is
            // themselves product-restricted must still be able to grant the
            // full range here. Operator ownership scoping stays on.
            'unbindedProducts' => fn () => ProductResource::collection(
                Product::withoutGlobalScope(ProductAccessProductScope::class)
                    ->whereIn('products.operator_id', app(ProductOwners::class)->of((int) $id))
                    ->where('is_active', true)
                    ->orderBy('code')
                    ->get(['id', 'code', 'name'])
            ),
            'type' => 'update',
        ]);
    }

    public function deleteDeliveryPlatformOperator($id)
    {
        $deliveryPlatformOperator = DeliveryPlatformOperator::findOrFail($id);
        $operatorId = $deliveryPlatformOperator->operator_id;

        $deliveryPlatformOperator->delete();

        return redirect()->route('operators.edit', [$operatorId]);
    }

    public function deleteOperatorPaymentGateway($id)
    {
        $operatorPaymentGateway = OperatorPaymentGateway::findOrFail($id);
        $operatorId = $operatorPaymentGateway->operator_id;

        $operatorPaymentGateway->delete();

        return redirect()->route('operators.edit', [$operatorId]);
    }

    public function deleteOperatorVend($id)
    {
        $operatorVend = OperatorVend::findOrFail($id);
        $operatorId = $operatorVend->operator_id;

        $operatorVend->delete();

        return redirect()->route('operators.edit', [$operatorId]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'country_id' => 'required',
            'name' => 'required',
            'timezone' => 'required',
            'bank_account_no' => ['nullable', 'string', 'max:30'],
            'bank_account_name' => ['nullable', 'string', 'max:120'],
            'email_recipients' => ['nullable', 'array'],
            'email_recipients.*.email' => ['required', 'email'],
            'email_recipients.*.label' => ['nullable', 'string', 'max:255'],
        ]);

        if (! $request->has('gst_vat_rate') or $request->gst_vat_rate == null) {
            $request->merge(['gst_vat_rate' => 0]);
        }
        $operator = Operator::create(
            collect($request->all())->except('email_recipients')->toArray()
        );

        // Save recipients into json column
        $operator->email_recipients_json = collect($request->input('email_recipients', []))
            ->map(fn ($r) => [
                'email' => strtolower(trim($r['email'] ?? '')),
                'label' => trim($r['label'] ?? ''),
            ])
            ->filter(fn ($r) => ! empty($r['email']))
            ->unique('email')
            ->values()
            ->all();
        $operator->save();

        // after $operator->save();
        $customEmails = collect($operator->email_recipients_json['customs'] ?? [])->pluck('email');
        $userEmails = User::whereIn('id', $operator->email_recipients_json['user_ids'] ?? [])
            ->whereNotNull('email')
            ->pluck('email');
        // dd($userEmails);
        $this->syncAlertEmailItemsGeneric($operator, $userEmails->merge($customEmails));

        // return redirect()->route('operators');
        return redirect()->route('operators.edit', [$operator->id]);
    }

    public function storeDeliveryPlatformOperator(Request $request, $operatorId)
    {
        $operator = Operator::findOrFail($operatorId);
        $operator->deliveryPlatformOperators()->create($request->all());

        return redirect()->route('operators.edit', [$operatorId]);
    }

    /**
     * Operator → Edit → Machine payment menu: switch one payment option on or off for the operator's machines
     * (OperatorPaymentMenu). Saves at once and answers the refreshed table.
     */
    public function setPaymentMethod(Request $request, $operatorId, OperatorPaymentMenu $menu)
    {
        $authUser = auth()->user();
        if ($authUser->operator_id && $authUser->operator_id != 1 && $authUser->operator_id != $operatorId) {
            abort(403);
        }

        $validated = $request->validate([
            'payment_method_id' => ['required', 'integer', 'exists:payment_methods,id'],
            'is_shown' => ['required', 'boolean'],
        ]);

        $operator = Operator::withoutGlobalScope(OperatorActiveScope::class)->findOrFail($operatorId);
        $menu->set($operator, PaymentMethod::findOrFail($validated['payment_method_id']), (bool) $validated['is_shown'], $authUser->id);

        return response()->json([
            'paymentMenus' => $menu->tableFor($operator),
            'paymentMenuMachines' => $menu->machinesFor($operator),
        ]);
    }

    /**
     * Operator → Edit → Machine Payment Menu: QR off (or back on) for all of the operator's machines (Brian,
     * 2026-12-15: Enterprise Singapore is HID card only). Saved at once, apart from the operator form.
     */
    public function setMachineQrOff(Request $request, $operatorId, OperatorPaymentMenu $menu)
    {
        $operator = $this->paymentMenuOperator($operatorId);
        $validated = $request->validate(['off' => ['required', 'boolean']]);
        $menu->setMachineQrOff($operator, (bool) $validated['off']);

        return response()->json([
            'machineQrOff' => $menu->machineQrOff((int) $operator->id),
            'paymentMenuMachines' => $menu->machinesFor($operator),
        ]);
    }

    /**
     * Operator → Edit → Machine Payment Menu: HID card payment and items per purchase for all of the operator's machines
     * (Brian, 2026-12-15). Applied by big board 334+; a machine below it keeps its own Setting page tick-boxes.
     */
    public function setMachineControls(Request $request, $operatorId, OperatorPaymentMenu $menu)
    {
        $operator = $this->paymentMenuOperator($operatorId);
        $validated = $request->validate([
            'hid' => ['nullable', 'in:'.OperatorPaymentMenu::HID_ON.','.OperatorPaymentMenu::HID_OFF],
            'cart_limit' => ['nullable', 'integer', 'min:0', 'max:'.OperatorPaymentMenu::CART_LIMIT_MAX],
        ]);
        $menu->setMachineControls(
            $operator,
            $validated['hid'] ?? null,
            isset($validated['cart_limit']) ? (int) $validated['cart_limit'] : null,
        );

        return response()->json([
            'machineControls' => $menu->machineControls((int) $operator->id),
            'paymentMenuMachines' => $menu->machinesFor($operator),
        ]);
    }

    /** Operator → Edit → Machine Payment Menu: whether each machine already holds the current menu (polled after a save). */
    public function paymentMenuMachines($operatorId, OperatorPaymentMenu $menu)
    {
        $operator = $this->paymentMenuOperator($operatorId);

        return response()->json(['paymentMenuMachines' => $menu->machinesFor($operator)]);
    }

    /** "Send to machines again": the same push a save queues, for a machine that was offline at the time. */
    public function pushPaymentMenu($operatorId, OperatorPaymentMenu $menu)
    {
        $operator = $this->paymentMenuOperator($operatorId);
        PushPaymentMenu::schedule($operator->id);

        return response()->json(['paymentMenuMachines' => $menu->machinesFor($operator)]);
    }

    /** Operator → Edit → Freezer Passcode: the codes and what each freezer holds (polled after a save). */
    public function freezerPasscode($operatorId, FreezerPasscodes $passcodes)
    {
        $operator = $this->paymentMenuOperator($operatorId);
        abort_unless($passcodes->operatorHasFreezer((int) $operator->id), 404);

        return response()->json(['freezerPasscode' => $passcodes->forOperator($operator->id)])
            ->header('Cache-Control', 'no-store');
    }

    /** A new code saves at once, away from the operator form, so no other screen's save can overwrite it. */
    public function setFreezerPasscode(Request $request, $operatorId, FreezerPasscodes $passcodes)
    {
        $operator = $this->paymentMenuOperator($operatorId);
        $validated = $request->validate(['code' => ['required', 'string']]);
        $passcodes->set($operator, $validated['code'], $request->user());

        return response()->json(['freezerPasscode' => $passcodes->forOperator($operator->id)])
            ->header('Cache-Control', 'no-store');
    }

    /**
     * Cash Back on / off for one operator (Brian, 2026-12-12: "control based on operator"), saved at once, apart from
     * the operator form. Its machines that can run Cash Back re-read their settings, paced, so they start or stop.
     */
    public function setCashBack(Request $request, $operatorId, MachineNudgePacer $pacer)
    {
        $operator = $this->paymentMenuOperator($operatorId);
        $validated = $request->validate(['enabled' => ['required', 'boolean']]);
        $operator->forceFill(['is_cash_back_enabled' => (bool) $validated['enabled']])->save();

        $pacer->schedule($this->cashBackVends($operator)->filter(fn (Vend $v) => CashBackProgram::boardReason($v) === null)->pluck('id'),
            MachineNudgePacer::CASH_BACK);

        return response()->json(['cashBack' => $this->cashBackState($operator->fresh())])->header('Cache-Control', 'no-store');
    }

    /** @return array{enabled: bool, machines: int, ready: int, has_settings: bool} */
    private function cashBackState(Operator $operator): array
    {
        $vends = $this->cashBackVends($operator);
        $enabled = (bool) $operator->is_cash_back_enabled;
        $parentId = Operator::withoutGlobalScopes()->where('code', OperatorScope::PARENT_CODE)->value('id');

        return [
            'enabled' => $enabled,
            'machines' => $vends->count(),
            'ready' => $vends->filter(fn (Vend $v) => CashBackProgram::boardReason($v) === null)->count(),
            // Settings it would run on: its own, else HIPL's for an HIPL-group member.
            'has_settings' => CashBackCampaign::query()->where('operator_id', $operator->id)->exists()
                || ($parentId && in_array((int) $operator->id, OperatorScope::groupOf((int) $parentId), true)
                    && CashBackCampaign::query()->where('operator_id', $parentId)->exists()),
        ];
    }

    private function cashBackVends(Operator $operator)
    {
        return Vend::withoutGlobalScopes()->where('operator_id', $operator->id)->where('is_active', 1)
            ->whereIn('machine_type', [Vend::MACHINE_TYPE_VENDING_MACHINE, Vend::MACHINE_TYPE_SMART_FREEZER])
            ->get(['id', 'code', 'machine_type', 'is_active', 'apk_version_code', 'apk_ver_json', 'apk_checked_in_at', 'operator_id']);
    }

    private function paymentMenuOperator($operatorId): Operator
    {
        $authUser = auth()->user();
        if ($authUser->operator_id && $authUser->operator_id != 1 && $authUser->operator_id != $operatorId) {
            abort(403);
        }

        return Operator::withoutGlobalScope(OperatorActiveScope::class)->findOrFail($operatorId);
    }

    public function storeOperatorPaymentGateway(Request $request, $operatorId)
    {
        // dd($request->all());
        $operator = Operator::findOrFail($operatorId);
        $operator->operatorPaymentGateways()->create($request->all());

        return redirect()->route('operators.edit', [$operatorId]);
    }

    public function update(Request $request, $operatorId)
    {
        $authUser = auth()->user();
        if ($authUser->operator_id && $authUser->operator_id != 1 && $authUser->operator_id != $operatorId) {
            abort(403);
        }

        $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'bank_account_no' => ['nullable', 'string', 'max:30'],
            'bank_account_name' => ['nullable', 'string', 'max:120'],
            'email_user_ids' => ['nullable', 'array'],
            'email_user_ids.*' => ['integer', 'exists:users,id'],
            'email_customs' => ['nullable', 'array'],
            'email_customs.*.email' => ['required', 'email'],
            'email_customs.*.label' => ['nullable', 'string', 'max:255'],
            'transaction_callback_url' => ['nullable', 'url', 'max:255'],
            'alert_callback_url' => ['nullable', 'url', 'max:255'],
            'product_access_mode' => ['nullable', 'in:all,list'],
            'access_product_ids' => ['nullable', 'array'],
            'access_product_ids.*' => ['integer'],
            // "Transaction Access From": blank = all history. No min/max bound -
            // an operator's date is the ceiling, answerable to nobody above it.
            'transaction_access_from' => ['nullable', 'date'],
        ]);

        if ($request->hasFile('logo')) {
            $request->validate([
                'logo' => ['image', 'max:400'],
            ]);
        }

        // Bypass active scope so an already-deactivated operator can be re-activated.
        $operator = Operator::withoutGlobalScope(OperatorActiveScope::class)->findOrFail($operatorId);
        $operator->load('logo');

        if ($request->boolean('logo_remove')) {
            $this->deleteOperatorLogo($operator);
        }

        if ($request->hasFile('logo')) {
            $this->deleteOperatorLogo($operator);

            $uploadedLogo = $request->file('logo');
            $image = Image::read($uploadedLogo)
                ->scaleDown(400, 400, fn ($constraint) => $constraint->upsize());

            $extension = $uploadedLogo->getClientOriginalExtension() ?: 'png';
            $filename = Str::uuid().'.'.strtolower($extension);
            $relativePath = 'sys/operators/logos/'.$filename;

            $disk = $this->logoStorageDisk();
            Storage::disk($disk)->put(
                $relativePath,
                (string) $image->encode(new AutoEncoder),
                ['visibility' => 'public']
            );

            $publicUrl = Storage::disk($disk)->url($relativePath);

            $operator->logo()->updateOrCreate(
                ['type' => Operator::LOGO_ATTACHMENT_TYPE],
                [
                    'local_url' => $relativePath,
                    'full_url' => $publicUrl,
                    'is_active' => true,
                ]
            );
        }

        // Update the rest of the fields
        // access_products / access_product_ids are the "Access Product(s)"
        // relation, NOT columns - leaving them in would make update() try to
        // mass-assign a non-column. product_access_mode IS a column and is set
        // explicitly below after validation.
        $payload = collect($request->all())
            ->except(['email_user_ids', 'email_customs', 'logo', 'logo_remove', 'transaction_callback_url', 'alert_callback_url', 'is_active', 'deactivated_at', 'access_products', 'access_product_ids', 'product_access_mode', 'manage_product_access', 'transaction_access_from'])
            ->toArray();
        $operator->update($payload);

        // "Access Product(s)" — the hard ceiling for every user under this
        // operator.
        //
        // GUARDED on an explicit marker that ONLY Operator/Edit.vue sends.
        //
        // /operators/{id}/update is shared with Operator/Form.vue (the modal on the
        // operators list, which does useForm(props.operator) - spreading the whole
        // OperatorResource row) and DeliveryPlatformOrder/Edit.vue. Because the
        // resource now emits product_access_mode, no resource-derived field can
        // tell the screens apart. An unguarded sync([]) here destroys the CEILING
        // for every user under the operator.
        if ($request->boolean('manage_product_access')) {
            $postedProductIds = collect($request->input('access_product_ids', []))
                ->map(fn ($id) => (int) $id)
                ->filter()
                ->unique();

            // Rows already bound are kept; only NEW ids are clamped to products
            // this operator actually OWNS. Proving a posted id merely exists is
            // not enough - otherwise a hand-rolled POST could seed operator X's
            // ceiling with operator Y's product ids, and those ids are handed to
            // every user under X as a live WHERE predicate. Clamping additions
            // only means a grant that predates a product changing operator is not
            // silently dropped just because someone opened the page.
            $existingProductIds = DB::table('operator_product')
                ->where('operator_id', $operator->id)
                ->pluck('product_id')
                ->map(fn ($id) => (int) $id);

            $grantableProductIds = Product::withoutGlobalScopes()
                ->whereIn('operator_id', app(ProductOwners::class)->of((int) $operator->id))
                ->pluck('id')
                ->map(fn ($id) => (int) $id);

            $accessProductIds = $postedProductIds->filter(
                fn ($id) => $existingProductIds->contains($id) || $grantableProductIds->contains($id)
            );

            // See UserController@update: sync() deletes anything not posted, and
            // edit() loads the bound list through OperatorProductFilterScope, so
            // a row the screen could not show must be re-added or it is silently
            // dropped. Losing one here SHRINKS the ceiling for every user under
            // this operator.
            $visibleToEditor = $operator->accessProducts()
                ->withoutGlobalScope(ProductAccessProductScope::class)
                ->pluck('products.id')
                ->map(fn ($id) => (int) $id);

            $operator->accessProducts()->sync(
                $accessProductIds->merge($existingProductIds->diff($visibleToEditor))
                    ->unique()
                    ->values()
                    ->all()
            );

            $operator->product_access_mode = $request->input('product_access_mode') === ProductAccess::MODE_LIST
                ? ProductAccess::MODE_LIST
                : ProductAccess::MODE_ALL;

            // "Transaction Access From". Guarded by the SAME manage_product_access
            // marker on purpose: both live in the access block of this one screen,
            // and every other caller of this endpoint omits the marker entirely.
            // normalise() turns the '' an untouched date input posts back into
            // null, i.e. "no restriction" - without it every save would write
            // 1970-01-01 and hide all history from the whole operator.
            $operator->transaction_access_from = \App\Support\TransactionAccess::normalise(
                $request->input('transaction_access_from')
            );

            $operator->save();

            // Every user under this operator inherits the change.
            ProductAccess::flush();
            \App\Support\TransactionAccess::flush();
        }

        // Active/inactive status (deactivate instead of delete).
        // Only touch it when the form actually sends the field.
        if ($request->has('is_active')) {
            $isActive = $request->boolean('is_active');
            $operator->is_active = $isActive;
            $operator->deactivated_at = $isActive ? null : ($operator->deactivated_at ?? now());
            $operator->save();
        }

        // Normalize the JSON we keep for the UI
        $userIds = collect($request->input('email_user_ids', []))
            ->map(fn ($v) => (int) $v)->filter()->values();

        $customs = collect($request->input('email_customs', []))
            ->map(fn ($r) => [
                'email' => strtolower(trim($r['email'] ?? '')),
                'label' => trim($r['label'] ?? ''),
            ])
            ->filter(fn ($r) => ! empty($r['email']))
            ->unique('email')
            ->values();

        $operator->email_recipients_json = [
            'user_ids' => $userIds->all(),
            'customs' => $customs->all(),
        ];
        $operator->save();

        // Flatten to email items (with user_id when available) for alert_email_items
        $userEmailItems = User::whereIn('id', $userIds)
            ->whereNotNull('email')
            ->get(['id', 'email'])
            ->map(fn ($u) => [
                'email' => strtolower(trim((string) $u->email)),
                'user_id' => (int) $u->id,
            ]);

        $customEmailItems = $customs->pluck('email')
            ->map(fn ($e) => [
                'email' => strtolower(trim((string) $e)),
                'user_id' => null,
            ]);

        $items = $userEmailItems->merge($customEmailItems);

        $this->syncAlertEmailItemsGeneric($operator, $items);

        // Handle callbacks
        $txnUrl = $request->input('transaction_callback_url');
        if ($txnUrl) {
            $operator->operatorCallbacks()->updateOrCreate(
                ['code' => 'transaction_upload'],
                ['url' => $txnUrl, 'format' => 'json']
            );
        } else {
            $operator->operatorCallbacks()->where('code', 'transaction_upload')->delete();
        }

        $alertUrl = $request->input('alert_callback_url');
        $alertCodes = ['channel_error_alert', 'vend_offline_alert', 'vend_power_restored_alert'];
        if ($alertUrl) {
            foreach ($alertCodes as $code) {
                $operator->operatorCallbacks()->updateOrCreate(
                    ['code' => $code],
                    ['url' => $alertUrl, 'format' => 'json']
                );
            }
        } else {
            $operator->operatorCallbacks()->whereIn('code', $alertCodes)->delete();
        }

        return redirect()->route('operators.edit', [$operatorId]);
    }

    /**
     * Operators are never deleted - vends, transactions, users and product
     * mappings all hang off operator_id. Flip is_active instead so the row
     * can be brought back. Mirrors the is_active branch of update().
     */
    public function toggleActivateDeactivate($operatorId)
    {
        // The active scope would hide the row we are trying to reactivate.
        $operator = Operator::withoutGlobalScope(OperatorActiveScope::class)->findOrFail($operatorId);

        $isActive = ! $operator->is_active;
        $operator->is_active = $isActive;
        $operator->deactivated_at = $isActive ? null : now();
        $operator->save();

        // Keep the caller's filters (status=inactive etc.) instead of
        // bouncing to the default active-only listing.
        return redirect()->back();
    }

    public function bindCustomer(Request $request)
    {
        $customer = Customer::findOrFail($request->customer_id);
        $customer->operator_id = $request->operator_id;
        $customer->save();

        return redirect()->route('operators.edit', [$request->operator_id]);
    }

    public function bindVend(Request $request)
    {
        $vend = Vend::findOrFail($request->vend_id);
        $vend->update(['operator_id' => $request->operator_id]);

        if ($vend->customer) {
            $vend->customer()->update(['operator_id' => $request->operator_id]);
        }

        return redirect()->route('operators.edit', [$request->operator_id]);
    }

    public function unbindCustomer(Request $request)
    {
        $customer = Customer::findOrFail($request->customer_id);
        $customer->operator_id = null;
        $customer->save();

        return redirect()->route('operators.edit', [$request->operator_id]);
    }

    public function unbindVend(Request $request)
    {
        $operator = Operator::findOrFail($request->operator_id);
        $vend = Vend::findOrFail($request->vend_id);
        $vend->update(['operator_id' => null]);

        return redirect()->route('operators.edit', [$request->operator_id]);
    }

    public function bindDeliveryPlatform(Request $request, $id)
    {
        $operator = Operator::findOrFail($id);
        // dd($request->all());
        $createdDeliveryPlatformOperator = $operator->deliveryPlatformOperators()->create($request->all());
        if ($request->has('oauth_client_id') and $request->has('oauth_client_secret')) {
            $createdDeliveryPlatformOperator->externalOauthToken()->updateOrCreate([
                'client_id' => $request->oauth_client_id,
                'client_secret' => $request->oauth_client_secret,
            ], [
                'granted_type' => $createdDeliveryPlatformOperator->deliveryPlatform->default_granted_type,
                'scopes' => $createdDeliveryPlatformOperator->deliveryPlatform->default_scopes,
            ]);
        }
    }

    public function unbindDeliveryPlatform($paymentGatewayOperatorId)
    {
        $paymentGatewayOperator = DeliveryPlatformOperator::findOrFail($paymentGatewayOperatorId);
        if ($paymentGatewayOperator->externalOauthToken()->exists()) {
            $paymentGatewayOperator->externalOauthToken()->delete();
        }
        $paymentGatewayOperator->delete();
    }

    protected function deleteOperatorLogo(Operator $operator): void
    {
        if (! $operator->relationLoaded('logo')) {
            $operator->load('logo');
        }

        $logo = $operator->logo;
        if (! $logo) {
            return;
        }

        $disk = $this->logoStorageDisk();

        if ($logo->local_url && Storage::disk($disk)->exists($logo->local_url)) {
            Storage::disk($disk)->delete($logo->local_url);
        }

        $logo->delete();
        $operator->unsetRelation('logo');
    }

    protected function logoStorageDisk(): string
    {
        $default = config('filesystems.default', 'public');

        return $default === 'local' ? 'public' : $default;
    }

    protected function syncAlertEmailItemsGeneric(?Operator $operator, Collection $emails, array $flags = []): void
    {
        $defaults = [
            'is_active' => true,
            'is_send_channel_error_log' => true,
            'is_send_offline_notification' => true,
            'is_send_power_restored_notification' => true,
            'is_send_transaction_no_entry_notification' => true,
        ];
        $flags = array_replace($defaults, $flags);

        DB::transaction(function () use ($operator, $emails, $flags) {
            $q = AlertEmailItem::query();
            $operator ? $q->where('operator_id', $operator->id)
                : $q->whereNull('operator_id');
            $q->delete();

            // Coerce to items with email + optional user_id
            $items = $emails
                ->map(function ($e) {
                    if (is_array($e)) {
                        $email = strtolower(trim((string) ($e['email'] ?? '')));
                        $userId = isset($e['user_id']) && is_numeric($e['user_id']) ? (int) $e['user_id'] : null;

                        return ['email' => $email, 'user_id' => $userId];
                    }
                    $email = strtolower(trim((string) $e));

                    return ['email' => $email, 'user_id' => null];
                })
                ->filter(fn ($it) => $it['email'] !== '')
                ->unique('email')
                ->values();

            if ($items->isEmpty()) {
                return;
            }

            $now = now();
            $rows = $items->map(fn ($it) => [
                'operator_id' => $operator?->id,
                'user_id' => $it['user_id'],
                'email' => $it['email'],
                'is_active' => $flags['is_active'],
                'is_send_channel_error_log' => $flags['is_send_channel_error_log'],
                'is_send_offline_notification' => $flags['is_send_offline_notification'],
                'is_send_power_restored_notification' => $flags['is_send_power_restored_notification'],
                'is_send_transaction_no_entry_notification' => $flags['is_send_transaction_no_entry_notification'],
                'created_at' => $now,
                'updated_at' => $now,
            ])->all();

            AlertEmailItem::insert($rows);
        });
    }

    public function storeOperatorCallback(Request $request, $operatorId)
    {
        $request->validate([
            'code' => 'required|string|max:255',
            'url' => 'required|url',
            'format' => 'nullable|string|in:json,xml,form',
            'description' => 'nullable|string|max:255',
        ]);

        $operator = Operator::findOrFail($operatorId);
        $operator->operatorCallbacks()->create($request->all());

        return redirect()->route('operators.edit', [$operatorId]);
    }

    public function deleteOperatorCallback($id)
    {
        $callback = \App\Models\OperatorCallback::findOrFail($id);
        $operatorId = $callback->operator_id;
        $callback->delete();

        return redirect()->route('operators.edit', [$operatorId]);
    }
}
