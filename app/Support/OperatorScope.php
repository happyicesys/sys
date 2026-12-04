<?php

namespace App\Support;

use App\Models\Operator;
use App\Models\Scopes\OperatorFilterScope;
use App\Models\Scopes\OperatorVendFilterScope;
use App\Models\User;

/**
 * Operator visibility — resolves WHICH operators the current viewer may see.
 *
 * This is the single definition of the rule that Vend/CustomerIndex has always
 * enforced inline (VendController::indexCustomer, ::index and
 * ::customerIndexAggregates):
 *
 *      HIPL staff  => HIPL + its sibling operators (PARENT_GROUP_CODES)
 *      everyone else => their own operator, and nothing else
 *
 * ==========================================================================
 * READ THIS BEFORE TOUCHING ANY CALLER
 * ==========================================================================
 * forUser()/current() return the viewer's CEILING, never a preference. A
 * request-supplied operator filter may only NARROW it — never widen it — so
 * every caller must run the requested ids through narrow(), or apply the
 * ceiling as its own predicate before the user filter.
 *
 * An EMPTY array means "sees nothing" and must still be applied: passing []
 * to whereIn() yields zero rows, which is correct. Never guard the predicate
 * with truthiness (`if ($ids)`), because that turns "sees nothing" into "sees
 * everything" — a silent cross-operator data leak.
 * ==========================================================================
 */
class OperatorScope
{
    /** Operator code whose staff can see the whole sibling group. */
    public const PARENT_CODE = 'HIPL';

    /**
     * HIPL and the operators it administers on the same tenancy. Kept in one
     * place so adding a sibling is a one-line change instead of a grep.
     *
     * CB (Citybox) joined 2026-09-03: the Smart Chillers sit under their own
     * operator so settlement never mixes with vending, but HIPL ops staff run
     * them from the same Dashboard and Machines index — without CB here the
     * default (empty) Operator filter hid every chiller from them.
     *
     * XO and MSW joined 2026-09-11: their machines take payment on our Omise
     * account and our NETS terminals, so HIPL ops staff run them alongside our
     * own. Their own staff still see only their own operator (forUser()).
     *
     * HI-SCF (Self Check-out freezer) joined 2026-11-03 (Brian, launching the smart
     * freezers): HIPL ops staff run 50001/50002, and the freezers sell HIPL's
     * catalogue (ProductOwners).
     */
    public const PARENT_GROUP_CODES = ['HIPL', 'HIMD', 'LEA', 'HIESG', 'UL-ST', 'CB', 'XO', 'MSW', 'HI-SCF'];

    /**
     * Operators pre-selected on every Operator filter for HIPL staff: the chips
     * a page opens with, and what a controller fills in when the request
     * carries no operators. Vue pages read it through the shared
     * `defaultOperatorCodes` Inertia prop (constants/defaultOperators.js), so
     * this is the only list — never spell it out in a page or controller again
     * (tests/Unit/NoInlineOperatorGroupTest.php).
     *
     * CB (Citybox) joined 2026-10-01 (Brian): HIPL ops staff run the Smart
     * Chillers, so every Operator filter now opens with them selected too.
     * HI-SCF (smart freezers) joined 2026-11-03 (Brian) for the SCF launch.
     */
    public const DEFAULT_FILTER_CODES = ['HIPL', 'HIMD', 'LEA', 'HIESG', 'UL-ST', 'XO', 'MSW', 'CB', 'HI-SCF'];

    /**
     * Per-request memo, keyed by user id — the ceiling is asked for several
     * times per page (query + options + guards) and must not re-query.
     *
     * @var array<int, array<int, int>>
     */
    private static array $memo = [];

    /**
     * Operator ids the given user may see.
     *
     * @return array<int, int> [] = sees nothing
     */
    public static function forUser(?User $user): array
    {
        if (! $user) {
            return [];
        }

        $key = (int) $user->getKey();

        if (isset(self::$memo[$key])) {
            return self::$memo[$key];
        }

        // NOT $user->operator: that relation inherits OperatorFilterScope,
        // which pins the lookup to auth()->user()->operator_id and so returns
        // null whenever $user is anyone other than the authenticated user -
        // silently memoising an empty ceiling for them (groupOf() looks the
        // operator up without scopes).
        return self::$memo[$key] = self::groupOf((int) $user->operator_id);
    }

