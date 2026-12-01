<?php
declare(strict_types=1);
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up():void {
        Schema::table('live_gateway_exceptions',function(Blueprint $table):void {
            $table->foreignId('refund_journal_id')->nullable()->unique()->constrained('financial_posting_journals')->restrictOnDelete();
            $table->foreignId('posted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('posting_note',500)->nullable();
            $table->timestamp('posted_at')->nullable();
        });
    }
    public function down():void {
        if(\Illuminate\Support\Facades\DB::table('live_gateway_exceptions')->whereNotNull('refund_journal_id')->exists()) throw new \RuntimeException('Reconcile posted gateway refunds before rollback.');
        Schema::table('live_gateway_exceptions',function(Blueprint $table):void {
            $table->dropForeign(['refund_journal_id']);$table->dropForeign(['posted_by']);$table->dropUnique(['refund_journal_id']);
            $table->dropColumn(['refund_journal_id','posted_by','posting_note','posted_at']);
        });
    }
};
