<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        foreach (['hotel_memberships'=>'permission_overrides','hotel_staff_roles'=>'permissions'] as $table=>$column) {
            DB::table($table)->whereNotNull($column)->chunkById(200,function ($rows) use ($table,$column): void {
                foreach ($rows as $row) {
                    $permissions=json_decode($row->{$column},true,512,JSON_THROW_ON_ERROR);
                    if (in_array('booking.create',$permissions,true)||in_array('reservation.read',$permissions,true)) $permissions[]='rates.read';
                    if (in_array('booking.assign_room',$permissions,true)) $permissions[]='inventory.blocks.read';
                    DB::table($table)->where('id',$row->id)->update([$column=>json_encode(array_values(array_unique($permissions)),JSON_THROW_ON_ERROR)]);
                }
            });
        }
    }
    public function down(): void {}
};
