<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Pengirim berbasis LID ("<15 digit>@lid") disimpan apa adanya, lebih panjang dari nomor HP.
    public function up(): void
    {
        Schema::table('koordinator_was', function (Blueprint $table) {
            $table->string('no_hp', 40)->change();
        });
    }

    public function down(): void
    {
        Schema::table('koordinator_was', function (Blueprint $table) {
            $table->string('no_hp', 15)->change();
        });
    }
};
