<?php

namespace Tests\Unit;

use App\Models\Daerah;
use App\Models\Desa;
use App\Models\Jamaah;
use App\Models\Kelompok;
use App\Models\Penilaian;
use App\Models\User;
use App\Support\BacaLembarNilai;
use App\Support\BukuHalaman;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BacaLembarNilaiTest extends TestCase
{
    use RefreshDatabase;

    /** Keluaran baca_halaman.py di server atas foto contoh 27 Nov 11:25 (hal. 15 Kelas 1, nilai 87), apa adanya. */
    private const NYATA = '{"jenis_lembar": "halaman_buku", "halaman": 15, "total_halaman": 164, "halaman_yakin": true, "bagian": [{"nilai": 87, "yakin": true, "kotak": [516, 1175, 577, 1219]}], "teks": ["Lembar Hafalan Doa,", "Juz Amma Anak-Anak", "Surat, Dalil Caberawit", "Penerapan Doa & Asmaul Husna", "dan diamalkan setiap hari.", "Hafal lafadh doa", "Faham arti / permintaan doa", "Mengamalkan doa (praktik / simulasi)", "Tulis arti / permintaan doa ini sesuai penjelasan guru:", "oleh santri", "Amalan sepekan - paraf orang tua bila doa diamalkan di rumah:", "Asmaul Husna1-22·hafalkan nama-nama berikut:", "1. Ar Rohman - Maha Pengasih", "12. Al Bari\'- Maha Mengadakan", "2. Ar Rohim - Maha Penyayang", "13. Al Mushowwir - Maha Membentuk Rupa", "3. Al Malik - Maha Merajai", "14. Al Ghoffar - Maha Pengampun", "4. Al Quddus - Maha Suci", "15. Al Qohhar - Maha Memaksa", "5. As Salam - Maha Memberi Kesejahteraan", "16. Al Wahhab - Maha Pemberi Karunia", "6. Al Mu\'min - Maha Memberi Keamanan", "17. Ar Rozzaq - Maha Pemberi Rezeki", "7. Al Muhaimin - Maha Memelihara", "18. Al Fattah - Maha Pembuka Rahmat", "8. Al \'Aziz - Maha Perkasa", "19. Al \'Alim - Maha Mengetahui", "9. Al Jabbar - Maha Kuasa", "20. Al Qobidh - Maha Menyempitkan", "10. Al Mutakabbir- Maha Megah", "21. Al Basith - Maha Melapangkan", "11. Al Kholiq - Maha Pencipta", "22. Al Khofidh - Maha Merendahkan", "Setoran Asmaul Husna 1-22:LancarBelum lancar", "Doa Harian dan Dalil", "Doa PR-PR Andalan /"], "detik": 2.49}';

    private const JUDUL_15 = 'D. Penerapan Doa & Asmaul Husna';

    private Kelompok $kelompok;

    private User $guru;

    private Jamaah $santri;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->app->instance(BukuHalaman::class, new BukuHalaman(base_path('tests/fixtures/buku')));

        $desa = Desa::create(['daerah_id' => Daerah::create(['nama' => 'Kediri Selatan 1'])->id, 'nama' => 'Kresek Selatan']);
        $this->kelompok = Kelompok::create(['desa_id' => $desa->id, 'nama' => 'Mangurejo Barat']);
        $this->guru = User::factory()->create(['kelompok_id' => $this->kelompok->id]);
        $this->santri = $this->santri('Muhammad Fadhil Abdurrahman Alfa');
    }

    private function santri(string $nama, ?Kelompok $kelompok = null, string $jenjang = 'caberawit_1'): Jamaah
    {
        return Jamaah::create([
            'kelompok_id' => ($kelompok ?? $this->kelompok)->id, 'nama_lengkap' => $nama, 'jenis_kelamin' => 'L',
            'kategori_usia' => 'caberawit', 'jenjang' => $jenjang, 'aktif' => true,
        ]);
    }

    private function penilaian(array $isi = []): Penilaian
    {
        return Penilaian::create($isi + [
            'kelompok_id' => $this->kelompok->id, 'jamaah_id' => $this->santri->id, 'jenjang' => 'caberawit_1',
            'tanggal' => '2026-11-27', 'guru_nama' => 'Ustadzah Uji', 'status' => 'membaca', 'created_by' => $this->guru->id,
        ]);
    }

    private function terapkan(array $keluaran, array $isi = []): Penilaian
    {
        $p = $this->penilaian($isi);
        app(BacaLembarNilai::class)->terapkan($p, $keluaran);

        return $p->fresh();
    }

    private function nyata(array $ganti = []): array
    {
        return $ganti + json_decode(self::NYATA, true);
    }

    /** Penilaian tersimpan pada halaman itu; menit = urutan waktu simpan. */
    private function tersimpan(Jamaah $santri, int $halaman, int $menit, array $isi = []): Penilaian
    {
        $this->travelTo(now()->startOfDay()->addMinutes($menit));

        return $this->penilaian($isi + [
            'kelompok_id' => $santri->kelompok_id, 'jamaah_id' => $santri->id, 'status' => 'tersimpan', 'halaman' => $halaman,
        ]);
    }

    public function test_keluaran_nyata_foto_contoh(): void
    {
        $p = $this->terapkan($this->nyata());

        $this->assertSame('perlu_cek', $p->status);
        $this->assertNull($p->galat);
        $h = $p->hasil_baca;
        $this->assertSame([15, true, 'kaki', 164, null], [$h['halaman'], $h['halaman_yakin'], $h['halaman_dari'], $h['total_halaman'], $h['buku_beda']]);
        $this->assertSame([['nilai' => 87, 'yakin' => true, 'kotak' => [516, 1175, 577, 1219], 'judul' => self::JUDUL_15]], $h['bagian']);
        $this->assertSame(2.49, $h['detik']); // sisa keluaran disimpan apa adanya
    }

    public function test_kaki_hilang_judul_menunjuk_satu_halaman(): void
    {
        $h = $this->terapkan($this->nyata(['halaman' => null, 'total_halaman' => null, 'halaman_yakin' => false]))->hasil_baca;

        $this->assertSame([15, true, 'judul'], [$h['halaman'], $h['halaman_yakin'], $h['halaman_dari']]);
        $this->assertSame(self::JUDUL_15, $h['bagian'][0]['judul']);
        $this->assertTrue($h['bagian'][0]['yakin']);
    }

    public function test_judul_menempel_dan_beda_huruf_tetap_cocok(): void
    {
        $h = $this->terapkan(['halaman' => null, 'bagian' => [], 'teks' => ['PEGON-DAN MAKNA kalimat:']])->hasil_baca;

        $this->assertSame([20, true], [$h['halaman'], $h['halaman_yakin']]);
    }

    public function test_judul_di_dua_halaman_atau_terlalu_pendek_tidak_menunjuk_halaman(): void
    {
        // "Doa Harian" ada di hal. 14 dan 16 daftar uji.
        $h = $this->terapkan(['halaman' => null, 'bagian' => [['nilai' => 80, 'yakin' => true]], 'teks' => ['Doa Harian']])->hasil_baca;
        $this->assertSame([null, false, null], [$h['halaman'], $h['halaman_yakin'], $h['halaman_dari']]);
        $this->assertSame('Bagian 1', $h['bagian'][0]['judul']);

        // Dua judul unik dari halaman berbeda = tidak tepat satu halaman.
        $h = $this->terapkan(['halaman' => null, 'bagian' => [], 'teks' => ['Penerapan Doa & Asmaul Husna', 'Bacaan Iqro Jilid 2']])->hasil_baca;
        $this->assertNull($h['halaman']);

        // Judul < 8 huruf (tanpa spasi/tanda baca) terlalu mudah termuat di teks lain: "shalat5" = 7, "doatidur" = 8.
        $buku = app(BukuHalaman::class);
        $this->assertSame([], $buku->cariJudul('caberawit_1', ['Praktik Shalat 5 waktu']));
        $this->assertSame([31], $buku->cariJudul('caberawit_1', ['Doa Tidur dan Doa Bangun']));
        $this->assertSame([], $buku->cariJudul('caberawit_2', ['Doa Tidur'])); // jenjang tanpa berkas
    }

    public function test_tanpa_kaki_dan_judul_pakai_halaman_teman_sekelas_ditandai_ragu(): void
    {
        $kelompokLain = Kelompok::create(['desa_id' => $this->kelompok->desa_id, 'nama' => 'Kelompok 2']);
        [$a, $b, $c] = [$this->santri('Teman A'), $this->santri('Teman B'), $this->santri('Teman C')];
        $this->tersimpan($c, 17, 1);
        $milikA = $this->tersimpan($a, 15, 2);
        $this->tersimpan($b, 16, 3);
        $this->travelTo(now()->startOfDay()->addMinutes(4));
        $milikA->touch(); // A disimpan ulang paling akhir di antara yang sah (id-nya bukan terbesar)
        // Yang dibuat sesudahnya tidak boleh dipakai:
        $this->tersimpan($this->santri, 14, 5);                                            // santri ini sendiri
        $this->tersimpan($this->santri('Kelompok Lain', $kelompokLain), 20, 6);            // kelompok lain
        $this->tersimpan($this->santri('Tanggal Lain'), 30, 7, ['tanggal' => '2026-11-20']); // tanggal lain
        $this->tersimpan($this->santri('Kelas 2', jenjang: 'caberawit_2'), 40, 8, ['jenjang' => 'caberawit_2']);
        $this->tersimpan($this->santri('Belum Disimpan'), 1, 9, ['status' => 'perlu_cek', 'halaman' => null]);

        $h = $this->terapkan(['jenis_lembar' => 'halaman_buku', 'halaman' => null, 'bagian' => [['nilai' => 87, 'yakin' => true]], 'teks' => []])->hasil_baca;

        $this->assertSame([15, false, 'teman'], [$h['halaman'], $h['halaman_yakin'], $h['halaman_dari']]);
        $this->assertSame(self::JUDUL_15, $h['bagian'][0]['judul']);
    }

    public function test_kaki_ragu_didahulukan_dari_teman(): void
    {
        $this->tersimpan($this->santri('Teman A'), 20, 1);

        $h = $this->terapkan(['halaman' => 16, 'total_halaman' => 164, 'halaman_yakin' => false, 'bagian' => [], 'teks' => []])->hasil_baca;

        $this->assertSame([16, false, 'kaki'], [$h['halaman'], $h['halaman_yakin'], $h['halaman_dari']]);
    }

    public function test_total_beda_dari_buku_memperingatkan_dan_halaman_ragu(): void
    {
        $h = $this->terapkan($this->nyata(['total_halaman' => 166, 'teks' => []]))->hasil_baca;
        $this->assertSame(['total_terbaca' => 166, 'total_buku' => 164], $h['buku_beda']);
        $this->assertSame([15, false, 'kaki'], [$h['halaman'], $h['halaman_yakin'], $h['halaman_dari']]);

        // Judul tetap bisa menunjuk halaman; peringatan buku tetap ada.
        $h = $this->terapkan($this->nyata(['total_halaman' => 166]))->hasil_baca;
        $this->assertSame([15, true, 'judul'], [$h['halaman'], $h['halaman_yakin'], $h['halaman_dari']]);
        $this->assertSame(166, $h['buku_beda']['total_terbaca']);

        // Total terbaca ragu: bukan bukti buku beda.
        $h = $this->terapkan($this->nyata(['total_halaman' => 166, 'halaman_yakin' => false]))->hasil_baca;
        $this->assertNull($h['buku_beda']);
    }

    public function test_jumlah_kotak_beda_dari_daftar_semua_nilai_ragu(): void
    {
        $dua = [['nilai' => 87, 'yakin' => true, 'kotak' => [1, 2, 3, 4]], ['nilai' => 90, 'yakin' => true, 'kotak' => [1, 9, 3, 12]]];

        $h = $this->terapkan($this->nyata(['bagian' => $dua]))->hasil_baca;
        $this->assertSame([[self::JUDUL_15, false], ['Hal. 15 bagian 2', false]], array_map(fn ($b) => [$b['judul'], $b['yakin']], $h['bagian']));

        // Jumlah sama (hal. 16 punya 2 bagian): nilai tetap yakin, judul dari daftar.
        $h = $this->terapkan($this->nyata(['halaman' => 16, 'bagian' => $dua, 'teks' => []]))->hasil_baca;
        $this->assertSame([['A. Bacaan Iqro Jilid 2', true], ['B. Doa Harian', true]], array_map(fn ($b) => [$b['judul'], $b['yakin']], $h['bagian']));
    }

    public function test_jenjang_tanpa_daftar_buku(): void
    {
        $kelas2 = $this->santri('Santri Kelas 2', jenjang: 'caberawit_2');
        $p = $this->terapkan($this->nyata(['bagian' => [['nilai' => 87, 'yakin' => true]]]), ['jamaah_id' => $kelas2->id, 'jenjang' => 'caberawit_2']);
        $h = $p->hasil_baca;

        // Tanpa total buku, kaki tidak bisa dipastikan buku yang benar: ragu, tanpa peringatan buku.
        $this->assertSame([15, false, 'kaki', null], [$h['halaman'], $h['halaman_yakin'], $h['halaman_dari'], $h['buku_beda']]);
        $this->assertSame(['Hal. 15 bagian 1', true], [$h['bagian'][0]['judul'], $h['bagian'][0]['yakin']]);
    }

    public function test_bukan_lembar_nilai_gagal_berpesan(): void
    {
        $p = $this->terapkan(['jenis_lembar' => 'bukan_lembar_nilai', 'halaman' => null, 'bagian' => [], 'teks' => ['Paraf guru']]);

        $this->assertSame(['gagal', BacaLembarNilai::GALAT['bukan_lembar_nilai']], [$p->status, $p->galat]);
        $this->assertSame(['Paraf guru'], $p->hasil_baca['teks']);
    }

    public function test_isi_manual_yang_sudah_tersimpan_tidak_ditimpa(): void
    {
        $p = $this->terapkan($this->nyata(), ['status' => 'tersimpan', 'halaman' => 15]);

        $this->assertSame('tersimpan', $p->status);
        $this->assertNull($p->hasil_baca);
    }

    /** JPEG dengan EXIF Orientation; pojok kiri atas merah untuk melihat arah putaran. */
    private function jpeg(int $lebar, int $tinggi, int $orientasi): string
    {
        $g = imagecreatetruecolor($lebar, $tinggi);
        imagefill($g, 0, 0, imagecolorallocate($g, 255, 255, 255));
        imagefilledrectangle($g, 0, 0, 299, 299, imagecolorallocate($g, 255, 0, 0));
        ob_start();
        imagejpeg($g);
        $jpeg = ob_get_clean();
        $ifd = pack('v', 1).pack('vvVv', 0x0112, 3, 1, $orientasi)."\x00\x00".pack('V', 0);
        $app1 = "Exif\x00\x00II*\x00".pack('V', 8).$ifd;

        return substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($app1) + 2).$app1.substr($jpeg, 2);
    }

    private function merah(string $jalur, int $x, int $y): bool
    {
        $g = imagecreatefromjpeg($jalur);
        $w = imagecolorat($g, $x, $y);

        return ($w >> 16 & 255) > 200 && ($w >> 8 & 255) < 80;
    }

    public function test_foto_diluruskan_dikecilkan_lalu_berkas_itu_yang_dibaca(): void
    {
        Process::fake(['*' => Process::result(self::NYATA)]);
        $p = $this->penilaian();
        Storage::disk('local')->put($path = "penilaian/{$p->id}.jpg", $this->jpeg(3000, 1500, 6)); // perlu diputar 90° searah jarum jam
        $p->update(['foto_path' => $path]);

        app(BacaLembarNilai::class)->baca($p);

        $jalur = Storage::disk('local')->path($path);
        [$lebar, $tinggi, $jenis] = getimagesize($jalur);
        $this->assertSame([1200, 2400, IMAGETYPE_JPEG], [$lebar, $tinggi, $jenis]);
        $this->assertTrue($this->merah($jalur, 1190, 10), 'pojok merah pindah ke kanan atas');
        $this->assertFalse($this->merah($jalur, 10, 10));
        Process::assertRan(fn ($proses) => $proses->command === [config('services.ocr.python'), base_path('ocr/baca_halaman.py'), $jalur]
            && $proses->timeout === 60);
        $this->assertSame(['perlu_cek', 15], [$p->fresh()->status, $p->fresh()->hasil_baca['halaman']]);
    }

    public function test_foto_kecil_tidak_dibesarkan_dan_orientasi_8_180(): void
    {
        Process::fake(['*' => Process::result(self::NYATA)]);
        foreach ([[8, [600, 800], [10, 790]], [3, [800, 600], [790, 590]], [1, [800, 600], [10, 10]]] as [$orientasi, $ukuran, $titik]) {
            $p = $this->penilaian(['jamaah_id' => $this->santri("Santri {$orientasi}")->id]);
            Storage::disk('local')->put($path = "penilaian/{$p->id}.jpg", $this->jpeg(800, 600, $orientasi));
            $p->update(['foto_path' => $path]);

            app(BacaLembarNilai::class)->baca($p);

            $jalur = Storage::disk('local')->path($path);
            $this->assertSame($ukuran, array_slice(getimagesize($jalur), 0, 2), "orientasi {$orientasi}");
            $this->assertTrue($this->merah($jalur, ...$titik), "orientasi {$orientasi}");
        }
    }

    public function test_foto_rusak_gagal_minta_foto_ulang(): void
    {
        Process::fake();
        $p = $this->penilaian();
        Storage::disk('local')->put($path = "penilaian/{$p->id}.jpg", 'bukan gambar');
        $p->update(['foto_path' => $path]);

        app(BacaLembarNilai::class)->baca($p);

        $this->assertSame(['gagal', BacaLembarNilai::GALAT['foto_rusak']], [$p->fresh()->status, $p->fresh()->galat]);
        Process::assertNothingRan();
    }

    private function penilaianBerfoto(string $nama = 'Santri Foto'): Penilaian
    {
        $p = $this->penilaian(['jamaah_id' => $this->santri($nama)->id]);
        Storage::disk('local')->put($path = "penilaian/{$p->id}.jpg", $this->jpeg(400, 300, 1));
        $p->update(['foto_path' => $path]);

        return $p;
    }

    public function test_python_tidak_ada_pembaca_mati_satu_alarm_untuk_dua_kegagalan(): void
    {
        Http::fake();
        config([
            'services.ocr.python' => base_path('tidak-ada/python3'),
            'services.telegram.bot_token' => 'token',
            'services.telegram.chat_id' => '123',
        ]);
        [$satu, $dua] = [$this->penilaianBerfoto('Satu'), $this->penilaianBerfoto('Dua')];

        app(BacaLembarNilai::class)->baca($satu);
        app(BacaLembarNilai::class)->baca($dua);

        foreach ([$satu, $dua] as $p) {
            $this->assertSame(['gagal', BacaLembarNilai::GALAT['pembaca_mati']], [$p->fresh()->status, $p->fresh()->galat]);
        }
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'api.telegram.org') && str_contains($r['text'], 'Pembaca foto Kurikulum'));
    }

    public function test_keluaran_bukan_json_atau_galat_skrip_atau_batas_waktu_pembaca_mati(): void
    {
        foreach ([
            Process::result('Traceback (most recent call last)'),
            Process::result('{"galat": "foto tidak terbaca"}', exitCode: 2),
            Process::result('', 'Killed', 137),
        ] as $i => $hasil) {
            Process::fake(['*' => $hasil]);
            $p = $this->penilaianBerfoto("Santri {$i}");

            app(BacaLembarNilai::class)->baca($p);

            $this->assertSame(['gagal', BacaLembarNilai::GALAT['pembaca_mati']], [$p->fresh()->status, $p->fresh()->galat], "kasus {$i}");
        }
    }

    public function test_dibatasi_empat_pembaca_serentak_dan_slot_dilepas(): void
    {
        $dipegang = array_map(fn ($i) => tap(Cache::lock("kurikulum:baca:{$i}", 90))->get(), [1, 2, 3]);
        Process::fake(function () {
            $this->assertFalse(Cache::lock('kurikulum:baca:4', 90)->get(), 'slot ke-4 dipakai selama membaca');

            return Process::result(self::NYATA);
        });
        $baca = app(BacaLembarNilai::class);
        $baca->tungguSlot = 0;

        $baca->baca($p = $this->penilaianBerfoto());

        $this->assertSame('perlu_cek', $p->fresh()->status);
        $this->assertTrue(Cache::lock('kurikulum:baca:4', 90)->get(), 'slot dilepas sesudah membaca');

        // Semua (4) slot penuh lebih lama dari batas tunggu: tetap dibaca tanpa slot ke-5, tidak digagalkan.
        Process::fake(function () {
            $this->assertTrue(($kelima = Cache::lock('kurikulum:baca:5', 90))->get(), 'tidak ada slot ke-5');
            $kelima->release();

            return Process::result(self::NYATA);
        });
        $baca->baca($p = $this->penilaianBerfoto('Santri Lain'));
        $this->assertSame('perlu_cek', $p->fresh()->status);
        array_map(fn ($k) => $k->release(), $dipegang);
    }

    public function test_alarm_tanpa_bot_telegram_hanya_masuk_log(): void
    {
        Http::fake();
        config(['services.ocr.python' => base_path('tidak-ada/python3'), 'services.telegram.bot_token' => null]);

        app(BacaLembarNilai::class)->baca($p = $this->penilaianBerfoto());

        $this->assertSame('gagal', $p->fresh()->status);
        Http::assertNothingSent();
    }
}
