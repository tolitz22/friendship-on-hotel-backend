<?php
declare(strict_types=1);
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up():void {
        Schema::create('live_booking_refund_links',function(Blueprint $table):void {
            $table->uuid('exception_id')->primary();
            $table->foreign('exception_id')->references('id')->on('live_gateway_exceptions')->restrictOnDelete();
            $table->foreignId('hotel_id')->constrained()->restrictOnDelete();
            $table->foreignId('folio_id')->constrained('reservation_folios')->restrictOnDelete();
            $table->foreignId('payment_record_id')->constrained('folio_payment_records')->restrictOnDelete();
            $table->foreignId('refund_request_id')->unique()->constrained('folio_refund_requests')->restrictOnDelete();
            $table->unsignedBigInteger('disbursement_evidence_id')->unique();
            $table->foreign('disbursement_evidence_id','gateway_refund_disbursement_fk')->references('id')->on('folio_refund_disbursement_evidence')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->index(['hotel_id','folio_id']);
        });
        Schema::create('live_booking_refund_cancellations',function(Blueprint $table):void {
            $table->foreignId('reservation_record_id')->primary()->constrained('reservation_records')->restrictOnDelete();
            $table->foreignId('hotel_id')->constrained()->restrictOnDelete();
            $table->foreignId('folio_adjustment_id')->unique()->constrained('folio_adjustments')->restrictOnDelete();
            $table->foreignId('cancelled_by')->constrained('users')->restrictOnDelete();
            $table->string('reason',500);
            $table->timestamp('created_at');
        });
    }
    public function down():void {
        if(\Illuminate\Support\Facades\DB::table('live_booking_refund_links')->exists()||\Illuminate\Support\Facades\DB::table('live_booking_refund_cancellations')->exists())throw new \RuntimeException('Archive reviewed booking refund history before rollback.');
        Schema::dropIfExists('live_booking_refund_cancellations');Schema::dropIfExists('live_booking_refund_links');
    }
};
