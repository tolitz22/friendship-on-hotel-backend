<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('booking_tax_snapshots', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('hotel_id');
            $table->unsignedBigInteger('reservation_record_id');
            $table->unsignedBigInteger('created_by');
            $table->string('currency', 3);
            $table->string('status', 24);
            $table->json('snapshot');
            $table->timestamp('created_at');
            $table->unique(['hotel_id', 'reservation_record_id'], 'booking_tax_snapshot_booking_unique');
            $table->foreign('hotel_id')->references('id')->on('hotels');
            $table->foreign('reservation_record_id')->references('id')->on('reservation_records');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('booking_tax_snapshots');
    }
};
