<?php
declare(strict_types=1);
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up():void {
        Schema::create('online_booking_notification_settings',function(Blueprint $t):void {
            $t->foreignId('hotel_id')->primary()->constrained()->cascadeOnDelete();
            $t->boolean('confirmation_email_enabled')->default(false);
            $t->text('arrival_instructions')->nullable();
            $t->unsignedInteger('revision')->default(1);
            $t->foreignId('updated_by')->constrained('users')->restrictOnDelete();
            $t->timestamps();
        });
        Schema::create('guest_confirmation_emails',function(Blueprint $t):void {
            $t->uuid('id')->primary();
            $t->foreignId('hotel_id')->constrained()->restrictOnDelete();
            $t->foreignId('reservation_record_id')->unique()->constrained('reservation_records')->restrictOnDelete();
            $t->uuid('hold_id')->unique();
            $t->foreign('hold_id')->references('id')->on('online_booking_holds')->restrictOnDelete();
            $t->string('reference',120);
            $t->text('payload_encrypted')->nullable();
            $t->string('status',20);
            $t->unsignedSmallInteger('attempts')->default(0);
            $t->timestamp('next_attempt_at')->nullable();
            $t->timestamp('expires_at');
            $t->timestamp('attempted_at')->nullable();
            $t->timestamp('submitted_at')->nullable();
            $t->string('outcome',80)->nullable();
            $t->timestamps();
            $t->index(['status','next_attempt_at']);
            $t->index(['hotel_id','created_at']);
        });
    }
    public function down():void {
        if(\Illuminate\Support\Facades\DB::table('guest_confirmation_emails')->exists())throw new \RuntimeException('Archive confirmation delivery history before rollback.');
        Schema::dropIfExists('guest_confirmation_emails');Schema::dropIfExists('online_booking_notification_settings');
    }
};
