<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('online_booking_analytics_sessions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('hotel_id')->constrained()->restrictOnDelete();
            $table->char('session_hash', 64);
            $table->string('source', 40)->default('direct');
            $table->string('medium', 40)->default('none');
            $table->string('campaign', 64)->default('none');
            $table->timestamp('searched_at')->nullable();
            $table->timestamp('selected_at')->nullable();
            $table->timestamps();
            $table->unique(['hotel_id', 'session_hash'], 'booking_analytics_session_unique');
            $table->index(['hotel_id', 'created_at'], 'booking_analytics_cohort_idx');
            $table->index('created_at', 'booking_analytics_retention_idx');
        });

        Schema::create('online_booking_analytics_holds', function (Blueprint $table): void {
            $table->foreignId('session_id')->constrained('online_booking_analytics_sessions')->cascadeOnDelete();
            $table->uuid('hold_id')->primary();
            $table->foreign('hold_id')->references('id')->on('online_booking_holds')->restrictOnDelete();
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('online_booking_analytics_holds');
        Schema::dropIfExists('online_booking_analytics_sessions');
    }
};
