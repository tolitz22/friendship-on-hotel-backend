<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('multi_room_deposit_applications', function (Blueprint $table): void {
            $table->foreignId('allocation_id')->primary()->constrained('folio_settlement_allocations')->restrictOnDelete();
            $table->foreignId('hotel_id')->constrained()->restrictOnDelete();
            $table->foreignId('room_allocation_id')->constrained('multi_room_live_allocations')->restrictOnDelete();
            $table->foreignId('assessment_id')->constrained('financial_folio_night_assessments')->restrictOnDelete();
            $table->foreignId('journal_id')->unique()->constrained('financial_posting_journals')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->unique(['room_allocation_id','assessment_id'],'multi_deposit_night_unique');
        });
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('multi_room_deposit_applications')->exists()) {
            throw new \RuntimeException('Reconcile multi-room deposit applications before rollback.');
        }
        Schema::dropIfExists('multi_room_deposit_applications');
    }
};
