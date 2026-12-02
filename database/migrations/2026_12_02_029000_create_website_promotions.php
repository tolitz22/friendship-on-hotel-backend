<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('website_promotions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('hotel_id')->constrained()->restrictOnDelete();
            $table->string('code', 32);
            $table->string('name', 100);
            $table->string('kind', 16);
            $table->unsignedBigInteger('value');
            $table->date('starts_on');
            $table->date('ends_on');
            $table->unsignedSmallInteger('minimum_nights');
            $table->unsignedInteger('max_redemptions')->nullable();
            $table->json('room_type_ids');
            $table->boolean('public_offer')->default(false);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('retired_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('retired_at')->nullable();
            $table->timestamps();
            $table->unique(['hotel_id', 'code']);
        });
        Schema::create('website_promotion_claims', function (Blueprint $table): void {
            $table->uuid('hold_id')->primary();
            $table->foreign('hold_id')->references('id')->on('online_booking_holds')->restrictOnDelete();
            $table->foreignId('promotion_id')->constrained('website_promotions')->restrictOnDelete();
            $table->foreignId('hotel_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('discount_minor');
            $table->unsignedBigInteger('quoted_total_minor');
            $table->timestamp('created_at');
            $table->index(['hotel_id', 'promotion_id']);
        });
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('website_promotion_claims')->exists()) {
            throw new \RuntimeException('Preserve website promotion redemption history before rollback.');
        }
        Schema::dropIfExists('website_promotion_claims');
        Schema::dropIfExists('website_promotions');
    }
};
