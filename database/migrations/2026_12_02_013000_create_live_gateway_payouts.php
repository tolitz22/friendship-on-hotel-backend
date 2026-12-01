<?php
declare(strict_types=1);
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void
    {
        Schema::create('live_gateway_payouts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('hotel_id')->constrained()->restrictOnDelete();
            $table->string('provider_payout_id',120)->unique();
            $table->string('merchant_id',120);
            $table->string('organization_id',120);
            $table->char('credential_fingerprint',64);
            $table->char('bank_destination_sha256',64);
            $table->char('provider_evidence_sha256',64);
            $table->unsignedBigInteger('gross_minor');
            $table->unsignedBigInteger('fee_minor');
            $table->unsignedBigInteger('net_minor');
            $table->date('provider_deposit_date');
            $table->date('bank_deposit_date');
            $table->string('bank_reference',160);
            $table->string('statement_reference',160);
            $table->char('statement_sha256',64);
            $table->string('status',16);
            $table->foreignId('prepared_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('review_note',500)->nullable();
            $table->foreignId('journal_id')->nullable()->unique()->constrained('financial_posting_journals')->restrictOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->unique(['hotel_id','bank_reference'],'live_payout_bank_reference_unique');
            $table->index(['hotel_id','status']);
        });
        Schema::create('live_gateway_payout_items', function (Blueprint $table): void {
            $table->uuid('payout_id');
            $table->foreign('payout_id')->references('id')->on('live_gateway_payouts')->restrictOnDelete();
            $table->uuid('hold_id')->unique();
            $table->foreign('hold_id')->references('hold_id')->on('online_booking_live_receipts')->restrictOnDelete();
            $table->string('provider_payment_id',120)->unique();
            $table->string('balance_transaction_id',120)->unique();
            $table->unsignedBigInteger('gross_minor');
            $table->unsignedBigInteger('fee_minor');
            $table->unsignedBigInteger('net_minor');
            $table->primary(['payout_id','hold_id']);
        });
    }
    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('live_gateway_payouts')->exists()) throw new \RuntimeException('Reconcile live payout history before rollback.');
        Schema::dropIfExists('live_gateway_payout_items');
        Schema::dropIfExists('live_gateway_payouts');
    }
};
