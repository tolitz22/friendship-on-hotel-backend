<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('reservation_room_transfers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('hotel_id')->constrained()->restrictOnDelete();
            $table->foreignId('reservation_record_id')->constrained('reservation_records')->restrictOnDelete();
            $table->foreignId('from_room_id')->constrained('rooms')->restrictOnDelete();
            $table->foreignId('to_room_id')->constrained('rooms')->restrictOnDelete();
            $table->foreignId('housekeeping_task_id')->unique()->constrained('housekeeping_tasks')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->date('effective_date');
            $table->string('reason', 300);
            $table->timestamp('created_at');
            $table->index(['hotel_id','reservation_record_id','id'], 'room_transfer_booking_idx');
            $table->index(['hotel_id','from_room_id'], 'room_transfer_origin_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reservation_room_transfers');
    }
};
