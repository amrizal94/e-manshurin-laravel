<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('koordinator_was', function (Blueprint $table) {
            $table->id();
            $table->foreignId('kelompok_id')->constrained()->cascadeOnDelete();
            $table->string('no_hp', 15)->index();
            $table->string('nama');
            $table->timestamps();
            $table->unique(['kelompok_id', 'no_hp']);
        });

        Schema::table('kelompoks', function (Blueprint $table) {
            $table->string('kode_daftar', 6)->nullable()->unique();
            $table->timestamp('kode_daftar_kedaluwarsa_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('kelompoks', function (Blueprint $table) {
            $table->dropUnique(['kode_daftar']);
            $table->dropColumn(['kode_daftar', 'kode_daftar_kedaluwarsa_at']);
        });

        Schema::dropIfExists('koordinator_was');
    }
};
