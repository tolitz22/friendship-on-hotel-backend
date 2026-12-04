<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Models\Hotel;
use App\Logging\SecurityLog;
use App\Models\HotelMembership;
use App\Models\User;
use App\Http\Middleware\EnsureHotelPermission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class HotelStaffController
{
    private const ROLES = ['admin','front_desk','housekeeping','maintenance'];
    public const PERMISSION_DEPENDENCIES = [
        'calendar.read'=>['reservation.read'],
        'reports.forecast'=>['reservation.read'],
        'lost_found.create'=>['lost_found.read'],
        'housekeeping.assigned'=>['housekeeping.read'],
        'maintenance.assigned'=>['maintenance.read'],
        'rates.calendar'=>['rates.read','availability.read'],
        'rates.base_update'=>['rates.calendar'],
        'rates.daily_update'=>['rates.calendar'],
        'rates.seasonal_manage'=>['rates.calendar'],
        'rates.restrictions_manage'=>['rates.calendar'],
        'inventory.block'=>['inventory.blocks.read','rooms.read','reservation.read'],
        'inventory.release'=>['inventory.blocks.read','rooms.read','reservation.read'],
        'finance.collect'=>['finance.read'],
        'finance.transactions'=>['finance.read'],
        'finance.incidental'=>['finance.read'],
        'cashier.open'=>['cashier.read'],
        'cashier.close'=>['cashier.read'],
        'cashier.recount'=>['cashier.read'],
        'expense.cash_return'=>['expense.record','cashier.read'],
        'reports.reconciliation'=>['finance.read'],
        'booking.cancel'=>['reservation.read'],
        'booking.add_room'=>['reservation.read','guest.read','availability.read','booking.create'],
        'booking.transfer_room'=>['reservation.read','booking.assign_room'],
        'booking.extend'=>['reservation.read'],
        'booking.departure_followup'=>['reservation.read'],
        'booking.no_show'=>['reservation.read'],
        'guest.create' => ['guest.read'],
        'booking.create' => ['guest.read','reservation.read','availability.read'],
        'booking.assign_room' => ['reservation.read'],
        'booking.check_in' => ['reservation.read'],
        'booking.check_out' => ['reservation.read','finance.read'],
        'booking.special_request' => ['reservation.read'],
        'cashier.write' => ['cashier.read','finance.read'],
        'approval.request' => ['approval.read','reservation.read'],
        'keycard.request' => ['keycard.read'],
        'reimbursement.submit' => ['reimbursement.read_own'],
    ];

    private function staffList(Hotel $hotel): array
    {
        return $hotel->memberships()->with('user:id,name,email,is_active')
            ->orderBy('user_id')->get()
            ->map(fn ($m): array => [
                'userId'=>(string)$m->user_id,
                'name'=>$m->user->name,
                'email'=>$m->user->email,
                'role'=>$m->role,
                'isOwner'=>(bool)$m->is_owner,
                'isActive'=>(bool)$m->is_active,
                'accountActive'=>(bool)$m->user->is_active,
                'permissions'=>EnsureHotelPermission::effectiveForMembership($m),
                'customPermissions'=>$m->permission_overrides !== null,
                'customRoleId'=>$m->custom_role_id === null ? null : (string)$m->custom_role_id,
            ])->all();
    }

    /**
     * Read-only role profiles from the same policy used by route authorization.
     * This is not a grant editor: independent approval and task ownership still apply.
     */
    public function permissions(Hotel $hotel): JsonResponse
    {
        $capabilities = [
            ['key'=>'occupancy.read','label'=>'View occupancy information','group'=>'Dashboard'],
            ['key'=>'reservation.read','label'=>'View bookings','group'=>'Bookings'],
            ['key'=>'guest.read','label'=>'View guest information','group'=>'Bookings'],
            ['key'=>'guest.create','label'=>'Register guests','group'=>'Bookings'],
            ['key'=>'booking.create','label'=>'Create bookings','group'=>'Bookings'],
            ['key'=>'booking.assign_room','label'=>'Assign rooms','group'=>'Bookings'],
            ['key'=>'booking.check_in','label'=>'Check in guests','group'=>'Bookings'],
            ['key'=>'booking.check_out','label'=>'Check out guests','group'=>'Bookings'],
            ['key'=>'booking.special_request','label'=>'Manage special requests','group'=>'Bookings'],
            ['key'=>'approval.read','label'=>'View approval status','group'=>'Bookings'],
            ['key'=>'approval.request','label'=>'Request exceptions','group'=>'Bookings'],
            ['key'=>'occupancy.observe','label'=>'Record occupancy observations','group'=>'Calendar and Availability'],
            ['key'=>'housekeeping.assigned','label'=>'Work on assigned housekeeping tasks','group'=>'Calendar and Availability'],
            ['key'=>'maintenance.assigned','label'=>'Work on assigned maintenance tasks','group'=>'Calendar and Availability'],
            ['key'=>'keycard.read','label'=>'View keycard information','group'=>'Calendar and Availability'],
            ['key'=>'keycard.request','label'=>'Request keycard access','group'=>'Calendar and Availability'],
            ['key'=>'finance.read','label'=>'View guest bills','group'=>'Finances'],
            ['key'=>'cashier.read','label'=>'View cashier shifts','group'=>'Finances'],
            ['key'=>'cashier.write','label'=>'Record routine guest payments','group'=>'Finances'],
            ['key'=>'expense.read','label'=>'View expenses','group'=>'Finances'],
            ['key'=>'expense.record','label'=>'Record expenses','group'=>'Finances'],
            ['key'=>'expense.record_direct','label'=>'Record direct expenses','group'=>'Finances'],
            ['key'=>'expense.review','label'=>'Review expenses','group'=>'Finances'],
            ['key'=>'supplier.read','label'=>'View suppliers','group'=>'Finances'],
            ['key'=>'supplier.manage','label'=>'Manage suppliers','group'=>'Finances'],
            ['key'=>'supplier.bill.post','label'=>'Post supplier bills','group'=>'Finances'],
            ['key'=>'supplier.bill.pay','label'=>'Pay supplier bills','group'=>'Finances'],
            ['key'=>'reimbursement.read_own','label'=>'View own expense claims','group'=>'Finances'],
            ['key'=>'reimbursement.submit','label'=>'Submit own expense claims','group'=>'Finances'],
            ['key'=>'reimbursement.read_all','label'=>'View all employee claims','group'=>'Finances'],
            ['key'=>'reimbursement.review','label'=>'Review employee claims','group'=>'Finances'],
            ['key'=>'reimbursement.pay','label'=>'Record employee reimbursements','group'=>'Finances'],
            ['key'=>'finance.approve','label'=>'Authorize restricted financial actions','group'=>'Finances'],
            ['key'=>'expense.policy','label'=>'Manage expense policy','group'=>'Settings'],
            ['key'=>'staff.manage','label'=>'Manage staff access','group'=>'Settings'],
        ];
        $capabilities = array_merge($capabilities, [
            ['key'=>'calendar.read','label'=>'Access booking calendar','group'=>'Calendar and Availability'],
            ['key'=>'availability.read','label'=>'View room availability','group'=>'Calendar and Availability'],
            ['key'=>'rooms.read','label'=>'View rooms and readiness','group'=>'Calendar and Availability'],
            ['key'=>'housekeeping.read','label'=>'View housekeeping tasks','group'=>'Calendar and Availability'],
            ['key'=>'maintenance.read','label'=>'View maintenance work orders','group'=>'Calendar and Availability'],
            ['key'=>'lost_found.read','label'=>'View lost and found','group'=>'Calendar and Availability'],
            ['key'=>'lost_found.create','label'=>'Record lost and found items','group'=>'Calendar and Availability'],
            ['key'=>'reports.forecast','label'=>'View booking forecast','group'=>'Reports'],
            ['key'=>'reports.demand','label'=>'View reservation demand report','group'=>'Reports'],
            ['key'=>'settings.readiness_history','label'=>'View readiness policy history','group'=>'Settings'],
        ]);
        $capabilities = array_merge($capabilities, [
            ['key'=>'booking.cancel','label'=>'Cancel bookings','group'=>'Bookings'],
            ['key'=>'booking.add_room','label'=>'Add rooms to bookings','group'=>'Bookings'],
            ['key'=>'booking.transfer_room','label'=>'Transfer occupied guests','group'=>'Bookings'],
            ['key'=>'booking.extend','label'=>'Extend stays','group'=>'Bookings'],
            ['key'=>'booking.departure_followup','label'=>'Record departure follow-up','group'=>'Bookings'],
            ['key'=>'booking.no_show','label'=>'Mark bookings as no-show','group'=>'Bookings'],
        ]);
        $capabilities = array_merge($capabilities, [
            ['key'=>'finance.collect','label'=>'Collect guest payments','group'=>'Finances'],
            ['key'=>'finance.incidental','label'=>'Add incidental charges','group'=>'Finances'],
            ['key'=>'cashier.open','label'=>'Open cashier shift','group'=>'Finances'],
            ['key'=>'cashier.close','label'=>'Close cashier shift','group'=>'Finances'],
            ['key'=>'cashier.recount','label'=>'Submit cash recount','group'=>'Finances'],
            ['key'=>'expense.cash_return','label'=>'Record supplier cash returns','group'=>'Finances'],
            ['key'=>'reports.reconciliation','label'=>'View financial reconciliation report','group'=>'Reports'],
            ['key'=>'finance.void','label'=>'Void payments','group'=>'Finances'],
            ['key'=>'finance.refund_request','label'=>'Request refunds','group'=>'Finances'],
            ['key'=>'finance.refund_review','label'=>'Review refunds','group'=>'Finances'],
            ['key'=>'finance.adjust','label'=>'Adjust folio charges','group'=>'Finances'],
            ['key'=>'finance.transactions','label'=>'View transaction register','group'=>'Finances'],
            ['key'=>'cashier.reconcile','label'=>'Reconcile cashier shifts','group'=>'Finances'],
            ['key'=>'reports.tax','label'=>'View tax reports','group'=>'Reports'],
        ]);
        $capabilities = array_merge($capabilities, [
            ['key'=>'rates.read','label'=>'View room rates','group'=>'Calendar and Availability'],
            ['key'=>'inventory.blocks.read','label'=>'View inventory blocks','group'=>'Calendar and Availability'],
            ['key'=>'rates.calendar','label'=>'View availability and rate calendar','group'=>'Calendar and Availability'],
            ['key'=>'rates.base_update','label'=>'Update base nightly rates','group'=>'Calendar and Availability'],
            ['key'=>'rates.daily_update','label'=>'Update individual nightly rates','group'=>'Calendar and Availability'],
            ['key'=>'rates.seasonal_manage','label'=>'Manage seasonal and promotional rate rules','group'=>'Calendar and Availability'],
            ['key'=>'rates.restrictions_manage','label'=>'Manage cancellation and deposit policies','group'=>'Calendar and Availability'],
            ['key'=>'inventory.block','label'=>'Block rooms','group'=>'Calendar and Availability'],
            ['key'=>'inventory.release','label'=>'Release room blocks','group'=>'Calendar and Availability'],
            ['key'=>'rates.plan_create','label'=>'Create rate plans','group'=>'Calendar and Availability'],
            ['key'=>'readiness.policy_manage','label'=>'Manage readiness enforcement policy','group'=>'Calendar and Availability'],
            ['key'=>'readiness.inspect','label'=>'Record room inspection','group'=>'Calendar and Availability'],
            ['key'=>'readiness.review','label'=>'Review room inspection','group'=>'Calendar and Availability'],
            ['key'=>'rooms.catalog_manage','label'=>'Manage room catalog','group'=>'Calendar and Availability'],
        ]);
        $capabilities = array_merge($capabilities, [
            ['key'=>'reports.occupancy_rates','label'=>'Occupancy & rates','group'=>'Reports'],
            ['key'=>'reports.revenue_source','label'=>'Revenue by source','group'=>'Reports'],
            ['key'=>'reports.arrivals_departures','label'=>'Arrivals & departures','group'=>'Reports'],
            ['key'=>'reports.room_type','label'=>'Room type performance','group'=>'Reports'],
            ['key'=>'reports.channels','label'=>'Booking channel analytics','group'=>'Reports'],
            ['key'=>'reports.website_conversion','label'=>'Website conversion','group'=>'Reports'],
            ['key'=>'reports.complimentary','label'=>'Complimentary booking authorizations','group'=>'Reports'],
            ['key'=>'reports.physical_occupancy','label'=>'Physical occupancy report','group'=>'Reports'],
            ['key'=>'reports.export','label'=>'Export and print reports','group'=>'Reports'],
        ]);
        $capabilities = array_merge($capabilities, [
            ['key'=>'settings.general_edit','label'=>'Edit hotel contact information','group'=>'Settings'],
            ['key'=>'settings.branding','label'=>'Manage hotel logo','group'=>'Settings'],
            ['key'=>'settings.website_profile','label'=>'Manage public hotel profile','group'=>'Settings'],
            ['key'=>'settings.website_rooms','label'=>'Manage website room listings','group'=>'Settings'],
            ['key'=>'settings.payment_policy','label'=>'Manage payment review policy','group'=>'Settings'],
            ['key'=>'settings.tax','label'=>'Manage tax configuration','group'=>'Settings'],
            ['key'=>'settings.online_booking','label'=>'Manage online booking and payment rules','group'=>'Settings'],
            ['key'=>'settings.notifications','label'=>'Manage booking email notifications','group'=>'Settings'],
            ['key'=>'settings.audit','label'=>'View business audit logs','group'=>'Settings'],
            ['key'=>'settings.roles_manage','label'=>'Manage custom roles and permissions','group'=>'Settings'],
        ]);
        $capabilities = array_map(fn ($capability) => $capability['key']==='rooms.catalog_manage' ? [...$capability,'group'=>'Settings'] : $capability, $capabilities);
        $capabilities = array_merge($capabilities, [
            ['key'=>'dashboard.occupancy','label'=>'View dashboard occupancy','group'=>'Dashboard'],
            ['key'=>'dashboard.arrivals','label'=>'View dashboard arrivals','group'=>'Dashboard'],
            ['key'=>'dashboard.departures','label'=>'View dashboard departures','group'=>'Dashboard'],
            ['key'=>'dashboard.alerts','label'=>'View overdue departure alerts','group'=>'Dashboard'],
            ['key'=>'dashboard.housekeeping','label'=>'View dashboard housekeeping summary','group'=>'Dashboard'],
            ['key'=>'dashboard.revenue','label'=>'View dashboard room charge summary','group'=>'Dashboard'],
            ['key'=>'dashboard.finance','label'=>'View dashboard accounting summary','group'=>'Dashboard'],
            ['key'=>'dashboard.quick_actions','label'=>'View dashboard quick actions','group'=>'Dashboard'],
        ]);
        $scoped = [
            'admin'=>['housekeeping.assigned','maintenance.assigned','staff.manage','finance.approve'],
            'front_desk'=>[],
            'housekeeping'=>['housekeeping.assigned'],
            'maintenance'=>['maintenance.assigned'],
        ];
        $labels = [
            'admin'=>['label'=>'Admin','description'=>'Property administration, front desk and authorized financial reviews. Some operations require independent review.'],
            'front_desk'=>['label'=>'Front Desk','description'=>'Reservations, check-in/out, guest billing and routine cashier operations; no manager authorizations.'],
            'housekeeping'=>['label'=>'Housekeeping','description'=>'Update own assigned cleaning tasks and complete permitted physical inspections.'],
            'maintenance'=>['label'=>'Maintenance','description'=>'Update own assigned work orders without booking or financial access.'],
        ];
        $roles = [];
        foreach ($labels as $role => $details) {
            $default = EnsureHotelPermission::defaultProfile((int)$hotel->id, $role);
            $permissions = array_values(array_unique(array_merge(
                $default['permissions'],
                $role === 'admin' ? $scoped[$role] : []
            )));
            $roles[] = [
                'key'=>$role,
                ...$details,
                'permissions'=>$permissions,
                'editablePermissions'=>$default['permissions'],
                'defaultEditablePermissions'=>$role === 'admin' ? [] : EnsureHotelPermission::forRole($role),
                'defaultRevision'=>$default['revision'],
                'retired'=>$default['retired'],
                'baseStaffCount'=>$hotel->memberships()->where('role',$role)->count(),
                'customEditablePermissions'=>EnsureHotelPermission::customForRole($role),
                'activeStaff'=>$hotel->memberships()->where('role',$role)->where('is_active',true)->count(),
            ];
        }
        return response()->json([
            'data'=>[
                'roles'=>$roles,
                'capabilities'=>$capabilities,
                'note'=>'Role defaults only. Actual access is checked against the active hotel membership, authentication capabilities, task assignment, transaction state and independent-review requirements on every action.',
                'editable'=>true,
                'editScope'=>'Custom roles may combine explicitly supported read-only reports and dashboard metrics across base roles. Operational writes remain scoped to the base role; administrator privileges cannot be delegated.',
            ],
        ]);
    }

    public function index(Hotel $hotel): JsonResponse
    {
        return response()->json(['data'=>$this->staffList($hotel)]);
    }

    /**
     * Administrator-created accounts have an initial password that the
     * employee must replace before any hotel operation is authorized.
     * Never return, log or audit the password or its hash.
     */
    public function createAccount(Request $request, Hotel $hotel): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => ['required', 'email', 'max:255'],
            'role' => ['required', Rule::in(self::ROLES)],
            'password' => ['required', 'confirmed', PasswordRule::min(12)->mixedCase()->numbers()],
        ]);

        $name = trim($data['name']);
        $email = strtolower(trim($data['email']));
        if ($name === '') {
            throw ValidationException::withMessages(['name' => ['A full name is required.']]);
        }

        $targetId = DB::transaction(function () use ($hotel, $request, $data, $name, $email): int {
            // Serialize administrator onboarding for this property.
            DB::table('hotels')->where('id', $hotel->id)->lockForUpdate()->first();
            EnsureHotelPermission::requireAssignable((int)$hotel->id, $data['role']);
            if (User::whereRaw('LOWER(email) = ?', [$email])->exists()) {
                throw ValidationException::withMessages([
                    'email' => ['This email already has an account. Attach the existing user instead.'],
                ]);
            }

            app(\App\Services\PlatformSubscriptionCapacity::class)->requireSpace((int) $hotel->id, 'staff');
            $user = User::create([
                'name' => $name,
                'email' => $email,
                'password' => Hash::make($data['password']),
                'is_active' => true,
                'must_change_password' => true,
            ]);
            HotelMembership::create([
                'hotel_id' => $hotel->id,
                'user_id' => $user->id,
                'role' => $data['role'],
                'is_active' => true,
            ]);
            $this->audit($hotel, (int) $request->user()->id, (int) $user->id,
                'account_created', null, [
                    'role' => $data['role'], 'isActive' => true, 'passwordChangeRequired' => true,
                ]);
            return (int) $user->id;
        }, 3);
        SecurityLog::record('pms.security.staff.account_created', ['hotel_id' => (int) $hotel->id, 'actor_id' => (int) $request->user()->id, 'target_user_id' => $targetId]);

        return response()->json([
            'message' => 'Staff account created. The employee must change their initial password when they first sign in.',
            'data' => $this->staffList($hotel),
        ], 201);
    }

    public function attach(Request $request, Hotel $hotel): JsonResponse
    {
        $data=$request->validate([
            'email'=>['required','email','max:255'],
            'role'=>['required',Rule::in(self::ROLES)],
        ]);
        $user=User::whereRaw('LOWER(email) = ?', [strtolower(trim($data['email']))])->first();
        if (!$user || !$user->is_active) {
            throw ValidationException::withMessages(['email'=>['An existing active account with this email is required.']]);
        }

        DB::transaction(function () use ($hotel,$user,$data,$request): void {
            DB::table('hotels')->where('id',$hotel->id)->lockForUpdate()->first();
            EnsureHotelPermission::requireAssignable((int)$hotel->id, $data['role']);
            if (HotelMembership::where('hotel_id',$hotel->id)->where('user_id',$user->id)->exists()) {
                throw ValidationException::withMessages(['email'=>['This account already belongs to the hotel.']]);
            }
            app(\App\Services\PlatformSubscriptionCapacity::class)->requireSpace((int) $hotel->id, 'staff');
            HotelMembership::create([
                'hotel_id'=>$hotel->id,'user_id'=>$user->id,
                'role'=>$data['role'],'is_active'=>true,
            ]);
            $this->audit($hotel,(int)$request->user()->id,(int)$user->id,'attached',null,['role'=>$data['role'],'isActive'=>true]);
        });
        SecurityLog::record('pms.security.staff.attached', ['hotel_id' => (int) $hotel->id, 'actor_id' => (int) $request->user()->id, 'target_user_id' => (int) $user->id]);
        return response()->json(['data'=>$this->staffList($hotel)],201);
    }

    public function history(Request $request, Hotel $hotel): JsonResponse
    {
        $input=$request->validate(['per_page'=>['sometimes','integer','min:1','max:50']]);
        $page=DB::table('hotel_staff_events')
            ->leftJoin('users as audit_actor','audit_actor.id','=','hotel_staff_events.actor_id')
            ->leftJoin('users as audit_target','audit_target.id','=','hotel_staff_events.target_user_id')
            ->where('hotel_staff_events.hotel_id',$hotel->id)->orderByDesc('hotel_staff_events.id')
            ->paginate((int)($input['per_page']??20),['hotel_staff_events.*','audit_actor.name as actor_name','audit_target.name as target_name']);
        return response()->json([
            'data'=>$page->getCollection()->map(fn(object $row):array=>[
                'id'=>(string)$row->id,'actorId'=>(string)$row->actor_id,
                'actorName'=>$row->actor_name,'targetName'=>$row->target_name,
                'targetUserId'=>(string)$row->target_user_id,'action'=>$row->action,
                'before'=>$row->before_state?json_decode($row->before_state,true):null,
                'after'=>json_decode($row->after_state,true),'createdAt'=>$row->created_at,
            ])->values(),
            'meta'=>['page'=>$page->currentPage(),'perPage'=>$page->perPage(),
                'total'=>$page->total(),'totalPages'=>$page->lastPage()],
        ]);
    }

    public function update(Request $request, Hotel $hotel, string $userId): JsonResponse
    {
        $data=$request->validate([
            'role'=>['sometimes','required',Rule::in(self::ROLES)],
            'isActive'=>['sometimes','required','boolean'],
            'expectedRole'=>['sometimes','required',Rule::in(self::ROLES)],
            'expectedIsActive'=>['sometimes','required','boolean'],
            'permissions'=>['sometimes','array','max:100'],
            'permissions.*'=>['string','distinct','max:80'],
            'expectedPermissions'=>['sometimes','array','max:100'],
            'expectedPermissions.*'=>['string','distinct','max:80'],
        ]);

        $event = DB::transaction(function () use ($request,$hotel,$userId,$data): ?string {
            // Lock the hotel to serialize membership changes and preserve at least one administrator.
            DB::table('hotels')->where('id',$hotel->id)->lockForUpdate()->first();
            $m=HotelMembership::where('hotel_id',$hotel->id)
                ->where('user_id',$userId)->lockForUpdate()->firstOrFail();
            if ($m->is_owner) {
                abort(403, 'Hotel owner access cannot be changed through staff management.');
            }
            // Fail closed if another manager changed this staff membership after
            // the editor loaded. Prevents silent permission overwrites.
            if ((array_key_exists('expectedRole',$data) && $data['expectedRole']!==$m->role)
                || (array_key_exists('expectedIsActive',$data)
                    && (bool)$data['expectedIsActive']!==(bool)$m->is_active)) {
                abort(409, 'This employee’s access changed. Refresh staff before saving.');
            }
            if (array_key_exists('expectedPermissions',$data)
                && array_values($data['expectedPermissions']) !== EnsureHotelPermission::effectiveForMembership($m)) {
                abort(409, 'This employee’s permissions changed. Refresh staff before saving.');
            }
            if ($m->custom_role_id !== null && (array_key_exists('permissions',$data)
                || (array_key_exists('role',$data) && $data['role'] !== $m->role))) {
                throw ValidationException::withMessages(['role'=>['Remove the custom role assignment before changing individual access.']]);
            }
            if (array_key_exists('permissions',$data)) {
                if ($m->role === 'admin' || (string)$request->user()->id === (string)$m->user_id) {
                    throw ValidationException::withMessages(['permissions'=>['Administrator permissions cannot be customized.']]);
                }
                if (array_diff($data['permissions'],EnsureHotelPermission::forHotelRole((int)$hotel->id,$m->role))) {
                    throw ValidationException::withMessages(['permissions'=>['Permissions must belong to the employee’s existing role.']]);
                }
                foreach (self::PERMISSION_DEPENDENCIES as $action => $required) {
                    if (in_array($action, $data['permissions'], true)
                        && array_diff($required, $data['permissions'])) {
                        throw ValidationException::withMessages([
                            'permissions'=>['An enabled action requires its related read permissions.'],
                        ]);
                    }
                }
            }
            $nextRole=$data['role']??$m->role;
            $nextActive=$data['isActive']??$m->is_active;
            if ($nextRole !== $m->role || ($nextActive && !$m->is_active)) EnsureHotelPermission::requireAssignable((int)$hotel->id,$nextRole);
            if ($m->is_owner && (!$nextActive || $nextRole !== 'admin')) {
                throw ValidationException::withMessages(['role'=>['The hotel owner cannot be deactivated or demoted.']]);
            }
            if ((string)$request->user()->id===(string)$m->user_id
                && (!$nextActive || $nextRole!=='admin')) {
                throw ValidationException::withMessages(['role'=>['You cannot remove your own administrator access.']]);
            }
            if ($m->role==='admin' && $m->is_active && (!$nextActive || $nextRole!=='admin')) {
                $count=HotelMembership::where('hotel_id',$hotel->id)
                    ->where('role','admin')->where('is_active',true)->count();
                if ($count<=1) {
                    throw ValidationException::withMessages(['role'=>['The hotel must keep an active administrator.']]);
                }
            }
            if ($nextActive && ! $m->is_active) {
                app(\App\Services\PlatformSubscriptionCapacity::class)->requireSpace((int) $hotel->id, 'staff');
            }
            $base = EnsureHotelPermission::forHotelRole((int)$hotel->id,$nextRole);
            $chosen = array_key_exists('permissions',$data)
                ? array_values(array_intersect($base,$data['permissions']))
                : ($nextRole !== $m->role ? $base : EnsureHotelPermission::effectiveForMembership($m));
            $override = $m->custom_role_id !== null ? $m->permission_overrides : ($nextRole === 'admin' || $chosen === $base ? null : $chosen);
            $before=['role'=>$m->role,'isActive'=>(bool)$m->is_active,
                'permissions'=>EnsureHotelPermission::effectiveForMembership($m)];
            $after=['role'=>$nextRole,'isActive'=>(bool)$nextActive,'permissions'=>$chosen];
            if ($before!==$after) {
                $m->update(['role'=>$nextRole,'is_active'=>$nextActive,'permission_overrides'=>$override]);
                $action = array_key_exists('permissions',$data)?'permissions_updated':'updated';
                $this->audit($hotel,(int)$request->user()->id,(int)$m->user_id,$action,$before,$after);
                return $action;
            }
            return null;
        });
        if ($event !== null) {
            SecurityLog::record('pms.security.staff.'.$event, ['hotel_id' => (int) $hotel->id, 'actor_id' => (int) $request->user()->id, 'target_user_id' => (int) $userId]);
        }

        return response()->json(['data'=>$this->staffList($hotel)]);
    }

    private function audit(Hotel $hotel,int $actor,int $target,string $action,?array $before,array $after): void
    {
        DB::table('hotel_staff_events')->insert([
            'hotel_id'=>$hotel->id,'actor_id'=>$actor,'target_user_id'=>$target,
            'action'=>$action,'before_state'=>$before===null?null:json_encode($before,JSON_THROW_ON_ERROR),
            'after_state'=>json_encode($after,JSON_THROW_ON_ERROR),'created_at'=>now(),
        ]);
    }
}
