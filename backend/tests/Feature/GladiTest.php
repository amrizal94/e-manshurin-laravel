<?php

namespace Tests\Feature;

use App\Models\Daerah;
use App\Models\Desa;
use App\Models\Kelompok;
use App\Models\KoordinatorWa;
use App\Models\LaporanBulanan;
use App\Models\LaporanMunaqosah;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GladiTest extends TestCase
{
    use RefreshDatabase;

    private Kelompok $sadon;

    private Kelompok $lain;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-08-02 18:30:00', 'UTC'));
        config(['services.monev.sheet_id' => 'SID']);
        Cache::put('monev.google_token', 'tok', 86400);
        Http::fake([
            'sheets.googleapis.com/*values:batchGet*' => Http::response(['valueRanges' => [['values' => []]]]),
            'sheets.googleapis.com/*values:batchUpdate' => Http::response(['totalUpdatedCells' => 15]),
        ]);

        $daerah = Daerah::create(['nama' => 'Kediri Selatan 1']);
        $desa = Desa::create(['daerah_id' => $daerah->id, 'nama' => 'Kresek Selatan']);
        $this->sadon = Kelompok::create(['desa_id' => $desa->id, 'nama' => 'Sadon']);
        $this->lain = Kelompok::create(['desa_id' => $desa->id, 'nama' => 'Kresek']);
    }

    private function laporan(Kelompok $kelompok): LaporanBulanan
    {
        return LaporanBulanan::create([
            'kelompok_id' => $kelompok->id, 'jenjang' => 'caberawit_3', 'bulan' => '2026-07-01',
            'tahun_pelajaran' => '2026/2027', 'guru_nama' => 'Ust. Ahmad', 'jumlah_santri' => 20,
            'pertemuan_terlaksana' => 8, 'rata_hadir' => 17.5, 'persen_materi' => 86, 'nilai_rata' => 78,
            'jumlah_tuntas' => 16, 'kendala' => 'Waktu KBM terbatas', 'uraian' => 'KBM 2x sepekan',
            'tindak_lanjut' => 'Tambah hari Ahad',
        ]);
    }

    private function dataKelompok(Kelompok $kelompok): array
    {
        $koordinator = KoordinatorWa::create([
            'kelompok_id' => $kelompok->id, 'nama' => 'Ahmad', 'no_hp' => '628123456789',
        ]);
        $munaqosah = LaporanMunaqosah::create([
            'kelompok_id' => $kelompok->id, 'koordinator_wa_id' => $koordinator->id,
            'tahun_pelajaran' => '2026/2027', 'semester' => 1, 'jenjang' => 'caberawit_3',
            'peserta' => 20, 'lulus' => 17, 'mengulang' => 2, 'tidak_hadir' => 1,
        ]);

        return [$this->laporan($kelompok), $munaqosah, $koordinator];
    }

    private function beriKode(Kelompok $kelompok, string $kode): void
    {
        $kelompok->kode_daftar = $kode;
        $kelompok->kode_daftar_kedaluwarsa_at = now()->addDay();
        $kelompok->save();
    }

    public function test_monev_ditahan_selama_gladi(): void
    {
        $this->artisan('gladi mulai')->expectsOutputToContain('Mode gladi aktif: laporan tidak dikirim ke Monev.')->assertExitCode(0);
        $laporan = $this->laporan($this->sadon);

        $this->artisan('monev:kirim')->expectsOutputToContain('mode gladi: Monev ditahan')->assertExitCode(0);

        Http::assertNothingSent();
        $this->assertNull($laporan->fresh()->sheet_kirim_at);
    }

    public function test_selesai_hanya_menghapus_data_dan_kode_baru(): void
    {
        $lama = $this->dataKelompok($this->lain);
        $this->beriKode($this->lain, '123456');
        $this->travel(1)->minutes();
        $this->artisan('gladi mulai')->assertExitCode(0);
        $baru = $this->dataKelompok($this->sadon);
        $this->beriKode($this->sadon, '654321');

        $this->artisan('gladi selesai')
            ->expectsOutputToContain('Dihapus: 1 laporan bulanan, 1 laporan munaqosah, 1 koordinator; kode dikosongkan 1 kelompok. Monev jalan lagi menit berikutnya.')
            ->assertExitCode(0);

        foreach ($lama as $data) {
            $this->assertModelExists($data);
        }
        foreach ($baru as $data) {
            $this->assertModelMissing($data);
        }
        $this->assertNull($lama[0]->fresh()->sheet_kirim_at);
        $this->assertNull($this->sadon->fresh()->kode_daftar);
        $this->assertNull($this->sadon->fresh()->kode_daftar_kedaluwarsa_at);
        $this->assertSame('123456', $this->lain->fresh()->kode_daftar);
        $this->assertDatabaseMissing('settings', ['key' => 'gladi']);
    }

    public function test_laporan_lama_yang_tertimpa_tidak_dikirim_ulang(): void
    {
        $laporan = $this->laporan($this->sadon);
        $this->travel(1)->minutes();
        $this->artisan('gladi mulai')->assertExitCode(0);
        $this->travel(5)->minutes();
        $laporan->update(['jumlah_santri' => 25]);
        $this->travel(1)->minutes();

        $this->artisan('gladi selesai')
            ->expectsOutputToContain("Peringatan: laporan id {$laporan->id} diubah selama gladi; minta kelompoknya lapor ulang.")
            ->assertExitCode(0);

        $segar = $laporan->fresh();
        $this->assertTrue($segar->updated_at->equalTo($laporan->updated_at));
        $this->assertTrue($segar->updated_at->equalTo($segar->sheet_kirim_at));
    }

    public function test_coba_menampilkan_peringatan_dan_hitungan_tanpa_mengubah_data(): void
    {
        $lama = $this->laporan($this->lain);
        $this->travel(1)->minutes();
        $this->artisan('gladi mulai')->assertExitCode(0);
        $gladi = Setting::get('gladi');
        $this->assertNotNull($gladi);
        $lama->update(['jumlah_santri' => 25]); // Tepat pada detik mulai juga dihitung.
        $baru = $this->dataKelompok($this->sadon);
        $this->beriKode($this->sadon, '654321');

        $this->artisan('gladi selesai --coba')
            ->expectsOutputToContain("[coba] Peringatan: laporan id {$lama->id} diubah selama gladi")
            ->expectsOutputToContain('[coba] Dihapus: 1 laporan bulanan, 1 laporan munaqosah, 1 koordinator; kode dikosongkan 1 kelompok.')
            ->assertExitCode(0);

        foreach ($baru as $data) {
            $this->assertModelExists($data);
        }
        $this->assertNull($lama->fresh()->sheet_kirim_at);
        $this->assertSame('654321', $this->sadon->fresh()->kode_daftar);
        $this->assertNotNull($this->sadon->fresh()->kode_daftar_kedaluwarsa_at);
        $this->assertSame($gladi, Setting::get('gladi'));
    }

    public function test_munaqosah_lama_diperingatkan_dan_yang_baru_dihapus_saat_selesai(): void
    {
        [, $lama] = $this->dataKelompok($this->lain);
        $this->travel(1)->minutes();
        $this->artisan('gladi mulai')->assertExitCode(0);
        $lama->update(['catatan' => 'Diubah saat mulai']);
        [, $baru] = $this->dataKelompok($this->sadon);
        $pesan = "Peringatan: laporan munaqosah id {$lama->id} diubah selama gladi; minta kelompoknya lapor ulang.";

        $this->artisan('gladi selesai --coba')->expectsOutput("[coba] {$pesan}")->assertExitCode(0);
        $this->assertModelExists($baru);
        $this->artisan('gladi selesai')->expectsOutput($pesan)->assertExitCode(0);
        $this->assertModelMissing($baru);
        $this->assertSame('Diubah saat mulai', $lama->fresh()->catatan);
    }

    public function test_mulai_dua_kali_ditolak_dengan_jam_mulai_dalam_wib(): void
    {
        $this->artisan('gladi mulai')->assertExitCode(0);
        $this->travel(5)->minutes();
        $this->artisan('gladi mulai')->expectsOutputToContain('Mode gladi sudah aktif sejak 03 Aug 01:30 WIB.')->assertExitCode(1);
    }

    public function test_selesai_tanpa_mulai_ditolak(): void
    {
        $this->artisan('gladi selesai')->expectsOutputToContain('Mode gladi tidak aktif.')->assertExitCode(1);
    }
}
