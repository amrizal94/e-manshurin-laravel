<?php

namespace Tests\Feature;

use App\Models\Daerah;
use App\Models\Desa;
use App\Models\Kelompok;
use App\Models\PesertaAcara;
use App\Models\User;
use App\Support\AbsenAcaraWa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AcaraApiTest extends TestCase
{
    use RefreshDatabase;

    private Daerah $daerah;

    private Kelompok $kelompok;

    private Kelompok $kelompokLain;

    protected function setUp(): void
    {
        parent::setUp();

        config(['acara' => [
            'kode' => 'sosialisasi-munaqosah-2026-12',
            'daerah' => 'Kediri Selatan 1',
            'nama' => 'Sosialisasi Munaqosah & Raport',
            'konfirmasi_mulai' => '2026-12-13',
            'tanggal' => '2026-12-16',
            'hadir_mulai' => '19:30',
            'lokasi' => [-7.8452807, 112.0649259],
            'radius_m' => 200,
        ]]);

        config(['app.zona_lokal' => 'Asia/Jakarta']);
        $this->daerah = Daerah::create(['nama' => 'Kediri Selatan 1']);
        $desa = Desa::create(['daerah_id' => $this->daerah->id, 'nama' => 'Alfa']);
        $desaLain = Desa::create(['daerah_id' => $this->daerah->id, 'nama' => 'Beta']);
        $this->kelompok = Kelompok::create(['desa_id' => $desa->id, 'nama' => 'Kelompok A']);
        $this->kelompokLain = Kelompok::create(['desa_id' => $desaLain->id, 'nama' => 'Kelompok B']);
    }

    private function akun(string $role, array $atribut = []): User
    {
        return User::factory()->create($atribut)->assignRole(Role::findOrCreate($role, 'web'));
    }

    private function peserta(array $atribut): PesertaAcara
    {
        return PesertaAcara::create($atribut + [
            'acara' => AbsenAcaraWa::acara()['kode'],
            'nama' => 'Peserta Uji',
            'peran' => 'ppg',
            'kelompok_id' => null,
            'konfirmasi_at' => '2026-12-14 01:12:00',
            'hadir_at' => '2026-12-16 01:12:00',
        ]);
    }

    public function test_daerah_lain_tidak_ikut_rekap_dan_adminnya_tak_melihat_ppg(): void
    {
        $lain = Daerah::create(['nama' => 'Daerah Lain']);
        $desa = Desa::create(['daerah_id' => $lain->id, 'nama' => 'Desa Lain']);
        Kelompok::create(['desa_id' => $desa->id, 'nama' => 'Kelompok Lain']);
        $this->peserta(['pengirim' => '628000000009', 'nama' => 'Pengurus Uji']);
        Role::findOrCreate('admin', 'web');
        $admin = User::factory()->create(['daerah_id' => $lain->id]);
        $admin->assignRole('admin');

        $data = $this->actingAs($admin, 'sanctum')->getJson('/api/acara/rekap')->assertOk()->json('data');

        $this->assertSame([], $data['kelompok']);
        $this->assertSame([], $data['ppg']);
    }

    public function test_rekap_mengikuti_cakupan_akun_dan_memuat_kedua_peserta_dalam_satu_slot(): void
    {
        $this->peserta(['pengirim' => '628000000001', 'nama' => 'Anwar', 'peran' => 'mt', 'kelompok_id' => $this->kelompok->id]);
        $this->peserta(['pengirim' => '628000000002', 'nama' => 'Burhan', 'peran' => 'ms', 'kelompok_id' => $this->kelompok->id]);
        $this->peserta(['pengirim' => '628000000003', 'nama' => 'Pengurus Uji']);
        $this->peserta(['pengirim' => '628000000004', 'nama' => 'Acara Lain', 'acara' => 'lain']);

        $adminDesa = $this->akun('admin', ['desa_id' => $this->kelompok->desa_id]);
        $this->actingAs($adminDesa)->getJson('/api/acara/rekap')
            ->assertOk()->assertJsonCount(1, 'data.kelompok')->assertJsonPath('data.kelompok.0.id', $this->kelompok->id)
            ->assertJsonPath('data.kelompok.0.koordinator', [])
            ->assertJsonCount(2, 'data.kelompok.0.mt_ms')
            ->assertJsonPath('data.kelompok.0.mt_ms.0.nama', 'Anwar')
            ->assertJsonPath('data.kelompok.0.mt_ms.1.peran', 'ms')
            ->assertJsonMissingPath('data.kelompok.0.mt_ms.0.pengirim')
            ->assertJsonPath('data.ppg', []);
        $csv = $this->actingAs($adminDesa)->get('/api/acara/ekspor')->assertOk()->getContent();
        $this->assertStringNotContainsString('Kelompok B', $csv);
        $this->assertStringNotContainsString('Pengurus Uji', $csv);

        $adminKelompok = $this->akun('admin', ['kelompok_id' => $this->kelompokLain->id]);
        $this->actingAs($adminKelompok)->getJson('/api/acara/rekap')->assertOk()
            ->assertJsonCount(1, 'data.kelompok')->assertJsonPath('data.kelompok.0.id', $this->kelompokLain->id)
            ->assertJsonPath('data.ppg', []);

        $adminDaerah = $this->akun('admin', ['daerah_id' => $this->daerah->id]);
        $this->actingAs($adminDaerah)->getJson('/api/acara/rekap')->assertOk()
            ->assertJsonCount(2, 'data.kelompok')->assertJsonCount(1, 'data.ppg');

        $this->actingAs($this->akun('super_admin'))->getJson('/api/acara/rekap')->assertOk()
            ->assertJsonPath('data.acara.konfirmasi', true)
            ->assertJsonPath('data.slot', [['key' => 'koordinator', 'label' => 'Koordinator GG'], ['key' => 'mt_ms', 'label' => 'MT/MS']])
            ->assertJsonPath('data.acara.tanggal', '2026-12-16')
            ->assertJsonPath('data.kelompok.1.id', $this->kelompokLain->id)
            ->assertJsonPath('data.kelompok.1.koordinator', [])
            ->assertJsonPath('data.kelompok.1.mt_ms', [])
            ->assertJsonCount(1, 'data.ppg')->assertJsonPath('data.ppg.0.nama', 'Pengurus Uji')
            ->assertJsonPath('data.ppg.0.hadir_at', '2026-12-16T01:12:00.000000Z')
            ->assertJsonMissingPath('data.ppg.0.pengirim');
    }

    public function test_petugas_absensi_tidak_bisa_melihat_rekap_atau_mengunduh_csv(): void
    {
        $this->actingAs($this->akun('absensi'))->getJson('/api/acara/rekap')->assertForbidden();
        $this->getJson('/api/acara/ekspor')->assertForbidden();
    }

    public function test_acara_mt_hanya_mengekspor_slot_mt(): void
    {
        config(['acara.peran' => 'mt', 'acara.konfirmasi' => false]);
        $this->peserta(['pengirim' => 'uji', 'peran' => 'mt', 'kelompok_id' => $this->kelompok->id]);
        $this->actingAs($this->akun('super_admin'))->getJson('/api/acara/rekap')->assertOk()
            ->assertJsonPath('data.acara.konfirmasi', false)
            ->assertJsonPath('data.slot', [['key' => 'mt_ms', 'label' => 'MT']])
            ->assertJsonPath('data.kelompok.0.koordinator', []);

        $csv = $this->get('/api/acara/ekspor')->assertOk()->getContent();
        $baris = array_slice(explode("\r\n", trim($csv)), 2);
        $this->assertSame(['MT', 'MT'], array_map(fn ($row) => str_getcsv($row, escape: '')[2], $baris));
    }

    public function test_csv_memuat_slot_kosong_waktu_wib_dan_mengamankan_sel_nama(): void
    {
        $this->peserta(['pengirim' => '628000000001', 'nama' => 'Salmá, Uji', 'peran' => 'mt', 'kelompok_id' => $this->kelompok->id]);
        $namaBerbahaya = ['=Nama', '+Nama', '-Nama', '@Nama', "\tNama", "\rNama"];
        foreach ($namaBerbahaya as $i => $nama) {
            $this->peserta(['pengirim' => '62800000001'.$i, 'nama' => $nama]);
        }

        $isi = $this->actingAs($this->akun('super_admin'))->get('/api/acara/ekspor')->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8')->getContent();
        $this->assertStringStartsWith("\u{FEFF}sep=,\r\n", $isi);

        $csv = fopen('php://temp', 'r+');
        fwrite($csv, $isi);
        rewind($csv);
        fgets($csv);
        $this->assertSame(['desa', 'kelompok', 'slot', 'peran', 'nama', 'nomor', 'konfirmasi (WIB)', 'hadir (WIB)'],
            fgetcsv($csv, escape: ''));
        $this->assertSame(['Alfa', 'Kelompok A', 'Koordinator GG', '', '', '', '', ''], fgetcsv($csv, escape: ''));
        $this->assertSame(['Alfa', 'Kelompok A', 'MT/MS', 'MT', 'Salmá, Uji', "\t628000000001", '2026-12-14 08:12', '2026-12-16 08:12'],
            fgetcsv($csv, escape: ''));
        $this->assertSame(['Beta', 'Kelompok B', 'Koordinator GG', '', '', '', '', ''], fgetcsv($csv, escape: ''));
        $this->assertSame(['Beta', 'Kelompok B', 'MT/MS', '', '', '', '', ''], fgetcsv($csv, escape: ''));

        $ppg = [];
        while (($baris = fgetcsv($csv, escape: '')) !== false) {
            $this->assertSame(['', '', 'PPG', 'Pengurus PPG'], array_slice($baris, 0, 4));
            $ppg[$baris[5]] = $baris[4];
        }
        fclose($csv);
        $this->assertCount(count($namaBerbahaya), $ppg);
        foreach ($namaBerbahaya as $i => $nama) {
            $this->assertSame("'".$nama, $ppg["\t62800000001".$i]);
        }
    }
}
