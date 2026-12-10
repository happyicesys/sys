<?php

namespace App\Support;

use App\Models\ProductMapping;
use App\Models\User;
use App\Models\Vend;
use Illuminate\Http\Request;

/**
 * Who may do what on Machine Settings (Setting/Edit). Brian, 2026-12-10 (EATZ's freezer 50002): an operator runs its
 * smart freezer from this page, so operator_admin / operator_supervisor may open it for their OWN machines and use
 * its everyday controls, while the machine form itself stays HappyIce's.
 *
 * - FULL (`update machine-settings`): the whole page — Save, mapping, Site, terminals, SIM, every freezer control.
 * - OPERATOR (`operator-update machine-settings`): the page's lower half and its controls. Brian, 2026-12-10 (second
 *   message, on 50002's page): the machine's own record from Begin Date down to Modem IMEI is VIEW ONLY
 *   (LOCKED_FIELDS, kept by keepLockedFields() whatever is posted); everything below it the operator may change and
 *   Save: label, mapping + upcoming mapping (its own or shared ones, mappingAllowed()), Replace Mapping, server price,
 *   fan reset, Site bind / unbind, stock qty, the freezer controls in FreezerControlService::OPERATOR_OPS, the
 *   setpoint schedule, View Screen and Sync APK Settings. The option lists carry only what this machine holds.
 *
 * FULL implies everything OPERATOR does, so a gate on the everyday controls takes either (OPERATE_MIDDLEWARE).
 */
final class MachineSettingsAccess
{
    public const FULL = 'update machine-settings';

    public const OPERATOR = 'operator-update machine-settings';

    /** Route middleware for the page's everyday controls. */
    public const OPERATE_MIDDLEWARE = 'permission:'.self::FULL.'|'.self::OPERATOR;

    /**
     * Columns from Begin Date to Modem IMEI on Setting/Edit (plus the hidden vending-only rows between them: APK
     * config chart / version, machine prefix), and the form keys that write them. An operator sees them, never sets them.
     */
    public const LOCKED_FIELDS = [
        'begin_date', 'termination_date', 'is_active', 'is_disposed', 'is_sold', 'is_testing',
        'vend_model_id', 'vend_serial_number_id', 'key_id', 'operator_id', 'vend_contract_id',
        'vend_config_id', 'vend_vend_config_version', 'vend_prefix_id', 'simcard_id', 'card_terminal_id',
        'cashless_terminal_id', 'modem_type_id', 'modem_unit_id', 'machine_type', 'name', 'serial_num',
    ];

    /** Form keys that act when present (pivots, bindings): dropped for an operator, so nothing moves. */
    public const LOCKED_KEYS = ['status', 'sticker_ids', 'card_terminal_unit_id', 'card_terminal_bound_from', 'citybox_equipment_id'];

    /** May change the machine itself (Save and every field). */
    public static function canEditMachine(?User $user): bool
    {
        return (bool) $user?->can(self::FULL);
    }

    /** May use the everyday controls: stock qty, operator freezer controls, View Screen, pushes. */
    public static function canOperate(?User $user): bool
    {
        return self::canEditMachine($user) || (bool) $user?->can(self::OPERATOR);
    }

    /** Opens the page with the operator's limited edit only. */
    public static function isLimited(?User $user): bool
    {
        return ! self::canEditMachine($user);
    }

    /**
     * For an operator's save: the view-only fields take the machine's current values and the act-when-present keys
     * are dropped, so a crafted post cannot move a SIM, a terminal, a sticker, the operator or the status.
     */
    public static function keepLockedFields(Request $request, Vend $vend): void
    {
        foreach (self::LOCKED_KEYS as $key) {
            $request->offsetUnset($key);
        }
        $current = [];
        foreach (self::LOCKED_FIELDS as $column) {
            $current[$column] = $vend->getRawOriginal($column);
        }
        $request->merge($current);
    }

    /**
     * A mapping an operator may bind: its own operator's, the machine's operator's, or a shared one (no operator) —
     * the list Setting/Edit offers it (SettingController::mappingVisibleToViewer). Staff may bind any. Null = unbind.
     */
    public static function mappingAllowed(?User $user, $mappingId, Vend $vend): bool
    {
        if (! $mappingId || self::canEditMachine($user) || (int) $user?->operator_id === 1) {
            return true;
        }

        return ProductMapping::withoutGlobalScopes()
            ->whereKey($mappingId)
            ->where(function ($q) use ($user, $vend) {
                $q->whereNull('operator_id')
                    ->orWhereIn('operator_id', array_filter([$user?->operator_id, $vend->operator_id]));
            })
            ->exists();
    }
}
