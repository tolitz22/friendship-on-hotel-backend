<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('room_type_photos', function (Blueprint $table): void {
            $table->string('object_key', 255)->nullable();
            $table->string('photo_mime', 32)->nullable();
        });
    }

    public function down(): void
    {
        // Bucket-only rows cannot be safely downgraded without restoring bytes.
        if (\Illuminate\Support\Facades\DB::table('room_type_photos')->whereNotNull('object_key')->exists()) {
            throw new \RuntimeException('Restore bucket pictures to database storage before rolling back.');
        }
        Schema::table('room_type_photos', function (Blueprint $table): void {
            $table->dropColumn(['object_key', 'photo_mime']);
        });
    }
};
