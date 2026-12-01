<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('online_booking_live_receipts', function (Blueprint $table): void {
            $table->uuid('hold_id')->primary();
            $table->foreign('hold_id')->references('id')->on('online_booking_holds')->restrictOnDelete();
            $table->foreignId('hotel_id')->constrained()->restrictOnDelete();
            $table->string('merchant_id', 120);
            $table->string('provider_session_id', 120)->unique();
            $table->string('provider_payment_id', 120)->unique();
            $table->string('mode', 8);
            $table->char('currency', 3);
            $table->unsignedBigInteger('gross_minor');
            $table->unsignedBigInteger('fee_minor');
            $table->unsignedBigInteger('net_minor');
            $table->timestamp('provider_paid_at');
            $table->timestamp('verified_at');
            $table->char('evidence_sha256', 64);
            $table->string('status', 16)->default('verified');
            $table->foreignId('reservation_record_id')->nullable()->unique()->constrained('reservation_records')->restrictOnDelete();
            $table->foreignId('folio_payment_record_id')->nullable()->unique()->constrained('folio_payment_records')->restrictOnDelete();
            $table->foreignId('receipt_journal_id')->nullable()->unique()->constrained('financial_posting_journals')->restrictOnDelete();
            $table->foreignId('deposit_journal_id')->nullable()->unique()->constrained('financial_posting_journals')->restrictOnDelete();
            $table->timestamps();
            $table->index(['hotel_id', 'status'], 'live_gateway_receipt_queue_idx');
        });
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('online_booking_live_receipts')->exists()) {
            throw new \RuntimeException('Archive and reconcile live gateway receipts before rollback.');
        }
        Schema::dropIfExists('online_booking_live_receipts');
    }
};
