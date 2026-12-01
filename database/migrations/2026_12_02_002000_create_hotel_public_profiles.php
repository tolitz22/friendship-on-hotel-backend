<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hotel_public_profiles', function (Blueprint $table): void {
            $table->foreignId('hotel_id')->primary()->constrained('hotels')->cascadeOnDelete();
            $table->string('slug', 80)->nullable()->unique();
            $table->string('public_name', 120)->nullable();
            $table->text('description')->nullable();
            $table->string('address', 300)->nullable();
            $table->string('contact_email', 255)->nullable();
            $table->string('contact_phone', 40)->nullable();
            $table->string('check_in_time', 5)->default('14:00');
            $table->string('check_out_time', 5)->default('12:00');
            $table->boolean('publication_ready')->default(false);
            $table->unsignedInteger('revision')->default(1);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hotel_public_profiles');
    }
};
