<?php

namespace Tests\Feature;

use App\Models\Daerah;
use App\Models\Desa;
use App\Models\Jamaah;
use App\Models\Kelompok;
use App\Models\Penilaian;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class BahanLatihTest extends TestCase
{
    use RefreshDatabase;

    private User $guru;

    private Kelompok $kelompok;

    private Jamaah $santri;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Role::findOrCreate('absensi');

        $daerah = Daerah::create(['nama' => 'Kediri Selatan 1']);
        $desa = Desa::create(['daerah_id' => $daerah->id, 'nama' => 'Kresek Selatan']);
        $this->kelompok = Kelompok::create(['desa_id' => $desa->id, 'nama' => 'Mangurejo Barat']);
        $this->guru = User::factory()->create(['kelompok_id' => $this->kelompok->id]);
        $this->guru->assignRole('absensi');
        $this->santri = Jamaah::create([
            'kelompok_id' => $this->kelompok->id, 'nama_lengkap' => 'Santri Uji', 'jenis_kelamin' => 'L',
            'kategori_usia' => 'caberawit', 'jenjang' => 'caberawit_1', 'aktif' => true,
        ]);
    }

    /** JPEG 800x600 putih dengan persegi merah di tengah kotak [100,100,200,150]. */
    private function fotoUji(): string
    {
        $g = imagecreatetruecolor(800, 600);
        imagefill($g, 0, 0, imagecolorallocate($g, 255, 255, 255));
        imagefilledrectangle($g, 120, 110, 180, 140, imagecolorallocate($g, 255, 0, 0));
        ob_start();
        imagepng($g);

        return ob_get_clean();
    }

    private function buat(array $ganti = [], bool $foto = true, string $status = 'perlu_cek'): Penilaian
    {
        $p = Penilaian::create($ganti + [
            'kelompok_id' => $this->kelompok->id, 'jamaah_id' => $this->santri->id, 'jenjang' => 'caberawit_1',
            'tanggal' => '2026-11-10', 'guru_nama' => 'Ustadzah Uji', 'status' => $status, 'created_by' => $this->guru->id,
            'hasil_baca' => ['jenis_lembar' => 'halaman_buku', 'halaman' => 5, 'total_halaman' => 40, 'halaman_yakin' => true,
                'bagian' => [['nilai' => 87, 'yakin' => true, 'kotak' => [100, 100, 200, 150], 'judul' => 'A']], 'teks' => []],
        ]);
        if ($foto) {
            Storage::disk('local')->put("penilaian/{$p->id}.jpg", $this->fotoUji());
            $p->update(['foto_path' => "penilaian/{$p->id}.jpg"]);
        }

        return $p;
    }

    private function kirimSimpan(Penilaian $p, array $nilai, int $halaman = 5)
    {
        return $this->actingAs($this->guru)->putJson("/api/kurikulum/penilaian/{$p->id}", [
            'halaman' => $halaman,
            'nilai' => array_map(fn ($n, $i) => ['aspek' => "Aspek {$i}", 'nilai' => $n], $nilai, array_keys($nilai)),
        ]);
    }

    private function latih(): array
    {
        return array_map('basename', Storage::disk('local')->files('latih'));
    }

    public function test_simpan_memotong_kotak_plus_20_persen_jadi_png_abu(): void
    {
        $p = $this->buat();
        $this->kirimSimpan($p, [87])->assertOk();

        $this->assertSame(["{$p->id}_0_87.png"], $this->latih());
        $png = Storage::disk('local')->get("latih/{$p->id}_0_87.png");
        $info = getimagesizefromstring($png);
        $this->assertSame([140, 70], [$info[0], $info[1]]);

        $g = imagecreatefromstring($png);
        $c = imagecolorsforindex($g, imagecolorat($g, 70, 35)); // di dalam persegi merah
        $this->assertTrue($c['red'] === $c['green'] && $c['green'] === $c['blue']);
        $this->assertEqualsWithDelta(76, $c['red'], 10); // terang merah murni = 0,299 x 255, bukan putih/hitam
    }

    public function test_kotak_di_pojok_kiri_atas_dipangkas(): void
    {
        $p = $this->buat(['hasil_baca' => ['halaman' => 5, 'bagian' => [['nilai' => 87, 'yakin' => true, 'kotak' => [0, 5, 40, 35]]]]]);
        $this->kirimSimpan($p, [87])->assertOk();

        // 40x30 -> x 0..48 (kiri terpangkas), y 0..41 (atas terpangkas dari -1)
        $info = getimagesizefromstring(Storage::disk('local')->get("latih/{$p->id}_0_87.png"));
        $this->assertSame([48, 41], [$info[0], $info[1]]);
    }

    public function test_kotak_di_tepi_gambar_dipangkas(): void
    {
        $p = $this->buat(['hasil_baca' => ['halaman' => 5, 'bagian' => [
            ['nilai' => 87, 'yakin' => true, 'kotak' => [760, 570, 800, 600]],
            ['nilai' => null, 'yakin' => false, 'kotak' => [700, 100, 820, 150]], // perkiraan kotak menjorok keluar foto
        ]]]);
        $this->kirimSimpan($p, [87, 90])->assertOk();

        // 40x30 -> kiri 8, atas 6, kanan/bawah terpangkas: 32+8 x 24+6
        $info = getimagesizefromstring(Storage::disk('local')->get("latih/{$p->id}_0_87.png"));
        $this->assertSame([40 + 8, 30 + 6], [$info[0], $info[1]]);
        // 120x50 -> x 676..800 (kanan terpangkas), y 90..160
        $info = getimagesizefromstring(Storage::disk('local')->get("latih/{$p->id}_1_90.png"));
        $this->assertSame([124, 70], [$info[0], $info[1]]);
    }

    public function test_kotak_koordinat_float_dibulatkan_dan_kotak_tak_sah_dilewati(): void
    {
        $p = $this->buat(['hasil_baca' => ['halaman' => 5, 'bagian' => [
            ['nilai' => 87, 'kotak' => [100.4, 99.6, 200.2, 150.0]],
            ['nilai' => 90, 'kotak' => [200, 100, 100, 150]],
            ['nilai' => 90, 'kotak' => [900, 100, 1000, 150]], // seluruhnya di luar foto 800x600
            ['nilai' => 90, 'kotak' => [100, 150, 200, 150]], // tinggi 0
            ['nilai' => 90, 'kotak' => [1, 2, 3]],
            ['nilai' => 90],
        ]]]);
        $this->kirimSimpan($p, [87, 90, 90, 90, 90, 90])->assertOk();

        $this->assertSame(["{$p->id}_0_87.png"], $this->latih());
        $info = getimagesizefromstring(Storage::disk('local')->get("latih/{$p->id}_0_87.png"));
        $this->assertSame([140, 70], [$info[0], $info[1]]); // dibulatkan ke [100,100,200,150], bukan dipotong ke 99
    }

    public function test_foto_hilang_tetap_tersimpan_tanpa_png(): void
    {
        $p = $this->buat();
        Storage::disk('local')->delete($p->foto_path);

        $this->kirimSimpan($p, [87])->assertOk();
        $this->assertSame('tersimpan', $p->fresh()->status);
        $this->assertSame([], Storage::disk('local')->files('latih'));
    }

    public function test_isi_manual_tanpa_png(): void
    {
        $p = $this->buat(['hasil_baca' => null], false);
        $this->kirimSimpan($p, [87])->assertOk();

        $this->assertSame([], Storage::disk('local')->files('latih'));
    }

    public function test_jumlah_bagian_beda_dengan_nilai_tanpa_png(): void
    {
        $p = $this->buat(['hasil_baca' => ['halaman' => 5, 'bagian' => [
            ['nilai' => 87, 'kotak' => [100, 100, 200, 150]],
            ['nilai' => 90, 'kotak' => [300, 100, 400, 150]],
        ]]]);
        $this->kirimSimpan($p, [87])->assertOk();

        $this->assertSame([], Storage::disk('local')->files('latih'));
    }

    public function test_dua_bagian_dinamai_dengan_indeks(): void
    {
        $p = $this->buat(['hasil_baca' => ['halaman' => 5, 'bagian' => [
            ['nilai' => 87, 'kotak' => [100, 100, 200, 150]],
            ['nilai' => 90, 'kotak' => [300, 100, 400, 150]],
        ]]]);
        $this->kirimSimpan($p, [87, 90])->assertOk();

        $ada = $this->latih();
        sort($ada);
        $this->assertSame(["{$p->id}_0_87.png", "{$p->id}_1_90.png"], $ada);
    }

    public function test_simpan_ulang_mengganti_berkas_sendiri_dan_tidak_menyentuh_milik_lain(): void
    {
        $p = $this->buat();
        $lain = "latih/{$p->id}1_0_70.png";
        Storage::disk('local')->put($lain, 'x');

        $this->kirimSimpan($p, [87])->assertOk();
        $this->kirimSimpan($p, [85])->assertOk();

        $ada = $this->latih();
        sort($ada);
        $this->assertSame(["{$p->id}1_0_70.png", "{$p->id}_0_85.png"], $ada);
    }

    public function test_gambar_rusak_tetap_tersimpan_tanpa_png(): void
    {
        $p = $this->buat();
        Storage::disk('local')->put($p->foto_path, 'bukan gambar');

        $this->kirimSimpan($p, [87])->assertOk();
        $this->assertSame([], Storage::disk('local')->files('latih'));
    }

    private function tersimpan(string $tanggal, array $bacaan, array $nilai, int $halaman = 5, int $halamanBaca = 5, string $status = 'tersimpan', bool $manual = false): Penilaian
    {
        $p = Penilaian::create([
            'kelompok_id' => $this->kelompok->id, 'jamaah_id' => $this->santri->id, 'jenjang' => 'caberawit_1',
            'tanggal' => $tanggal, 'guru_nama' => 'U', 'status' => $status, 'created_by' => $this->guru->id,
            'halaman' => $halaman,
            'hasil_baca' => $manual ? null : ['halaman' => $halamanBaca, 'bagian' => array_map(
                fn ($b) => ['nilai' => $b[0], 'yakin' => $b[1], 'kotak' => [1, 1, 10, 10]], $bacaan)],
        ]);
        foreach ($nilai as $i => $n) {
            $p->nilais()->create(['jamaah_id' => $this->santri->id, 'aspek' => "A{$i}", 'nilai' => $n]);
        }

        return $p;
    }

    private function dataAkurasi(): array
    {
        return [
            $this->tersimpan('2026-11-01', [[87, true]], [87], 5, 5),
            $this->tersimpan('2026-11-04', [[80, true]], [85], 6, 6),
            $this->tersimpan('2026-11-30', [[70, false]], [70], 7, 9), // halaman bacaan salah
            // pengecoh
            $this->tersimpan('2026-10-31', [[50, true]], [99], 11, 11),
            $this->tersimpan('2026-12-01', [[50, true]], [99], 12, 12),
            $this->tersimpan('2026-11-05', [[50, true]], [99], 13, 13, 'perlu_cek'),
            $this->tersimpan('2026-11-06', [], [99], 14, 14, 'tersimpan', true),
        ];
    }

    public function test_akurasi_per_bulan_mengabaikan_pengecoh(): void
    {
        $this->dataAkurasi();

        $this->artisan('kurikulum:akurasi-baca', ['--bulan' => '2026-11'])
            ->expectsOutputToContain('3 penilaian ber-foto tersimpan, 3 bagian')
            ->expectsOutputToContain('Nilai benar tanpa koreksi: 66,7% (2/3)')
            ->expectsOutputToContain('Ragu: 33,3% (1/3)')
            ->expectsOutputToContain('Halaman benar: 66,7% (2/3)')
            ->assertSuccessful();
    }

    public function test_akurasi_pasangan_beda_jumlah_dihitung_salah(): void
    {
        // bacaan null + pasangan null (jumlah beda) tetap salah, bukan "sama-sama null"
        $this->tersimpan('2026-11-03', [[87, true], [null, false]], [87]);

        $this->artisan('kurikulum:akurasi-baca', ['--bulan' => '2026-11'])
            ->expectsOutputToContain('Nilai benar tanpa koreksi: 0,0% (0/2)')
            ->assertSuccessful();
    }

    public function test_akurasi_bulan_salah_format_gagal_dan_bulan_kosong_sukses(): void
    {
        $this->artisan('kurikulum:akurasi-baca', ['--bulan' => '2026-13'])->assertFailed();
        $this->artisan('kurikulum:akurasi-baca', ['--bulan' => 'abc'])->assertFailed();
        $this->artisan('kurikulum:akurasi-baca', ['--bulan' => '2026-11'])
            ->expectsOutputToContain('Belum ada')->assertSuccessful();

        $this->travelTo(now()->setDate(2026, 11, 20));
        $this->tersimpan('2026-11-03', [[87, true]], [87]);
        $this->artisan('kurikulum:akurasi-baca')->expectsOutputToContain('Bulan 2026-11: 1 penilaian')->assertSuccessful();

        $this->tersimpan('2026-09-10', [], [87], 6, 6); // terbaca tanpa kotak Nilai: tanpa bagi nol
        $this->artisan('kurikulum:akurasi-baca', ['--bulan' => '2026-09'])
            ->expectsOutputToContain('Belum ada')->assertSuccessful();
    }

    public function test_akurasi_menghitung_berkas_latih_dari_awalan_id_persis(): void
    {
        $p = $this->tersimpan('2026-11-03', [[87, true]], [87]);
        Storage::disk('local')->put("latih/{$p->id}_0_87.png", 'x');
        Storage::disk('local')->put("latih/{$p->id}1_0_70.png", 'x');

        $this->artisan('kurikulum:akurasi-baca', ['--bulan' => '2026-11'])
            ->expectsOutputToContain('Berkas latih: 1')->assertSuccessful();
    }
}
