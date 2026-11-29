<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('reservation_pricing_revisions', function (Blueprint $table): void {
            $table->string('revision_mode', 24)->default('full');
            $table->unsignedBigInteger('retained_subtotal_minor')->default(0);
        });
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('reservation_pricing_revisions')->where('revision_mode', 'tax_delta')->exists()) {
            throw new \RuntimeException('Cannot remove revision mode while tax delta revisions exist.');
        }
        Schema::table('reservation_pricing_revisions', function (Blueprint $table): void {
            $table->dropColumn(['revision_mode', 'retained_subtotal_minor']);
        });
    }
};
