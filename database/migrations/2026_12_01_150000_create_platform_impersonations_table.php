<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('platform_impersonations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('actor_id');
            $table->unsignedBigInteger('target_user_id');
            $table->unsignedBigInteger('hotel_id');
            $table->string('reason', 500);
            // Application supplies explicit lifecycle dates. DATETIME avoids
            // legacy MySQL/MariaDB implicit TIMESTAMP defaults and auto-updates.
            $table->dateTime('started_at');
            $table->dateTime('expires_at');
            $table->dateTime('ended_at')->nullable();
            $table->string('end_reason', 40)->nullable();
            $table->index(['actor_id', 'started_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_impersonations');
    }
};
