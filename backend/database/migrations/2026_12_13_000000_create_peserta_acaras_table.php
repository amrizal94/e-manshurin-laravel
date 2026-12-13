<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('peserta_acaras', function (Blueprint $table) {
            $table->id();
            $table->string('acara', 50);
            $table->string('pengirim', 40);
            $table->string('nama', 100);
            $table->string('peran', 20);
            $table->foreignId('kelompok_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('konfirmasi_at')->nullable();
            $table->timestamp('hadir_at')->nullable();
            $table->timestamps();
            $table->unique(['acara', 'pengirim']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('peserta_acaras');
    }
};
