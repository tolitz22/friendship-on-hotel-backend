<?php
declare(strict_types=1);
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up():void {
        Schema::create('live_gateway_events',function(Blueprint $table):void {
            $table->uuid('id')->primary();
            $table->foreignId('hotel_id')->constrained()->restrictOnDelete();
            $table->string('merchant_id',120);
            $table->char('credential_fingerprint',64);
            $table->string('provider_event_id',160)->unique();
            $table->string('event_type',80);
            $table->string('resource_id',160);
            $table->string('payment_id',160)->nullable();
            $table->string('payout_id',160)->nullable();
            $table->char('payload_sha256',64);
            $table->string('status',20);
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->uuid('lease_token')->nullable();
            $table->timestamp('lease_until')->nullable();
            $table->string('outcome',80)->nullable();
            $table->timestamps();
            $table->index(['status','next_attempt_at']);
            $table->index(['hotel_id','payment_id']);
        });
    }
    public function down():void {
        if(\Illuminate\Support\Facades\DB::table('live_gateway_events')->exists())throw new \RuntimeException('Archive authenticated gateway event evidence before rollback.');
        Schema::dropIfExists('live_gateway_events');
    }
};
