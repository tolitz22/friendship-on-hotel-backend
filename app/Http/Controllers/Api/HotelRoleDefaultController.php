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
            if ($before['permissions'] === $selected) return $before;
            $revision = $before['revision'] + 1;
            DB::table('hotel_role_default_revisions')->insert([
                'hotel_id'=>$hotel->id, 'base_role'=>$baseRole, 'revision'=>$revision,
                'permissions'=>json_encode($selected, JSON_THROW_ON_ERROR), 'actor_id'=>$request->user()->id, 'created_at'=>now(),
            ]);
            return ['permissions'=>$selected, 'revision'=>$revision];
        });
        return response()->json(['data'=>$profile]);
    }
}
