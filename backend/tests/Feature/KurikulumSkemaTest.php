<?php

namespace Tests\Feature;

use App\Models\Daerah;
use App\Models\Desa;
use App\Models\Jamaah;
use App\Models\Kelompok;
use App\Models\LaporanBulanan;
use App\Models\Penilaian;
use App\Models\PenilaianNilai;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class KurikulumSkemaTest extends TestCase
{
    use RefreshDatabase;

    private Kelompok $kelompok;

    private User $guru;

    protected function setUp(): void
    {
        parent::setUp();

        $daerah = Daerah::create(['nama' => 'Daerah A']);
        $desa = Desa::create(['daerah_id' => $daerah->id, 'nama' => 'Kresek Selatan']);
        $this->kelompok = Kelompok::create(['desa_id' => $desa->id, 'nama' => 'Mangurejo Barat']);
        $this->guru = User::factory()->create();
    }

    public function test_kolom_keempat_tabel_ada(): void
    {
        $this->assertTrue(Schema::hasColumns('jamaahs', ['jenjang']));
        $this->assertTrue(Schema::hasColumns('penilaians', [
            'id', 'kelompok_id', 'jenjang', 'tanggal', 'guru_nama', 'foto_path', 'status', 'hasil_baca',
            'galat', 'token_masuk', 'token_keluar', 'created_by', 'created_at', 'updated_at', 'jamaah_id', 'halaman',
        ]));
        $this->assertTrue(Schema::hasColumns('penilaian_nilais', ['id', 'penilaian_id', 'jamaah_id', 'aspek', 'nilai']));
        $this->assertTrue(Schema::hasColumns('laporan_bulanans', [
            'id', 'kelompok_id', 'jenjang', 'bulan', 'tahun_pelajaran', 'guru_nama', 'jumlah_santri',
            'pertemuan_terlaksana', 'rata_hadir', 'persen_materi', 'nilai_rata', 'jumlah_tuntas',
            'lulus_munaqosah', 'kendala', 'uraian', 'tindak_lanjut', 'sheet_baris', 'sheet_kirim_at',
            'sheet_galat', 'created_by', 'created_at', 'updated_at',
        ]));
    }

    public function test_label_jenjang_persis_tab_daftar(): void
    {
        $this->assertCount(17, Jamaah::JENJANG);
        $this->assertSame([
            'PAUD-TK', 'Caberawit Kelas 1', 'Caberawit Kelas 2', 'Caberawit Kelas 3', 'Caberawit Kelas 4',
            'Caberawit Kelas 5', 'Caberawit Kelas 6', 'Pra Remaja SMP 1', 'Pra Remaja SMP 2', 'Pra Remaja SMP 3',
            'Remaja SMA 1', 'Remaja SMA 2', 'Remaja SMA 3', 'Pra Nikah 1', 'Pra Nikah 2', 'Pra Nikah 3', 'Pra Nikah 4',
        ], array_values(Jamaah::JENJANG));
    }

    public function test_jenjang_per_kategori_mencakup_tiap_jenjang_sekali(): void
    {
        $semua = array_merge(...array_values(Jamaah::JENJANG_PER_KATEGORI));
        $this->assertSame(array_keys(Jamaah::JENJANG), $semua);

        $label = fn (string $kategori) => array_map(fn ($k) => Jamaah::JENJANG[$k], Jamaah::JENJANG_PER_KATEGORI[$kategori]);
        $this->assertSame(['PAUD-TK'], $label('paud_tk'));
        $this->assertSame('Caberawit Kelas 6', $label('caberawit')[5]);
        $this->assertSame(['Pra Remaja SMP 1', 'Pra Remaja SMP 2', 'Pra Remaja SMP 3'], $label('praremaja'));
        $this->assertSame(['Remaja SMA 1', 'Remaja SMA 2', 'Remaja SMA 3'], $label('remaja'));
        $this->assertSame(['Pra Nikah 1', 'Pra Nikah 2', 'Pra Nikah 3', 'Pra Nikah 4'], $label('usman'));
    }

    public function test_perubahan_jenjang_tercatat_di_activity_log(): void
    {
        $santri = $this->santri();
        $santri->update(['jenjang' => 'caberawit_4']);

        $log = Activity::where('subject_type', Jamaah::class)->where('event', 'updated')->latest('id')->first();
        $this->assertSame('caberawit_4', $log->properties['attributes']['jenjang']);
        $this->assertSame('caberawit_3', $log->properties['old']['jenjang']);
    }

    public function test_nilai_satu_santri_satu_aspek_tidak_boleh_dobel(): void
    {
        $penilaian = $this->penilaian();
        $santri = $this->santri();
        PenilaianNilai::create(['penilaian_id' => $penilaian->id, 'jamaah_id' => $santri->id, 'aspek' => 'Bacaan', 'nilai' => 80]);

        $this->expectException(QueryException::class);
        PenilaianNilai::create(['penilaian_id' => $penilaian->id, 'jamaah_id' => $santri->id, 'aspek' => 'Bacaan', 'nilai' => 90]);
    }

    public function test_satu_halaman_tersimpan_per_santri_per_jenjang(): void
    {
        $santri = $this->santri();
        $this->penilaian(['jamaah_id' => $santri->id, 'halaman' => 15]);
        $this->penilaian(['jamaah_id' => $santri->id, 'halaman' => 15, 'jenjang' => 'caberawit_4']); // buku kelas lain
        $this->penilaian(['jamaah_id' => $santri->id]); // belum disimpan: halaman null
        $this->penilaian(['jamaah_id' => $santri->id]);

        $this->assertSame($santri->id, Penilaian::where('halaman', 15)->first()->jamaah->id);

        $this->expectException(QueryException::class);
        $this->penilaian(['jamaah_id' => $santri->id, 'halaman' => 15]);
    }

    public function test_hapus_penilaian_ikut_menghapus_nilainya(): void
    {
        $penilaian = $this->penilaian();
        $penilaian->nilais()->create(['jamaah_id' => $this->santri()->id, 'aspek' => 'Hafalan', 'nilai' => 75]);

        $penilaian->delete();

        $this->assertSame(0, PenilaianNilai::count());
    }

    public function test_hapus_akun_guru_tidak_menghapus_penilaian_dan_laporan(): void
    {
        $penilaian = $this->penilaian();
        $laporan = $this->laporan();

        $this->guru->delete();

        $this->assertNull($penilaian->fresh()->created_by);
        $this->assertNull($laporan->fresh()->created_by);
    }

    public function test_satu_laporan_per_kelompok_jenjang_bulan(): void
    {
        $this->laporan();
        $this->laporan(['jenjang' => 'caberawit_4']); // jenjang lain boleh

        $this->expectException(QueryException::class);
        $this->laporan();
    }

    public function test_cast_kolom(): void
    {
        $penilaian = $this->penilaian(['hasil_baca' => ['jenis_lembar' => 'tabel_kelas', 'aspek' => ['Bacaan']]]);
        $laporan = $this->laporan()->fresh();

        $this->assertSame('tabel_kelas', $penilaian->fresh()->hasil_baca['jenis_lembar']);
        $this->assertSame('2026-11-01', $laporan->bulan->toDateString());
        $this->assertSame('12.5', $laporan->rata_hadir);
        $this->assertSame('86.00', $laporan->persen_materi);
    }

    private function santri(): Jamaah
    {
        return Jamaah::create([
            'kelompok_id' => $this->kelompok->id,
            'nama_lengkap' => 'Santri Satu',
            'jenis_kelamin' => 'L',
            'kategori_usia' => 'caberawit',
            'jenjang' => 'caberawit_3',
        ]);
    }

    private function penilaian(array $isi = []): Penilaian
    {
        return Penilaian::create($isi + [
            'kelompok_id' => $this->kelompok->id,
            'jenjang' => 'caberawit_3',
            'tanggal' => '2026-11-27',
            'guru_nama' => 'Guru A',
            'created_by' => $this->guru->id,
        ]);
    }

    private function laporan(array $isi = []): LaporanBulanan
    {
        return LaporanBulanan::create($isi + [
            'kelompok_id' => $this->kelompok->id,
            'jenjang' => 'caberawit_3',
            'bulan' => '2026-11-01',
            'tahun_pelajaran' => '2026/2027',
            'guru_nama' => 'Guru A',
            'jumlah_santri' => 15,
            'pertemuan_terlaksana' => 4,
            'rata_hadir' => 12.5,
            'persen_materi' => 86,
            'kendala' => 'Tidak ada',
            'uraian' => '-',
            'tindak_lanjut' => '-',
            'created_by' => $this->guru->id,
        ]);
    }
}
