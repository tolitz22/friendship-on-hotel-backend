<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        // Existing individual overrides predate these previously unguarded reads.
        // Custom role profiles are intentionally not broadened.
        $common = ['availability.read','rooms.read','housekeeping.read','maintenance.read','lost_found.read','lost_found.create','reports.demand','settings.readiness_history'];
        DB::table('hotel_memberships')->whereNull('custom_role_id')->whereNotNull('permission_overrides')
            ->whereIn('role',['front_desk','housekeeping','maintenance'])->chunkById(200,function ($members) use ($common): void {
                foreach ($members as $member) {
                    $old=json_decode($member->permission_overrides,true,512,JSON_THROW_ON_ERROR);
                    $add=$common;
                    if ($member->role==='front_desk' && in_array('reservation.read',$old,true)) {
                        $add[]='calendar.read'; $add[]='reports.forecast';
                    }
                    DB::table('hotel_memberships')->where('id',$member->id)->update([
                        'permission_overrides'=>json_encode(array_values(array_unique(array_merge($old,$add))),JSON_THROW_ON_ERROR),
                    ]);
                }
            });
    }
    public function down(): void
    {
        // Do not erase permission selections made by administrators after rollout.
    }
};
