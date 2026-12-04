<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        // Preserve previously authorized actions for explicit grants during the split.
        $split = [
            'booking.cancel'=>'booking.create',
            'booking.add_room'=>'booking.create',
            'booking.transfer_room'=>'booking.assign_room',
            'booking.extend'=>'booking.check_out',
            'booking.departure_followup'=>'booking.check_out',
            'booking.no_show'=>'booking.check_in',
        ];
        foreach (['hotel_memberships'=>'permission_overrides','hotel_staff_roles'=>'permissions'] as $table=>$column) {
            $query=DB::table($table)->whereNotNull($column);
            if ($table==='hotel_memberships') $query->where('role','front_desk');
            else $query->where('base_role','front_desk');
            $query->chunkById(200,function ($rows) use ($table,$column,$split): void {
                foreach ($rows as $row) {
                    $permissions=json_decode($row->{$column},true,512,JSON_THROW_ON_ERROR);
                    foreach ($split as $new=>$old) {
                        if (in_array($old,$permissions,true)) $permissions[]=$new;
                    }
                    DB::table($table)->where('id',$row->id)->update([
                        $column=>json_encode(array_values(array_unique($permissions)),JSON_THROW_ON_ERROR),
                    ]);
                }
            });
        }
    }
    public function down(): void
    {
        // Preserve subsequent explicit permission selections.
    }
};
