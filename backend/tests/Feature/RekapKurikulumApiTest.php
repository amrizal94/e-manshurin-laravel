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
use App\Support\RekapKurikulum;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class RekapKurikulumApiTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/kurikulum/rekap';

    private Daerah $daerah1;

    private Daerah $daerah2;

    private Desa $desaA;

    private Desa $desaB;

    private Desa $desaC;

    private Kelompok $kA1; // "Alpha", desa A

    private Kelompok $kA2; // "Beta", desa A

    private Kelompok $kB1;

    private Kelompok $kC1;

    private int $halaman = 0;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['super_admin', 'admin', 'absensi'] as $role) {
            Role::findOrCreate($role);
        }

        $this->daerah1 = Daerah::create(['nama' => 'Daerah Satu']);
        $this->daerah2 = Daerah::create(['nama' => 'Daerah Dua']);
        // Dibuat terbalik dari urutan abjad.
        $this->desaC = Desa::create(['daerah_id' => $this->daerah2->id, 'nama' => 'Desa C']);
        $this->desaB = Desa::create(['daerah_id' => $this->daerah1->id, 'nama' => 'Desa B']);
        $this->desaA = Desa::create(['daerah_id' => $this->daerah1->id, 'nama' => 'Desa A']);
        $this->kC1 = Kelompok::create(['desa_id' => $this->desaC->id, 'nama' => 'Delta']);
        $this->kB1 = Kelompok::create(['desa_id' => $this->desaB->id, 'nama' => 'Gamma']);
        $this->kA2 = Kelompok::create(['desa_id' => $this->desaA->id, 'nama' => 'Beta']);
        $this->kA1 = Kelompok::create(['desa_id' => $this->desaA->id, 'nama' => 'Alpha']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function akun(array $atribut, string $role = 'admin'): User
    {
        $user = User::factory()->create($atribut);
        $user->assignRole($role);

        return $user;
    }

    private function santri(string $nama, Kelompok $kelompok, string $jenjang = 'caberawit_1', bool $aktif = true): Jamaah
    {
        return Jamaah::create([
            'kelompok_id' => $kelompok->id,
            'nama_lengkap' => $nama,
            'jenis_kelamin' => 'L',
            'kategori_usia' => 'caberawit',
            'jenjang' => $jenjang,
            'aktif' => $aktif,
        ]);
    }

    private function lap(Kelompok $kelompok, int $jumlah, float $hadir, array $lain = [], string $jenjang = 'caberawit_1', string $bulan = '2026-11-01'): LaporanBulanan
    {
        return LaporanBulanan::create($lain + [
            'kelompok_id' => $kelompok->id,
            'jenjang' => $jenjang,
            'bulan' => $bulan,
            'tahun_pelajaran' => '2026/2027',
            'guru_nama' => 'Ustadzah Uji',
            'jumlah_santri' => $jumlah,
            'pertemuan_terlaksana' => 4,
            'rata_hadir' => $hadir,
            'persen_materi' => null,
            'nilai_rata' => null,
            'jumlah_tuntas' => null,
            'kendala' => 'tidak_ada',
            'uraian' => '-',
            'tindak_lanjut' => '-',
        ]);
    }

    private function nilai(Jamaah $santri, string $tanggal, array $angka, string $status = 'tersimpan', string $jenjang = 'caberawit_1'): Penilaian
    {
        $p = Penilaian::create([
            'kelompok_id' => $santri->kelompok_id,
            'jamaah_id' => $santri->id,
            'jenjang' => $jenjang,
            'tanggal' => $tanggal,
            'guru_nama' => 'Ustadzah '.$santri->nama_lengkap,
            'status' => $status,
            'halaman' => ++$this->halaman,
        ]);
        foreach (array_values($angka) as $i => $n) {
            PenilaianNilai::create(['penilaian_id' => $p->id, 'jamaah_id' => $santri->id, 'aspek' => 'Aspek '.($i + 1), 'nilai' => $n]);
        }

        return $p;
    }

    private function rekap(?User $akun, array $q)
    {
        return ($akun ? $this->actingAs($akun) : $this)->getJson(self::URL.'?'.http_build_query($q));
    }

    /** Baris respons berkunci id. */
    private function baris($res): array
    {
        return collect($res->json('data.baris'))->keyBy('id')->all();
    }

    private function bulan(?User $akun, array $q = [])
    {
        return $this->rekap($akun, $q + ['periode' => 'bulan', 'tanggal' => '2026-11-15']);
    }

    // --- kategori ---

    public function test_kategori_langsung(): void
    {
        $this->assertSame('sangat_baik', RekapKurikulum::kategori(85));
        $this->assertSame('baik', RekapKurikulum::kategori(84.9));
        $this->assertSame('baik', RekapKurikulum::kategori(75));
        $this->assertSame('cukup', RekapKurikulum::kategori(74.9));
        $this->assertSame('cukup', RekapKurikulum::kategori(60));
        $this->assertSame('perlu_perhatian', RekapKurikulum::kategori(59.9));
        $this->assertNull(RekapKurikulum::kategori(null));
        // Kategori dari nilai yang tampil: 84,96 tampil 85,0 = sangat baik.
        $this->assertSame(['nilai' => 85.0, 'kategori' => 'sangat_baik'], RekapKurikulum::angka(84.96));
        $this->assertSame(['nilai' => null, 'kategori' => null], RekapKurikulum::angka(null));
    }

    public function test_batas_kategori_lewat_api(): void
    {
        $desa = Desa::create(['daerah_id' => $this->daerah1->id, 'nama' => 'Desa Batas']);
        $harapan = [85 => 'sangat_baik', '84.9' => 'baik', 75 => 'baik', '74.9' => 'cukup', 60 => 'cukup', '59.9' => 'perlu_perhatian'];
        $kelompok = [];
        foreach (array_reverse($harapan, true) as $nilai => $kategori) {
            $k = Kelompok::create(['desa_id' => $desa->id, 'nama' => 'K '.$nilai]);
            $this->lap($k, 10, 5, ['nilai_rata' => $nilai]);
            $kelompok[$nilai] = $k;
        }

        $baris = $this->baris($this->bulan($this->akun(['desa_id' => $desa->id]))->assertOk());

        $this->assertCount(6, $baris);
        foreach ($harapan as $nilai => $kategori) {
            $b = $baris[$kelompok[$nilai]->id];
            $this->assertEquals((float) $nilai, $b['nilai_rata']['nilai'], "nilai $nilai");
            $this->assertSame($kategori, $b['nilai_rata']['kategori'], "kategori $nilai");
        }
    }

    public function test_hadir_tepat_di_batas(): void
    {
        $this->lap($this->kA1, 20, 17);

        $b = $this->baris($this->bulan($this->akun(['kelompok_id' => $this->kA1->id])))[$this->kA1->id];

        $this->assertEquals(85.0, $b['hadir']['nilai']);
        $this->assertSame('sangat_baik', $b['hadir']['kategori']);
        $this->assertNull($b['materi']['nilai']);
        $this->assertNull($b['materi']['kategori']);
    }

    // --- status lapor ---

    public function test_status_lapor(): void
    {
        $desa = Desa::create(['daerah_id' => $this->daerah1->id, 'nama' => 'Desa Status']);
        $mk = fn ($n) => Kelompok::create(['desa_id' => $desa->id, 'nama' => $n]);
        // Terbalik dari abjad.
        $kBulanLain = $mk('E Bulan lain');
        $kLaporTanpaSantri = $mk('D Lapor tanpa santri');
        $kSebagian = $mk('C Sebagian');
        $kKosong = $mk('B Kosong');
        $kBelum = $mk('A Belum');

        $this->santri('S1', $kBelum);
        $this->santri('Nonaktif', $kKosong, 'caberawit_1', false);
        $this->santri('S2', $kSebagian, 'caberawit_2');
        $this->santri('S3', $kSebagian, 'caberawit_1');
        $this->lap($kSebagian, 5, 4);
        $this->lap($kLaporTanpaSantri, 5, 4);
        $this->santri('S4', $kBulanLain);
        $this->lap($kBulanLain, 5, 5, [], 'caberawit_1', '2026-12-01');
        $this->lap($kBulanLain, 5, 5, [], 'caberawit_1', '2026-10-01');

        $akun = $this->akun(['desa_id' => $desa->id]);
        $res = $this->bulan($akun)->assertOk();
        $this->assertSame(['A Belum', 'B Kosong', 'C Sebagian', 'D Lapor tanpa santri', 'E Bulan lain'], array_column($res->json('data.baris'), 'nama'));
        $b = $this->baris($res);

        $this->assertSame(['belum', 0, 1], [$b[$kBelum->id]['status_lapor'], $b[$kBelum->id]['lapor'], $b[$kBelum->id]['wajib']]);
        foreach (['hadir', 'materi', 'nilai_rata', 'tuntas'] as $k) {
            $this->assertSame(['nilai' => null, 'kategori' => null], $b[$kBelum->id][$k]);
        }
        $this->assertSame(['tanpa_santri', 0, 0], [$b[$kKosong->id]['status_lapor'], $b[$kKosong->id]['lapor'], $b[$kKosong->id]['wajib']]);
        $this->assertSame(['sebagian', 1, 2], [$b[$kSebagian->id]['status_lapor'], $b[$kSebagian->id]['lapor'], $b[$kSebagian->id]['wajib']]);
        $this->assertSame(['sudah', 1, 1], [$b[$kLaporTanpaSantri->id]['status_lapor'], $b[$kLaporTanpaSantri->id]['lapor'], $b[$kLaporTanpaSantri->id]['wajib']]);
        $this->assertSame(['belum', 0, 1], [$b[$kBulanLain->id]['status_lapor'], $b[$kBulanLain->id]['lapor'], $b[$kBulanLain->id]['wajib']]);
        $this->assertNull($b[$kBulanLain->id]['hadir']['nilai']);

        // Filter jenjang: hanya pasangan jenjang itu.
        $b = $this->baris($this->bulan($akun, ['jenjang' => 'caberawit_2']));
        $this->assertSame(['belum', 0, 1], [$b[$kSebagian->id]['status_lapor'], $b[$kSebagian->id]['lapor'], $b[$kSebagian->id]['wajib']]);
        $this->assertSame(['tanpa_santri', 0, 0], [$b[$kBelum->id]['status_lapor'], $b[$kBelum->id]['lapor'], $b[$kBelum->id]['wajib']]);
        $this->assertSame(['tanpa_santri', 0, 0], [$b[$kLaporTanpaSantri->id]['status_lapor'], $b[$kLaporTanpaSantri->id]['lapor'], $b[$kLaporTanpaSantri->id]['wajib']]);
    }

    // --- cakupan ---

    public function test_cakupan_akun(): void
    {
        $akunDesa = $this->akun(['desa_id' => $this->desaA->id]);
        $res = $this->bulan($akunDesa)->assertOk();
        $this->assertSame('kelompok', $res->json('data.tingkat'));
        $this->assertSame([$this->kA1->id, $this->kA2->id], array_column($res->json('data.baris'), 'id')); // Alpha, Beta

        $res = $this->bulan($this->akun(['kelompok_id' => $this->kB1->id], 'absensi'))->assertOk();
        $this->assertSame('kelompok', $res->json('data.tingkat'));
        $this->assertSame([$this->kB1->id], array_column($res->json('data.baris'), 'id'));

        // Kolom bertumpuk: kelompok menang, satu baris.
        $res = $this->bulan($this->akun(['kelompok_id' => $this->kA1->id, 'daerah_id' => $this->daerah2->id]))->assertOk();
        $this->assertSame('kelompok', $res->json('data.tingkat'));
        $this->assertSame([$this->kA1->id], array_column($res->json('data.baris'), 'id'));

        $res = $this->bulan($this->akun(['daerah_id' => $this->daerah1->id]))->assertOk();
        $this->assertSame('desa', $res->json('data.tingkat'));
        $this->assertSame([$this->desaA->id, $this->desaB->id], array_column($res->json('data.baris'), 'id'));

        // Desa daerah kedua yang abjadnya paling awal: urutan nama, bukan urutan daerah (indeks unik daerah_id+nama).
        $desa0 = Desa::create(['daerah_id' => $this->daerah2->id, 'nama' => 'Desa 0']);
        $res = $this->bulan($this->akun([], 'super_admin'))->assertOk();
        $this->assertSame('desa', $res->json('data.tingkat'));
        $this->assertSame([$desa0->id, $this->desaA->id, $this->desaB->id, $this->desaC->id], array_column($res->json('data.baris'), 'id'));
    }

    public function test_tanpa_login_ditolak(): void
    {
        $this->rekap(null, ['periode' => 'bulan'])->assertUnauthorized();
        $this->getJson(self::URL.'/santri')->assertUnauthorized();
    }

    // --- gabungan berbobot ---

    private function duaLaporanDesaA(): void
    {
        $this->lap($this->kA1, 20, 18, ['persen_materi' => 90, 'nilai_rata' => 90, 'jumlah_tuntas' => 18]);
        $this->lap($this->kA2, 10, 6, ['persen_materi' => 60, 'nilai_rata' => 60, 'jumlah_tuntas' => 6]);
        // Pengecoh: desa lain, bulan lain.
        $this->lap($this->kC1, 10, 1, ['persen_materi' => 1, 'nilai_rata' => 1, 'jumlah_tuntas' => 1]);
        $this->lap($this->kA1, 50, 1, ['persen_materi' => 1, 'nilai_rata' => 1, 'jumlah_tuntas' => 1], 'caberawit_2', '2026-12-01');
    }

    public function test_gabungan_desa_berbobot(): void
    {
        $this->duaLaporanDesaA();

        $res = $this->bulan($this->akun(['daerah_id' => $this->daerah1->id]))->assertOk();
        $b = $this->baris($res);

        foreach (['hadir', 'materi', 'nilai_rata', 'tuntas'] as $k) {
            $this->assertEquals(80.0, $b[$this->desaA->id][$k]['nilai'], $k); // rata datar = 75, salah
            $this->assertSame('baik', $b[$this->desaA->id][$k]['kategori'], $k);
        }
        $this->assertSame(['sudah', 2, 2], [$b[$this->desaA->id]['status_lapor'], $b[$this->desaA->id]['lapor'], $b[$this->desaA->id]['wajib']]);
        $this->assertSame('tanpa_santri', $b[$this->desaB->id]['status_lapor']);
        $this->assertNull($b[$this->desaB->id]['hadir']['nilai']);
    }

    public function test_laporan_tanpa_nilai_tak_menggeser_dan_santri_nol_aman(): void
    {
        $this->duaLaporanDesaA();
        $this->lap($this->kA2, 30, 15, [], 'caberawit_2'); // materi/nilai/tuntas null
        $this->lap($this->kA1, 0, 0, ['persen_materi' => 5, 'nilai_rata' => 5, 'jumlah_tuntas' => 0], 'caberawit_3'); // 0 santri

        $res = $this->bulan($this->akun(['daerah_id' => $this->daerah1->id]))->assertOk();
        $a = $this->baris($res)[$this->desaA->id];

        $this->assertEquals(80.0, $a['materi']['nilai']);
        $this->assertEquals(80.0, $a['nilai_rata']['nilai']);
        $this->assertEquals(80.0, $a['tuntas']['nilai']);
        $this->assertEquals(65.0, $a['hadir']['nilai']); // (18 + 6 + 15) * 100 / 60
        $this->assertSame(4, $a['lapor']);
    }

    public function test_filter_jenjang_bulan(): void
    {
        $this->lap($this->kA1, 20, 18, ['nilai_rata' => 90]);
        $this->lap($this->kA1, 10, 6, ['nilai_rata' => 60], 'caberawit_2');
        $akun = $this->akun(['kelompok_id' => $this->kA1->id], 'absensi');

        $b = $this->baris($this->bulan($akun, ['jenjang' => 'caberawit_2']))[$this->kA1->id];
        $this->assertEquals(60.0, $b['nilai_rata']['nilai']);
        $this->assertEquals(60.0, $b['hadir']['nilai']);

        $res = $this->bulan($akun, ['jenjang' => 'caberawit_2']);
        $this->assertSame('caberawit_2', $res->json('data.jenjang'));

        $b = $this->baris($this->bulan($akun))[$this->kA1->id]; // digabung berbobot
        $this->assertEquals(80.0, $b['nilai_rata']['nilai']);
        $this->assertEquals(80.0, $b['hadir']['nilai']); // (18 + 6) * 100 / 30
        $this->assertSame(['sudah', 2, 2], [$b['status_lapor'], $b['lapor'], $b['wajib']]);
    }

    public function test_rentang_bulan_dan_tanggal_default_zona_lokal(): void
    {
        $res = $this->bulan($this->akun([], 'super_admin'), ['tanggal' => '2026-02-10'])->assertOk();
        $this->assertSame(['2026-02-01', '2026-02-28'], [$res->json('data.dari'), $res->json('data.sampai')]);

        // 18:00 UTC 30 Nov = 01:00 WIB 1 Des.
        Carbon::setTestNow('2026-11-30 18:00:00');
        $res = $this->rekap($this->akun([], 'super_admin'), ['periode' => 'bulan'])->assertOk();
        $this->assertSame(['2026-12-01', '2026-12-31'], [$res->json('data.dari'), $res->json('data.sampai')]);
    }

    // --- minggu ---

    private function dataMinggu(): array
    {
        $s1 = $this->santri('S1', $this->kA1);
        $s2 = $this->santri('S2', $this->kA1);
        $s3 = $this->santri('S3', $this->kA1);
        $s4 = $this->santri('S4', $this->kA2);
        $luar = $this->santri('Luar', $this->kC1);

        // Disisipkan tidak berurutan. Rata santri: s1 82,5 / s2 70 / s3 69,5 (rata datar kA1 = 77, bukan 74).
        $this->nilai($s3, '2026-11-26', [69, 70]);
        $this->nilai($s1, '2026-11-29', [60]); // tepat Minggu: ikut
        $this->nilai($s2, '2026-11-30', [10]); // Senin berikutnya: tidak
        $this->nilai($s4, '2026-11-25', [100, 80]);
        $this->nilai($s1, '2026-11-23', [90, 90, 90]); // tepat Senin: ikut
        $this->nilai($s1, '2026-11-22', [10]); // Minggu sebelumnya: tidak
        $this->nilai($s2, '2026-11-24', [70]);
        $this->nilai($s2, '2026-11-24', [10], 'perlu_cek');
        $this->nilai($s3, '2026-11-24', [10], 'membaca');
        $this->nilai($s2, '2026-11-24', [10], 'tersimpan', 'caberawit_2');
        $this->nilai($luar, '2026-11-24', [10]);

        return [$s1, $s2, $s3, $s4];
    }

    public function test_minggu_kelompok(): void
    {
        $this->dataMinggu();

        $res = $this->rekap($this->akun(['desa_id' => $this->desaA->id]), ['periode' => 'minggu', 'tanggal' => '2026-11-25', 'jenjang' => 'caberawit_1'])->assertOk();
        $this->assertSame(['2026-11-23', '2026-11-29', 'minggu'], [$res->json('data.dari'), $res->json('data.sampai'), $res->json('data.periode')]);
        $b = $this->baris($res);

        $a = $b[$this->kA1->id];
        $this->assertEquals(74.0, $a['nilai_rata']['nilai']);
        $this->assertSame('cukup', $a['nilai_rata']['kategori']);
        $this->assertEquals(66.7, $a['tuntas']['nilai']); // s1 dan s2 tuntas (70 tepat), s3 69,5 tidak
        $this->assertSame('cukup', $a['tuntas']['kategori']);
        $this->assertEquals(90.0, $b[$this->kA2->id]['nilai_rata']['nilai']);
        $this->assertEquals(100.0, $b[$this->kA2->id]['tuntas']['nilai']);
        foreach ($b as $baris) {
            $this->assertSame(['nilai' => null, 'kategori' => null], $baris['hadir']);
            $this->assertSame(['nilai' => null, 'kategori' => null], $baris['materi']);
            $this->assertNull($baris['status_lapor']);
            $this->assertNull($baris['lapor']);
            $this->assertNull($baris['wajib']);
        }
    }

    public function test_minggu_filter_jenjang_dan_tanpa_data(): void
    {
        $this->dataMinggu();
        $akun = $this->akun(['desa_id' => $this->desaA->id]);

        $b = $this->baris($this->rekap($akun, ['periode' => 'minggu', 'tanggal' => '2026-11-25', 'jenjang' => 'caberawit_2']));
        $this->assertEquals(10.0, $b[$this->kA1->id]['nilai_rata']['nilai']);
        $this->assertEquals(0.0, $b[$this->kA1->id]['tuntas']['nilai']);
        $this->assertSame('perlu_perhatian', $b[$this->kA1->id]['nilai_rata']['kategori']);
        $this->assertSame(['nilai' => null, 'kategori' => null], $b[$this->kA2->id]['nilai_rata']);
        $this->assertSame(['nilai' => null, 'kategori' => null], $b[$this->kA2->id]['tuntas']);
    }

    public function test_minggu_batas_senin_dan_minggu_serta_baris_desa(): void
    {
        $this->dataMinggu();
        $akun = $this->akun(['daerah_id' => $this->daerah1->id]);

        foreach (['2026-11-23', '2026-11-25', '2026-11-29'] as $tanggal) {
            $res = $this->rekap($akun, ['periode' => 'minggu', 'tanggal' => $tanggal, 'jenjang' => 'caberawit_1'])->assertOk();
            $this->assertSame(['2026-11-23', '2026-11-29'], [$res->json('data.dari'), $res->json('data.sampai')], $tanggal);
        }

        $b = $this->baris($res);
        $this->assertSame('desa', $res->json('data.tingkat'));
        // s1 82,5 / s2 70 / s3 69,5 / s4 90 -> 78,0; tuntas 3 dari 4.
        $this->assertEquals(78.0, $b[$this->desaA->id]['nilai_rata']['nilai']);
        $this->assertSame('baik', $b[$this->desaA->id]['nilai_rata']['kategori']);
        $this->assertEquals(75.0, $b[$this->desaA->id]['tuntas']['nilai']);
        $this->assertNull($b[$this->desaB->id]['nilai_rata']['nilai']); // Luar (desa C) tak masuk
        $this->assertArrayNotHasKey($this->desaC->id, $b);
    }

    // --- validasi ---

    public function test_validasi_rekap(): void
    {
        $akun = $this->akun([], 'super_admin');

        $this->rekap($akun, ['periode' => 'tahun'])->assertStatus(422)->assertJsonValidationErrors('periode');
        $this->rekap($akun, [])->assertStatus(422)->assertJsonValidationErrors('periode');
        $this->rekap($akun, ['periode' => 'bulan', 'jenjang' => 'bukan_jenjang'])->assertStatus(422)->assertJsonValidationErrors('jenjang');
        $this->rekap($akun, ['periode' => 'bulan', 'tanggal' => '25-11-2026'])->assertStatus(422)->assertJsonValidationErrors('tanggal');
    }

    public function test_validasi_santri(): void
    {
        $akun = $this->akun(['kelompok_id' => $this->kA1->id], 'absensi');
        $dasar = ['jenjang' => 'caberawit_1', 'dari' => '2026-11-10', 'sampai' => '2026-11-20'];

        $this->actingAs($akun)->getJson(self::URL.'/santri?'.http_build_query(['sampai' => '2026-11-09'] + $dasar))
            ->assertStatus(422)->assertJsonValidationErrors('sampai');
        $this->actingAs($akun)->getJson(self::URL.'/santri?'.http_build_query(array_diff_key($dasar, ['jenjang' => 1])))
            ->assertStatus(422)->assertJsonValidationErrors('jenjang');
        $this->actingAs($akun)->getJson(self::URL.'/santri?'.http_build_query(['jenjang' => 'bukan_jenjang'] + $dasar))
            ->assertStatus(422)->assertJsonValidationErrors('jenjang');

        // Akun daerah tanpa kelompok_id: wajib memilih.
        $this->actingAs($this->akun(['daerah_id' => $this->daerah1->id]))->getJson(self::URL.'/santri?'.http_build_query($dasar))
            ->assertStatus(422)->assertJsonValidationErrors('kelompok_id');
    }

    // --- /santri ---

    private function santriUrl(array $q): string
    {
        return self::URL.'/santri?'.http_build_query($q + ['jenjang' => 'caberawit_1', 'dari' => '2026-11-10', 'sampai' => '2026-11-20']);
    }

    public function test_cakupan_santri(): void
    {
        $q = ['kelompok_id' => $this->kA1->id];

        $this->actingAs($this->akun(['desa_id' => $this->desaB->id]))->getJson($this->santriUrl($q))
            ->assertForbidden()->assertJsonPath('message', 'Kelompok ini di luar cakupan akun.');
        $this->actingAs($this->akun(['kelompok_id' => $this->kA2->id], 'absensi'))->getJson($this->santriUrl($q))->assertForbidden();
        $this->actingAs($this->akun(['desa_id' => $this->desaA->id]))->getJson($this->santriUrl($q))->assertOk();
        // Tanpa kelompok_id: kelompok akun sendiri.
        $this->actingAs($this->akun(['kelompok_id' => $this->kA1->id], 'absensi'))->getJson($this->santriUrl([]))
            ->assertOk()->assertJsonPath('data.kelompok.id', $this->kA1->id);
    }

    public function test_daftar_santri(): void
    {
        // Disisipkan terbalik dari abjad.
        $zaki = $this->santri('Zaki', $this->kA1);
        $doni = $this->santri('Doni nonaktif tanpa nilai', $this->kA1, 'caberawit_1', false);
        $cici = $this->santri('Cici nonaktif', $this->kA1, 'caberawit_1', false);
        $budi = $this->santri('Budi', $this->kA1);
        $adi = $this->santri('Adi', $this->kA1);
        $eko = $this->santri('Eko', $this->kA1, 'caberawit_2');
        $lain = $this->santri('Fuad', $this->kA2);

        $akhir = $this->nilai($adi, '2026-11-20', [80, 60, 100]); // tepat sampai: ikut
        $awal = $this->nilai($adi, '2026-11-10', [70]); // tepat dari: ikut
        $this->nilai($adi, '2026-11-21', [0]);
        $this->nilai($adi, '2026-11-09', [0]);
        $this->nilai($adi, '2026-11-15', [0], 'perlu_cek');
        $this->nilai($adi, '2026-11-15', [0], 'tersimpan', 'caberawit_2');
        $this->nilai($zaki, '2026-11-15', [60, 59]);
        $this->nilai($zaki, '2026-11-16', [100], 'membaca');
        $this->nilai($cici, '2026-11-12', [85]);
        $this->nilai($lain, '2026-11-12', [100]);
        $this->nilai($eko, '2026-11-12', [100], 'tersimpan', 'caberawit_2');

        $res = $this->actingAs($this->akun(['desa_id' => $this->desaA->id]))->getJson($this->santriUrl(['kelompok_id' => $this->kA1->id]))->assertOk();

        $this->assertSame(['id' => $this->kA1->id, 'nama' => 'Alpha'], $res->json('data.kelompok'));
        $this->assertSame(['caberawit_1', '2026-11-10', '2026-11-20'], [$res->json('data.jenjang'), $res->json('data.dari'), $res->json('data.sampai')]);
        $santri = $res->json('data.santri');
        $this->assertSame(['Adi', 'Budi', 'Cici nonaktif', 'Zaki'], array_column($santri, 'nama'));

        // Adi: 80, 60, 100, 70 -> 77,5; riwayat urut tanggal walau disisipkan terbalik.
        $this->assertSame([$adi->id, 77.5, 'baik', true], [$santri[0]['id'], $santri[0]['rata'], $santri[0]['kategori'], $santri[0]['tuntas']]);
        $this->assertSame([$awal->id, $akhir->id], array_column($santri[0]['riwayat'], 'penilaian_id'));
        $this->assertSame([
            'penilaian_id' => $akhir->id, 'tanggal' => '2026-11-20', 'halaman' => $akhir->halaman, 'guru_nama' => 'Ustadzah Adi', 'rata' => 80,
            'nilai' => [['aspek' => 'Aspek 1', 'nilai' => 80], ['aspek' => 'Aspek 2', 'nilai' => 60], ['aspek' => 'Aspek 3', 'nilai' => 100]],
        ], $santri[0]['riwayat'][1]);
        $this->assertEquals(70.0, $santri[0]['riwayat'][0]['rata']);

        // Budi: aktif tanpa nilai.
        $this->assertSame([null, null, null, []], [$santri[1]['rata'], $santri[1]['kategori'], $santri[1]['tuntas'], $santri[1]['riwayat']]);
        // Cici: tak aktif tapi bernilai -> tetap muncul.
        $this->assertSame([85, 'sangat_baik', true], [$santri[2]['rata'], $santri[2]['kategori'], $santri[2]['tuntas']]);
        // Zaki: 59,5.
        $this->assertSame([59.5, 'perlu_perhatian', false], [$santri[3]['rata'], $santri[3]['kategori'], $santri[3]['tuntas']]);
        $this->assertCount(1, $santri[3]['riwayat']);
    }

    public function test_santri_batas_tuntas(): void
    {
        $hampir = $this->santri('Hampir', $this->kA1);
        $tepat = $this->santri('Tepat', $this->kA1);
        $this->nilai($tepat, '2026-11-12', [70]);
        $this->nilai($hampir, '2026-11-12', array_merge(array_fill(0, 24, 70), [69])); // 1749 / 25 = 69,96

        $santri = $this->actingAs($this->akun(['kelompok_id' => $this->kA1->id], 'absensi'))
            ->getJson($this->santriUrl([]))->assertOk()->json('data.santri');

        // Tepat 70 = tuntas. 69,96 tampil 70,0 tapi belum tuntas (sama dengan hitungan minggu & usulan laporan).
        $this->assertSame(['Hampir', 'Tepat'], array_column($santri, 'nama'));
        $this->assertEquals([70.0, 'cukup', false], [$santri[0]['rata'], $santri[0]['kategori'], $santri[0]['tuntas']]);
        $this->assertSame(false, $santri[0]['tuntas']);
        $this->assertEquals([70.0, 'cukup', true], [$santri[1]['rata'], $santri[1]['kategori'], $santri[1]['tuntas']]);
        $this->assertSame(true, $santri[1]['tuntas']);
    }

    public function test_santri_aktif_tanpa_jenjang_tidak_wajib_lapor(): void
    {
        Jamaah::create([
            'kelompok_id' => $this->kB1->id, 'nama_lengkap' => 'Belum Berjenjang', 'jenis_kelamin' => 'L',
            'kategori_usia' => 'caberawit', 'jenjang' => null, 'aktif' => true,
        ]);

        $b = $this->baris($this->bulan($this->akun(['desa_id' => $this->desaB->id]))->assertOk());
        $this->assertSame(['tanpa_santri', 0, 0], [$b[$this->kB1->id]['status_lapor'], $b[$this->kB1->id]['lapor'], $b[$this->kB1->id]['wajib']]);
    }
}
