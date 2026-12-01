<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('online_booking_payments', function (Blueprint $table): void {
            $table->uuid('hold_id')->primary();
            $table->foreign('hold_id')->references('id')->on('online_booking_holds')->restrictOnDelete();
            $table->foreignId('hotel_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);
            $table->string('reference', 100)->unique();
            $table->string('status', 32);
            $table->string('provider_session_id', 160)->nullable()->unique();
            $table->string('provider_payment_id', 160)->nullable()->unique();
            $table->text('checkout_url_encrypted')->nullable();
            $table->unsignedBigInteger('provider_fee_minor')->nullable();
            $table->unsignedBigInteger('provider_net_minor')->nullable();
            $table->timestamp('observed_paid_at')->nullable();
            $table->string('exception_code', 80)->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamps();
            $table->index(['hotel_id', 'status', 'updated_at'], 'online_payment_queue_idx');
        });
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('online_booking_payments')->exists()) {
            throw new \RuntimeException('Reconcile and archive payment history before rollback.');
        }
        Schema::dropIfExists('online_booking_payments');
    }
};
