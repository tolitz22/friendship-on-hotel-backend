<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reservation_records', function (Blueprint $table): void {
            // Historical and other unclassified records must not invent a channel.
            $table->string('booking_source', 24)->default('unknown');
            $table->index(['hotel_id', 'booking_source'], 'reservation_hotel_booking_source_idx');
        });
    }

    public function down(): void
    {
        Schema::table('reservation_records', function (Blueprint $table): void {
            $table->dropIndex('reservation_hotel_booking_source_idx');
            $table->dropColumn('booking_source');
        });
    }
};
