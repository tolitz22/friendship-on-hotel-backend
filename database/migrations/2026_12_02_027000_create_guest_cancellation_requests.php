<?php
declare(strict_types=1);
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up():void {
  Schema::create('guest_cancellation_requests',function(Blueprint $t){
   $t->uuid('id')->primary();$t->foreignId('hotel_id')->constrained()->restrictOnDelete();
   $t->foreignId('reservation_record_id')->unique()->constrained('reservation_records')->restrictOnDelete();
   $t->string('status',20);$t->char('preview_version',64);$t->string('currency',3)->nullable();
   $t->unsignedBigInteger('estimated_fee_minor')->nullable();$t->date('requested_check_in');$t->date('requested_check_out');
   $t->boolean('free_window');$t->foreignId('resolved_by')->nullable()->constrained('users')->restrictOnDelete();
   $t->string('resolution_note',500)->nullable();$t->timestamp('resolved_at')->nullable();$t->timestamps();
   $t->index(['hotel_id','status','created_at']);
  });
 }
 public function down():void {
  if(\Illuminate\Support\Facades\DB::table('guest_cancellation_requests')->exists())throw new \RuntimeException('Archive guest cancellation history before rollback.');
  Schema::dropIfExists('guest_cancellation_requests');
 }
};
