<?php

namespace Tests\Feature;

use App\Models\Acara;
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
        Acara::where('kode', 'pengajian-mt-2026-12-19')->update(['daerah_id' => $daerah->id]);
        $desa = Desa::create(['daerah_id' => $daerah->id, 'nama' => 'Desa Uji']);
        Kelompok::create(['desa_id' => $desa->id, 'nama' => 'Kelompok Uji']);

        $bot = new AbsenAcaraWa;
        $this->assertStringContainsString("Khusus *MT*.\n\nDaftar hadir — silakan tulis *nama lengkap*", $bot->balas(self::NOMOR, 'HADIR'));
        $this->assertSame("Silakan pilih *Desa* (balas *angka saja*):\n1. Desa Uji", $bot->balas(self::NOMOR, 'Budi Santoso'));
        $bot->balas(self::NOMOR, '1');
        $bot->balas(self::NOMOR, '1');
        $this->assertSame(0, PesertaAcara::count());
        $this->assertSame("✅ *Kehadiran tercatat*\n*Budi Santoso* · MT · Kelompok Uji\n\nData salah? Balas *ubah*.\n\n"
            ."الحمد لله جزا كم الله خيرا\nMudah2 an Alloh paring Sehat, aman, slamet, lancar dan Barokah...", $bot->lokasi(self::NOMOR, -7.8449, 112.0647));
        $peserta = PesertaAcara::sole();
        $this->assertSame('mt', $peserta->peran);
        $this->assertNotNull($peserta->hadir_at);
        $this->assertNull($peserta->konfirmasi_at);

        $data = (new RekapAcaraPdf)->tampilan(now('Asia/Jakarta'))->getData();
        $this->assertSame(['mt_ms' => 'MT'], $data['slot']);
        $this->assertSame(['Hadir' => '1 orang', 'Kelompok lengkap' => '1/1'], $data['ringkasan']);

        // ubah: juga tanpa pilih peran, tetap MT.
        $bot->balas(self::NOMOR, 'ubah');
        $this->assertStringStartsWith('Silakan pilih *Desa*', $bot->balas(self::NOMOR, 'Ahmad Baru'));
        $bot->balas(self::NOMOR, '1');
        $this->assertStringContainsString('*Ahmad Baru* · MT · Kelompok Uji', $bot->balas(self::NOMOR, '1'));
        $this->assertSame('mt', $peserta->refresh()->peran);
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
