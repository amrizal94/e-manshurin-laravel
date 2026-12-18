<?php

namespace Tests\Feature;

use App\Models\Daerah;
use App\Models\Desa;
use App\Models\Kelompok;
use App\Models\PesertaAcara;
use App\Models\Setting;
use App\Support\AbsenAcaraWa;
use App\Support\RekapAcaraPdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class AbsenAcaraMtTest extends TestCase
{
    use RefreshDatabase;

    private const NOMOR = '628000000001';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.zona_lokal' => 'Asia/Jakarta']);
        $this->travelTo(Carbon::parse('2026-12-19 07:30', 'Asia/Jakarta'));
    }

    public function test_sebelum_dibuka_tidak_memulai_sesi(): void
    {
        $bot = new AbsenAcaraWa;
        foreach (['18 21:00', '19 07:29'] as $waktu) {
            $this->travelTo(Carbon::parse('2026-12-'.$waktu, 'Asia/Jakarta'));
            $this->assertStringContainsString('dibuka Sabtu, 19 Des pukul 07.30 WIB', $bot->balas(self::NOMOR, 'HADIR'));
            $this->assertNull($bot->balas(self::NOMOR, 'Budi Santoso'));
            $this->assertSame($waktu === '19 07:29', RekapAcaraPdf::tersedia());
            $this->assertSame(0, PesertaAcara::count());
        }
    }

    public function test_mt_hadir_dengan_lokasi_dan_masuk_rekap(): void
    {
        Setting::set(AbsenAcaraWa::SAKLAR_LOKASI, '1');
        $daerah = Daerah::create(['nama' => 'Kediri Selatan 1']);
        $desa = Desa::create(['daerah_id' => $daerah->id, 'nama' => 'Desa Uji']);
        Kelompok::create(['desa_id' => $desa->id, 'nama' => 'Kelompok Uji']);

        $bot = new AbsenAcaraWa;
        foreach (['HADIR', 'Budi Santoso', '2', '1', '1'] as $pesan) {
            $bot->balas(self::NOMOR, $pesan);
        }
        $this->assertSame(0, PesertaAcara::count());
        $bot->lokasi(self::NOMOR, -7.8449, 112.0647);
        $peserta = PesertaAcara::sole();
        $this->assertSame('mt', $peserta->peran);
        $this->assertNotNull($peserta->hadir_at);
        $this->assertNull($peserta->konfirmasi_at);

        $data = (new RekapAcaraPdf)->tampilan(now('Asia/Jakarta'))->getData();
        $this->assertSame(['mt_ms' => 'MT'], $data['slot']);
        $this->assertSame(['Hadir' => '1 orang', 'Kelompok lengkap' => '1/1'], $data['ringkasan']);

        $bot->balas(self::NOMOR, 'ubah');
        $bot->balas(self::NOMOR, 'Nama Baru');
        $this->assertStringContainsString('khusus *MT*', $bot->balas(self::NOMOR, '3'));
        $this->assertSame('Budi Santoso', $peserta->refresh()->nama);
    }

    public function test_selain_mt_ditolak_dan_sesi_dihapus(): void
    {
        $bot = new AbsenAcaraWa;
        foreach (['1', '3', '4'] as $pilihan) {
            $this->assertStringContainsString('nama lengkap', $bot->balas(self::NOMOR, 'HADIR'));
            $this->assertStringContainsString('4. Pengurus PPG', $bot->balas(self::NOMOR, 'Budi Santoso'));
            $this->assertStringEndsWith("khusus *MT* 🙏\nSalah pilih? Kirim *HADIR* lagi.", $bot->balas(self::NOMOR, $pilihan));
            $this->assertNull($bot->balas(self::NOMOR, '2'));
            $this->assertSame(0, PesertaAcara::count());
        }
    }

    public function test_cek_lokasi_jalan_sebelum_daftar_hadir_dibuka(): void
    {
        $this->travelTo(Carbon::parse('2026-12-18 21:00', 'Asia/Jakarta'));
        $bot = new AbsenAcaraWa;
        $this->assertStringContainsString('kirim *lokasi*', $bot->balas(self::NOMOR, 'cek lokasi'));
        $this->assertStringContainsString('bisa daftar hadir ✅', $bot->lokasi(self::NOMOR, -7.8449, 112.0647));
        $this->assertSame(0, PesertaAcara::count());
    }

    public function test_setelah_acara_bot_diam(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20 00:00', 'Asia/Jakarta'));
        $this->assertNull((new AbsenAcaraWa)->balas(self::NOMOR, 'HADIR'));
    }
}
