<?php
declare(strict_types=1);
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up():void {
  Schema::create('guest_booking_lookup_contacts',function(Blueprint $t){
   $t->foreignId('reservation_record_id')->primary()->constrained('reservation_records')->restrictOnDelete();
   $t->foreignId('hotel_id')->constrained()->restrictOnDelete();
   $t->foreignId('guest_id')->constrained('guests')->restrictOnDelete();
   $t->uuid('hold_id')->unique();$t->foreign('hold_id')->references('id')->on('online_booking_holds')->restrictOnDelete();
   $t->char('recipient_hash',64);$t->timestamp('created_at');
  });
  Schema::create('guest_booking_lookup_challenges',function(Blueprint $t){
   $t->uuid('id')->primary();$t->foreignId('hotel_id')->constrained()->cascadeOnDelete();
   $t->unsignedBigInteger('reservation_record_id')->nullable();$t->char('reference_hash',64);$t->char('recipient_hash',64);
   $t->char('code_hash',64)->nullable();$t->text('payload_encrypted')->nullable();
   $t->string('status',20);$t->unsignedTinyInteger('attempts')->default(0);
   $t->timestamp('expires_at');$t->timestamp('claimed_at')->nullable();$t->timestamp('created_at');$t->timestamp('updated_at');
   $t->index(['hotel_id','reference_hash','created_at'],'guest_lookup_reference_limit');
   $t->index(['hotel_id','recipient_hash','created_at'],'guest_lookup_recipient_limit');
   $t->index(['status','expires_at']);
  });
  Schema::create('guest_booking_lookup_sessions',function(Blueprint $t){
   $t->char('token_hash',64)->primary();$t->foreignId('hotel_id')->constrained()->cascadeOnDelete();
   $t->foreignId('reservation_record_id')->constrained('reservation_records')->cascadeOnDelete();
   $t->char('recipient_hash',64);$t->timestamp('expires_at');$t->timestamp('created_at');
   $t->index('expires_at');$t->index(['hotel_id','reservation_record_id'],'guest_lookup_session_booking_idx');
  });
 }
 public function down():void {
  Schema::dropIfExists('guest_booking_lookup_sessions');Schema::dropIfExists('guest_booking_lookup_challenges');Schema::dropIfExists('guest_booking_lookup_contacts');
 }
};
