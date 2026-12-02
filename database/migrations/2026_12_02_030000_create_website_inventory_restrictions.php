<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('website_inventory_restrictions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('hotel_id')->constrained()->restrictOnDelete();
            $table->foreignId('room_type_id')->constrained('room_types')->cascadeOnDelete();
            $table->date('stay_date');
            $table->unsignedInteger('revision');
            $table->unsignedSmallInteger('website_limit')->nullable();
            $table->unsignedSmallInteger('staff_reserve')->default(0);
            $table->boolean('stop_sell')->default(false);
            $table->boolean('closed_arrival')->default(false);
            $table->boolean('closed_departure')->default(false);
            $table->unsignedSmallInteger('min_nights')->nullable();
            $table->unsignedSmallInteger('max_nights')->nullable();
            $table->string('same_day_cutoff', 5)->nullable();
            $table->foreignId('updated_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['hotel_id', 'room_type_id', 'stay_date'], 'website_restriction_day_unique');
        });
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('website_inventory_restrictions')->exists()) {
            throw new \RuntimeException('Archive website restrictions before removing enforcement.');
        }
        Schema::dropIfExists('website_inventory_restrictions');
    }
};
