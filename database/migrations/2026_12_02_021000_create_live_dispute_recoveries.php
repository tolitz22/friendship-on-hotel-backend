<?php
declare(strict_types=1);
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up():void {
        Schema::table('live_gateway_chargebacks',function(Blueprint $table):void{
            $table->date('original_paid_date')->nullable();$table->date('original_deduction_date')->nullable();
            $table->date('posting_business_date')->nullable();$table->string('historical_reason',500)->nullable();
        });
        Schema::create('live_dispute_recoveries',function(Blueprint $table):void {
            $table->uuid('exception_id')->primary();
            $table->foreign('exception_id')->references('exception_id')->on('live_gateway_chargebacks')->restrictOnDelete();
            $table->foreignId('hotel_id')->constrained()->restrictOnDelete();
            $table->string('provider_payout_id',120)->unique();$table->string('adjustment_id',120)->unique();
            $table->string('balance_transaction_id',120)->unique();$table->char('evidence_sha256',64);
            $table->unsignedBigInteger('amount_minor');$table->date('provider_deposit_date');$table->date('bank_date');
            $table->string('bank_reference',160);$table->string('decision_reference',160);$table->char('decision_sha256',64);
            $table->string('statement_reference',160);$table->char('statement_sha256',64);
            $table->string('status',16);$table->foreignId('prepared_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('journal_id')->nullable()->unique()->constrained('financial_posting_journals')->restrictOnDelete();
            $table->string('review_note',500)->nullable();$table->timestamps();
            $table->unique(['hotel_id','bank_reference'],'dispute_recovery_bank_unique');
            $table->unique(['hotel_id','decision_reference'],'dispute_recovery_decision_unique');
        });
    }
    public function down():void {
        if(\Illuminate\Support\Facades\DB::table('live_dispute_recoveries')->exists()
            ||\Illuminate\Support\Facades\DB::table('live_gateway_chargebacks')->whereNotNull('historical_reason')->exists())throw new \RuntimeException('Archive recovery and correction evidence before rollback.');
        Schema::dropIfExists('live_dispute_recoveries');
        Schema::table('live_gateway_chargebacks',fn(Blueprint $t)=>$t->dropColumn(['original_paid_date','original_deduction_date','posting_business_date','historical_reason']));
    }
};
