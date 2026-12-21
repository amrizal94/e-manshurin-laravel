<?php

namespace Tests\Feature;

use App\Models\Acara;
use App\Models\Daerah;
use App\Models\Desa;
use App\Models\Kelompok;
use App\Models\Setting;
use App\Support\AbsenAcaraWa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AcaraUjiCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.wa.gateway_url' => 'https://wa.test', 'services.wa.device_api_key' => 'uji', 'services.wa.healthcheck_target' => 'bot-uji']);
        $this->travelTo(Carbon::parse('2026-12-19 07:30', 'Asia/Jakarta'));
        $daerah = Daerah::create(['nama' => 'Kediri Selatan 1']);
        Acara::where('kode', 'pengajian-mt-2026-12-19')->update(['daerah_id' => $daerah->id]);
        $desa = Desa::create(['daerah_id' => $daerah->id, 'nama' => 'Desa Uji']);
        Kelompok::create(['desa_id' => $desa->id, 'nama' => 'Kelompok Uji']);
        Setting::set(AbsenAcaraWa::SAKLAR_LOKASI, '1');
    }

    public function test_hadir_dan_bersihkan_peserta(): void
    {
        Http::fake();
        $this->artisan('acara:uji')->expectsOutputToContain('Kehadiran tercatat')->assertSuccessful();
        $this->assertDatabaseCount('peserta_acaras', 0);
        Http::assertNothingSent();
    }

    public function test_kirim_satu_pdf(): void
    {
        Http::fake(['*' => Http::response(['success' => true])]);
        $this->artisan('acara:uji --pdf')->doesntExpectOutputToContain('bot-uji')->assertSuccessful();
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['type'] === 'document' && $request['target'] === 'bot-uji');
        $this->assertDatabaseCount('peserta_acaras', 0);
    }

    public function test_pdf_gagal_tetap_membersihkan_peserta(): void
    {
        Http::fake(['*' => Http::response(['success' => false])]);
        $this->artisan('acara:uji --pdf')->expectsOutputToContain('PDF GAGAL')->assertFailed();
        $this->assertDatabaseCount('peserta_acaras', 0);
    }
}
