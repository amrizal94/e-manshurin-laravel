<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Jenjang = kelas mengaji (Caberawit Kelas 3, Pra Nikah 2, ...), lebih halus dari kategori_usia.
 * Kosong dulu untuk semua jamaah lama; pengurus yang mengisi. Daftar nilainya dijaga
 * Jamaah::JENJANG_PER_KATEGORI di validasi, bukan CHECK — sama seperti kategori_usia.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('jamaahs', function (Blueprint $table) {
            $table->string('jenjang')->nullable();
            $table->index(['kelompok_id', 'jenjang']);
        });
    }

    public function down(): void
    {
        Schema::table('jamaahs', function (Blueprint $table) {
            $table->dropIndex(['kelompok_id', 'jenjang']);
            $table->dropColumn('jenjang');
        });
    }
};
