<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('online_booking_public_rates', function (Blueprint $table): void {
            $table->foreignId('room_type_id')->primary()->constrained('room_types')->cascadeOnDelete();
            $table->foreignId('rate_plan_id')->constrained('room_rate_plans')->restrictOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('online_booking_public_rates');
    }
};
