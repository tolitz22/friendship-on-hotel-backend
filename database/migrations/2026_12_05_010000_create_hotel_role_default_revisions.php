<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('hotel_role_default_revisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('hotel_id')->constrained()->cascadeOnDelete();
            $table->string('base_role', 32);
            $table->unsignedInteger('revision');
            $table->json('permissions');
            $table->unsignedBigInteger('actor_id');
            $table->timestamp('created_at');
            $table->unique(['hotel_id', 'base_role', 'revision']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hotel_role_default_revisions');
    }
};
