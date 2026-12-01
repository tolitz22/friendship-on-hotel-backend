<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('online_booking_requests', function (Blueprint $table): void {
            $table->uuid('hold_id')->primary();
            $table->foreign('hold_id')->references('id')->on('online_booking_holds')->restrictOnDelete();
            $table->foreignId('hotel_id')->constrained()->restrictOnDelete();
            $table->string('status', 20)->default('pending');
            $table->char('guest_fingerprint', 64);
            $table->text('guest_payload')->nullable();
            $table->foreignId('reservation_record_id')->nullable()->unique()->constrained('reservation_records')->restrictOnDelete();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->index(['hotel_id', 'status', 'created_at'], 'online_booking_request_queue_idx');
        });
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('online_booking_requests')->exists()) {
            throw new \RuntimeException('Archive website booking requests before rolling back.');
        }
        Schema::dropIfExists('online_booking_requests');
    }
};
