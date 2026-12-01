<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sandbox_gateway_payouts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('hotel_id')->constrained()->restrictOnDelete();
            $table->string('reference', 120);
            $table->string('evidence_reference', 160);
            $table->char('payload_hash', 64);
            $table->unsignedBigInteger('gross_minor');
            $table->unsignedBigInteger('fee_minor');
            $table->unsignedBigInteger('net_minor');
            $table->string('status', 16);
            $table->foreignId('prepared_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('review_note', 500)->nullable();
            $table->timestamps();
            $table->unique(['hotel_id', 'reference'], 'sandbox_payout_reference_unique');
            $table->unique(['hotel_id', 'evidence_reference'], 'sandbox_payout_evidence_unique');
            $table->index(['hotel_id', 'status']);
        });
        Schema::create('sandbox_gateway_payout_items', function (Blueprint $table): void {
            $table->uuid('payout_id');
            $table->foreign('payout_id')->references('id')->on('sandbox_gateway_payouts')->restrictOnDelete();
            $table->uuid('hold_id');
            $table->foreign('hold_id')->references('hold_id')->on('online_booking_payments')->restrictOnDelete();
            $table->string('provider_payment_id', 160);
            $table->unsignedBigInteger('gross_minor');
            $table->unsignedBigInteger('fee_minor');
            $table->unsignedBigInteger('net_minor');
            $table->primary(['payout_id', 'hold_id']);
        });
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('sandbox_gateway_payouts')->exists()) {
            throw new \RuntimeException('Archive sandbox payout evidence before rollback.');
        }
        Schema::dropIfExists('sandbox_gateway_payout_items');
        Schema::dropIfExists('sandbox_gateway_payouts');
    }
};
