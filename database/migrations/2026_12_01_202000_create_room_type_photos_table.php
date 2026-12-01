<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('room_type_photos', function (Blueprint $table): void {
            $table->foreignId('room_type_id')->primary()->constrained('room_types')->cascadeOnDelete();
            $table->longText('photo_data');
            $table->char('photo_hash', 64);
            $table->timestamp('updated_at');
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('room_type_photos');
    }
};
