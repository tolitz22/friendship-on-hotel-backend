<?php
declare(strict_types=1);
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up():void {
        Schema::table('live_gateway_payouts',function(Blueprint $table):void{
            $table->unsignedBigInteger('refund_offset_minor')->default(0);
        });
        Schema::create('live_gateway_payout_refunds',function(Blueprint $table):void{
            $table->uuid('payout_id');
            $table->foreign('payout_id')->references('id')->on('live_gateway_payouts')->restrictOnDelete();
            $table->uuid('exception_id')->unique();
            $table->foreign('exception_id')->references('id')->on('live_gateway_exceptions')->restrictOnDelete();
            $table->string('balance_transaction_id',120)->unique();
            $table->unsignedBigInteger('deduction_minor');
            $table->char('evidence_sha256',64);
            $table->primary(['payout_id','exception_id']);
        });
    }
    public function down():void {
        if(\Illuminate\Support\Facades\DB::table('live_gateway_payout_refunds')->exists())throw new \RuntimeException('Archive reconciled mixed payouts before rollback.');
        Schema::dropIfExists('live_gateway_payout_refunds');
        Schema::table('live_gateway_payouts',fn(Blueprint $table)=>$table->dropColumn('refund_offset_minor'));
    }
};
