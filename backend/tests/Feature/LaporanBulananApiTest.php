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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class LaporanBulananApiTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/kurikulum/laporan';

    private Desa $desa;

    private Kelompok $kelompok;

    private Kelompok $kelompokLain; // desa yang sama

    private Kelompok $kelompokJauh; // desa lain

    private User $guru;

    private User $guruLain;

    private User $akunDesa;

    private User $akunDesaLain;

    private User $pusat;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['super_admin', 'admin', 'absensi'] as $role) {
            Role::findOrCreate($role);
        }

        $daerah = Daerah::create(['nama' => 'Kediri Selatan 1']);
        $this->desa = Desa::create(['daerah_id' => $daerah->id, 'nama' => 'Kresek Selatan']);
        $desaLain = Desa::create(['daerah_id' => $daerah->id, 'nama' => 'Desa Seberang']);
        $this->kelompok = Kelompok::create(['desa_id' => $this->desa->id, 'nama' => 'Mangurejo Barat']);
        $this->kelompokLain = Kelompok::create(['desa_id' => $this->desa->id, 'nama' => 'Kelompok 2']);
        $this->kelompokJauh = Kelompok::create(['desa_id' => $desaLain->id, 'nama' => 'Kelompok Seberang']);

        $this->guru = $this->akun(['kelompok_id' => $this->kelompok->id], 'absensi');
        $this->guruLain = $this->akun(['kelompok_id' => $this->kelompokLain->id], 'absensi');
        $this->akunDesa = $this->akun(['desa_id' => $this->desa->id], 'admin');
        $this->akunDesaLain = $this->akun(['desa_id' => $desaLain->id], 'admin');
        $this->pusat = $this->akun([], 'super_admin');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function akun(array $atribut, string $role): User
    {
        $user = User::factory()->create($atribut);
        $user->assignRole($role);

        return $user;
    }

    private function santri(string $nama, ?Kelompok $kelompok = null, string $jenjang = 'caberawit_1', bool $aktif = true): Jamaah
    {
        return Jamaah::create([
            'kelompok_id' => ($kelompok ?? $this->kelompok)->id,
            'nama_lengkap' => $nama,
            'jenis_kelamin' => 'L',
            'kategori_usia' => 'caberawit',
            'jenjang' => $jenjang,
            'aktif' => $aktif,
        ]);
    }

    /** Satu lembar penilaian + nilai-nilainya (aspek diberi nomor). Kelompok mengikuti santri. */
    private function nilai(Jamaah $santri, string $tanggal, ?int $halaman, array $angka, string $status = 'tersimpan', ?string $jenjang = null): Penilaian
    {
        $p = Penilaian::create([
            'kelompok_id' => $santri->kelompok_id,
            'jamaah_id' => $santri->id,
            'jenjang' => $jenjang ?? 'caberawit_1',
            'tanggal' => $tanggal,
            'guru_nama' => 'Ustadzah Uji',
            'status' => $status,
            'halaman' => $halaman,
        ]);
        foreach (array_values($angka) as $i => $n) {
            PenilaianNilai::create(['penilaian_id' => $p->id, 'jamaah_id' => $santri->id, 'aspek' => 'Aspek '.($i + 1), 'nilai' => $n]);
        }

        return $p;
    }

    /**
     * Kelas November 2026: rata-rata santri 80 / 65 / 72, tapi jumlah nilainya beda-beda (2 / 1 / 3), jadi rata-rata
     * datar semua baris (73,5) beda dari rata-rata santri (72,3). Disusun acak, dengan pengecoh yang akan menggeser
     * hasil bila filternya hilang. Mengembalikan [A, B, C].
     */
    private function kelasNovember(): array
    {
        $a = $this->santri('Santri A');
        $b = $this->santri('Santri B');
        $c = $this->santri('Santri C');
        $luar = $this->santri('Santri Kelompok Lain', $this->kelompokLain);
        $caber2 = $this->santri('Santri Kelas 2', $this->kelompok, 'caberawit_2');

        $this->nilai($c, '2026-11-12', 16, [72]);
        // Pengecoh: bulan lalu (hari terakhir) dan bulan depan (tepat tanggal 1), halaman & nilai yang menggeser.
        $this->nilai($b, '2026-12-01', 17, [100, 100]);
        $this->nilai($a, '2026-11-20', 15, [70]);
        $this->nilai($b, '2026-10-31', 14, [100, 100]);
        $this->nilai($b, '2026-11-01', 15, [65]); // tepat awal bulan: ikut
        $this->nilai($c, '2026-11-30', 15, [72, 72]); // tepat akhir bulan: ikut
        $this->nilai($a, '2026-11-03', 16, [90]);
        // Pengecoh: belum disimpan, kelompok lain, jenjang lain.
        $this->nilai($a, '2026-11-10', 99, [10, 10, 10], 'perlu_cek');
        $this->nilai($c, '2026-11-11', null, [10], 'membaca');
        $this->nilai($luar, '2026-11-10', 18, [100, 100]);
        $this->nilai($a, '2026-11-10', 19, [100, 100], 'tersimpan', 'caberawit_2');
        $this->nilai($caber2, '2026-11-10', 20, [100], 'tersimpan', 'caberawit_2');

        return [$a, $b, $c];
    }

    private function bacaUsulan(string $bulan = '2026-11', string $jenjang = 'caberawit_1', ?User $akun = null, array $tambah = [])
    {
        return $this->actingAs($akun ?? $this->guru)->getJson(self::URL.'?'.http_build_query(
            ['jenjang' => $jenjang, 'bulan' => $bulan] + $tambah
        ));
    }

    private function badan(array $ganti = []): array
    {
        return $ganti + [
            'kelompok_id' => $this->kelompok->id,
            'jenjang' => 'caberawit_1',
            'bulan' => '2026-11',
            'guru_nama' => 'Ustadzah Uji',
            'jumlah_santri' => 10,
            'pertemuan_terlaksana' => 4,
            'rata_hadir' => 8,
            'persen_materi' => 90,
            'nilai_rata' => 72.3,
            'jumlah_tuntas' => 2,
            'lulus_munaqosah' => null,
            'kendala' => 'Tidak ada kendala',
            'uraian' => 'Berjalan baik',
            'tindak_lanjut' => 'Lanjut',
        ];
    }

    private function simpan(array $ganti = [], ?User $akun = null)
    {
        return $this->actingAs($akun ?? $this->guru)->putJson(self::URL, $this->badan($ganti));
    }

    /** Kirim body yang melanggar satu aturan: 422 di $kunci, dan baris yang sudah ada tak berubah. */
    private function tolak(array $ganti, string $kunci): void
    {
        $this->simpan()->assertOk();
        $jumlah = LaporanBulanan::count();

        $this->simpan($ganti + ['guru_nama' => 'Guru Baru'])->assertStatus(422)->assertJsonValidationErrors($kunci);

        $this->assertSame($jumlah, LaporanBulanan::count());
        $this->assertSame('Ustadzah Uji', LaporanBulanan::first()->guru_nama);
    }

    // ---------- usulan ----------

    public function test_usulan_nilai_rata_dari_rata_rata_santri_dan_tuntas_70_ke_atas(): void
    {
        $this->kelasNovember();

        $r = $this->bacaUsulan()->assertOk();

        $this->assertSame(72.3, $r->json('data.nilai_rata'));
        $this->assertSame(2, $r->json('data.jumlah_tuntas'));
        $this->assertSame(72.3, $r->json('data.usulan.nilai_rata'));
        $this->assertSame(2, $r->json('data.usulan.jumlah_tuntas'));
        $this->assertFalse($r->json('data.tersimpan'));
        $this->assertNull($r->json('data.id'));
        $this->assertSame([15, 16], $r->json('data.halaman_dinilai'));
        $this->assertSame('belum', $r->json('data.status_kirim.status'));
        foreach (['guru_nama', 'pertemuan_terlaksana', 'rata_hadir', 'persen_materi', 'lulus_munaqosah', 'kendala', 'uraian', 'tindak_lanjut'] as $k) {
            $this->assertNull($r->json("data.$k"), $k);
        }
        $this->assertSame('2026-11', $r->json('data.bulan'));
        $this->assertSame($this->kelompok->id, $r->json('data.kelompok_id'));
    }

    public function test_batas_tuntas_tepat_70_lulus_dan_69_koma_5_tidak(): void
    {
        $p = $this->santri('Pas 70');
        $q = $this->santri('Hampir');
        $this->nilai($p, '2026-11-05', 1, [60]);
        $this->nilai($p, '2026-11-06', 2, [80]);
        $this->nilai($q, '2026-11-05', 1, [69]);
        $this->nilai($q, '2026-11-06', 2, [70]);

        $r = $this->bacaUsulan()->assertOk();

        $this->assertSame(1, $r->json('data.jumlah_tuntas'));
        $this->assertSame(69.8, $r->json('data.nilai_rata')); // (70 + 69,5) / 2
    }

    public function test_tanpa_nilai_null_dan_jumlah_santri_hanya_aktif_jenjang_kelompok_itu(): void
    {
        $this->santri('Aktif 1');
        $this->santri('Aktif 2');
        $this->santri('Tidak aktif', $this->kelompok, 'caberawit_1', false);
        $this->santri('Kelas lain', $this->kelompok, 'caberawit_2');
        $this->santri('Kelompok lain', $this->kelompokLain);

        $r = $this->bacaUsulan()->assertOk();

        $this->assertSame(2, $r->json('data.jumlah_santri'));
        $this->assertNull($r->json('data.nilai_rata'));
        $this->assertNull($r->json('data.jumlah_tuntas'));
        $this->assertSame([], $r->json('data.halaman_dinilai'));
    }

    public function test_tahun_pelajaran_juli_sampai_juni(): void
    {
        foreach (['2026-12' => '2026/2027', '2027-03' => '2026/2027', '2026-07' => '2026/2027', '2027-06' => '2026/2027', '2026-06' => '2025/2026'] as $bulan => $tahun) {
            $this->assertSame($tahun, $this->bacaUsulan($bulan)->json('data.tahun_pelajaran'), $bulan);
        }
    }

    public function test_tahun_pelajaran_dihitung_server_saat_simpan(): void
    {
        $this->simpan(['bulan' => '2026-06', 'tahun_pelajaran' => '1999/2000'])->assertOk();
        $this->simpan(['bulan' => '2026-07'])->assertOk();
        $this->simpan(['bulan' => '2027-03'])->assertOk();

        $this->assertSame('2025/2026', LaporanBulanan::whereDate('bulan', '2026-06-01')->value('tahun_pelajaran'));
        $this->assertSame('2026/2027', LaporanBulanan::whereDate('bulan', '2026-07-01')->value('tahun_pelajaran'));
        $this->assertSame('2026/2027', LaporanBulanan::whereDate('bulan', '2027-03-01')->value('tahun_pelajaran'));
    }

    public function test_tanggal_lapor_memakai_zona_lokal(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-30 23:30:00', 'UTC')); // sudah 1 Desember di Asia/Jakarta

        $this->assertSame('2026-12-01', $this->bacaUsulan()->json('data.tanggal_lapor'));
        $this->assertSame('2026-12-01', $this->simpan()->json('data.tanggal_lapor'));

        Carbon::setTestNow(Carbon::parse('2026-12-05 10:00:00', 'UTC'));
        $this->assertSame('2026-12-01', $this->bacaUsulan()->json('data.tanggal_lapor')); // tersimpan: tanggal ubahan terakhir
    }

    // ---------- simpan ----------

    public function test_simpan_lalu_baca_dan_angka_bertipe_number(): void
    {
        $r = $this->simpan(['rata_hadir' => 8.5, 'persen_materi' => 87.5])->assertOk();

        $d = $r->json('data');
        $this->assertTrue($d['tersimpan']);
        $this->assertIsInt($d['id']);
        $this->assertSame('2026/2027', $d['tahun_pelajaran']);
        $this->assertSame('Ustadzah Uji', $d['guru_nama']);
        $this->assertSame(10, $d['jumlah_santri']);
        $this->assertSame(4, $d['pertemuan_terlaksana']);
        $this->assertSame(8.5, $d['rata_hadir']);
        $this->assertSame(87.5, $d['persen_materi']);
        $this->assertSame(72.3, $d['nilai_rata']);
        $this->assertSame(2, $d['jumlah_tuntas']);
        $this->assertNull($d['lulus_munaqosah']);
        $this->assertSame('Tidak ada kendala', $d['kendala']);
        $this->assertSame('menunggu', $d['status_kirim']['status']);

        $this->assertSame($d['id'], $this->bacaUsulan()->json('data.id'));
        $this->assertSame(8.5, $this->bacaUsulan()->json('data.rata_hadir'));
    }

    public function test_put_kedua_bulan_sama_tetap_satu_baris_dan_nilai_berubah(): void
    {
        $pertama = $this->simpan([], $this->pusat)->assertOk()->json('data.id');
        $kedua = $this->simpan(['guru_nama' => 'Guru Pengganti', 'jumlah_santri' => 12], $this->guru)->assertOk()->json('data.id');

        $this->assertSame($pertama, $kedua);
        $this->assertSame(1, LaporanBulanan::count());
        $baris = LaporanBulanan::first();
        $this->assertSame('Guru Pengganti', $baris->guru_nama);
        $this->assertSame(12, $baris->jumlah_santri);
        $this->assertSame($this->pusat->id, $baris->created_by); // pembuat pertama tetap
    }

    public function test_bulan_lain_dan_jenjang_lain_baris_baru(): void
    {
        $this->simpan()->assertOk();
        $this->simpan(['bulan' => '2026-10'])->assertOk();
        $this->simpan(['jenjang' => 'caberawit_2'])->assertOk();

        $this->assertSame(3, LaporanBulanan::count());
    }

    public function test_uraian_dan_tindak_lanjut_kosong_tersimpan_string_kosong(): void
    {
        $this->simpan(['uraian' => '', 'tindak_lanjut' => null])->assertOk();

        $baris = LaporanBulanan::first();
        $this->assertSame('', $baris->uraian);
        $this->assertSame('', $baris->tindak_lanjut);
    }

    public function test_sebelas_kendala_diterima(): void
    {
        $this->assertCount(11, LaporanBulanan::KENDALA);
        foreach (LaporanBulanan::KENDALA as $kendala) {
            $this->simpan(['kendala' => $kendala])->assertOk();
        }
        $this->assertSame(1, LaporanBulanan::count());
    }

    // ---------- validasi ----------

    public function test_kendala_di_luar_daftar_ditolak(): void
    {
        $this->tolak(['kendala' => 'tidak ada kendala'], 'kendala');
        $this->tolak(['kendala' => 'Kekurangan guru/pengajar'], 'kendala');
        $this->tolak(['kendala' => 'Lainnya.'], 'kendala');
        $this->tolak(['kendala' => 'Cuaca buruk'], 'kendala');
    }

    public function test_lulus_munaqosah_hanya_desember_dan_juni(): void
    {
        $this->tolak(['lulus_munaqosah' => 3], 'lulus_munaqosah'); // November
        $this->assertSame(1, LaporanBulanan::count());

        $this->simpan(['lulus_munaqosah' => null])->assertOk(); // null di November sah
        $this->simpan(['bulan' => '2026-12', 'lulus_munaqosah' => 3])->assertOk()->assertJsonPath('data.lulus_munaqosah', 3);
        $this->simpan(['bulan' => '2027-06', 'lulus_munaqosah' => 0])->assertOk()->assertJsonPath('data.lulus_munaqosah', 0);
        $this->simpan(['bulan' => '2027-01', 'lulus_munaqosah' => 1])->assertStatus(422)->assertJsonValidationErrors('lulus_munaqosah');
        $this->assertSame(3, LaporanBulanan::count());
    }

    public function test_lulus_munaqosah_tak_boleh_melebihi_jumlah_santri(): void
    {
        $this->tolak(['jumlah_santri' => 5, 'rata_hadir' => 4, 'jumlah_tuntas' => 6], 'jumlah_tuntas');
        $this->simpan(['bulan' => '2026-12', 'jumlah_santri' => 5, 'rata_hadir' => 4, 'lulus_munaqosah' => 6])
            ->assertStatus(422)->assertJsonValidationErrors('lulus_munaqosah');
    }

    public function test_persen_materi_0_sampai_100(): void
    {
        $this->tolak(['persen_materi' => 100.01], 'persen_materi');
        $this->tolak(['persen_materi' => -1], 'persen_materi');
        $this->simpan(['persen_materi' => 100])->assertOk();
        $this->simpan(['persen_materi' => 0])->assertOk();
        $this->simpan(['persen_materi' => null])->assertOk()->assertJsonPath('data.persen_materi', null);
    }

    public function test_rata_hadir_tidak_boleh_melebihi_jumlah_santri(): void
    {
        $this->tolak(['jumlah_santri' => 10, 'rata_hadir' => 10.1], 'rata_hadir');
        $this->simpan(['jumlah_santri' => 10, 'rata_hadir' => 10])->assertOk();
        $this->tolak(['rata_hadir' => -0.5], 'rata_hadir');
    }

    public function test_isian_wajib_dan_batas_lain(): void
    {
        $this->tolak(['guru_nama' => null], 'guru_nama');
        $this->tolak(['jenjang' => 'tidak_ada'], 'jenjang');
        $this->tolak(['bulan' => '2026-13'], 'bulan');
        $this->tolak(['bulan' => '2026-11-01'], 'bulan');
        $this->tolak(['jumlah_santri' => 1001], 'jumlah_santri');
        $this->tolak(['pertemuan_terlaksana' => 101], 'pertemuan_terlaksana');
        $this->tolak(['nilai_rata' => 100.5], 'nilai_rata');
        $this->tolak(['kendala' => null], 'kendala');
    }

    // ---------- izin ----------

    public function test_akun_kelompok_lain_tidak_bisa_menulis_atau_membaca(): void
    {
        $this->simpan([], $this->guruLain)->assertForbidden(); // kelompok_id = kelompok kita
        $this->assertSame(0, LaporanBulanan::count());

        $this->simpan()->assertOk();
        $this->actingAs($this->guruLain)->getJson(self::URL.'?'.http_build_query([
            'jenjang' => 'caberawit_1', 'bulan' => '2026-11', 'kelompok_id' => $this->kelompok->id,
        ]))->assertForbidden();
    }

    public function test_akun_desa_hanya_membaca(): void
    {
        $this->simpan([], $this->akunDesa)->assertForbidden();
        $this->assertSame(0, LaporanBulanan::count());

        $this->simpan()->assertOk();
        $this->bacaUsulan('2026-11', 'caberawit_1', $this->akunDesa, ['kelompok_id' => $this->kelompok->id])
            ->assertOk()->assertJsonPath('data.tersimpan', true);
        $this->bacaUsulan('2026-11', 'caberawit_1', $this->akunDesa)->assertStatus(422)->assertJsonValidationErrors('kelompok_id');
        $this->bacaUsulan('2026-11', 'caberawit_1', $this->akunDesaLain, ['kelompok_id' => $this->kelompok->id])->assertForbidden();
    }

    public function test_akun_daerah_hanya_membaca(): void
    {
        $akunDaerah = $this->akun(['daerah_id' => $this->desa->daerah_id], 'admin');

        $this->simpan(['kelompok_id' => $this->kelompok->id], $akunDaerah)->assertForbidden();
        $this->assertSame(0, LaporanBulanan::count());

        $this->simpan()->assertOk();
        $this->bacaUsulan('2026-11', 'caberawit_1', $akunDaerah, ['kelompok_id' => $this->kelompok->id])
            ->assertOk()->assertJsonPath('data.tersimpan', true);
    }

    public function test_akun_pusat_menulis_kelompok_mana_pun(): void
    {
        $this->simpan(['kelompok_id' => $this->kelompokJauh->id], $this->pusat)->assertOk();
        $this->simpan(['kelompok_id' => $this->kelompokLain->id], $this->pusat)->assertOk();

        $this->assertSame(2, LaporanBulanan::count());
        $this->assertSame($this->kelompokJauh->id, $this->simpan(['kelompok_id' => $this->kelompokJauh->id], $this->pusat)->json('data.kelompok_id'));
    }

    public function test_kelompok_tak_ada_dari_akun_pusat_ditolak(): void
    {
        $this->simpan(['kelompok_id' => 99999], $this->pusat)->assertStatus(422)->assertJsonValidationErrors('kelompok_id');
        $this->assertSame(0, LaporanBulanan::count());
    }

    // ---------- daftar & status kirim ----------

    public function test_daftar_mengikuti_cakupan_akun_dan_urut_nama_kelompok_lalu_jenjang(): void
    {
        $this->simpan(['jenjang' => 'caberawit_2'])->assertOk();
        $this->simpan()->assertOk();
        $this->simpan(['jenjang' => 'paud_tk'])->assertOk(); // urutan kelas: paud_tk sebelum caberawit (abjad terbalik)
        $this->simpan(['kelompok_id' => $this->kelompokLain->id], $this->pusat)->assertOk();
        $this->simpan(['kelompok_id' => $this->kelompokJauh->id], $this->pusat)->assertOk();
        $this->simpan(['bulan' => '2026-10'])->assertOk(); // bulan lain

        $ambil = fn (User $u, string $bulan = '2026-11') => $this->actingAs($u)->getJson(self::URL.'/daftar?bulan='.$bulan);

        $desa = $ambil($this->akunDesa)->assertOk()->json('data');
        $this->assertSame(
            [['Kelompok 2', 'caberawit_1'], ['Mangurejo Barat', 'paud_tk'], ['Mangurejo Barat', 'caberawit_1'], ['Mangurejo Barat', 'caberawit_2']],
            array_map(fn ($i) => [$i['kelompok']['nama'], $i['jenjang']], $desa)
        );
        $this->assertSame(['id', 'kelompok', 'jenjang', 'guru_nama', 'jumlah_santri', 'nilai_rata', 'updated_at', 'status_kirim'], array_keys($desa[0]));
        $this->assertSame(['id', 'nama'], array_keys($desa[0]['kelompok']));

        $this->assertCount(3, $ambil($this->guru)->json('data')); // hanya kelompoknya
        $this->assertCount(1, $ambil($this->akunDesaLain)->json('data')); // hanya desa seberang
        $this->assertSame('Kelompok Seberang', $ambil($this->akunDesaLain)->json('data.0.kelompok.nama'));
        $this->assertCount(5, $ambil($this->pusat)->json('data'));
        $this->assertCount(1, $ambil($this->guru, '2026-10')->json('data'));
        $this->actingAs($this->guru)->getJson(self::URL.'/daftar')->assertStatus(422)->assertJsonValidationErrors('bulan');
    }

    public function test_status_kirim_menunggu_terkirim_gagal_dan_kirim_lebih_lama_dari_ubahan(): void
    {
        $id = $this->simpan()->json('data.id');
        $atur = fn (array $kolom) => DB::table('laporan_bulanans')->where('id', $id)->update(
            $kolom + ['updated_at' => '2026-11-20 10:00:00', 'sheet_kirim_at' => null, 'sheet_galat' => null]
        );
        $status = fn () => $this->bacaUsulan()->json('data.status_kirim');
        $daftar = fn () => $this->actingAs($this->guru)->getJson(self::URL.'/daftar?bulan=2026-11')->json('data.0.status_kirim');

        $atur([]);
        $this->assertSame(['status' => 'menunggu', 'kirim_at' => null, 'galat' => null], $status());

        $atur(['sheet_kirim_at' => '2026-11-20 10:05:00']);
        $this->assertSame(['status' => 'terkirim', 'kirim_at' => '2026-11-20T10:05:00+00:00', 'galat' => null], $status());
        $this->assertSame('terkirim', $daftar()['status']);

        $atur(['sheet_kirim_at' => '2026-11-20 10:00:00']); // persis sama dengan updated_at: masih terkirim
        $this->assertSame('terkirim', $status()['status']);

        $atur(['sheet_kirim_at' => '2026-11-20 09:00:00']); // dikirim sebelum diubah lagi
        $this->assertSame('menunggu', $status()['status']);
        $this->assertSame('menunggu', $daftar()['status']);

        $atur(['sheet_galat' => 'Tab Kel. Mangurejo Barat tidak ada']);
        $this->assertSame(['status' => 'gagal', 'kirim_at' => null, 'galat' => 'Tab Kel. Mangurejo Barat tidak ada'], $status());
        $this->assertSame('gagal', $daftar()['status']);

        // Terkirim lebih dulu dari gagal: kirim yang sudah menyusul ubahan = terkirim walau galat lama masih ada.
        $atur(['sheet_galat' => 'galat lama', 'sheet_kirim_at' => '2026-11-20 10:30:00']);
        $this->assertSame('terkirim', $status()['status']);
    }

    public function test_ubahan_di_detik_yang_sama_dengan_kiriman_tetap_menunggu(): void
    {
        $this->freezeTime();
        $id = $this->simpan()->json('data.id');
        // monev:kirim baru saja menandai versi pertama terkirim (kirim_at = updated_at yang dimuatnya).
        DB::table('laporan_bulanans')->where('id', $id)->update(['sheet_kirim_at' => LaporanBulanan::find($id)->updated_at]);
        $this->assertSame('terkirim', $this->bacaUsulan()->json('data.status_kirim.status'));

        $this->simpan(['jumlah_santri' => 11])->assertJsonPath('data.status_kirim.status', 'menunggu');
        $this->assertSame(1, LaporanBulanan::whereColumn('sheet_kirim_at', '<', 'updated_at')->count());

        // Ubahan jam kemudian: updated_at = sekarang (tanggal lapor), bukan sekadar +1 detik dari sebelumnya.
        $this->travel(2)->hours();
        $this->simpan(['jumlah_santri' => 12])->assertOk();
        $this->assertSame(now()->toDateTimeString(), LaporanBulanan::find($id)->updated_at->toDateTimeString());
    }

    public function test_put_pertama_serentak_yang_kalah_jadi_ubah_bukan_500(): void
    {
        $sekali = false;
        LaporanBulanan::creating(function (LaporanBulanan $l) use (&$sekali) {
            if ($sekali) {
                return;
            }
            $sekali = true;
            // Permintaan lain menyimpan laporan yang sama tepat sebelum insert ini.
            $lain = $l->replicate();
            $lain->guru_nama = 'Guru Lain';
            $lain->saveQuietly();
        });

        $this->simpan(['guru_nama' => 'Guru Kedua'])->assertOk()->assertJsonPath('data.guru_nama', 'Guru Kedua');
        $this->assertSame(1, LaporanBulanan::count());
        $this->assertSame('Guru Kedua', LaporanBulanan::first()->guru_nama);
    }

    public function test_simpan_ulang_laporan_gagal_jadi_menunggu_tanpa_galat_lama(): void
    {
        $id = $this->simpan()->json('data.id');
        DB::table('laporan_bulanans')->where('id', $id)->update(['sheet_galat' => 'tab Kel. Mangurejo Barat tidak ada']);

        // Isi sama persis: tetap harus dicoba kirim lagi, bukan tertahan "gagal" sampai monev:kirim berikutnya.
        $this->simpan()->assertJsonPath('data.status_kirim', ['status' => 'menunggu', 'kirim_at' => null, 'galat' => null]);
        $this->assertNull(DB::table('laporan_bulanans')->where('id', $id)->value('sheet_galat'));
    }

    public function test_usulan_tetap_terbaru_walau_laporan_sudah_tersimpan(): void
    {
        [, $b] = $this->kelasNovember();
        $this->simpan()->assertOk();

        $this->nilai($b, '2026-11-25', 18, [100, 100]); // B: (65 + 100 + 100) / 3 = 88,33 -> tuntas bertambah

        $r = $this->bacaUsulan()->assertOk();
        $this->assertSame(72.3, $r->json('data.nilai_rata')); // yang tersimpan tidak berubah
        $this->assertSame(2, $r->json('data.jumlah_tuntas'));
        $this->assertSame(80.1, $r->json('data.usulan.nilai_rata')); // (80 + 88,33 + 72) / 3
        $this->assertSame(3, $r->json('data.usulan.jumlah_tuntas'));
        $this->assertSame([15, 16, 18], $r->json('data.halaman_dinilai'));
    }
}
