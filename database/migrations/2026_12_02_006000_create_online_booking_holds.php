<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('online_booking_holds', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('hotel_id')->constrained()->restrictOnDelete();
            $table->foreignId('room_type_id')->constrained('room_types')->restrictOnDelete();
            $table->date('check_in');
            $table->date('check_out');
            $table->string('status', 16)->default('held');
            $table->timestamp('expires_at');
            $table->char('checkout_secret_hash', 64);
            $table->char('quote_token_hash', 64);
            $table->json('quote_snapshot');
            $table->timestamps();
            $table->unique(['hotel_id', 'checkout_secret_hash'], 'online_hold_checkout_unique');
            $table->unique(['hotel_id', 'quote_token_hash'], 'online_hold_quote_unique');
            $table->index(['hotel_id', 'room_type_id', 'status', 'expires_at'], 'online_hold_inventory_idx');
            $table->index(['status', 'expires_at'], 'online_hold_expiry_idx');
        });
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('online_booking_holds')->exists()) {
            throw new \RuntimeException('Archive and reconcile website hold history before rolling back.');
        }
        Schema::dropIfExists('online_booking_holds');
    }
};
