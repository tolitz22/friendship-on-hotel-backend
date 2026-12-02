<?php
declare(strict_types=1);
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up():void {
  Schema::table('online_booking_notification_settings',function(Blueprint $t){$t->boolean('lifecycle_email_enabled')->default(false);$t->timestamp('lifecycle_enabled_at')->nullable();});
  Schema::create('guest_lifecycle_contacts',function(Blueprint $t){
   $t->foreignId('reservation_record_id')->primary()->constrained('reservation_records')->restrictOnDelete();
   $t->foreignId('hotel_id')->constrained()->restrictOnDelete();$t->foreignId('guest_id')->constrained('guests')->restrictOnDelete();
   $t->char('recipient_hash',64);$t->timestamp('created_at');
  });
  Schema::create('guest_lifecycle_emails',function(Blueprint $t){
   $t->uuid('id')->primary();$t->foreignId('hotel_id')->constrained()->restrictOnDelete();
   $t->foreignId('reservation_record_id')->nullable()->constrained('reservation_records')->restrictOnDelete();
   $t->uuid('hold_id');$t->foreign('hold_id')->references('id')->on('online_booking_holds')->restrictOnDelete();
   $t->string('event_key',100);$t->unsignedBigInteger('source_event_id')->nullable();$t->string('kind',24);$t->string('reference',120);$t->text('payload_encrypted')->nullable();
   $t->string('status',20);$t->unsignedSmallInteger('attempts')->default(0);$t->timestamp('next_attempt_at')->nullable();
   $t->timestamp('expires_at');$t->timestamp('attempted_at')->nullable();$t->timestamp('submitted_at')->nullable();$t->string('outcome',80)->nullable();$t->timestamps();
   $t->unique(['hotel_id','event_key']);$t->index(['status','next_attempt_at']);$t->index(['hotel_id','created_at']);
  });
 }
 public function down():void {
  if(\Illuminate\Support\Facades\DB::table('guest_lifecycle_emails')->exists()||\Illuminate\Support\Facades\DB::table('guest_lifecycle_contacts')->exists())throw new \RuntimeException('Archive lifecycle email history before rollback.');
  Schema::dropIfExists('guest_lifecycle_emails');Schema::dropIfExists('guest_lifecycle_contacts');
  Schema::table('online_booking_notification_settings',fn(Blueprint $t)=>$t->dropColumn(['lifecycle_email_enabled','lifecycle_enabled_at']));
 }
};
