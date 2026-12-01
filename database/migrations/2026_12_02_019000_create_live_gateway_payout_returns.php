<?php
declare(strict_types=1);
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up():void {
        Schema::create('live_gateway_payout_returns',function(Blueprint $table):void {
            $table->uuid('payout_id')->primary();
            $table->foreign('payout_id')->references('id')->on('live_gateway_payouts')->restrictOnDelete();
            $table->foreignId('hotel_id')->constrained()->restrictOnDelete();
            $table->string('provider_transfer_id',160)->unique();
            $table->char('evidence_sha256',64);
            $table->unsignedBigInteger('amount_minor');
            $table->date('provider_return_date');
            $table->date('bank_return_date');
            $table->string('bank_reference',160);
            $table->string('statement_reference',160);
            $table->char('statement_sha256',64);
            $table->string('status',16);
            $table->foreignId('prepared_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('review_note',500)->nullable();
            $table->foreignId('journal_id')->nullable()->unique()->constrained('financial_posting_journals')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['hotel_id','bank_reference'],'gateway_return_bank_ref_unique');
            $table->index(['hotel_id','status']);
        });
    }
    public function down():void {
        if(\Illuminate\Support\Facades\DB::table('live_gateway_payout_returns')->exists())throw new \RuntimeException('Archive reviewed return history before rollback.');
        Schema::dropIfExists('live_gateway_payout_returns');
    }
};
