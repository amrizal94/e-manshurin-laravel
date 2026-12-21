<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('acaras', function (Blueprint $table) {
            $table->id();
            $table->string('kode', 50)->unique();
            $table->string('nama');
            $table->foreignId('daerah_id')->nullable()->constrained()->nullOnDelete();
            $table->date('konfirmasi_mulai');
            $table->date('tanggal');
            $table->string('hadir_mulai', 5);
            $table->decimal('lat', 10, 7)->nullable();
            $table->decimal('lng', 10, 7)->nullable();
            $table->unsignedInteger('radius_m')->default(200);
            $table->boolean('konfirmasi')->default(true);
            $table->string('peran')->nullable();
            $table->text('penutup')->nullable();
            $table->timestamps();
        });

        $daerah = DB::table('daerahs')->where('nama', 'Kediri Selatan 1')->value('id');
        $bawaan = [
            'daerah_id' => $daerah,
            'lat' => -7.8452807,
            'lng' => 112.0649259,
            'radius_m' => 200,
            'created_at' => now(),
            'updated_at' => now(),
        ];
        $acaras = [
            [
                'kode' => 'sosialisasi-munaqosah-2026-12',
                'nama' => 'Sosialisasi Munaqosah & Raport',
                'konfirmasi_mulai' => '2026-12-13',
                'tanggal' => '2026-12-16',
                'hadir_mulai' => '19:30',
                'konfirmasi' => true,
                'peran' => null,
                'penutup' => null,
            ],
            [
                'kode' => 'pengajian-mt-2026-12-19',
                'nama' => 'Pengajian MT Daerah - Kediri Selatan 1',
                'konfirmasi_mulai' => '2026-12-19',
                'tanggal' => '2026-12-19',
                'hadir_mulai' => '07:30',
                'konfirmasi' => false,
                'peran' => 'mt',
                'penutup' => "الحمد لله جزا كم الله خيرا\nMudah2 an Alloh paring Sehat, aman, slamet, lancar dan Barokah...",
            ],
        ];
        foreach ($acaras as $acara) {
            if (! DB::table('acaras')->where('kode', $acara['kode'])->exists()) {
                DB::table('acaras')->insert($acara + $bawaan);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('acaras');
    }
};