    /**
     * An operator's group: HIPL => HIPL + its siblings (PARENT_GROUP_CODES), anyone else => itself.
     * The rule forUser() applies to a viewer, asked of an operator — e.g. which machines a Happy Hour
     * campaign's live groups cover (Brian, 2026-10-15: an HIPL campaign's groups take the siblings').
     *
     * @return array<int, int> [] = unknown operator
     */
    public static function groupOf(int $operatorId): array
    {
        // OperatorActiveScope is dropped too, so a user whose own operator has been
        // deactivated still sees their own campaigns instead of a blank page (they
        // still cannot see anyone else's).
        $operator = Operator::withoutGlobalScopes()->find($operatorId);

        if (! $operator) {
            return [];
        }

        if ($operator->code !== self::PARENT_CODE) {
            return [(int) $operator->id];
        }

        // OperatorFilterScope pins non-HIPL viewers to their own operator row;
        // drop it here so the group lookup is a property of the code list and
        // not of whoever happens to be authenticated. OperatorActiveScope is
        // deliberately kept — a deactivated sibling is out of scope.
        return Operator::withoutGlobalScope(OperatorFilterScope::class)
            ->whereIn('code', self::PARENT_GROUP_CODES)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->values()
            ->all();
    }

    /**
     * Ids of DEFAULT_FILTER_CODES — the default Operator filter of an HIPL
     * viewer. Callers decide HIPL-or-not themselves (everyone else defaults to
     * their own operator). A deactivated operator drops out, exactly as it did
     * from the old per-page `Operator::where('code', …)->first()` lists.
     *
     * OperatorFilterScope is dropped because queued exports call this with no
     * authenticated user; for an HIPL viewer that scope is a no-op anyway.
     *
     * @return array<int, int>
     */
    public static function defaultFilterIds(): array
    {
        return Operator::withoutGlobalScope(OperatorFilterScope::class)
            ->whereIn('code', self::DEFAULT_FILTER_CODES)
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    /**
     * Operator ids the authenticated user may see.
     *
     * @return array<int, int> [] = sees nothing
     */
    public static function current(): array
    {
        return self::forUser(auth()->user());
    }

    /**
     * Constrain a request-supplied operator filter to the viewer's ceiling.
     *
     * Accepts whatever the filter widgets post: null, the string 'all', a
     * single id, or an array of ids. Anything that is not an explicit,
     * in-scope selection collapses to the full ceiling.
     *
     * @param  mixed  $requested
     * @return array<int, int> [] = sees nothing
     */
    public static function narrow($requested, ?User $user = null): array
    {
        $ceiling = $user ? self::forUser($user) : self::current();

        if ($requested === null || $requested === '' || $requested === 'all') {
            return $ceiling;
        }

        $requestedIds = collect(is_array($requested) ? $requested : [$requested])
            ->reject(fn ($id) => $id === null || $id === '' || $id === 'all')
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->unique()
            ->all();

        if (empty($requestedIds)) {
            return $ceiling;
        }

        return array_values(array_intersect($ceiling, $requestedIds));
    }

    /**
     * Whether the viewer may act on a row belonging to the given operator.
     */
    public static function allows(?int $operatorId, ?User $user = null): bool
    {
        if ($operatorId === null) {
            return false;
        }

        return in_array($operatorId, $user ? self::forUser($user) : self::current(), true);
    }

    /**
     * Operators whose SALES and PAYMENTS the user may see: operator 1 every operator, anyone else
     * their own, nobody none. This is the rule the sales pages already show through their global
     * scopes (OperatorVendFilterScope::viewerOperatorId, OperatorTransactionFilterScope), as an id
     * list a queue worker can apply.
     *
     * NOT forUser(): that is HIPL's sibling group, while operator 1 reads ARK / KMY / NMLK sales on
     * screen, and on LSH and IDN operator 1 is not even called HIPL. A CSV must hold what its page
     * shows. Not memoised: an export asks once.
     *
     * @return array<int, int> [] = sees nothing, and must still be applied
     */
    public static function salesCeiling(?User $user): array
    {
        $operatorId = (int) $user?->operator_id;

        if ($operatorId === 0) {
            return [];
        }

        if ($operatorId !== OperatorVendFilterScope::UNRESTRICTED_OPERATOR_ID) {
            return [$operatorId];
        }

        return Operator::withoutGlobalScopes()->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Flush the memo — for tests that act as more than one user per process.
     */
    public static function flush(): void
    {
        self::$memo = [];
    }
}
