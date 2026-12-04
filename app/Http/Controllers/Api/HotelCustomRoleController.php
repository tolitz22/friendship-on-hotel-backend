<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Middleware\EnsureHotelPermission;
use App\Logging\SecurityLog;
use App\Models\Hotel;
use App\Models\HotelMembership;
use App\Models\HotelStaffRole;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class HotelCustomRoleController
{
    private const BASES = ['front_desk', 'housekeeping', 'maintenance'];

    private function present(HotelStaffRole $role): array
    {
        return [
            'id'=>(string)$role->id, 'name'=>$role->name, 'baseRole'=>$role->base_role,
            'permissions'=>$role->permissions, 'revision'=>$role->revision,
            'staffCount'=>HotelMembership::where('hotel_id',$role->hotel_id)->where('custom_role_id',$role->id)->count(),
        ];
    }

    public function index(Hotel $hotel): JsonResponse
    {
        return response()->json(['data'=>HotelStaffRole::where('hotel_id',$hotel->id)->orderBy('name')->get()
            ->map(fn($role)=>$this->present($role))->values()]);
    }

    private function input(Request $request, string $base, bool $creating): array
    {
        $data=$request->validate([
            'name'=>['required','string','max:80'],
            'permissions'=>['present','array','max:100'],
            'permissions.*'=>['string','distinct','max:80'],
            'expectedRevision'=>[$creating?'sometimes':'required','integer','min:1'],
        ]);
        $name=trim($data['name']);
        $key=mb_strtolower($name);
        if ($name==='' || in_array($key,['admin','owner','super admin','superadmin','platform admin','front desk','housekeeping','maintenance'],true)) {
            throw ValidationException::withMessages(['name'=>['Choose a unique custom role name, not a built-in role name.']]);
        }
        $allowed=EnsureHotelPermission::customForRole($base);
        if (!in_array($base,self::BASES,true) || array_diff($data['permissions'],$allowed)) {
            throw ValidationException::withMessages(['permissions'=>['Permissions must belong to the selected non-administrator base role.']]);
        }
        $dependencies=HotelStaffController::PERMISSION_DEPENDENCIES;
        foreach ($dependencies as $action=>$required) {
            if (in_array($action,$data['permissions'],true) && array_diff($required,$data['permissions'])) {
                throw ValidationException::withMessages(['permissions'=>['An enabled action requires its related read permissions.']]);
            }
        }
        return ['name'=>$name,'name_key'=>$key,'permissions'=>array_values(array_intersect($allowed,$data['permissions']))];
    }

    public function store(Request $request, Hotel $hotel): JsonResponse
    {
        $base=$request->validate(['baseRole'=>['required',Rule::in(self::BASES)]])['baseRole'];
        $values=$this->input($request,$base,true);
        $role=DB::transaction(function () use ($request,$hotel,$base,$values) {
            DB::table('hotels')->where('id',$hotel->id)->lockForUpdate()->first();
            $this->checkName($hotel,$values['name_key']);
            $role=HotelStaffRole::create([...$values,'hotel_id'=>$hotel->id,'base_role'=>$base,'revision'=>1]);
            $this->roleAudit($request,$hotel,$role,'created',null,$this->present($role));
            return $role;
        });
        SecurityLog::record('pms.security.staff.custom_role_created',['hotel_id'=>(int)$hotel->id,'actor_id'=>(int)$request->user()->id,'custom_role_id'=>(int)$role->id]);
        return response()->json(['data'=>$this->present($role)],201);
    }

    public function update(Request $request, Hotel $hotel, string $roleId): JsonResponse
    {
        $role=DB::transaction(function () use ($request,$hotel,$roleId) {
            DB::table('hotels')->where('id',$hotel->id)->lockForUpdate()->first();
            $role=HotelStaffRole::where('hotel_id',$hotel->id)->whereKey($roleId)->lockForUpdate()->firstOrFail();
            $values=$this->input($request,$role->base_role,false);
            if ((int)$request->input('expectedRevision')!==$role->revision) abort(409,'Role changed. Refresh before saving.');
            if ($request->has('baseRole') && $request->input('baseRole')!==$role->base_role) {
                throw ValidationException::withMessages(['baseRole'=>['The base role cannot be changed.']]);
            }
            $this->checkName($hotel,$values['name_key'],(int)$role->id);
            $members=HotelMembership::where('hotel_id',$hotel->id)->where('custom_role_id',$role->id)->get();
            $before=$members->mapWithKeys(fn($member)=>[$member->id=>$this->snapshot($member)])->all();
            $beforeRole=$this->present($role);
            $role->update([...$values,'revision'=>$role->revision+1]);
            $this->roleAudit($request,$hotel,$role,'updated',$beforeRole,$this->present($role));
            foreach ($members as $member) {
                $this->audit($request,$hotel,$member,'custom_role_updated',$before[$member->id],$this->snapshot($member));
            }
            return $role;
        });
        SecurityLog::record('pms.security.staff.custom_role_updated',['hotel_id'=>(int)$hotel->id,'actor_id'=>(int)$request->user()->id,'custom_role_id'=>(int)$role->id]);
        return response()->json(['data'=>$this->present($role)]);
    }

    public function assign(Request $request, Hotel $hotel, string $userId): JsonResponse
    {
        $data=$request->validate(['customRoleId'=>['present','nullable','integer','min:1'],
            'expectedCustomRoleId'=>['present','nullable','integer','min:1'],
            'expectedRole'=>['required',Rule::in(self::BASES)]]);
        $member=DB::transaction(function () use ($request,$hotel,$userId,$data) {
            DB::table('hotels')->where('id',$hotel->id)->lockForUpdate()->first();
            $member=HotelMembership::where('hotel_id',$hotel->id)->where('user_id',$userId)->lockForUpdate()->firstOrFail();
            if (!in_array($member->role,self::BASES,true) || (string)$member->user_id===(string)$request->user()->id) abort(403);
            if ($member->role!==$data['expectedRole'] || (string)$member->custom_role_id!==(string)$data['expectedCustomRoleId']) abort(409,'Employee access changed. Refresh before saving.');
            $before=$this->snapshot($member);
            if ($data['customRoleId']!==null) {
                $role=HotelStaffRole::where('hotel_id',$hotel->id)->whereKey($data['customRoleId'])->firstOrFail();
                if ($role->base_role!==$member->role) {
                    throw ValidationException::withMessages(['customRoleId'=>['Choose a role with the employee’s existing base role.']]);
                }
                // Explicit assignment replaces individual overrides with the shared profile.
                $member->update(['custom_role_id'=>$role->id,'permission_overrides'=>null]);
            } else {
                // Unassigning must not silently grant the base role's broader access.
                $member->update(['custom_role_id'=>null,'permission_overrides'=>array_values(array_intersect(EnsureHotelPermission::forHotelRole((int)$hotel->id,$member->role),$before['permissions']))]);
            }
            $this->audit($request,$hotel,$member,'custom_role_assigned',$before,$this->snapshot($member));
            return $member;
        });
        return response()->json(['data'=>$this->snapshot($member)]);
    }

    public function destroy(Request $request,Hotel $hotel,string $roleId): JsonResponse
    {
        $revision=$request->validate(['expectedRevision'=>['required','integer','min:1']])['expectedRevision'];
        DB::transaction(function () use ($request,$hotel,$roleId,$revision): void {
            DB::table('hotels')->where('id',$hotel->id)->lockForUpdate()->first();
            $role=HotelStaffRole::where('hotel_id',$hotel->id)->whereKey($roleId)->lockForUpdate()->firstOrFail();
            abort_if($role->revision!==(int)$revision,409,'Role changed. Refresh before deleting.');
            abort_if(HotelMembership::where('custom_role_id',$role->id)->exists(),409,'Remove all staff assignments, including inactive staff, before deleting this role.');
            $this->roleAudit($request,$hotel,$role,'deleted',$this->present($role),null);
            $role->delete();
        });
        SecurityLog::record('pms.security.staff.custom_role_deleted',['hotel_id'=>(int)$hotel->id,'actor_id'=>(int)$request->user()->id,'custom_role_id'=>(int)$roleId]);
        return response()->json(['message'=>'Custom role deleted.']);
    }

    public function history(Request $request,Hotel $hotel): JsonResponse
    {
        $page=DB::table('hotel_staff_role_events as e')->leftJoin('users as u','u.id','=','e.actor_id')
            ->where('e.hotel_id',$hotel->id)->orderByDesc('e.id')->paginate(30,['e.*','u.name as actor_name']);
        return response()->json(['data'=>$page->getCollection()->map(fn($row)=>[
            'id'=>(string)$row->id,'roleId'=>(string)$row->role_id,'roleName'=>$row->role_name,
            'actorId'=>(string)$row->actor_id,'actorName'=>$row->actor_name,'action'=>$row->action,
            'before'=>$row->before_state===null?null:json_decode($row->before_state,true),
            'after'=>$row->after_state===null?null:json_decode($row->after_state,true),'createdAt'=>$row->created_at,
        ])->values(),'meta'=>['page'=>$page->currentPage(),'totalPages'=>$page->lastPage(),'total'=>$page->total()]]);
    }

    private function roleAudit(Request $request,Hotel $hotel,HotelStaffRole $role,string $action,?array $before,?array $after): void
    {
        DB::table('hotel_staff_role_events')->insert([
            'hotel_id'=>$hotel->id,'role_id'=>$role->id,'role_name'=>$role->name,'actor_id'=>$request->user()->id,
            'action'=>$action,'before_state'=>$before===null?null:json_encode($before,JSON_THROW_ON_ERROR),
            'after_state'=>$after===null?null:json_encode($after,JSON_THROW_ON_ERROR),'created_at'=>now(),
        ]);
    }

    private function checkName(Hotel $hotel,string $key,?int $except=null): void
    {
        $query=HotelStaffRole::where('hotel_id',$hotel->id)->where('name_key',$key);
        if ($except!==null) $query->where('id','!=',$except);
        if ($query->exists()) throw ValidationException::withMessages(['name'=>['This role name is already used.']]);
    }

    private function snapshot(HotelMembership $member): array
    {
        return ['role'=>$member->role,'isActive'=>(bool)$member->is_active,
            'customRoleId'=>$member->custom_role_id===null?null:(string)$member->custom_role_id,
            'permissions'=>EnsureHotelPermission::effectiveForMembership($member)];
    }

    private function audit(Request $request,Hotel $hotel,HotelMembership $member,string $action,array $before,array $after): void
    {
        DB::table('hotel_staff_events')->insert([
            'hotel_id'=>$hotel->id,'actor_id'=>$request->user()->id,'target_user_id'=>$member->user_id,
            'action'=>$action,'before_state'=>json_encode($before,JSON_THROW_ON_ERROR),
            'after_state'=>json_encode($after,JSON_THROW_ON_ERROR),'created_at'=>now(),
        ]);
    }
}
