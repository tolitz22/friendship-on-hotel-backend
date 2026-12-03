<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('consolidated_payment_receipts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('hotel_id')->constrained();
            $table->unsignedBigInteger('booking_id');
            $table->unsignedBigInteger('actor_id');
            $table->string('request_key', 100);
            $table->string('method', 20);
            $table->string('reference', 120);
            $table->char('payload_sha256', 64);
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);
            $table->text('receipt_snapshot');
            $table->timestamps();
            $table->unique(['hotel_id', 'request_key'], 'consolidated_receipt_key_unique');
            $table->unique(['hotel_id', 'method', 'reference'], 'consolidated_receipt_reference_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('consolidated_payment_receipts');
    }
};
