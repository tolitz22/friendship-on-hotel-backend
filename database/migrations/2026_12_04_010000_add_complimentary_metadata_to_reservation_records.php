<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reservation_records', function (Blueprint $table): void {
            $table->boolean('is_complimentary')->default(false);
            $table->string('complimentary_reason', 120)->nullable();
            $table->text('complimentary_remarks')->nullable();
            $table->unsignedBigInteger('complimentary_authorized_by')->nullable();
            $table->timestamp('complimentary_authorized_at')->nullable();
            $table->unsignedBigInteger('complimentary_room_value_minor')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('reservation_records', function (Blueprint $table): void {
            $table->dropColumn([
                'is_complimentary', 'complimentary_reason', 'complimentary_remarks',
                'complimentary_authorized_by', 'complimentary_authorized_at',
                'complimentary_room_value_minor',
            ]);
        });
    }
};
