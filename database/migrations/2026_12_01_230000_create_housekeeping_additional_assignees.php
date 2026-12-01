<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('housekeeping_additional_assignees', function (Blueprint $table): void {
            $table->foreignId('hotel_id')->constrained()->restrictOnDelete();
            $table->foreignId('task_id')->constrained('housekeeping_tasks')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->primary(['task_id', 'user_id']);
            $table->index(['hotel_id', 'user_id', 'task_id'], 'hk_extra_staff_scope_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('housekeeping_additional_assignees');
    }
};
