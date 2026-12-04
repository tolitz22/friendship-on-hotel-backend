<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('hotel_staff_role_events',function(Blueprint $table):void {
            $table->id();
            $table->foreignId('hotel_id')->constrained()->cascadeOnDelete();
            // Historical role IDs are retained after deletion.
            $table->unsignedBigInteger('role_id');
            $table->string('role_name',80);
            $table->unsignedBigInteger('actor_id');
            $table->string('action',32);
            $table->json('before_state')->nullable();
            $table->json('after_state')->nullable();
            $table->timestamp('created_at');
            $table->index(['hotel_id','id']);
        });
        foreach (['hotel_memberships'=>'permission_overrides','hotel_staff_roles'=>'permissions'] as $table=>$column) {
            DB::table($table)->whereNotNull($column)->chunkById(200,function($rows) use ($table,$column):void {
                foreach ($rows as $row) {
                    $p=json_decode($row->{$column},true,512,JSON_THROW_ON_ERROR);
                    $role=$table==='hotel_memberships'?$row->role:$row->base_role;
                    if ($role==='front_desk') {
                        if (in_array('rooms.read',$p,true)&&in_array('reservation.read',$p,true)) $p[]='dashboard.occupancy';
                        if (in_array('reservation.read',$p,true)) array_push($p,'dashboard.arrivals','dashboard.departures','dashboard.alerts');
                    }
                    if ($role==='housekeeping'&&in_array('housekeeping.read',$p,true)) $p[]='dashboard.housekeeping';
                    if (count(array_intersect($p,['booking.create','booking.check_in','booking.check_out','booking.extend','housekeeping.read','maintenance.read','rooms.read']))) $p[]='dashboard.quick_actions';
                    DB::table($table)->where('id',$row->id)->update([$column=>json_encode(array_values(array_unique($p)),JSON_THROW_ON_ERROR)]);
                }
            });
        }
    }
    public function down(): void { Schema::dropIfExists('hotel_staff_role_events'); }
};
