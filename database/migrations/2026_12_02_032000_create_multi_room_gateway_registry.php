<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('multi_room_gateway_attempts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('hotel_id')->constrained()->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->string('request_key', 100);
            $table->char('request_hash', 64);
            $table->string('reference', 100)->unique();
            $table->char('credential_fingerprint', 64);
            $table->json('quote_snapshot');
            $table->char('quote_hash', 64);
            $table->unsignedBigInteger('gross_minor');
            $table->timestamp('expires_at');
            $table->string('status', 32);
            $table->string('provider_session_id', 120)->nullable()->unique();
            $table->text('checkout_url_encrypted')->nullable();
            $table->string('exception_code', 80)->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamps();
            $table->unique(['hotel_id', 'request_key'], 'multi_gateway_request_unique');
            $table->index(['hotel_id','status','last_checked_at'], 'multi_gateway_queue_idx');
        });
        Schema::create('multi_room_gateway_receipts', function (Blueprint $table): void {
            $table->uuid('attempt_id')->primary();
            $table->foreign('attempt_id')->references('id')->on('multi_room_gateway_attempts')->restrictOnDelete();
            $table->foreignId('hotel_id')->constrained()->restrictOnDelete();
            $table->string('provider_session_id', 120)->unique();
            $table->string('provider_payment_id', 120)->unique();
            $table->string('mode', 8);
            $table->char('currency', 3);
            $table->unsignedBigInteger('gross_minor');
            $table->unsignedBigInteger('fee_minor');
            $table->unsignedBigInteger('net_minor');
            $table->timestamp('provider_paid_at');
            $table->timestamp('verified_at');
            $table->char('evidence_sha256', 64);
            $table->string('status', 32);
            $table->timestamps();
        });
        Schema::create('multi_room_gateway_allocations', function (Blueprint $table): void {
            $table->id();
            $table->uuid('attempt_id');
            $table->foreign('attempt_id')->references('attempt_id')->on('multi_room_gateway_receipts')->restrictOnDelete();
            $table->foreignId('room_type_id')->constrained('room_types')->restrictOnDelete();
            $table->unsignedSmallInteger('position');
            $table->unsignedBigInteger('room_total_minor');
            $table->unsignedBigInteger('tax_minor');
            $table->unsignedBigInteger('advance_minor');
            $table->unsignedBigInteger('security_minor');
            $table->unique(['attempt_id','position'], 'multi_gateway_allocation_unique');
        });
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('multi_room_gateway_attempts')->exists()) {
            throw new \RuntimeException('Archive gateway evidence before removing the registry.');
        }
        Schema::dropIfExists('multi_room_gateway_allocations');
        Schema::dropIfExists('multi_room_gateway_receipts');
        Schema::dropIfExists('multi_room_gateway_attempts');
    }
};
