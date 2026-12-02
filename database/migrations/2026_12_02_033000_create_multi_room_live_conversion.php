<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('gateway_provider_identity_claims', function (Blueprint $table): void {
            $table->id();
            $table->string('kind', 16);
            $table->string('provider_id', 160);
            $table->string('owner_kind', 20);
            $table->uuid('owner_id');
            $table->foreignId('hotel_id')->constrained()->restrictOnDelete();
            $table->timestamp('created_at');
            $table->unique(['kind','provider_id'],'gateway_identity_global_unique');
        });
        Schema::table('website_multi_room_checkouts', function (Blueprint $table): void {
            $table->string('payment_choice', 8)->default('hotel');
        });
        Schema::create('multi_room_live_receipts', function (Blueprint $table): void {
            $table->uuid('checkout_id')->primary();
            $table->foreign('checkout_id')->references('id')->on('website_multi_room_checkouts')->restrictOnDelete();
            $table->foreignId('hotel_id')->constrained()->restrictOnDelete();
            $table->string('merchant_id',120);
            $table->char('credential_fingerprint',64);
            $table->string('provider_session_id',120)->unique();
            $table->string('provider_payment_id',120)->unique();
            $table->char('quote_sha256',64);
            $table->char('evidence_sha256',64);
            $table->unsignedBigInteger('gross_minor');
            $table->unsignedBigInteger('fee_minor');
            $table->unsignedBigInteger('net_minor');
            $table->timestamp('provider_paid_at');
            $table->timestamp('verified_at');
            $table->string('status',24);
            $table->foreignId('receipt_journal_id')->nullable()->unique()->constrained('financial_posting_journals')->restrictOnDelete();
            $table->timestamps();
            $table->index(['hotel_id','status']);
        });
        Schema::create('multi_room_live_allocations', function (Blueprint $table): void {
            $table->id();
            $table->uuid('checkout_id');
            $table->foreign('checkout_id')->references('checkout_id')->on('multi_room_live_receipts')->restrictOnDelete();
            $table->unsignedSmallInteger('position');
            $table->foreignId('reservation_record_id')->unique()->constrained('reservation_records')->restrictOnDelete();
            $table->foreignId('folio_payment_record_id')->nullable()->unique()->constrained('folio_payment_records')->restrictOnDelete();
            $table->foreignId('deposit_journal_id')->nullable()->unique()->constrained('financial_posting_journals')->restrictOnDelete();
            $table->unsignedBigInteger('advance_minor');
            $table->unique(['checkout_id','position'],'multi_live_allocation_position');
        });
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('gateway_provider_identity_claims')->exists()
            || \Illuminate\Support\Facades\DB::table('multi_room_live_receipts')->exists()
            || \Illuminate\Support\Facades\DB::table('website_multi_room_checkouts')->where('payment_choice','online')->exists()) {
            throw new \RuntimeException('Archive and reconcile gateway identity and conversion history before rollback.');
        }
        Schema::dropIfExists('multi_room_live_allocations');
        Schema::dropIfExists('multi_room_live_receipts');
        Schema::table('website_multi_room_checkouts',fn(Blueprint $table)=>$table->dropColumn('payment_choice'));
        Schema::dropIfExists('gateway_provider_identity_claims');
    }
};
