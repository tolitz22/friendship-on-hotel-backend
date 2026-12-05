<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rooms', function (Blueprint $table) {
            $table->text('notes')->nullable();
            $table->decimal('area_sqm', 10, 2)->nullable();
            $table->string('color', 7)->nullable();
            $table->string('bed_naming_strategy', 16)->nullable();
            $table->json('bed_names')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('rooms', function (Blueprint $table) {
            $table->dropColumn(['notes', 'area_sqm', 'color', 'bed_naming_strategy', 'bed_names']);
        });
    }
};
