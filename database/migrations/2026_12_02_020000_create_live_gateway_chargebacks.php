<?php
declare(strict_types=1);
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up():void {
        Schema::create('live_gateway_chargebacks',function(Blueprint $table):void {
            $table->uuid('exception_id')->primary();
            $table->foreign('exception_id')->references('id')->on('live_gateway_exceptions')->restrictOnDelete();
            $table->foreignId('hotel_id')->constrained()->restrictOnDelete();
            $table->uuid('hold_id')->unique();
            $table->foreign('hold_id')->references('hold_id')->on('online_booking_live_receipts')->restrictOnDelete();
            $table->foreignId('journal_id')->unique()->constrained('financial_posting_journals')->restrictOnDelete();
            $table->string('decision_reference',160);
            $table->char('decision_sha256',64);
            $table->date('decision_date');
            $table->foreignId('posted_by')->constrained('users')->restrictOnDelete();
            $table->string('note',500);
            $table->timestamp('created_at');
            $table->unique(['hotel_id','decision_reference'],'gateway_chargeback_decision_unique');
        });
    }
    public function down():void {
        if(\Illuminate\Support\Facades\DB::table('live_gateway_chargebacks')->exists())throw new \RuntimeException('Archive posted chargebacks before rollback.');
        Schema::dropIfExists('live_gateway_chargebacks');
    }
};
