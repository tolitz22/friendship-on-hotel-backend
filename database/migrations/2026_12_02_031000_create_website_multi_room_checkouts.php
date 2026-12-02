<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('website_multi_room_checkouts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('hotel_id')->constrained()->restrictOnDelete();
            $table->date('check_in');
            $table->date('check_out');
            $table->string('status', 16);
            $table->timestamp('expires_at');
            $table->char('secret_hash', 64);
            $table->char('quote_hash', 64);
            $table->json('quote_snapshot');
            $table->char('guest_fingerprint', 64)->nullable();
            $table->text('guest_payload')->nullable();
            $table->foreignId('group_reservation_id')->nullable()->unique()->constrained('group_reservations')->restrictOnDelete();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['hotel_id', 'secret_hash'], 'multi_checkout_secret_unique');
            $table->unique(['hotel_id', 'quote_hash'], 'multi_checkout_quote_unique');
            $table->index(['hotel_id', 'status', 'expires_at'], 'multi_checkout_expiry_idx');
            $table->index(['status', 'expires_at']);
        });
        Schema::create('website_multi_room_lines', function (Blueprint $table): void {
            $table->id();
            $table->uuid('checkout_id');
            $table->foreign('checkout_id')->references('id')->on('website_multi_room_checkouts')->restrictOnDelete();
            $table->foreignId('room_type_id')->constrained('room_types')->restrictOnDelete();
            $table->unsignedSmallInteger('position');
            $table->unique(['checkout_id', 'position']);
            $table->index(['room_type_id', 'checkout_id']);
        });
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('website_multi_room_checkouts')->exists()) {
            throw new \RuntimeException('Archive and reconcile multi-room checkout history before rollback.');
        }
        Schema::dropIfExists('website_multi_room_lines');
        Schema::dropIfExists('website_multi_room_checkouts');
    }
};
