<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Kurikulum Terpadu: penilaian (satu lembar nilai, dari foto atau isi manual), nilainya per
 * santri per aspek, dan laporan bulanan Form 4 yang dikirim ke spreadsheet Monev.
 *
 * created_by nullOnDelete, bukan cascade seperti tabel lama: menghapus akun guru tidak boleh
 * ikut menghapus nilai dan laporan yang pernah ia simpan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('penilaians', function (Blueprint $table) {
            $table->id();
            $table->foreignId('kelompok_id')->constrained('kelompoks')->cascadeOnDelete();
            $table->string('jenjang');
            $table->date('tanggal'); // waktu setempat
            $table->string('guru_nama');
            $table->string('foto_path')->nullable(); // disk local, privat
            $table->string('status')->default('membaca'); // membaca | perlu_cek | tersimpan | gagal
            $table->json('hasil_baca')->nullable(); // keluaran model apa adanya
            $table->text('galat')->nullable();
            $table->unsignedInteger('token_masuk')->nullable();
            $table->unsignedInteger('token_keluar')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            // Halaman buku per santri. halaman diisi saat Simpan (bukan saat baca), jadi unique ini berarti satu
            // nilai tersimpan per santri per halaman; NULL tidak saling bentrok di pgsql maupun sqlite.
            $table->foreignId('jamaah_id')->nullable()->constrained('jamaahs')->cascadeOnDelete();
            $table->unsignedSmallInteger('halaman')->nullable();
            $table->unique(['jamaah_id', 'jenjang', 'halaman']);

            $table->index(['kelompok_id', 'jenjang', 'tanggal']);
        });

        // Ditulis sekali per simpan, tidak diubah per baris — tanpa timestamps.
        Schema::create('penilaian_nilais', function (Blueprint $table) {
            $table->id();
            $table->foreignId('penilaian_id')->constrained('penilaians')->cascadeOnDelete();
            $table->foreignId('jamaah_id')->constrained('jamaahs')->cascadeOnDelete();
            $table->string('aspek', 80);
            $table->smallInteger('nilai');

            $table->unique(['penilaian_id', 'jamaah_id', 'aspek']);
            $table->index('jamaah_id');
        });

        // SQLite (tes) tidak bisa menambah CHECK ke tabel yang sudah ada; di sana cukup validasi.
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE penilaian_nilais ADD CONSTRAINT penilaian_nilais_nilai_check CHECK (nilai BETWEEN 10 AND 100)');
        }

        Schema::create('laporan_bulanans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('kelompok_id')->constrained('kelompoks')->cascadeOnDelete();
            $table->string('jenjang');
            $table->date('bulan'); // selalu tanggal 1
            $table->string('tahun_pelajaran', 9); // "2026/2027"
            $table->string('guru_nama');
            $table->unsignedSmallInteger('jumlah_santri');
            $table->unsignedSmallInteger('pertemuan_terlaksana');
            $table->decimal('rata_hadir', 5, 1);
            $table->decimal('persen_materi', 5, 2)->nullable();
            $table->decimal('nilai_rata', 5, 1)->nullable();
            $table->unsignedSmallInteger('jumlah_tuntas')->nullable();
            $table->unsignedSmallInteger('lulus_munaqosah')->nullable(); // hanya Desember dan Juni
            $table->string('kendala');
            $table->text('uraian');
            $table->text('tindak_lanjut');
            $table->unsignedInteger('sheet_baris')->nullable();
            $table->timestamp('sheet_kirim_at')->nullable();
            $table->text('sheet_galat')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['kelompok_id', 'jenjang', 'bulan']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('laporan_bulanans');
        Schema::dropIfExists('penilaian_nilais');
        Schema::dropIfExists('penilaians');
    }
};
