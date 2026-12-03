<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('live_gateway_payout_multi_items', function (Blueprint $table): void {
            $table->uuid('payout_id');
            $table->foreign('payout_id')->references('id')->on('live_gateway_payouts')->restrictOnDelete();
            $table->uuid('checkout_id')->primary();
            $table->foreign('checkout_id')->references('checkout_id')->on('multi_room_live_receipts')->restrictOnDelete();
            $table->string('provider_payment_id',120)->unique();
            $table->string('balance_transaction_id',120)->unique();
            $table->unsignedBigInteger('gross_minor');
            $table->unsignedBigInteger('fee_minor');
            $table->unsignedBigInteger('net_minor');
        });
        // A durable common namespace prevents races between distinct payout
        // item tables and legacy refund/dispute recovery writers.
        Schema::create('gateway_payout_transaction_claims', function (Blueprint $table): void {
            $table->string('balance_transaction_id',120)->primary();
            $table->string('owner_kind',24);
            $table->uuid('owner_id');
            $table->foreignId('hotel_id')->constrained()->restrictOnDelete();
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        if (DB::table('live_gateway_payout_multi_items')->exists() || DB::table('gateway_payout_transaction_claims')->exists()) {
            throw new \RuntimeException('Reconcile payout assignment history before rollback.');
        }
        Schema::dropIfExists('gateway_payout_transaction_claims');
        Schema::dropIfExists('live_gateway_payout_multi_items');
    }
};
