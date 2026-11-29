<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::table('hotels', function (Blueprint $table) {
            $table->longText('logo_data')->nullable();
        });
    }
    public function down(): void {
        Schema::table('hotels', function (Blueprint $table) {
            $table->dropColumn('logo_data');
        });
    }
};
