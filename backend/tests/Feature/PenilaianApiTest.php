<?php

namespace Tests\Feature;

use App\Models\Daerah;
use App\Models\Desa;
use App\Models\Jamaah;
use App\Models\Kelompok;
use App\Models\Penilaian;
use App\Models\PenilaianNilai;
use App\Models\User;
use App\Support\BacaLembarNilai;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PenilaianApiTest extends TestCase
{
    use RefreshDatabase;

    private User $guru;

    private User $guruLain;

    private User $akunDesa;

    private User $pusat;

    private Kelompok $kelompok;

    private Jamaah $santri;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('public');
        // Pembaca palsu: tidak ada Python/RapidOCR di tes. Keluaran tanpa halaman/nilai = perlu_cek.
        Process::fake(['*' => Process::result(json_encode([
            'jenis_lembar' => 'halaman_buku', 'halaman' => null, 'total_halaman' => null, 'halaman_yakin' => false,
            'bagian' => [], 'teks' => [],
        ]))]);

        foreach (['super_admin', 'admin', 'absensi'] as $role) {
            Role::findOrCreate($role);
        }

        $daerah = Daerah::create(['nama' => 'Kediri Selatan 1']);
        $desa = Desa::create(['daerah_id' => $daerah->id, 'nama' => 'Kresek Selatan']);
        $this->kelompok = Kelompok::create(['desa_id' => $desa->id, 'nama' => 'Mangurejo Barat']);
        $kelompokLain = Kelompok::create(['desa_id' => $desa->id, 'nama' => 'Kelompok 2']);

        $this->guru = User::factory()->create(['kelompok_id' => $this->kelompok->id]);
        $this->guru->assignRole('absensi');
        $this->guruLain = User::factory()->create(['kelompok_id' => $kelompokLain->id]);
        $this->guruLain->assignRole('absensi');
        $this->akunDesa = User::factory()->create(['desa_id' => $desa->id]);
        $this->akunDesa->assignRole('admin');
        $this->pusat = User::factory()->create();
        $this->pusat->assignRole('super_admin');

        $this->santri = $this->santri('Muhammad Fadhil Abdurrahman Alfa');
    }

    private function santri(string $nama, string $jenjang = 'caberawit_1', bool $aktif = true): Jamaah
    {
        return Jamaah::create([
            'kelompok_id' => $this->kelompok->id,
            'nama_lengkap' => $nama,
            'jenis_kelamin' => 'L',
            'kategori_usia' => 'caberawit',
            'jenjang' => $jenjang,
            'aktif' => $aktif,
        ]);
    }

    private function kirim(?User $akun = null, array $ganti = [], bool $foto = true)
    {
        return $this->actingAs($akun ?? $this->guru)->post('/api/kurikulum/penilaian', $ganti + [
            'jenjang' => 'caberawit_1',
            'tanggal' => '2026-11-27',
            'guru_nama' => 'Ustadzah Uji',
            'jamaah_id' => $this->santri->id,
        ] + ($foto ? ['foto' => UploadedFile::fake()->image('hal.jpg', 120, 160)] : []), ['Accept' => 'application/json']);
    }

    private function simpan(int $id, int $halaman, array $nilai = ['D. Penerapan Doa & Asmaul Husna' => 87], ?User $akun = null)
    {
        return $this->actingAs($akun ?? $this->guru)->putJson("/api/kurikulum/penilaian/{$id}", [
            'halaman' => $halaman,
            'nilai' => collect($nilai)->map(fn ($n, $a) => ['aspek' => $a, 'nilai' => $n])->values()->all(),
        ]);
    }

    public function test_foto_disimpan_privat_lalu_dibaca_di_latar(): void
    {
        $r = $this->kirim()->assertStatus(202)->assertJsonPath('data.status', 'membaca');
        $p = Penilaian::findOrFail($r->json('data.id'));

        $this->assertSame("penilaian/{$p->id}.jpg", $p->foto_path);
        Storage::disk('local')->assertExists($p->foto_path);
        Storage::disk('public')->assertMissing($p->foto_path);
        $this->assertSame(storage_path('app/private'), config('filesystems.disks.local.root'));
        $this->assertSame($this->kelompok->id, $p->kelompok_id);
        $this->assertSame($this->guru->id, $p->created_by);
        // defer() berjalan sesudah respons (terminate); kerangka pembaca mengubahnya ke perlu_cek.
        $this->assertSame('perlu_cek', $p->status);
    }

    public function test_tanpa_foto_langsung_perlu_cek(): void
    {
        $r = $this->kirim(foto: false)->assertCreated()->assertJsonPath('data.status', 'perlu_cek');
        $this->assertNull(Penilaian::find($r->json('data.id'))->foto_path);
    }

    public function test_png_dan_webp_diterima(): void
    {
        $this->kirim(ganti: ['foto' => UploadedFile::fake()->image('hal.png', 120, 160)])->assertStatus(202);
        $this->kirim(ganti: ['foto' => UploadedFile::fake()->image('hal.webp', 120, 160)])->assertStatus(202);

        // Pembaca menimpanya dengan JPEG, jadi nama .jpg sesuai isinya.
        foreach (Penilaian::all() as $p) {
            $this->assertSame('perlu_cek', $p->status);
            $this->assertSame(IMAGETYPE_JPEG, getimagesize(Storage::disk('local')->path($p->foto_path))[2]);
        }
    }

    public function test_heic_ditolak_berpesan_jpg(): void
    {
        $heic = UploadedFile::fake()->createWithContent('hal.heic', "\x00\x00\x00\x18ftypheic\x00\x00\x00\x00mif1heic".str_repeat("\x00", 64));

        $this->kirim(ganti: ['foto' => $heic])->assertStatus(422)->assertJsonPath('errors.foto.0', 'Foto tidak terbaca. Kirim sebagai JPG.');
        $this->assertSame(0, Penilaian::count());
    }

    public function test_batas_foto_10_mb(): void
    {
        // JPEG sah + ekor nol: getimagesize hanya membaca kepala, jadi ukurannya yang diuji.
        $kecil = UploadedFile::fake()->image('a.jpg', 20, 20); // dipegang: berkas sementaranya hilang bila objeknya lepas
        $kepala = file_get_contents($kecil->getRealPath());
        $jpeg = fn (int $kb) => UploadedFile::fake()->createWithContent('hal.jpg', str_pad($kepala, $kb * 1024, chr(0)));

        $this->kirim(ganti: ['foto' => $jpeg(10241)])->assertStatus(422)->assertJsonPath('errors.foto.0', 'Foto lebih dari 10 MB.');
        $this->assertSame(0, Penilaian::count());
        $this->kirim(ganti: ['foto' => $jpeg(10240)])->assertStatus(202);
    }

    /** Sisi panjang > 4800 px (2x ukuran kirim web) ditolak sebelum dibuka gd; lebar maupun tinggi. */
    public function test_foto_berdimensi_raksasa_ditolak(): void
    {
        $this->kirim(ganti: ['foto' => UploadedFile::fake()->image('hal.jpg', 4801, 10)])->assertStatus(422)
            ->assertJsonPath('errors.foto.0', 'Foto terlalu besar. Kirim lewat aplikasi, atau kecilkan dulu.');
        $this->kirim(ganti: ['foto' => UploadedFile::fake()->image('hal.jpg', 10, 4801)])->assertStatus(422);
        $this->assertSame(0, Penilaian::count());

        $this->kirim(ganti: ['foto' => UploadedFile::fake()->image('hal.jpg', 10, 4800)])->assertStatus(202);
    }

    public function test_santri_jenjang_lain_atau_tidak_aktif_ditolak(): void
    {
        $kelas2 = $this->santri('Anak Kelas Dua', 'caberawit_2');
        $this->kirim(ganti: ['jamaah_id' => $kelas2->id])->assertStatus(422)->assertJsonValidationErrors('jamaah_id');

        $keluar = $this->santri('Anak Sudah Keluar', aktif: false);
        $this->kirim(ganti: ['jamaah_id' => $keluar->id])->assertStatus(422)->assertJsonValidationErrors('jamaah_id');

        $this->kirim(ganti: ['jamaah_id' => 999999], akun: $this->pusat)->assertStatus(422)->assertJsonValidationErrors('jamaah_id');
        $this->assertSame(0, Penilaian::count());
    }

    public function test_akun_kelompok_lain_tidak_bisa_menulis_maupun_membuka_foto(): void
    {
        $this->kirim(akun: $this->guruLain)->assertForbidden();
        $this->assertSame(0, Penilaian::count());

        $id = $this->kirim()->json('data.id');
        $this->simpan($id, 15, akun: $this->guruLain)->assertForbidden();
        $this->actingAs($this->guruLain)->get("/api/kurikulum/penilaian/{$id}/foto")->assertForbidden();
        $this->actingAs($this->guruLain)->getJson("/api/kurikulum/penilaian/{$id}")->assertForbidden();
        $this->assertSame('perlu_cek', Penilaian::find($id)->status);
    }

    public function test_akun_desa_hanya_membaca(): void
    {
        $this->kirim(akun: $this->akunDesa)->assertForbidden();
        $akunDaerah = User::factory()->create(['daerah_id' => Daerah::first()->id]);
        $akunDaerah->assignRole('admin');
        $this->kirim(akun: $akunDaerah)->assertForbidden();
        $this->assertSame(0, Penilaian::count());

        $id = $this->kirim()->json('data.id');
        $this->simpan($id, 15)->assertOk();

        $this->actingAs($this->akunDesa)->getJson('/api/kurikulum/penilaian?jenjang=caberawit_1&bulan=2026-11')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.nilai.0.nilai', 87);
        $this->actingAs($this->akunDesa)->getJson("/api/kurikulum/penilaian/{$id}")->assertOk();
        $this->simpan($id, 16, akun: $this->akunDesa)->assertForbidden();
        $this->actingAs($this->akunDesa)->get("/api/kurikulum/penilaian/{$id}/foto")->assertForbidden();
    }

    public function test_pusat_boleh_menulis_dan_membuka_foto(): void
    {
        $id = $this->kirim(akun: $this->pusat)->assertStatus(202)->json('data.id');
        $this->simpan($id, 15, akun: $this->pusat)->assertOk();
        $this->actingAs($this->pusat)->get("/api/kurikulum/penilaian/{$id}/foto")->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    }

    public function test_guru_membuka_foto_sendiri_dan_isi_manual_tanpa_foto_404(): void
    {
        $id = $this->kirim()->json('data.id');
        $this->actingAs($this->guru)->get("/api/kurikulum/penilaian/{$id}/foto")->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Content-Security-Policy', "default-src 'none'; sandbox");

        $manual = $this->kirim(foto: false)->json('data.id');
        $this->actingAs($this->guru)->get("/api/kurikulum/penilaian/{$manual}/foto")->assertNotFound();

        Storage::disk('local')->delete(Penilaian::find($id)->foto_path);
        $this->actingAs($this->guru)->get("/api/kurikulum/penilaian/{$id}/foto")->assertNotFound();
    }

    public function test_batas_nilai_halaman_dan_bagian_ganda(): void
    {
        $id = $this->kirim(foto: false)->json('data.id');

        $this->simpan($id, 15, ['A' => 5])->assertStatus(422)->assertJsonValidationErrors('nilai.0.nilai');
        $this->simpan($id, 15, ['A' => 101])->assertStatus(422);
        $this->simpan($id, 0)->assertStatus(422)->assertJsonValidationErrors('halaman');
        $this->simpan($id, 1000)->assertStatus(422)->assertJsonValidationErrors('halaman');
        $this->simpan($id, 15, [str_repeat('a', 81) => 80])->assertStatus(422);
        $this->simpan($id, 15, [])->assertStatus(422)->assertJsonValidationErrors('nilai');
        $this->actingAs($this->guru)->putJson("/api/kurikulum/penilaian/{$id}", [
            'halaman' => 15, 'nilai' => [['aspek' => 'A', 'nilai' => 80], ['aspek' => 'A', 'nilai' => 90]],
        ])->assertStatus(422);
        $this->assertSame(0, PenilaianNilai::count());
        $this->assertSame('perlu_cek', Penilaian::find($id)->status);

        $this->simpan($id, 1, ['A' => 10])->assertOk();
        $this->simpan($id, 999, ['A' => 100])->assertOk();
    }

    public function test_put_kedua_mengganti_nilai_pertama(): void
    {
        $id = $this->kirim()->json('data.id');
        $this->simpan($id, 15, ['A' => 70, 'B' => 75])->assertOk()->assertJsonPath('data.status', 'tersimpan');
        $this->simpan($id, 15, ['A' => 90, 'B' => 95])->assertOk();

        $this->assertSame(2, PenilaianNilai::count());
        $this->assertEquals(['A' => 90, 'B' => 95], PenilaianNilai::where('penilaian_id', $id)->pluck('nilai', 'aspek')->all());
        $this->assertSame($this->santri->id, PenilaianNilai::first()->jamaah_id);
        $p = Penilaian::find($id);
        $this->assertSame([15, 'tersimpan'], [$p->halaman, $p->status]);
    }

    public function test_halaman_sama_dinilai_ulang_mengganti_yang_lama(): void
    {
        $lama15 = $this->kirim()->json('data.id');
        $this->simpan($lama15, 15, ['A' => 60])->assertOk();
        $lama16 = $this->kirim()->json('data.id');
        $this->simpan($lama16, 16, ['A' => 65])->assertOk();
        // Santri lain, halaman sama: tidak ikut terhapus.
        $teman = $this->santri('Teman Sekelas');
        $teman15 = $this->kirim(ganti: ['jamaah_id' => $teman->id])->json('data.id');
        $this->simpan($teman15, 15, ['A' => 70])->assertOk();
        $fotoLama = Penilaian::find($lama15)->foto_path;
        Storage::disk('local')->assertExists($fotoLama);

        $baru = $this->kirim(ganti: ['tanggal' => '2026-12-04'])->json('data.id');
        $this->simpan($baru, 15, ['A' => 85])->assertOk();

        $this->assertNull(Penilaian::find($lama15));
        Storage::disk('local')->assertMissing($fotoLama);
        $this->assertNotNull(Penilaian::find($lama16));
        Storage::disk('local')->assertExists(Penilaian::find($lama16)->foto_path);
        $this->assertNotNull(Penilaian::find($teman15));
        $this->assertEquals([$baru => 85, $lama16 => 65, $teman15 => 70], PenilaianNilai::pluck('nilai', 'penilaian_id')->all());

        // Naik kelas: halaman 15 buku Kelas 2 tidak menghapus halaman 15 buku Kelas 1.
        $this->santri->update(['jenjang' => 'caberawit_2']);
        $kelas2 = $this->kirim(ganti: ['jenjang' => 'caberawit_2'])->json('data.id');
        $this->simpan($kelas2, 15, ['A' => 90])->assertOk();
        $this->assertNotNull(Penilaian::find($baru));
    }

    public function test_get_memperingatkan_halaman_yang_sudah_dinilai(): void
    {
        $lama = $this->kirim()->json('data.id');
        $this->simpan($lama, 15, ['D. Penerapan Doa & Asmaul Husna' => 80])->assertOk();

        $baru = $this->kirim(ganti: ['tanggal' => '2026-12-04'])->json('data.id');
        Penilaian::find($baru)->update(['hasil_baca' => [
            'jenis_lembar' => 'halaman_buku', 'halaman' => 15, 'halaman_yakin' => true, 'total_halaman' => 164,
            'bagian' => [['judul' => 'D. Penerapan Doa & Asmaul Husna', 'nilai' => 87, 'yakin' => true, 'kotak' => [1, 2, 3, 4]]],
        ]]);

        $r = $this->actingAs($this->guru)->getJson("/api/kurikulum/penilaian/{$baru}")->assertOk();
        $r->assertJsonPath('data.santri.nama', 'Muhammad Fadhil Abdurrahman Alfa')
            ->assertJsonPath('data.hasil.halaman', 15)
            ->assertJsonPath('data.hasil.halaman_yakin', true)
            ->assertJsonPath('data.hasil.bagian.0.nilai', 87)
            ->assertJsonPath('data.peringatan.sudah_dinilai.penilaian_id', $lama)
            ->assertJsonPath('data.peringatan.sudah_dinilai.tanggal', '2026-11-27')
            ->assertJsonPath('data.peringatan.sudah_dinilai.nilai.0.nilai', 80)
            ->assertJsonPath('data.peringatan.buku_beda', null)
            // Bahan layar cek saat halaman diubah: judul dari daftar buku + halaman tersimpan lain milik santri ini.
            ->assertJsonPath('data.buku.total_halaman', 164)
            ->assertJsonPath('data.buku.judul.15', ['D. Penerapan Doa & Asmaul Husna'])
            ->assertJsonPath('data.buku.judul.14', ['B. Menulis Khot', 'C. Hafalan Surat 3 ayat · Makkiyah'])
            ->assertJsonPath('data.tersimpan_lain', [
                ['halaman' => 15, 'tanggal' => '2026-11-27', 'nilai' => [['aspek' => 'D. Penerapan Doa & Asmaul Husna', 'nilai' => 80]]],
            ]);
        // Belum tersimpan (halaman null) tidak ikut; jenjang tanpa berkas buku = judul kosong (objek, bukan larik).
        $ketiga = $this->kirim()->assertStatus(202)->json('data.id');
        $this->actingAs($this->guru)->getJson("/api/kurikulum/penilaian/{$baru}")->assertJsonCount(1, 'data.tersimpan_lain');
        Penilaian::find($ketiga)->update(['jenjang' => 'praremaja_1']);
        $r = $this->actingAs($this->guru)->getJson("/api/kurikulum/penilaian/{$ketiga}")
            ->assertJsonPath('data.buku.total_halaman', null)->assertJsonPath('data.tersimpan_lain', []);
        $this->assertStringContainsString('"judul":{}', $r->getContent());

        // Halaman terbaca lain, atau santri lain dengan halaman 15: tanpa peringatan.
        Penilaian::find($baru)->update(['hasil_baca' => ['halaman' => 16]]);
        $this->actingAs($this->guru)->getJson("/api/kurikulum/penilaian/{$baru}")->assertJsonPath('data.peringatan.sudah_dinilai', null)
            ->assertJsonPath('data.hasil.halaman_yakin', false);
        $teman = $this->santri('Teman Sekelas');
        $punyaTeman = $this->kirim(ganti: ['jamaah_id' => $teman->id])->json('data.id');
        Penilaian::find($punyaTeman)->update(['hasil_baca' => ['halaman' => 15]]);
        $this->actingAs($this->guru)->getJson("/api/kurikulum/penilaian/{$punyaTeman}")->assertJsonPath('data.peringatan.sudah_dinilai', null);
        // Halaman tersimpan milik teman tidak masuk riwayat santri ini.
        $this->simpan($punyaTeman, 16)->assertOk();
        $this->actingAs($this->guru)->getJson("/api/kurikulum/penilaian/{$baru}")->assertJsonCount(1, 'data.tersimpan_lain');
        // Halaman 15 buku jenjang lain (sebelum naik kelas) bukan peringatan.
        $this->santri->update(['jenjang' => 'caberawit_2']);
        $kelas2 = $this->kirim(ganti: ['jenjang' => 'caberawit_2'])->json('data.id');
        Penilaian::find($kelas2)->update(['hasil_baca' => ['halaman' => 15, 'buku_beda' => ['total_terbaca' => 166, 'total_buku' => 164]]]);
        $this->actingAs($this->guru)->getJson("/api/kurikulum/penilaian/{$kelas2}")
            ->assertJsonPath('data.peringatan.sudah_dinilai', null)
            ->assertJsonPath('data.peringatan.buku_beda', ['total_terbaca' => 166, 'total_buku' => 164]);
        // Dirinya sendiri yang sudah tersimpan di halaman itu bukan peringatan.
        Penilaian::find($lama)->update(['hasil_baca' => ['halaman' => 15]]);
        $this->actingAs($this->guru)->getJson("/api/kurikulum/penilaian/{$lama}")->assertJsonPath('data.peringatan.sudah_dinilai', null)
            ->assertJsonPath('data.tersimpan_lain', []);
    }

    public function test_pembaca_tidak_menimpa_isi_manual_yang_sudah_tersimpan(): void
    {
        $id = $this->kirim(foto: false)->json('data.id');
        $this->simpan($id, 15)->assertOk();

        app(BacaLembarNilai::class)->baca(Penilaian::find($id));
        $this->assertSame('tersimpan', Penilaian::find($id)->status);
    }

    public function test_daftar_santri_dengan_status_hari_itu_dan_halaman_terakhir(): void
    {
        $belum = $this->santri('Belum Dinilai');
        $this->santri('Anak Kelas Dua', 'caberawit_2');
        $this->santri('Anak Sudah Keluar', aktif: false);

        $p14 = $this->kirim(ganti: ['tanggal' => '2026-11-20'])->json('data.id');
        $this->simpan($p14, 14)->assertOk();
        $p15 = $this->kirim(ganti: ['tanggal' => '2026-11-26'])->json('data.id');
        $this->simpan($p15, 15)->assertOk();
        $this->kirim(ganti: ['tanggal' => '2026-11-26'], foto: false); // belum disimpan, bukan halaman terakhir
        $this->kirim(); // foto pertama hari ini, lalu difoto ulang
        $hariIni = $this->kirim()->json('data.id');
        $susulan = $this->kirim(ganti: ['tanggal' => '2026-11-10'])->json('data.id'); // diisi belakangan, bertanggal lama
        $this->simpan($susulan, 9)->assertOk();
        $this->kirim(ganti: ['tanggal' => '2026-11-28'], foto: false);

        $r = $this->actingAs($this->guru)->getJson('/api/kurikulum/penilaian/santri?jenjang=caberawit_1&tanggal=2026-11-27')
            ->assertOk()->assertJsonCount(2, 'data');
        $this->assertSame(['Belum Dinilai', 'Muhammad Fadhil Abdurrahman Alfa'], array_column($r->json('data'), 'nama'));
        $r->assertJsonPath('data.0.id', $belum->id)
            ->assertJsonPath('data.0.penilaian', null)
            ->assertJsonPath('data.0.halaman_terakhir', null)
            ->assertJsonPath('data.1.penilaian.id', $hariIni)
            ->assertJsonPath('data.1.penilaian.status', 'perlu_cek')
            ->assertJsonPath('data.1.halaman_terakhir', ['nomor' => 15, 'tanggal' => '2026-11-26']);

        $this->actingAs($this->guruLain)->getJson('/api/kurikulum/penilaian/santri?jenjang=caberawit_1&tanggal=2026-11-27')
            ->assertOk()->assertJsonCount(0, 'data');

        // Naik kelas: penilaian buku Kelas 1 tidak terbawa ke daftar Kelas 2.
        $this->santri->update(['jenjang' => 'caberawit_2']);
        $this->actingAs($this->guru)->getJson('/api/kurikulum/penilaian/santri?jenjang=caberawit_2&tanggal=2026-11-27')
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.1.id', $this->santri->id)
            ->assertJsonPath('data.1.penilaian', null)
            ->assertJsonPath('data.1.halaman_terakhir', null);
    }

    public function test_daftar_bulanan_mengikuti_cakupan_dan_bulan(): void
    {
        $this->kirim(ganti: ['tanggal' => '2026-11-01'], foto: false);
        $this->kirim(ganti: ['tanggal' => '2026-11-30'], foto: false);
        $this->kirim(ganti: ['tanggal' => '2026-12-01'], foto: false);
        $this->kirim(ganti: ['tanggal' => '2026-10-31'], foto: false);

        $this->actingAs($this->guru)->getJson('/api/kurikulum/penilaian?jenjang=caberawit_1&bulan=2026-11')
            ->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.tanggal', '2026-11-01')->assertJsonPath('data.1.tanggal', '2026-11-30');
        $this->actingAs($this->guru)->getJson('/api/kurikulum/penilaian?jenjang=caberawit_2&bulan=2026-11')->assertJsonCount(0, 'data');
        $this->actingAs($this->guruLain)->getJson('/api/kurikulum/penilaian?jenjang=caberawit_1&bulan=2026-11')
            ->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($this->guru)->getJson('/api/kurikulum/penilaian?jenjang=caberawit_1&bulan=2026-13')->assertStatus(422);
    }
}
