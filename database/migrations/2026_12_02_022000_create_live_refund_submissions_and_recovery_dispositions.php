<?php
declare(strict_types=1);
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up():void {
        Schema::create('live_refund_submissions',function(Blueprint $t):void {
            $t->uuid('hold_id')->primary();$t->foreign('hold_id')->references('hold_id')->on('online_booking_live_receipts')->restrictOnDelete();
            $t->foreignId('hotel_id')->constrained()->restrictOnDelete();
            $t->string('provider_payment_id',160)->unique();$t->string('merchant_id',120);$t->char('credential_fingerprint',64);
            $t->uuid('request_id')->unique();$t->unsignedBigInteger('amount_minor');$t->string('reason',500);
            $t->string('status',24);$t->foreignId('prepared_by')->constrained('users')->restrictOnDelete();
            $t->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->string('approval_note',500)->nullable();$t->string('provider_refund_id',160)->nullable()->unique();
            $t->string('provider_status',24)->nullable();$t->char('evidence_sha256',64)->nullable();$t->timestamp('attempted_at')->nullable();
            $t->timestamps();$t->index(['hotel_id','status']);
        });
        Schema::create('live_recovery_dispositions',function(Blueprint $t):void {
            $t->uuid('exception_id')->primary();$t->foreign('exception_id')->references('exception_id')->on('live_dispute_recoveries')->restrictOnDelete();
            $t->foreignId('hotel_id')->constrained()->restrictOnDelete();$t->unsignedBigInteger('amount_minor');
            $t->date('bank_date');$t->string('bank_reference',160);$t->string('statement_reference',160);$t->char('statement_sha256',64);
            $t->string('recipient_evidence_reference',160);$t->char('recipient_evidence_sha256',64);
            $t->string('status',16);$t->foreignId('prepared_by')->constrained('users')->restrictOnDelete();
            $t->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();$t->string('review_note',500)->nullable();
            $t->foreignId('journal_id')->nullable()->unique()->constrained('financial_posting_journals')->restrictOnDelete();
            $t->timestamps();$t->unique(['hotel_id','bank_reference'],'recovery_disposition_bank_unique');
        });
    }
    public function down():void {
        if(\Illuminate\Support\Facades\DB::table('live_refund_submissions')->exists()||\Illuminate\Support\Facades\DB::table('live_recovery_dispositions')->exists())throw new \RuntimeException('Archive refund and disposition evidence before rollback.');
        Schema::dropIfExists('live_recovery_dispositions');Schema::dropIfExists('live_refund_submissions');
    }
};
