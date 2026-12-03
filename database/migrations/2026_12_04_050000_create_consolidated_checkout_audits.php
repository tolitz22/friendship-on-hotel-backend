<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('consolidated_checkout_audits', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('hotel_id')->constrained();
            $table->unsignedBigInteger('reservation_record_id');
            $table->unsignedBigInteger('performed_by');
            $table->longText('snapshot');
            $table->char('snapshot_sha256', 64);
            $table->timestamp('created_at');
            $table->unique(['hotel_id', 'reservation_record_id'], 'consolidated_checkout_booking_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('consolidated_checkout_audits');
    }
};
