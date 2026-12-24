<?php

namespace App\Http\Middleware;

use App\Models\Operator;
use App\Models\Scopes\OperatorActiveScope;
use App\Models\Setting;
use App\Support\ProductAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     *
     * @return string|null
     */
    public function version(Request $request)
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array
     */
    public function share(Request $request)
    {
        $user = $request->user();
        $operator = $user?->operator;
        if ($operator) {
            $operator->loadMissing('logo');
            // Goes to every signed-in user on every page: the bank and office-only fields stay on the server
            // (Admin > Operators sends them through OperatorResource to those who may see them).
            $operator->makeHidden([
                'bank_account_name', 'bank_account_no', 'payout_group_id', 'email_recipients_json', 'remarks',
                'created_by', 'updated_by',
            ]);
        }

        // Cached singleton — flushed automatically whenever the Setting row
        // is saved, so the value is always identical to a fresh query.
        $setting = Setting::singleton();
        $allowOverrideIds = collect($setting?->allow_overwrite_logo_operator_ids_array ?? [])
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->unique()
            ->values();

        $defaultLogoUrl = config('app.logo_url');
        $logoUrl = $defaultLogoUrl;
        $canOverrideLogo = false;

        if ($operator) {
            $canOverrideLogo = $allowOverrideIds->contains((int) $operator->id);
            if ($canOverrideLogo && $operator->logo?->full_url) {
                $logoUrl = $operator->logo->full_url;
            }
        }

        $smallLogoUrl = config('app.small_logo_url');

        // One service for both badge closures, so they share its read of the user's page views
        // (it was read twice per page). Made only when a closure runs, after the controller, so the
        // page being opened has already stamped its own last_viewed_at.
        $noteService = null;
        $notes = function () use (&$noteService) {
            return $noteService ??= app(\App\Services\NoteNotificationService::class);
        };

        return array_merge(parent::share($request), [
            // Smart Chiller (CityBox) integration switch — the vend Create page enables its radio branch on this.
            'cityboxEnabled' => (bool) config('citybox.openapi.enabled'),
            'auth' => [
                'user' => $user,
                'operator' => $operator,
                'operator.name' => $operator ? $operator->name : null,
                'operatorCountry' => $operator ? $operator->country : null,
                'roles' => function () use ($request) {
                    return $request->user() ? $request->user()->roles->pluck('name')->all() : null;
                },
                // The first role's permission names, read straight from the pivot. Loading them as
                // Permission models (`$role->permissions->pluck('name')`, ~330 rows) cost 16-46 ms on every
                // page for an admin; this is one plain query (PERF_BASE_PAGE_COST_2026-12-07.md). Same
                // rule as before: no role = null, and only the FIRST role counts (see CLAUDE.md).
                'permissions' => function () use ($request) {
                    $role = $request->user()?->roles->first();
                    if (! $role) {
                        return null;
                    }
                    $tables = config('permission.table_names');

                    return DB::table($tables['role_has_permissions'])
                        ->join($tables['permissions'], $tables['permissions'].'.id', '=', $tables['role_has_permissions'].'.permission_id')
                        ->where($tables['role_has_permissions'].'.role_id', $role->getKey())
                        ->orderBy($tables['permissions'].'.id')
                        ->pluck($tables['permissions'].'.name')
                        ->all();
                },
                'operatorRole' => $user ? $user->hasRole('operator') : null,
                // Single source for the Vue side of the driver-role checks, so
                // pages do not each hard-code a role name. See
                // User::DRIVER_ROLES - sup_driver mirrors driver.
                'isDriver' => $user ? $user->isDriver() : false,
                // The full Operation Dashboard 403s a product-restricted viewer
                // (BlockWhenProductRestricted), so MachineIdLink sends them to
                // Dashboard (Lite) instead.
                'productRestricted' => fn () => $user ? ProductAccess::isRestricted() : false,
                'profile' => $user ? $user->profile : null,
                // 'profile.baseCurrency' => $request->user() ? $request->user()->profile->baseCurrency : null,
                'timezone' => $operator ? $operator->timezone : config('app.timezone'),
                'canOverrideOperatorLogo' => $canOverrideLogo,
                'operatorLogoUrl' => $operator?->logo?->full_url,
            ],
            // No `ziggy` prop (audit PERF-05, 2026-11-07): route() reads the global Ziggy that @routes writes into the
            // page once, and no page read this ~60 KB copy, which went out with every Inertia response.
            // Every page's Operator filter (Components/OperatorFilter.vue) reads
            // this instead of a per-controller operatorOptions prop, so its
            // All / Active toggle can offer deactivated operators as well.
            // Only the active scope is bypassed; OperatorFilterScope still pins
            // operator users to their own row. Closure so partial reloads that
            // ask for specific props skip the query.
            'operatorFilterOptions' => function () use ($user) {
                if (! $user) {
                    return [];
                }

                return Operator::withoutGlobalScope(OperatorActiveScope::class)
                    ->orderBy('name')
                    ->get(['id', 'code', 'name', 'is_active'])
                    ->map(fn ($o) => [
                        'id' => $o->id,
                        'code' => $o->code,
                        'name' => $o->name,
                        'full_name' => $o->code.' - '.$o->name,
                        'is_active' => (bool) $o->is_active,
                    ])
                    ->values()
                    ->all();
            },
            // What an HIPL viewer's Operator filter opens with. One list, on
            // the server: see OperatorScope::DEFAULT_FILTER_CODES.
            'defaultOperatorCodes' => \App\Support\OperatorScope::DEFAULT_FILTER_CODES,
            // The UI language (users.locale, set by the top-right switch) and the version of its
            // dictionary, which the page fetches once from /i18n/{locale}.json?v= (TranslationCatalog).
            'i18n' => function () use ($user) {
                $catalog = app(\App\Services\I18n\TranslationCatalog::class);
                $locale = \App\Services\I18n\TranslationCatalog::normalize($user?->locale);

                return [
                    'locale' => $locale,
                    'version' => $catalog->version($locale),
                    'locales' => \App\Services\I18n\TranslationCatalog::LOCALES,
                ];
            },
            'logoUrl' => $logoUrl,
            'smallLogoUrl' => $smallLogoUrl ?: $logoUrl,
            'defaultLogoUrl' => $defaultLogoUrl,
            // config(), not env(): env() returns null once config is cached, and
            // the backend warehouse filters key on config('app.cms_url') — both
            // sides must agree on whether this deployment has a CMS.
            'isCmsUrlSet' => ! empty(config('app.cms_url')),
            // Whether this deployment runs the CityBox integration. Drives
            // CityBox-specific wording/fields (e.g. the product form's warehouse
            // source help text) so non-CityBox deployments never see the term.
            'isCityboxEnabled' => (bool) config('citybox.openapi.enabled'),
            // Address-autofill map provider. When unset (or set to an
            // unsupported value) the address search API is disabled and the
            // Building/Street fields fall back to manual entry. Only 'onemap'
            // is wired into the frontend SearchAddressInput today.
            'mapProvider' => config('app.map_provider'),
            // App-wide reporting floor (data genesis). Frontend derived figures
            // — e.g. CustomerIndex "Avg Mthly Sales $" month count — must use
            // the same floor as the backend. See config/reporting.php.
            'reportingFloorDate' => config('reporting.floor_date', '2023-01-01'),
            // Admin > Visitor History: the uuid LogVisitorActivity minted for
            // THIS page view. Authenticated.vue posts dwell time back against it
            // via navigator.sendBeacon, which is the only way to know how long
            // the last page before a tab close was actually open. Null on any
            // request that isn't a logged page view.
            'visitorVisit' => $request->attributes->get('visitor_visit_uuid'),
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
                'info' => fn () => $request->session()->get('info'),
                'mcpNewToken' => fn () => $request->session()->get('mcpNewToken'),
            ],
            // Messenger-style unread-note badges for the sidebar, keyed by menu
            // href. Resolved as a closure so it evaluates AFTER the controller
            // body — the page being opened has already stamped last_viewed_at,
            // so its own badge reads 0 ("clear on visit") while other pages
            // keep their accurate counts. See NoteNotificationService.
            'noteBadges' => function () use ($user, $notes) {
                if (! $user) {
                    return new \stdClass;
                }

                return $notes()->badgeCounts($user);
            },
            // Separate @-mention badge counts keyed by href — clears on visit
            // (uses last_viewed_at) just like noteBadges. See NoteNotificationService.
            'noteMentionBadges' => function () use ($user, $notes) {
                if (! $user) {
                    return new \stdClass;
                }

                return $notes()->mentionBadgeCounts($user);
            },
        ]);
    }
}
