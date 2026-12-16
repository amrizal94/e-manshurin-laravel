<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Rekap hasil munaqosah per kelompok x jenjang x semester, dilapor koordinator lewat menu 4 bot WA.
        Schema::create('laporan_munaqosahs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('kelompok_id')->constrained()->cascadeOnDelete();
            $table->foreignId('koordinator_wa_id')->nullable()->constrained('koordinator_was')->nullOnDelete();
            $table->string('tahun_pelajaran', 9);
            $table->unsignedTinyInteger('semester');
            $table->string('jenjang', 20);
            $table->unsignedSmallInteger('peserta');
            $table->unsignedSmallInteger('lulus');
            $table->unsignedSmallInteger('mengulang');
            $table->unsignedSmallInteger('tidak_hadir');
            $table->text('catatan')->nullable();
            $table->timestamps();
            $table->unique(['kelompok_id', 'tahun_pelajaran', 'semester', 'jenjang']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('laporan_munaqosahs');
    }
};
