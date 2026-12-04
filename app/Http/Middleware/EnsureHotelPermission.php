<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Hotel;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authorize a specific action against the CURRENT hotel membership, not a
 * frontend role label or a role cached when a Sanctum token was issued.
 */
final class EnsureHotelPermission
{
    private const ROLE_PERMISSIONS = [
        'admin' => ['reimbursement.read_own', 'reimbursement.submit', 'reimbursement.read_all', 'reimbursement.review', 'reimbursement.pay', 'supplier.read', 'supplier.manage', 'supplier.bill.post', 'supplier.bill.pay', 'expense.read', 'expense.record', 'expense.record_direct', 'expense.review', 'expense.policy', 'booking.create', 'booking.check_in', 'booking.check_out', 'booking.assign_room', 'booking.special_request', 'guest.read', 'guest.create', 'reservation.read', 'finance.read', 'approval.read', 'approval.request', 'cashier.read', 'cashier.write', 'keycard.read', 'keycard.request', 'occupancy.read', 'calendar.read', 'availability.read', 'rooms.read', 'housekeeping.read', 'maintenance.read', 'lost_found.read', 'lost_found.create', 'reports.forecast', 'reports.demand', 'settings.readiness_history', 'booking.cancel', 'booking.add_room', 'booking.transfer_room', 'booking.extend', 'booking.departure_followup', 'booking.no_show', 'finance.collect', 'finance.incidental', 'cashier.open', 'cashier.close', 'cashier.recount', 'expense.cash_return', 'reports.reconciliation', 'finance.void', 'finance.refund_request', 'finance.refund_review', 'finance.adjust', 'finance.transactions', 'cashier.reconcile', 'reports.tax', 'rates.read', 'inventory.blocks.read', 'rates.calendar', 'rates.base_update', 'rates.daily_update', 'rates.seasonal_manage', 'rates.restrictions_manage', 'inventory.block', 'inventory.release', 'rates.plan_create', 'readiness.policy_manage', 'readiness.inspect', 'readiness.review', 'rooms.catalog_manage', 'reports.occupancy_rates', 'reports.revenue_source', 'reports.arrivals_departures', 'reports.room_type', 'reports.channels', 'reports.website_conversion', 'reports.complimentary', 'reports.physical_occupancy', 'reports.export', 'settings.general_edit', 'settings.branding', 'settings.website_profile', 'settings.website_rooms', 'settings.payment_policy', 'settings.tax', 'settings.online_booking', 'settings.notifications', 'settings.audit', 'settings.roles_manage', 'staff.manage', 'dashboard.occupancy', 'dashboard.arrivals', 'dashboard.departures', 'dashboard.alerts', 'dashboard.housekeeping', 'dashboard.revenue', 'dashboard.finance', 'dashboard.quick_actions'],
        'front_desk' => ['reimbursement.read_own', 'reimbursement.submit', 'expense.record', 'booking.create', 'booking.check_in', 'booking.check_out', 'booking.assign_room', 'booking.special_request', 'guest.read', 'guest.create', 'reservation.read', 'finance.read', 'approval.read', 'approval.request', 'cashier.read', 'cashier.write', 'keycard.read', 'keycard.request', 'calendar.read', 'availability.read', 'rooms.read', 'housekeeping.read', 'maintenance.read', 'lost_found.read', 'lost_found.create', 'reports.forecast', 'reports.demand', 'settings.readiness_history', 'booking.cancel', 'booking.add_room', 'booking.transfer_room', 'booking.extend', 'booking.departure_followup', 'booking.no_show', 'finance.collect', 'finance.incidental', 'cashier.open', 'cashier.close', 'cashier.recount', 'expense.cash_return', 'reports.reconciliation', 'rates.read', 'inventory.blocks.read', 'dashboard.occupancy', 'dashboard.arrivals', 'dashboard.departures', 'dashboard.alerts', 'dashboard.quick_actions'],
        'housekeeping' => ['reimbursement.read_own', 'reimbursement.submit', 'occupancy.read', 'occupancy.observe', 'housekeeping.assigned', 'availability.read', 'rooms.read', 'housekeeping.read', 'maintenance.read', 'lost_found.read', 'lost_found.create', 'reports.demand', 'settings.readiness_history', 'rates.read', 'dashboard.housekeeping', 'dashboard.quick_actions'],
        'maintenance' => ['reimbursement.read_own', 'reimbursement.submit', 'maintenance.assigned', 'availability.read', 'rooms.read', 'housekeeping.read', 'maintenance.read', 'lost_found.read', 'lost_found.create', 'reports.demand', 'settings.readiness_history', 'rates.read', 'dashboard.quick_actions'],
    ];

    // New write privileges are opt-in custom-role grants, never built-in reception defaults.
    public static function customForRole(string $role): array
    {
        $base=self::forRole($role);
        if (!in_array($role,['front_desk','housekeeping','maintenance'],true)) return $base;
        $shared=[
            'dashboard.occupancy', 'dashboard.arrivals', 'dashboard.departures', 'dashboard.alerts', 'dashboard.housekeeping', 'dashboard.revenue', 'dashboard.finance', 'dashboard.quick_actions', 'reports.occupancy_rates','reports.revenue_source','reports.arrivals_departures','reports.room_type','reports.channels','reports.website_conversion','reports.complimentary','reports.physical_occupancy','reports.export','reports.tax','rates.calendar','rates.read','availability.read'
        ];
        return array_values(array_unique(array_merge($base,$shared,$role==='front_desk' ? [
            'finance.transactions', 'settings.audit', 'rates.calendar', 'rates.base_update', 'rates.daily_update', 'rates.seasonal_manage', 'rates.restrictions_manage', 'inventory.block', 'inventory.release', 'reports.occupancy_rates', 'reports.revenue_source', 'reports.arrivals_departures', 'reports.room_type', 'reports.channels', 'reports.website_conversion', 'reports.complimentary', 'reports.physical_occupancy', 'reports.export', 'reports.tax', 'settings.general_edit', 'settings.branding', 'rooms.catalog_manage', 'settings.website_profile', 'settings.website_rooms'
        ] : [])));
    }

    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $hotel = $request->route('hotel');
        if (! $hotel instanceof Hotel) {
            abort(404);
        }

