<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('avatar_object_key', 255)->nullable();
            $table->char('avatar_hash', 64)->nullable();
            $table->string('avatar_mime', 32)->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('users')->whereNotNull('avatar_object_key')->exists()) {
            throw new \RuntimeException('Remove or export saved avatars before rolling back.');
        }
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['avatar_object_key', 'avatar_hash', 'avatar_mime']);
        });
    }
};
