<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('group_payment_receipts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('hotel_id')->constrained()->restrictOnDelete();
            $table->foreignId('group_reservation_id')->constrained('group_reservations')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('request_key', 100);
            $table->char('payload_sha256', 64);
            $table->string('method', 32);
            $table->string('reference', 120);
            $table->unsignedBigInteger('amount_minor');
            $table->json('allocations');
            $table->timestamps();
            $table->unique(['hotel_id', 'request_key']);
            $table->unique(['hotel_id', 'method', 'reference']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('group_payment_receipts');
    }
};