        $user = $request->user();
        if (! $user || ! $user->is_active || ! $user->tokenCan('hotel:read')) {
            abort(403);
        }

        $membership = $user->memberships()
            ->where('hotel_id', $hotel->getKey())
            ->where('is_active', true)->first();

        if ($membership === null) {
            abort(404);
        }

        $allowed = in_array($permission, self::effectiveForMembership($membership), true);

        // Admin tokens require the legacy write ability. Receptionist tokens
        // require an explicitly issued booking capability (never read alone).
        $tokenAllowed = (str_starts_with($permission, 'booking.') || $permission === 'guest.create' || $permission === 'approval.request' || $permission === 'cashier.write' || (!$request->isMethodSafe() && in_array($permission, ['settings.general_edit', 'settings.branding', 'rooms.catalog_manage', 'settings.website_profile', 'settings.website_rooms', 'settings.payment_policy', 'settings.tax', 'settings.online_booking', 'settings.notifications', 'settings.roles_manage', 'staff.manage'], true)) || in_array($permission, ['rates.base_update', 'rates.daily_update', 'rates.seasonal_manage', 'rates.restrictions_manage', 'inventory.block', 'inventory.release', 'rates.plan_create', 'readiness.policy_manage', 'readiness.inspect', 'readiness.review', 'rooms.catalog_manage'], true) || in_array($permission, ['finance.collect', 'finance.incidental', 'cashier.open', 'cashier.close', 'cashier.recount', 'expense.cash_return', 'finance.void', 'finance.refund_request', 'finance.refund_review', 'finance.adjust', 'cashier.reconcile'], true) || $permission === 'keycard.request' || in_array($permission, ['expense.record', 'expense.record_direct', 'expense.review', 'expense.policy', 'supplier.manage', 'supplier.bill.post', 'supplier.bill.pay', 'reimbursement.review', 'reimbursement.pay'], true))
            ? ($membership->role === 'admin' ? $user->tokenCan('hotel:write') : $user->tokenCan('booking:write'))
            : $user->tokenCan('hotel:read');
        if ($permission === 'reports.physical_occupancy' && $membership->role === 'admin') {
            $tokenAllowed = $user->tokenCan('hotel:write');
        }
        if ($permission === 'reimbursement.submit') {
            $tokenAllowed = $user->tokenCan('reimbursement:submit');
        }
        if (! $allowed || ! $tokenAllowed) {
            abort(403, 'Your hotel role does not permit this operation.');
        }

        return $next($request);
    }

    /**
     * Staff overrides are a subset of the role template, never a way to
     * become a manager. NULL inherits the template; [] revokes every listed
     * delegated capability. Permissions are read from the current membership
     * for every API request, including long-lived sessions.
     */
    public static function effectiveForMembership(\App\Models\HotelMembership $membership): array
    {
        $base = self::forHotelRole((int) $membership->hotel_id, $membership->role);
        if ($membership->role === 'admin') return $base;
        if ($membership->custom_role_id !== null) {
            $custom = \App\Models\HotelStaffRole::query()
                ->whereKey($membership->custom_role_id)
                ->where('hotel_id', $membership->hotel_id)
                ->where('base_role', $membership->role)->first();
            if (!$custom) return [];
            $base = array_values(array_intersect(self::customForRole($membership->role), $custom->permissions ?? []));
        }
        $overrides = $membership->permission_overrides;
        if ($overrides === null) return $base;
        return array_values(array_intersect($base, $overrides));
    }

    /** Hotel-specific defaults never grant capabilities beyond the built-in role. */
    public static function defaultProfile(int $hotelId, string $role): array
    {
        $base = self::forRole($role);
        if (!in_array($role, ['front_desk', 'housekeeping', 'maintenance'], true)) {
            return ['permissions' => $base, 'revision' => 0, 'retired' => false];
        }

        $record = \Illuminate\Support\Facades\DB::table('hotel_role_default_revisions')
            ->where('hotel_id', $hotelId)->where('base_role', $role)
            ->orderByDesc('revision')->first();
        if ($record === null) return ['permissions' => $base, 'revision' => 0, 'retired' => false];

        return [
            'permissions' => array_values(array_intersect($base, json_decode($record->permissions, true, 512, JSON_THROW_ON_ERROR))),
            'revision' => (int) $record->revision,
            'retired' => (bool) $record->retired,
        ];
    }

    public static function forHotelRole(int $hotelId, string $role): array
    {
        $profile = self::defaultProfile($hotelId, $role);
        return $profile['retired'] ? [] : $profile['permissions'];
    }

    public static function requireAssignable(int $hotelId, string $role): void
    {
        if (self::defaultProfile($hotelId, $role)['retired']) {
            throw \Illuminate\Validation\ValidationException::withMessages(['role'=>['Restore this role before assigning staff.']]);
        }
    }

    public static function forRole(string $role): array
    {
        return self::ROLE_PERMISSIONS[$role] ?? [];
    }
}
