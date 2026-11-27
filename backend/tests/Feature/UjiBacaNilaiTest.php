<?php

namespace Tests\Feature;

use App\Console\Commands\UjiBacaNilai;
use App\Models\Penilaian;
use App\Support\BukuHalaman;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

class UjiBacaNilaiTest extends TestCase
{
    use RefreshDatabase;

    private string $folder;

    /** Ukuran (sisi panjang) berkas yang dibaca, per nama berkas. */
    private array $dibaca = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(BukuHalaman::class, new BukuHalaman(base_path('tests/fixtures/buku')));
        $this->folder = sys_get_temp_dir().'/uji-baca-'.uniqid();
        File::ensureDirectoryExists($this->folder);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->folder);
        parent::tearDown();
    }

    private function foto(string $nama, array $kunci, string $pola = 'garis', int $abu = 200, int $lebar = 3000): void
    {
        $g = imagecreatetruecolor($lebar, $tinggi = intdiv($lebar * 2, 3));
        imagefill($g, 0, 0, imagecolorallocate($g, $abu, $abu, $abu));
        if ($pola === 'garis') {
            for ($x = 0; $x < $lebar; $x += 100) {
                imagefilledrectangle($g, $x, 0, $x + 49, $tinggi - 1, imagecolorallocate($g, 20, 20, 20));
            }
        }
        imagejpeg($g, "{$this->folder}/{$nama}.jpg", 90);
        file_put_contents("{$this->folder}/{$nama}.kunci.json", json_encode($kunci));
    }

    private static function keluaran(?int $halaman, bool $halamanYakin, array $bagian): array
    {
        return ['jenis_lembar' => 'halaman_buku', 'halaman' => $halaman, 'total_halaman' => $halaman ? 164 : null,
            'halaman_yakin' => $halamanYakin, 'teks' => [],
            'bagian' => array_map(fn ($b) => ['nilai' => $b[0], 'yakin' => $b[1], 'kotak' => [0, 0, 1, 1]], $bagian)];
    }

    /**
     * Pembaca palsu: $tanpa[nama] = keluaran tanpa pemindai, $dengan[nama] = sesudah pemindai menemukan halaman.
     * Nama yang ada di $dengan = pindai.py menemukan halaman (kode 0), lainnya kode 1.
     */
    private function pembaca(array $tanpa, array $dengan = []): void
    {
        $dipindai = [];
        Process::fake(function (PendingProcess $p) use ($tanpa, $dengan, &$dipindai) {
            [$python, $skrip, $jalur] = $p->command;
            $nama = explode('.', basename($jalur))[0];
            if (str_ends_with($skrip, 'pindai.py')) {
                $ketemu = isset($dengan[$nama]);
                $dipindai[$jalur] = $ketemu;

                return Process::result('', '', $ketemu ? 0 : 1);
            }
            $this->dibaca[basename($jalur)] = max(array_slice(getimagesize($jalur), 0, 2));
            $k = ($dipindai[$jalur] ?? false) ? $dengan[$nama] : $tanpa[$nama];
            unset($dipindai[$jalur]);

            return $k === null ? Process::result('', 'Traceback rapidocr', 1) : Process::result(json_encode($k));
        });
    }

    private function jalankan(array $opsi = []): array
    {
        $kode = Artisan::call('kurikulum:uji-baca', ['folder' => $this->folder] + $opsi);

        return [$kode, Artisan::output()];
    }

    /** Baris tabel ringkas varian itu: kolom dipisah "|", spasi tepi dibuang. */
    private function baris(string $keluaran, string $varian): array
    {
        foreach (explode("\n", $keluaran) as $l) {
            $kolom = array_map('trim', explode('|', trim($l)));
            if (($kolom[1] ?? null) === $varian && str_contains($l, '%')) {
                return array_slice($kolom, 1, -1);
            }
        }
        $this->fail("baris {$varian} tidak ada:\n{$keluaran}");
    }

    private function tigaFoto(): void
    {
        $this->foto('a', ['halaman' => 15, 'nilai' => [87]]);
        $this->foto('b', ['halaman' => 15, 'nilai' => [90]], 'polos', 230);
        $this->foto('c', ['halaman' => 15, 'nilai' => [75]], 'polos', 60);
    }

    public function test_skor_per_varian_kalibrasi_dan_pemindai(): void
    {
        $this->tigaFoto();
        $this->pembaca([
            'a' => self::keluaran(15, true, [[87, true]]),           // benar semua, yakin
            'b' => self::keluaran(null, false, [[98, true]]),        // salah-tapi-yakin, halaman tak terbaca
            'c' => self::keluaran(15, false, [[75, false]]),         // benar tapi ragu, halaman kaki tak yakin
        ], [
            'b' => self::keluaran(15, true, [[90, true]]),           // pemindai menolong b
        ]);

        [$kode, $out] = $this->jalankan();

        $this->assertSame(0, $kode, $out);
        $this->assertSame(['2400', '66,7% (2/3)', '33,3% (1/3)', '33,3% (1/3)', '66,7% (2/3) (kaki 2)', '0', '', '0'],
            [...array_slice($this->baris($out, '2400'), 0, 6), ...array_slice($this->baris($out, '2400'), 7)]);
        $this->assertSame(['2400 + pindai', '100,0% (3/3)', '0,0% (0/3)', '33,3% (1/3)', '100,0% (3/3) (kaki 3)', '0', '1/3', '0'],
            [...array_slice($this->baris($out, '2400 + pindai'), 0, 6), ...array_slice($this->baris($out, '2400 + pindai'), 7)]);
        $this->assertSame('66,7% (2/3)', $this->baris($out, '1600')[1]);
        $this->assertStringContainsString('TIDAK LOLOS (2400)', $out);
        $this->assertStringContainsString('Pemindai 2400 + pindai: halaman benar +33.3 poin, LAYAK', $out);
        $this->assertStringContainsString('Pemindai 1600 + pindai: halaman benar +33.3 poin, LAYAK', $out);
        $this->assertStringNotContainsString('Pemindai 2400:', $out);

        // Dibaca pada ukuran tiap varian; aslinya 3000 px.
        $this->assertSame(['a.2400.jpg' => 2400, 'b.2400.jpg' => 2400, 'c.2400.jpg' => 2400,
            'a.1600.jpg' => 1600, 'b.1600.jpg' => 1600, 'c.1600.jpg' => 1600], $this->dibaca);

        // Rincian varian utama: bacaan (kunci), "?" = ragu.
        $this->assertMatchesRegularExpression('/\|\s*b\.jpg\s*\|\s*- \(15\)\s*\|\s*-\s*\|\s*98 \(90\)\s*\|/', $out);
        $this->assertMatchesRegularExpression('/\|\s*c\.jpg\s*\|\s*15 \(15\)\s*\|\s*kaki\s*\|\s*75\? \(75\)\s*\|/', $out);

        // Ambang dari foto terbaca yakin saja (a); b (terang, tajam 0) dan c (gelap) tidak ikut.
        [$tajam, $terang] = UjiBacaNilai::nilaiMutu("{$this->folder}/a.jpg");
        $this->assertGreaterThan(1000, $tajam);
        $this->assertStringContainsString(sprintf('AMBANG_TAJAM = %d, AMBANG_TERANG = %d', floor($tajam * 0.9), floor($terang * 0.9)), $out);
        $this->assertMatchesRegularExpression('/\|\s*a\.jpg\s*\|\s*\d+\s*\|\s*\d+\s*\|\s*ya\s*\|/', $out);
        $this->assertMatchesRegularExpression('/\|\s*b\.jpg\s*\|\s*\d\s*\|\s*2[23]\d\s*\|\s*tidak\s*\|/', $out); // JPEG: ±2

        $this->assertSame(0, Penilaian::count());
        $this->assertDirectoryDoesNotExist("{$this->folder}/.uji-tmp");
        $this->assertFileExists("{$this->folder}/a.jpg", 'foto asli tidak disentuh');
    }

    public function test_lolos_dan_pemindai_yang_menurunkan_nilai_tidak_dipasang(): void
    {
        $this->foto('a', ['halaman' => 15, 'nilai' => [87]]);
        for ($i = 1; $i <= 9; $i++) {
            $this->foto("s{$i}", ['halaman' => 15, 'nilai' => [80]]);
        }
        $tanpa = ['a' => self::keluaran(null, false, [[87, true]])];
        $dengan = ['a' => self::keluaran(15, true, [[78, false]])]; // halaman naik, nilai turun
        for ($i = 1; $i <= 9; $i++) {
            $tanpa["s{$i}"] = self::keluaran(15, true, [[80, true]]);
        }
        $this->pembaca($tanpa, $dengan);

        [$kode, $out] = $this->jalankan(['--sisi' => ['2400']]);

        $this->assertSame(0, $kode, $out);
        $this->assertSame('100,0% (10/10)', $this->baris($out, '2400')[1]);
        $this->assertStringContainsString('LOLOS (2400): ≥ 90%', $out);
        $this->assertStringContainsString('Pemindai 2400 + pindai: halaman benar +10.0 poin, tidak dipasang', $out);
        $this->assertStringNotContainsString('Membaca 1600', $out);
    }

    public function test_pemindai_tepat_5_poin_dengan_nilai_sama_layak(): void
    {
        $tanpa = $dengan = [];
        for ($i = 1; $i <= 20; $i++) {
            $this->foto("s{$i}", ['halaman' => 15, 'nilai' => [80]], lebar: 300);
            $tanpa["s{$i}"] = self::keluaran($i === 1 ? null : 15, $i !== 1, [[80, true]]);
        }
        $dengan['s1'] = self::keluaran(15, true, [[80, true]]);
        $this->pembaca($tanpa, $dengan);

        [, $out] = $this->jalankan(['--sisi' => ['2400']]);

        $this->assertStringContainsString('Pemindai 2400 + pindai: halaman benar +5.0 poin, LAYAK', $out);
    }

    public function test_terbaca_yakin_butuh_halaman_yakin_benar_dan_semua_nilai_yakin_benar(): void
    {
        $kasus = [
            'ok' => [15, [80], self::keluaran(15, true, [[80, true]])],
            'h_ragu' => [15, [80], self::keluaran(15, false, [[80, true]])],
            'h_salah' => [41, [80], self::keluaran(40, true, [[80, true]])], // hal. 40/41 tak ada di daftar fixture
            'n_salah' => [15, [80], self::keluaran(15, true, [[81, true]])],
            'n_ragu' => [15, [80], self::keluaran(15, true, [[80, false]])],
            'tanpa_kotak' => [15, [], self::keluaran(15, true, [])],
        ];
        foreach ($kasus as $nama => [$halaman, $nilai]) {
            // tanpa_kotak polos terang (tajam ±0), ok bergaris gelap: ambang = tajam tanpa_kotak, terang ok.
            $this->foto($nama, ['halaman' => $halaman, 'nilai' => $nilai], $nama === 'tanpa_kotak' ? 'polos' : 'garis', 220, 300);
        }
        $this->pembaca(array_map(fn ($k) => $k[2], $kasus));

        [, $out] = $this->jalankan(['--sisi' => ['2400'], '--tanpa-pindai' => true]);

        foreach ($kasus as $nama => $_) {
            $harap = in_array($nama, ['ok', 'tanpa_kotak']) ? 'ya' : 'tidak';
            $this->assertMatchesRegularExpression("/\\|\\s*{$nama}\\.jpg\\s*\\|\\s*\\d+\\s*\\|\\s*\\d+\\s*\\|\\s*{$harap}\\s*\\|/", $out, $nama);
        }
        $ok = UjiBacaNilai::nilaiMutu("{$this->folder}/ok.jpg");
        $polos = UjiBacaNilai::nilaiMutu("{$this->folder}/tanpa_kotak.jpg");
        $this->assertGreaterThan($polos[0] + 1000, $ok[0]);
        $this->assertLessThan($polos[1] - 50, $ok[1]);
        $this->assertStringContainsString(sprintf('AMBANG_TAJAM = %d, AMBANG_TERANG = %d', floor($polos[0] * 0.9), floor($ok[1] * 0.9)), $out);
    }

    public function test_tanpa_kotak_nilai_sama_sekali_tidak_membagi_nol(): void
    {
        $this->foto('a', ['halaman' => 15, 'nilai' => []], lebar: 300);
        $this->pembaca(['a' => self::keluaran(15, true, [])], ['a' => self::keluaran(15, true, [])]);

        [$kode, $out] = $this->jalankan(['--sisi' => ['2400']]);

        $this->assertSame(0, $kode, $out);
        $this->assertSame(['-', '-', '-', '100,0% (1/1) (kaki 1)'], array_slice($this->baris($out, '2400'), 1, 4));
        $this->assertStringContainsString('TIDAK LOLOS', $out);
        $this->assertStringNotContainsString('Pemindai 2400 + pindai:', $out);
    }

    public function test_batas_lolos_90_persen_dan_2_persen_salah_yakin(): void
    {
        // 50 bagian (hal. 40: tak ada di daftar fixture, jadi jumlah kotak tidak dicocokkan).
        // 45 benar (90%) + 1 salah-yakin (2%) = lolos; 2 salah-yakin = tidak; 44 benar tanpa salah-yakin = tidak.
        foreach ([[1, 4, 'LOLOS (2400): ≥'], [2, 3, 'TIDAK LOLOS'], [0, 6, 'TIDAK LOLOS']] as [$salahYakin, $kosong, $harap]) {
            File::cleanDirectory($this->folder);
            $baca = array_fill(0, 50, [80, true]);
            for ($i = 0; $i < $salahYakin + $kosong; $i++) {
                $baca[$i] = $i < $salahYakin ? [81, true] : [null, false];
            }
            $this->foto('a', ['halaman' => 40, 'nilai' => array_fill(0, 50, 80)]);
            $this->pembaca(['a' => self::keluaran(40, true, $baca)]);

            [, $out] = $this->jalankan(['--sisi' => ['2400'], '--tanpa-pindai' => true]);

            $this->assertStringContainsString($harap, $out, "salah-yakin {$salahYakin}, kosong {$kosong}");
            $this->assertStringNotContainsString('Pemindai', $out);
        }
    }

    public function test_jumlah_kotak_beda_dari_kunci(): void
    {
        $this->foto('a', ['halaman' => 15, 'nilai' => [87, 90]]);   // satu kotak terlewat
        $this->foto('b', ['halaman' => 40, 'nilai' => [70]]);       // satu kotak lebih; hal. 40 tak ada di daftar fixture
        $this->foto('k', ['halaman' => 40, 'nilai' => [60, null]]);  // kotak kedua kosong, tak terbaca
        $this->pembaca([
            'a' => self::keluaran(15, true, [[87, true]]),
            'b' => self::keluaran(40, true, [[70, true], [50, true]]),
            'k' => self::keluaran(40, true, [[60, true]]),
        ]);

        [, $out] = $this->jalankan(['--sisi' => ['2400'], '--tanpa-pindai' => true]);

        // a: 87 benar + kotak hilang (ragu); b: 70 benar, kotak lebih yakin = salah-tapi-yakin;
        // k: 60 benar, kotak kosong tak terbaca = benar (tersimpan tanpa nilai) tapi ragu.
        $this->assertSame(['66,7% (4/6)', '16,7% (1/6)', '33,3% (2/6)'], array_slice($this->baris($out, '2400'), 1, 3));
    }

    public function test_galat_pembaca_dan_bukan_lembar_dihitung_salah_tanpa_berhenti(): void
    {
        $this->foto('a', ['halaman' => 15, 'nilai' => [87]]);
        $this->foto('b', ['halaman' => 15, 'nilai' => [90]]);
        $this->foto('c', ['halaman' => 16, 'nilai' => [70, 71]]);
        $this->foto('d', ['halaman' => 15, 'nilai' => [60]]);
        file_put_contents("{$this->folder}/d.jpg", 'bukan jpeg');
        $this->pembaca([
            'a' => self::keluaran(15, true, [[87, true]]),
            'b' => null,
            'c' => ['jenis_lembar' => 'bukan_lembar_nilai', 'halaman' => null, 'total_halaman' => null,
                'halaman_yakin' => false, 'teks' => [], 'bagian' => []],
        ]);

        [$kode, $out] = $this->jalankan(['--sisi' => ['2400'], '--tanpa-pindai' => true]);

        $this->assertSame(0, $kode);
        $this->assertSame(['20,0% (1/5)', '0,0% (0/5)', '80,0% (4/5)', '25,0% (1/4) (kaki 1)', '0'],
            array_slice($this->baris($out, '2400'), 1, 5));
        $this->assertSame('2', $this->baris($out, '2400')[8]);
        $this->assertStringContainsString('Traceback rapidocr', $out);
        $this->assertStringContainsString('foto tidak bisa dibuka', $out);
        $this->assertArrayNotHasKey('d.2400.jpg', $this->dibaca, 'foto rusak tidak dikirim ke pembaca');
        $this->assertMatchesRegularExpression('/\|\s*d\.jpg\s*\|\s*-\s*\|\s*-\s*\|\s*tidak\s*\|/', $out);
    }

    public function test_halaman_salah_tapi_yakin_dihitung(): void
    {
        $this->foto('a', ['halaman' => 15, 'nilai' => [87]]);
        $this->foto('b', ['halaman' => 16, 'nilai' => [87]]);
        $this->pembaca(['a' => self::keluaran(16, true, [[87, true]]), 'b' => self::keluaran(15, false, [[87, true]])]);

        [, $out] = $this->jalankan(['--sisi' => ['2400'], '--tanpa-pindai' => true]);

        $this->assertSame(['0,0% (0/2)', '1'], array_slice($this->baris($out, '2400'), 4, 2));
        $this->assertStringContainsString('belum bisa diusulkan', $out);
    }

    public function test_kunci_salah_ditolak_sebelum_membaca(): void
    {
        Process::fake();
        $this->foto('ok', ['halaman' => 15, 'nilai' => [87]]);
        $this->foto('teks', ['halaman' => 15, 'nilai' => ['87']]);
        $this->foto('jenjang', ['halaman' => 15, 'nilai' => [87], 'jenjang' => '../../.env']);
        $this->foto('tanpa_buku', ['halaman' => 15, 'nilai' => [87], 'jenjang' => 'paud_tk']);
        $this->foto('halaman', ['halaman' => '15', 'nilai' => [87]]);
        $this->foto('peta', ['halaman' => 15, 'nilai' => ['a' => 87]]);
        $this->foto('skalar', ['halaman' => 15, 'nilai' => 87]);
        $this->foto('jenjang_daftar', ['halaman' => 15, 'nilai' => [87], 'jenjang' => ['caberawit_1']]);
        $this->foto('jenjang_jalur', ['halaman' => 15, 'nilai' => [87], 'jenjang' => '../buku/caberawit_1']); // berkasnya ada
        $this->foto('hilang', ['halaman' => 15, 'nilai' => [87]]);
        unlink("{$this->folder}/hilang.kunci.json");

        [$kode, $out] = $this->jalankan();

        $this->assertSame(1, $kode);
        foreach (['teks.jpg', 'jenjang.jpg', 'tanpa_buku.jpg', 'halaman.jpg', 'peta.jpg', 'hilang.jpg', 'skalar.jpg', 'jenjang_daftar.jpg', 'jenjang_jalur.jpg'] as $f) {
            $this->assertStringContainsString($f, $out);
        }
        $this->assertStringNotContainsString('ok.jpg', $out);
        Process::assertNothingRan();
    }

    public function test_jenjang_opsi_dipakai_bila_kunci_diam(): void
    {
        Process::fake();
        $this->foto('a', ['halaman' => 15, 'nilai' => [87]]);

        [$kode, $out] = $this->jalankan(['--jenjang' => 'caberawit_2']); // fixture hanya punya caberawit_1

        $this->assertSame(1, $kode);
        $this->assertStringContainsString('a.jpg', $out);
    }

    public function test_folder_kosong_atau_tidak_ada(): void
    {
        [$kode, $out] = $this->jalankan();
        $this->assertSame([1, true], [$kode, str_contains($out, 'Tidak ada foto')]);

        $kode = Artisan::call('kurikulum:uji-baca', ['folder' => $this->folder.'/tidak-ada']);
        $this->assertSame([1, true], [$kode, str_contains(Artisan::output(), 'tidak ada')]);
    }

    public function test_nilai_mutu_sama_dengan_rumus_web(): void
    {
        // 4x3, satu piksel putih di (1,1): piksel dalam (1,1) L = 1020, (2,1) L = -255.
        $g = imagecreatetruecolor(4, 3);
        imagesetpixel($g, 1, 1, imagecolorallocate($g, 255, 255, 255));
        imagepng($g, $berkas = "{$this->folder}/kecil.png");

        [$tajam, $terang] = UjiBacaNilai::nilaiMutu($berkas);

        $this->assertEqualsWithDelta(406406.25, $tajam, 0.01);
        $this->assertEqualsWithDelta(255 / 12, $terang, 0.01);
        // Bobot abu: hijau murni = 0.587 * 255.
        $g = imagecreatetruecolor(2, 2);
        imagefill($g, 0, 0, imagecolorallocate($g, 0, 255, 0));
        imagepng($g, $berkas);
        $this->assertEqualsWithDelta(0.587 * 255, UjiBacaNilai::nilaiMutu($berkas)[1], 0.01);

        // Diukur pada salinan 512 px: kotak-kotak 1 px pada 1024 px melebur jadi rata.
        $g = imagecreatetruecolor(1024, 768);
        $putih = imagecolorallocate($g, 255, 255, 255);
        for ($y = 0; $y < 768; $y++) {
            for ($x = $y % 2; $x < 1024; $x += 2) {
                imagesetpixel($g, $x, $y, $putih);
            }
        }
        imagepng($g, $berkas);
        $this->assertLessThan(1000, UjiBacaNilai::nilaiMutu($berkas)[0]);
    }
}
