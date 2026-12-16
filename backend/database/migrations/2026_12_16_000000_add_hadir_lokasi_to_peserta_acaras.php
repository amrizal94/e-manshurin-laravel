<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Koordinat lokasi WA saat daftar hadir, untuk link peta di rekap PDF (permintaan panitia 16 Des 2026).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('peserta_acaras', function (Blueprint $table) {
            $table->decimal('hadir_lat', 10, 7)->nullable();
            $table->decimal('hadir_lng', 10, 7)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('peserta_acaras', function (Blueprint $table) {
            $table->dropColumn(['hadir_lat', 'hadir_lng']);
        });
    }
};
