<?php
declare(strict_types=1);
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void
    {
        Schema::create('online_booking_live_sessions', function (Blueprint $table): void {
            $table->uuid('hold_id')->primary();
            $table->foreign('hold_id')->references('id')->on('online_booking_holds')->restrictOnDelete();
            $table->foreignId('hotel_id')->constrained()->restrictOnDelete();
            $table->string('merchant_id', 120);
            $table->char('credential_fingerprint', 64);
            $table->string('reference', 100)->unique();
            $table->unsignedBigInteger('amount_minor');
            $table->string('provider_session_id', 120)->nullable()->unique();
            $table->text('checkout_url_encrypted')->nullable();
            $table->string('status', 32);
            $table->string('exception_code', 80)->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamps();
            $table->index(['hotel_id', 'status', 'last_checked_at'], 'live_gateway_session_queue_idx');
        });
    }
    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('online_booking_live_sessions')->exists()) {
            throw new \RuntimeException('Reconcile live payment sessions before rollback.');
        }
        Schema::dropIfExists('online_booking_live_sessions');
    }
};
