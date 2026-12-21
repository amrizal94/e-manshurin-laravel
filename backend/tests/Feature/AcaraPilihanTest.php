<?php

namespace Tests\Feature;

use App\Models\Acara;
use App\Models\PesertaAcara;
use App\Models\User;
use App\Support\AbsenAcaraWa;
use App\Support\RekapAcaraPdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AcaraPilihanTest extends TestCase
{
    use RefreshDatabase;

    public function test_pilihan_acara_berdasarkan_tanggal_lokal(): void
    {
        config(['app.zona_lokal' => 'Asia/Jakarta']);
        $this->travelTo(Carbon::parse('2026-12-16 17:00:00', 'UTC'));
        $this->assertSame('pengajian-mt-2026-12-19', AbsenAcaraWa::acara()['kode']);

        $this->travelTo(Carbon::parse('2026-12-20 00:00:00', 'Asia/Jakarta'));
        $this->assertSame('pengajian-mt-2026-12-19', AbsenAcaraWa::acara()['kode']);
        $this->assertFalse(AbsenAcaraWa::hariAcara());

        Acara::query()->delete();
        $bot = new AbsenAcaraWa;
        $this->assertNull(AbsenAcaraWa::acara());
        $this->assertFalse(AbsenAcaraWa::hariAcara());
        $this->assertNull($bot->balas('uji', 'HADIR'));
        $this->assertNull($bot->pesanBebas('uji', 'Mohon ganti nama peserta'));
        $this->assertNull($bot->lokasi('uji', -7.8452807, 112.0649259));
        $this->assertFalse($bot->menungguLokasi('uji'));
        $this->assertFalse(RekapAcaraPdf::tersedia());
        $this->assertSame('Belum ada acara', (new RekapAcaraPdf)->tampilan(now())->getData()['nama']);
        $this->artisan('acara:uji')->expectsOutput('Belum ada acara.')->assertFailed();

        $admin = User::factory()->create()->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($admin)->getJson('/api/acara/rekap')
            ->assertOk()->assertJsonPath('data.kelompok', [])->assertJsonPath('data.ppg', []);
        $this->get('/api/acara/ekspor')->assertOk();
    }

    public function test_rekap_memilih_kode_acara_yang_diminta(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20 00:00:00', 'Asia/Jakarta'));
        $lama = 'sosialisasi-munaqosah-2026-12';
        PesertaAcara::create(['acara' => $lama, 'pengirim' => 'uji', 'nama' => 'Peserta Lama', 'peran' => 'ppg', 'hadir_at' => now()]);
        $admin = User::factory()->create()->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($admin)->getJson('/api/acara/rekap')
            ->assertOk()->assertJsonPath('data.acara.tanggal', '2026-12-19')->assertJsonPath('data.ppg', []);
        $this->getJson('/api/acara/rekap?acara='.$lama)
            ->assertOk()->assertJsonPath('data.acara.tanggal', '2026-12-16')
            ->assertJsonPath('data.acara.konfirmasi', true)->assertJsonPath('data.ppg.0.nama', 'Peserta Lama');
        $csv = $this->get('/api/acara/ekspor?acara='.$lama)
            ->assertOk()->assertHeader('Content-Disposition', 'attachment; filename="absensi-'.$lama.'.csv"')->getContent();
        $this->assertStringContainsString('Peserta Lama', $csv);
        $view = (new RekapAcaraPdf)->tampilan(now('Asia/Jakarta'), $lama);
        $this->assertSame('Sosialisasi Munaqosah & Raport', $view->getData()['nama']);
        $this->assertStringContainsString('Peserta Lama', $view->render());
    }
}
