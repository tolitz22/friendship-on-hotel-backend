<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('hotel_staff_roles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('hotel_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('name_key', 80);
            $table->string('base_role', 32);
            $table->json('permissions');
            $table->unsignedInteger('revision')->default(1);
            $table->timestamps();
            $table->unique(['hotel_id', 'name_key']);
        });
        Schema::table('hotel_memberships', function (Blueprint $table): void {
            $table->foreignId('custom_role_id')->nullable()->constrained('hotel_staff_roles')->restrictOnDelete();
        });
    }
    public function down(): void
    {
        Schema::table('hotel_memberships', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('custom_role_id');
        });
        Schema::dropIfExists('hotel_staff_roles');
    }
};
