<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('folio_night_tax_charge_evidence', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('hotel_id');
            $table->unsignedBigInteger('reservation_record_id');
            $table->unsignedBigInteger('folio_id');
            $table->unsignedBigInteger('folio_entry_id')->unique();
            $table->unsignedBigInteger('tax_policy_id');
            $table->date('stay_date');
            $table->string('classification', 24);
            $table->string('price_mode', 12);
            $table->unsignedInteger('rate_bps');
            $table->unsignedBigInteger('entered_minor');
            $table->unsignedBigInteger('base_minor');
            $table->unsignedBigInteger('tax_minor');
            $table->unsignedBigInteger('gross_minor');
            $table->string('review_token', 64);
            $table->timestamp('created_at');
            $table->index(['hotel_id', 'reservation_record_id'], 'night_tax_charge_booking_idx');
            $table->foreign('folio_entry_id')->references('id')->on('folio_entries');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('folio_night_tax_charge_evidence');
    }
};
