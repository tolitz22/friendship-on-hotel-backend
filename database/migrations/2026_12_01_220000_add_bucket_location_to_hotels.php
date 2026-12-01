<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('hotels', function (Blueprint $table): void {
            $table->string('logo_object_key', 255)->nullable();
            $table->char('logo_hash', 64)->nullable();
            $table->string('logo_mime', 32)->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('hotels')->whereNotNull('logo_object_key')->exists()) {
            throw new \RuntimeException('Restore bucket logos before rolling back.');
        }
        Schema::table('hotels', function (Blueprint $table): void {
            $table->dropColumn(['logo_object_key', 'logo_hash', 'logo_mime']);
        });
    }
};
