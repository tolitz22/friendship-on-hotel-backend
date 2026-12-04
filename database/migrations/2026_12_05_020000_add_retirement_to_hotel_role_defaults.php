<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('hotel_role_default_revisions', function (Blueprint $table): void {
            $table->boolean('retired')->default(false);
            $table->json('before_permissions')->nullable();
        });
    }
    public function down(): void
    {
        Schema::table('hotel_role_default_revisions', function (Blueprint $table): void {
            $table->dropColumn(['retired','before_permissions']);
        });
    }
};
