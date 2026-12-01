<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('room_type_public_profiles', function (Blueprint $table): void {
            $table->foreignId('room_type_id')->primary()->constrained('room_types')->cascadeOnDelete();
            $table->text('description')->nullable();
            $table->json('amenities')->nullable();
            $table->string('bed_configuration', 120)->nullable();
            $table->unsignedInteger('max_adults');
            $table->unsignedInteger('max_children')->default(0);
            $table->unsignedInteger('display_order')->default(0);
            $table->boolean('visible')->default(false);
            $table->unsignedInteger('revision')->default(1);
            $table->timestamps();
        });
        Schema::create('room_type_public_photos', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('room_type_id')->constrained('room_types')->restrictOnDelete();
            $table->unsignedInteger('position');
            $table->longText('photo_data');
            $table->char('photo_hash', 64);
            $table->string('object_key', 255)->nullable();
            $table->string('photo_mime', 32)->nullable();
            $table->timestamps();
            $table->index(['room_type_id', 'position'], 'public_room_photo_order_idx');
        });
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('room_type_public_photos')->whereNotNull('object_key')->exists()) {
            throw new \RuntimeException('Remove or archive bucket gallery images before rolling back.');
        }
        Schema::dropIfExists('room_type_public_photos');
        Schema::dropIfExists('room_type_public_profiles');
    }
};
