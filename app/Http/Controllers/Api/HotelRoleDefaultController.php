<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Middleware\EnsureHotelPermission;
use App\Models\Hotel;
use App\Models\HotelMembership;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class HotelRoleDefaultController
{
    public function update(Request $request, Hotel $hotel, string $baseRole): JsonResponse
    {
        abort_unless(in_array($baseRole, ['front_desk', 'housekeeping', 'maintenance'], true), 403);
        $data = $request->validate([
            'permissions'=>['present','array','max:100'],
            'permissions.*'=>['string','distinct','max:80'],
            'expectedRevision'=>['required','integer','min:0'],
        ]);
        $allowed = EnsureHotelPermission::forRole($baseRole);
        if (array_diff($data['permissions'], $allowed)) {
            throw ValidationException::withMessages(['permissions'=>['Permissions must belong to this operational role. Use a custom role for additional delegated access.']]);
        }
        foreach (HotelStaffController::PERMISSION_DEPENDENCIES as $action => $required) {
            if (in_array($action, $data['permissions'], true) && array_diff($required, $data['permissions'])) {
                throw ValidationException::withMessages(['permissions'=>['An enabled action requires its related read permissions.']]);
            }
        }
        $selected = array_values(array_intersect($allowed, $data['permissions']));
        $profile = DB::transaction(function () use ($request, $hotel, $baseRole, $data, $selected) {
            DB::table('hotels')->where('id', $hotel->id)->lockForUpdate()->first();
            abort_unless(HotelMembership::where('hotel_id', $hotel->id)->where('user_id', $request->user()->id)
                ->where('role', 'admin')->where('is_active', true)->exists(), 403);
            $before = EnsureHotelPermission::defaultProfile((int)$hotel->id, $baseRole);
            abort_if($before['revision'] !== (int)$data['expectedRevision'], 409, 'Role changed. Refresh before saving.');
            abort_if($before['retired'],409,'Restore this role before editing.');
            if ($before['permissions'] === $selected) return $before;
            $revision = $before['revision'] + 1;
            DB::table('hotel_role_default_revisions')->insert([
                'hotel_id'=>$hotel->id, 'base_role'=>$baseRole, 'revision'=>$revision,
                'permissions'=>json_encode($selected, JSON_THROW_ON_ERROR), 'before_permissions'=>json_encode($before['permissions'], JSON_THROW_ON_ERROR), 'retired'=>false, 'actor_id'=>$request->user()->id, 'created_at'=>now(),
            ]);
            return ['permissions'=>$selected, 'revision'=>$revision, 'retired'=>false];
        });
        return response()->json(['data'=>$profile]);
    }

    public function retire(Request $request, Hotel $hotel, string $baseRole): JsonResponse
    {
        return $this->changeLifecycle($request, $hotel, $baseRole, true);
    }

    public function restore(Request $request, Hotel $hotel, string $baseRole): JsonResponse
    {
        return $this->changeLifecycle($request, $hotel, $baseRole, false);
    }

    private function changeLifecycle(Request $request, Hotel $hotel, string $baseRole, bool $retired): JsonResponse
    {
        abort_unless(in_array($baseRole, ['front_desk','housekeeping','maintenance'], true),403);
        $data = $request->validate(['expectedRevision'=>['required','integer','min:0']]);
        $profile = DB::transaction(function () use ($request,$hotel,$baseRole,$retired,$data) {
            DB::table('hotels')->where('id',$hotel->id)->lockForUpdate()->first();
            abort_unless(HotelMembership::where('hotel_id',$hotel->id)->where('user_id',$request->user()->id)
                ->where('role','admin')->where('is_active',true)->exists(),403);
            $before=EnsureHotelPermission::defaultProfile((int)$hotel->id,$baseRole);
            abort_if($before['revision'] !== (int)$data['expectedRevision'],409,'Role changed. Refresh before continuing.');
            if ($before['retired'] === $retired) return $before;
            if ($retired) {
                abort_if(HotelMembership::where('hotel_id',$hotel->id)->where('role',$baseRole)->exists(),409,'Reassign all staff, including inactive staff, before deleting this default role.');
                abort_if(DB::table('staff_invitations')->where('hotel_id',$hotel->id)->where('role',$baseRole)
                    ->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at','>',now())->exists(),409,'Revoke pending invitations before deleting this role.');
            }
            $revision=$before['revision']+1;
            $permissions=json_encode($before['permissions'],JSON_THROW_ON_ERROR);
            DB::table('hotel_role_default_revisions')->insert([
                'hotel_id'=>$hotel->id,'base_role'=>$baseRole,'revision'=>$revision,
                'permissions'=>$permissions,'before_permissions'=>$permissions,'retired'=>$retired,
                'actor_id'=>$request->user()->id,'created_at'=>now(),
            ]);
            return ['permissions'=>$before['permissions'],'revision'=>$revision,'retired'=>$retired];
        });
        return response()->json(['data'=>$profile]);
    }

    public function history(Request $request, Hotel $hotel): JsonResponse
    {
        $page=DB::table('hotel_role_default_revisions as r')
            ->leftJoin('users as u','u.id','=','r.actor_id')
            ->leftJoin('hotel_role_default_revisions as p',function($join){
                $join->on('p.hotel_id','=','r.hotel_id')->on('p.base_role','=','r.base_role')
                    ->on('p.revision','=',DB::raw('r.revision - 1'));
            })->where('r.hotel_id',$hotel->id)->orderByDesc('r.id')
            ->paginate(30,['r.*','u.name as actor_name','p.permissions as previous_permissions','p.retired as previous_retired']);
        return response()->json(['data'=>$page->getCollection()->map(function($row){
            $before=$row->before_permissions??$row->previous_permissions;
            return [
                'id'=>(string)$row->id,'baseRole'=>$row->base_role,'revision'=>(int)$row->revision,
                'actorName'=>$row->actor_name,'createdAt'=>$row->created_at,
                'action'=>(bool)$row->retired?'retired':((bool)$row->previous_retired?'restored':'updated'),
                'before'=>$before===null?null:json_decode($before,true,512,JSON_THROW_ON_ERROR),
                'after'=>json_decode($row->permissions,true,512,JSON_THROW_ON_ERROR),
            ];
        })->values(),'meta'=>['page'=>$page->currentPage(),'totalPages'=>$page->lastPage(),'total'=>$page->total()]]);
    }
}
