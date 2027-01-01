<?php

namespace Tests\Feature;

use App\Models\Daerah;
use App\Models\Desa;
use App\Models\Kelompok;
use App\Models\LaporanBulanan;
use App\Models\LaporanMunaqosah;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class IngatkanLaporanTest extends TestCase
{
    use RefreshDatabase;

    private Desa $desa;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.zona_lokal' => 'Asia/Jakarta',
            'services.wa.device_api_key' => 'secret-uji',
            'services.wa.gateway_url' => 'https://wa.example.test',
        ]);
        $daerah = Daerah::create(['nama' => 'Daerah Uji']);
        $this->desa = Desa::create(['daerah_id' => $daerah->id, 'nama' => 'Desa Uji']);
        Carbon::setTestNow(Carbon::parse('2027-01-01 01:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function kelompok(string $nama, string ...$nomor): Kelompok
    {
        $kelompok = Kelompok::create(['desa_id' => $this->desa->id, 'nama' => $nama]);
        foreach ($nomor as $hp) {
            $kelompok->koordinatorWa()->create(['no_hp' => $hp, 'nama' => 'Koordinator Uji']);
        }

        return $kelompok;
    }

    private function lapor(Kelompok $kelompok, string $bulan): void
    {
        LaporanBulanan::create([
            'kelompok_id' => $kelompok->id, 'jenjang' => 'paud_tk', 'bulan' => $bulan,
            'tahun_pelajaran' => '2026/2027', 'guru_nama' => 'Pengajar Uji', 'jumlah_santri' => 1,
            'pertemuan_terlaksana' => 1, 'rata_hadir' => 1, 'kendala' => LaporanBulanan::KENDALA[0],
            'uraian' => '', 'tindak_lanjut' => '',
        ]);
    }

    public function test_kedua_saklar_harus_aktif(): void
    {
        Http::fake(['https://wa.example.test/api/send' => Http::response(['success' => true])]);
        $this->kelompok('Kelompok A', '628000000011');
        $this->artisan('laporan:ingatkan')->assertSuccessful();
        Setting::set(Setting::PENGINGAT_AKTIF, '1');
        $this->artisan('laporan:ingatkan')->assertSuccessful();
        Setting::set(Setting::BOT_WA_AKTIF, '1');
        Setting::set(Setting::PENGINGAT_AKTIF, '0');
        $this->artisan('laporan:ingatkan')->assertSuccessful();
        Http::assertNothingSent();

        Setting::set(Setting::PENGINGAT_AKTIF, '1');
        $this->artisan('laporan:ingatkan')->assertSuccessful();
        Http::assertSentCount(1);
    }

    public function test_tanggal_dan_jam_lokal_serta_teks_akhir_pada_tanggal_terbesar(): void
    {
        Http::fake(['https://wa.example.test/api/send' => Http::response(['success' => true])]);
        $this->kelompok('Kelompok A', '628000000011');
        Setting::set(Setting::BOT_WA_AKTIF, '1');
        Setting::set(Setting::PENGINGAT_AKTIF, '1');
        Setting::set(Setting::PENGINGAT_TANGGAL, '5,1,3');
        Setting::set(Setting::PENGINGAT_JAM, '00:30');
        Setting::set(Setting::PENGINGAT_TEKS_AKHIR, 'Akhir: {kelompok} / {bulan}');
        Setting::set(Setting::BATAS_LAPOR_TGL, '8');

        Carbon::setTestNow(Carbon::parse('2026-12-31 17:29:00', 'UTC'));
        $this->artisan('laporan:ingatkan')->assertSuccessful();
        Carbon::setTestNow(Carbon::parse('2027-01-02 04:00:00', 'UTC'));
        $this->artisan('laporan:ingatkan')->assertSuccessful();
        Http::assertNothingSent();

        Carbon::setTestNow(Carbon::parse('2026-12-31 17:30:00', 'UTC'));
        $this->artisan('laporan:ingatkan')->assertSuccessful();
        Http::assertSent(fn ($request) => $request['message'] === 'Assalamualaikum 🙏 *Laporan bulanan* Desember 2026 kelompok *Kelompok A* belum masuk. Batas lapor tgl 8. Balas *1* untuk mulai.');

        Carbon::setTestNow(Carbon::parse('2027-01-04 18:00:00', 'UTC'));
        $this->artisan('laporan:ingatkan')->assertSuccessful();
        Http::assertSent(fn ($request) => $request['message'] === 'Akhir: Kelompok A / Desember 2026');
        Http::assertSentCount(2);
    }

    public function test_semua_koordinator_yang_perlu_diingatkan_menerima_pesan_sekali(): void
    {
        Http::fake(['https://wa.example.test/api/send' => Http::response(['success' => true])]);
        $perlu = $this->kelompok('Kelompok A', '628000000011', '628000000012');
        $sudah = $this->kelompok('Kelompok B', '628000000021');
        $this->kelompok('Kelompok C');
        $this->lapor($perlu, '2027-01-01');
        $this->lapor($sudah, '2026-12-01');
        Setting::set(Setting::BOT_WA_AKTIF, '1');
        Setting::set(Setting::PENGINGAT_AKTIF, '1');

        $this->artisan('laporan:ingatkan')->assertSuccessful();
        Carbon::setTestNow(now()->addMinute());
        $this->artisan('laporan:ingatkan')->assertSuccessful();

        Http::assertSentCount(2);
        foreach (['628000000011', '628000000012'] as $nomor) {
            Http::assertSent(fn ($request) => $request['target'] === $nomor && $request['type'] === 'text');
        }
    }

    public function test_lapor_sebagian_diingatkan_mulai_tanggal_kedua_hanya_bila_ada_kelas_kurang(): void
    {
        Http::fake(['https://wa.example.test/api/send' => Http::response(['success' => true])]);
        Setting::set(Setting::BOT_WA_AKTIF, '1');
        Setting::set(Setting::PENGINGAT_AKTIF, '1');
        $sebagian = $this->kelompok('Sebagian', '628000000031');
        $lengkap = $this->kelompok('Lengkap', '628000000032');
        foreach ([[$sebagian, 'paud_tk', 3], [$sebagian, 'caberawit_2', 2], [$sebagian, 'caberawit_1', 4], [$sebagian, 'caberawit_6', 0],
            [$lengkap, 'paud_tk', 5], [$lengkap, 'caberawit_6', 0]] as [$k, $jenjang, $peserta]) {
            LaporanMunaqosah::create(['kelompok_id' => $k->id, 'tahun_pelajaran' => '2026/2027', 'semester' => 1, 'jenjang' => $jenjang,
                'peserta' => $peserta, 'lulus' => $peserta, 'mengulang' => 0, 'tidak_hadir' => 0]);
        }
        $this->lapor($sebagian, '2026-12-01');
        $this->lapor($lengkap, '2026-12-01');

        $this->artisan('laporan:ingatkan')->assertSuccessful();
        Http::assertNothingSent();

        Carbon::setTestNow(Carbon::parse('2027-01-03 01:00:00', 'UTC'));
        $this->artisan('laporan:ingatkan')->assertSuccessful();
        $this->artisan('laporan:ingatkan')->assertSuccessful();
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => $r['target'] === '628000000031' && $r['message'] === "Assalamualaikum 🙏 Laporan bulanan Desember 2026 kelompok *Sebagian* sudah masuk 1 jenjang, terima kasih.\nYang belum: Kelas 1, Kelas 2.\nBatas lapor tgl 3.\n\nBalas *1* untuk melanjutkan.");

        Carbon::setTestNow(Carbon::parse('2027-01-04 01:00:00', 'UTC'));
        $this->artisan('laporan:ingatkan')->assertSuccessful();
        Http::assertSentCount(2);
        Http::assertSent(fn ($r) => str_contains($r['message'], "Kelas 2.\n\nBalas *1*"));
    }

    public function test_yang_sudah_lapor_munaqosah_diakui_dulu_sebelum_ditagih_bulanan(): void
    {
        Http::fake(['https://wa.example.test/api/send' => Http::response(['success' => true])]);
        Setting::set(Setting::BOT_WA_AKTIF, '1');
        Setting::set(Setting::PENGINGAT_AKTIF, '1');
        $jenjang = array_keys(LaporanMunaqosah::JENJANG);
        foreach ([[$this->kelompok('Lengkap', '628000000041'), $jenjang], [$this->kelompok('Separuh', '628000000042'), array_slice($jenjang, 0, 3)]] as [$k, $daftar]) {
            foreach ($daftar as $j) {
                LaporanMunaqosah::create(['kelompok_id' => $k->id, 'tahun_pelajaran' => '2026/2027', 'semester' => 1, 'jenjang' => $j,
                    'peserta' => 1, 'lulus' => 1, 'mengulang' => 0, 'tidak_hadir' => 0]);
            }
        }

        $this->artisan('laporan:ingatkan')->assertSuccessful();
        Http::assertSent(fn ($r) => $r['message'] === "Assalamualaikum 🙏 Hasil munaqosah sudah kami terima, terima kasih.\n\n*Laporan bulanan* Desember 2026 kelompok *Lengkap* belum masuk. Batas lapor tgl 3. Balas *1* untuk mulai.");
        Http::assertSent(fn ($r) => str_contains($r['message'], 'sudah kami terima 3 dari 7 jenjang, terima kasih.'));

        Setting::set(Setting::PENGINGAT_TEKS_AKHIR, 'Akhir: {kelompok}');
        Carbon::setTestNow(Carbon::parse('2027-01-04 01:00:00', 'UTC'));
        $this->artisan('laporan:ingatkan')->assertSuccessful();
        Http::assertSent(fn ($r) => $r['message'] === "Hasil munaqosah sudah kami terima, terima kasih.\n\nAkhir: Lengkap");
    }

    public function test_mode_uji_mengirim_sekali_per_kelompok_hanya_ke_nomor_uji(): void
    {
        Http::fake(['https://wa.example.test/api/send' => Http::response(['success' => true])]);
        $this->kelompok('Kelompok A', '628000000011', '628000000012');
        $this->kelompok('Kelompok B', '628000000021');
        $this->kelompok('Kelompok C');
        Setting::set(Setting::BOT_WA_AKTIF, '1');
        Setting::set(Setting::PENGINGAT_AKTIF, '1');
        Setting::set(Setting::PENGINGAT_NOMOR_UJI, '0800-000-0099');
        Setting::set(Setting::PENGINGAT_TEKS, '{kelompok} / {bulan}');

        $this->artisan('laporan:ingatkan')->assertSuccessful();
        $this->artisan('laporan:ingatkan')->assertSuccessful();

        Http::assertSentCount(2);
        foreach (['Kelompok A', 'Kelompok B'] as $nama) {
            Http::assertSent(fn ($request) => $request['target'] === '628000000099'
                && $request['message'] === "[UJI] {$nama} / Desember 2026");
        }
    }

    public function test_gagal_kirim_dicatat_dan_tidak_menghentikan_penerima_lain(): void
    {
        $kelompok = $this->kelompok('Kelompok A', '628000000011', '628000000012');
        Setting::set(Setting::BOT_WA_AKTIF, '1');
        Setting::set(Setting::PENGINGAT_AKTIF, '1');
        Http::fake(fn ($request) => Http::response(['success' => $request['target'] !== '628000000011']));
        Log::spy();

        $this->artisan('laporan:ingatkan')->assertSuccessful();
        $this->artisan('laporan:ingatkan')->assertSuccessful();

        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => $request['target'] === '628000000012');
        Log::shouldHaveReceived('warning')->once()->with('Gagal mengirim pengingat laporan WA.', [
            'kelompok_id' => $kelompok->id,
            'penerima' => $kelompok->koordinatorWa()->where('no_hp', '628000000011')->value('id'),
            'periode' => '2026-12',
        ]);
    }
}
