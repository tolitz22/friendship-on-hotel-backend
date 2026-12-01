<?php
declare(strict_types=1);
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('live_gateway_exceptions', function(Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('hotel_id')->constrained()->restrictOnDelete();
            $table->string('merchant_id',120);
            $table->string('organization_id',120);
            $table->string('provider_payout_id',120);
            $table->string('provider_resource_id',120);
            $table->string('balance_transaction_id',120)->unique();
            $table->string('provider_payment_id',120);
            $table->string('kind',16);
            $table->uuid('hold_id')->nullable();
            $table->foreign('hold_id')->references('hold_id')->on('online_booking_live_receipts')->restrictOnDelete();
            $table->unsignedBigInteger('amount_minor');
            $table->unsignedBigInteger('fee_minor');
            $table->unsignedBigInteger('deduction_minor');
            $table->timestamp('provider_transaction_at');
            $table->char('evidence_sha256',64);
            $table->string('status',16)->default('pending');
            $table->foreignId('imported_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('review_note',500)->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->unique(['provider_resource_id','kind'],'gateway_exception_resource_unique');
            $table->index(['hotel_id','provider_payment_id'],'gateway_exception_payment_idx');
            $table->index(['hotel_id','status']);
        });
    }
    public function down(): void {
        if (\Illuminate\Support\Facades\DB::table('live_gateway_exceptions')->exists()) throw new \RuntimeException('Reconcile gateway exception history before rollback.');
        Schema::dropIfExists('live_gateway_exceptions');
    }
};
