<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        $split = [
            'finance.collect'=>'cashier.write',
            'finance.incidental'=>'cashier.write',
            'cashier.open'=>'cashier.write',
            'cashier.close'=>'cashier.write',
            'cashier.recount'=>'cashier.write',
            'expense.cash_return'=>'cashier.write',
            'reports.reconciliation'=>'finance.read',
        ];
        foreach (['hotel_memberships'=>'permission_overrides','hotel_staff_roles'=>'permissions'] as $table=>$column) {
            DB::table($table)->whereNotNull($column)
                ->where($table==='hotel_memberships'?'role':'base_role','front_desk')
                ->chunkById(200,function ($rows) use ($table,$column,$split): void {
                    foreach ($rows as $row) {
                        $permissions=json_decode($row->{$column},true,512,JSON_THROW_ON_ERROR);
                        foreach ($split as $new=>$old) if (in_array($old,$permissions,true)) $permissions[]=$new;
                        DB::table($table)->where('id',$row->id)->update([$column=>json_encode(array_values(array_unique($permissions)),JSON_THROW_ON_ERROR)]);
                    }
                });
        }
    }
    public function down(): void {}
};
