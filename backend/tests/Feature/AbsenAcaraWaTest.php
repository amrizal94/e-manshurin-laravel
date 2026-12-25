<?php

namespace Tests\Feature;

use App\Models\Acara;
use App\Models\Daerah;
use App\Models\Desa;
use App\Models\Kelompok;
use App\Models\KoordinatorWa;
use App\Models\PesertaAcara;
use App\Models\Setting;
use App\Support\AbsenAcaraWa;
use App\Support\RekapAcaraPdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AbsenAcaraWaTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'secret-acara-test';

    private const NOMOR = '628000000001';

    private const PEMBUKA = "Assalamualaikum 🙏\n*Sosialisasi Munaqosah & Raport* (Rabu, 16 Des)\n\n";

    private const PERAN = "Silakan pilih peran Bapak/Ibu (balas *angka 1–4*):\n"
        ."1. Koordinator guru generus\n2. MT\n3. MS (bila kelompok belum ada MT)\n4. Pengurus PPG";

    private const PANDUAN = "Halo 👋 Untuk izin tidak hadir pengajian, kirim pesan dengan format:\n\n"
        ."izin (nama lengkap) (alasan)\n\nContoh:\nizin Budi Santoso ada acara keluarga\n\n"
        .'Nama harus sama persis dengan yang terdaftar ya. Terima kasih 🙏';

    private const LOKASI_DEKAT = ['type' => 'location', 'message' => '', 'lat' => -7.8449, 'lng' => 112.0647]; // ±50 m

    private const LOKASI_JAUH = ['type' => 'location', 'message' => '', 'lat' => -7.8167, 'lng' => 112.0117]; // ±6 km

    private Kelompok $kelompok;

    private int $idPesan = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Acara::where('kode', '!=', 'sosialisasi-munaqosah-2026-12')->delete();

        $this->travelTo(Carbon::parse('2026-12-14 01:12:00', 'UTC'));
        config([
            'app.zona_lokal' => 'Asia/Jakarta',
            'services.wa.device_api_key' => self::SECRET,
            'services.wa.gateway_url' => 'https://wa.example.test',
        ]);
        Http::fake(['https://wa.example.test/api/send' => Http::response(['success' => true])]);
        Setting::set(Setting::BOT_WA_AKTIF, '0');

        $daerah = Daerah::create(['nama' => 'Kediri Selatan 1']);
        Acara::query()->update(['daerah_id' => $daerah->id]);
        $desa = Desa::create(['daerah_id' => $daerah->id, 'nama' => 'Desa Uji']);
        $this->kelompok = Kelompok::create(['desa_id' => $desa->id, 'nama' => 'Kelompok Uji']);
    }

    private function kirim(string $pesan, array $tambahan = []): string
    {
        $payload = $tambahan + [
            'event' => 'message.received',
            'from' => self::NOMOR,
            'type' => 'text',
            'message' => $pesan,
            'message_id' => 'uji-'.++$this->idPesan,
        ];

        return $this->withHeader('X-Webhook-Signature', 'sha256='.hash_hmac('sha256', json_encode($payload), self::SECRET))
            ->postJson('/api/wa/webhook', $payload)->assertOk()->assertJson(['success' => true])->json('message');
    }

    public function test_konfirmasi_koordinator_dan_ppg_saat_bot_laporan_mati(): void
    {
        $this->assertSame(self::PEMBUKA.'Konfirmasi kehadiran — silakan tulis *nama lengkap* Bapak/Ibu saja, tanpa desa/kelompok:', $this->kirim('hadir'));
        $this->assertSame(self::PERAN, $this->kirim('Budi Santoso'));
        $this->assertSame("Silakan pilih *Desa* (balas *angka saja*):\n1. Desa Uji", $this->kirim('1'));

        // Urutan baru tidak menggeser arti angka yang sudah ditampilkan.
        Desa::create(['daerah_id' => $this->kelompok->desa->daerah_id, 'nama' => 'Desa Awal']);
        $this->assertSame("Silakan pilih *Kelompok* di Desa *Desa Uji* (balas *angka saja*):\n1. Kelompok Uji", $this->kirim('1'));
        Kelompok::create(['desa_id' => $this->kelompok->desa_id, 'nama' => 'Kelompok Awal']);
        $this->assertSame("✅ *Konfirmasi tercatat*\n*Budi Santoso* · Koordinator guru generus · Kelompok Uji\n\n"
            ."الحمدلله جزا كم الله خيرا 🙏\nRabu, 16 Des pukul 19.30 WIB di lokasi, pindai QR atau kirim *HADIR* lagi untuk daftar hadir.\nData salah? Balas *ubah*.", $this->kirim('1'));
        $peserta = PesertaAcara::sole();
        $this->assertSame($this->kelompok->id, $peserta->kelompok_id);
        $this->assertSame('2026-12-14 01:12:00', $peserta->konfirmasi_at->toDateTimeString());
        $this->assertNull($peserta->hadir_at);

        $nomorPpg = ['from' => '628000000002'];
        $this->kirim('HADIR', $nomorPpg);
        $this->assertSame(self::PERAN, $this->kirim('Siti Aminah', $nomorPpg));
        $this->assertStringContainsString("*Siti Aminah* · Pengurus PPG\n", $this->kirim('4', $nomorPpg));
        $this->assertDatabaseHas('peserta_acaras', ['pengirim' => $nomorPpg['from'], 'peran' => 'ppg', 'kelompok_id' => null]);
    }

    public function test_batas_tanggal_mengikuti_wib_dan_setelah_acara_kembali_ke_panduan_lama(): void
    {
        $this->travelTo(Carbon::parse('2026-12-12 16:30:00', 'UTC'));
        $this->assertSame('Konfirmasi dibuka Minggu 13 Des 🙏', $this->kirim('HADIR'));
        $this->travelTo(Carbon::parse('2026-12-12 17:00:00', 'UTC'));
        $this->assertStringContainsString('Konfirmasi kehadiran', $this->kirim('HADIR'));
        $this->travelTo(Carbon::parse('2026-12-16 13:00:00', 'UTC'));
        $this->assertSame(self::PEMBUKA.'Daftar hadir — silakan tulis *nama lengkap* Bapak/Ibu saja, tanpa desa/kelompok:', $this->kirim('HADIR'));
        $this->kirim('Budi Santoso');
        $this->travelTo(Carbon::parse('2026-12-16 17:00:00', 'UTC'));
        $this->assertSame('Kirim panduan format', $this->kirim('HADIR'));
        $this->assertSame('Kirim panduan format', $this->kirim('4'));
        Http::assertNotSent(fn ($request) => $request['message'] === self::PANDUAN); // panduan dibisukan sementara
        $this->assertDatabaseCount('peserta_acaras', 0);
    }

    public function test_rabu_mencatat_hadir_lewat_satu_pesan_atau_alur_lengkap(): void
    {
        $this->kirim('HADIR');
        $this->kirim('Budi Santoso');
        $this->kirim('4');
        $this->travelTo(Carbon::parse('2026-12-16 13:00:00', 'UTC'));
        $this->assertSame("✅ *Kehadiran tercatat*\n*Budi Santoso* · Pengurus PPG\n\n"
            ."الحمدلله جزا كم الله خيرا 🙏\nData salah? Balas *ubah*.", $this->kirim('HADIR'));
        $this->assertDatabaseHas('peserta_acaras', [
            'pengirim' => self::NOMOR, 'konfirmasi_at' => '2026-12-14 01:12:00', 'hadir_at' => '2026-12-16 13:00:00',
        ]);

        $nomorBaru = ['from' => '628000000002'];
        $this->kirim('HADIR', $nomorBaru);
        $this->kirim('Siti Aminah', $nomorBaru);
        foreach (['3', '1', '1'] as $jawaban) {
            $balasan = $this->kirim($jawaban, $nomorBaru);
        }
        $this->assertStringContainsString("*Siti Aminah* · MS · Kelompok Uji\n", $balasan);
        $this->assertDatabaseHas('peserta_acaras', [
            'pengirim' => $nomorBaru['from'], 'peran' => 'ms', 'kelompok_id' => $this->kelompok->id,
            'konfirmasi_at' => null, 'hadir_at' => '2026-12-16 13:00:00',
        ]);
    }

    public function test_hari_acara_daftar_hadir_baru_dibuka_pukul_1930(): void
    {
        $this->kirim('HADIR');
        $this->kirim('Budi Santoso');
        $this->kirim('4');

        $this->travelTo(Carbon::parse('2026-12-16 12:29:00', 'UTC'));
        $this->assertStringEndsWith('Daftar hadir dibuka pukul 19.30 WIB, kirim *HADIR* lagi saat itu.', $this->kirim('HADIR'));
        $this->assertNull(PesertaAcara::sole()->hadir_at);
        // Nomor baru: catatan jam di atas, pertanyaan nama tetap baris terakhir.
        $this->assertSame(self::PEMBUKA."Daftar hadir baru dibuka pukul 19.30 WIB.\n\nKonfirmasi kehadiran dulu — silakan tulis *nama lengkap* Bapak/Ibu saja, tanpa desa/kelompok:",
            $this->kirim('HADIR', ['from' => '628000000009']));

        $this->travelTo(Carbon::parse('2026-12-16 12:30:00', 'UTC'));
        $this->assertStringContainsString('Kehadiran tercatat', $this->kirim('HADIR'));
        $this->assertNotNull(PesertaAcara::sole()->hadir_at);
    }

    public function test_hadir_ulang_dan_ubah_mempertahankan_baris_dan_waktu(): void
    {
        $this->kirim('HADIR');
        $this->kirim('Budi Santoso');
        $this->kirim('4');
        $this->assertSame("Sudah tercatat konfirmasi pukul 08:12 WIB:\n*Budi Santoso* · Pengurus PPG\n\nData salah? Balas *ubah*.",
            $this->kirim('HADIR'));

        $this->travelTo(Carbon::parse('2026-12-16 13:12:00', 'UTC'));
        $this->kirim('HADIR');
        $awal = PesertaAcara::sole();
        $this->travel(2)->minutes();
        $this->assertSame("Sudah tercatat hadir pukul 20:12 WIB:\n*Budi Santoso* · Pengurus PPG\n\nData salah? Balas *ubah*.",
            $this->kirim('HADIR'));
        $this->assertSame(self::PEMBUKA.'Daftar hadir — silakan tulis *nama lengkap* Bapak/Ibu saja, tanpa desa/kelompok:', $this->kirim('ubah'));
        $this->kirim('Budiman Santoso');
        $this->kirim('4');
        $baru = PesertaAcara::sole();
        $this->assertSame($awal->id, $baru->id);
        $this->assertSame('Budiman Santoso', $baru->nama);
        $this->assertEquals($awal->konfirmasi_at, $baru->konfirmasi_at);
        $this->assertEquals($awal->hadir_at, $baru->hadir_at);

        $this->travel(10)->minutes();
        $this->assertStringContainsString('silakan tulis *nama lengkap*', $this->kirim('ubah')); // sesi habis, peserta terdaftar tetap boleh ubah
    }

    public function test_teks_sesudah_hadir_diabaikan_dan_salah_ketik_diarahkan(): void
    {
        $this->assertStringContainsString('silakan tulis *nama lengkap*', $this->kirim('Hadir pak'));
        $this->kirim('Budi Santoso');
        $this->kirim('4');
        $this->assertSame('Budi Santoso', PesertaAcara::sole()->nama);

        $lain = ['from' => '628000000009'];
        $this->assertStringContainsString('kirim kata *HADIR*', $this->kirim('Absen', $lain));
        $this->assertSame('Kirim panduan format', $this->kirim('Siap', $lain));
    }

    public function test_jawaban_pendek_bukan_nama_ditolak(): void
    {
        $this->kirim('HADIR');
        $this->assertStringContainsString('*nama lengkap*', $this->kirim('UDAH'));
        $this->assertStringContainsString('*nama lengkap*', $this->kirim('oke 🙏'));
        $this->assertStringContainsString('*nama lengkap*', $this->kirim('Nama :'));
        $this->assertStringContainsString('pilih peran', $this->kirim('nama : Bapak Udayana Putri'));
        $this->assertStringContainsString('pilih *Desa*', $this->kirim('2 MT'));
        $this->assertStringContainsString('Pilihan belum sesuai', $this->kirim('1 1'));
        $this->kirim('1');
        $this->assertStringContainsString("*Udayana Putri* · MT · Kelompok Uji\n", $this->kirim('1. Kelompok Uji'));
    }

    public function test_kalimat_bebas_hari_acara_diarahkan_sekali_per_nomor(): void
    {
        $ganti = 'Mohon maaf Niki atas nama Ebit diganti dengan Rosita, dikarenakan yang bersangkutan sakit 🙏';
        $this->assertSame('Kirim panduan format', $this->kirim($ganti)); // sebelum hari acara: tetap diam

        $this->travelTo(Carbon::parse('2026-12-16 05:00:00', 'UTC'));
        $this->assertSame(AbsenAcaraWa::PESAN_BEBAS, $this->kirim($ganti));
        $this->assertSame('Kirim panduan format', $this->kirim('Ngapunten di ralat jadi koordinator guru')); // sekali saja
        $this->assertSame('Kirim panduan format', $this->kirim('Alhamdulillah sudah nggih pak, matur nuwun 🙏', ['from' => '628000000005']));
        $this->assertSame('Kirim panduan format', $this->kirim('Waalaikumsalam warahmatullahi wabarakatuh', ['from' => '628000000005']));
        $this->assertStringContainsString('silakan tulis *nama lengkap*', $this->kirim('HADIR', ['from' => '628000000005']));

        $this->travelTo(Carbon::parse('2026-12-17 05:00:00', 'UTC'));
        $this->assertSame('Kirim panduan format', $this->kirim($ganti, ['from' => '628000000004'])); // sesudah acara
    }

    public function test_hadir_sesudah_salam_tetap_memulai_isian(): void
    {
        $this->assertStringContainsString('silakan tulis *nama lengkap*', $this->kirim("ASSALAMUALAIKUM\nHADIR"));
        $this->assertStringContainsString('silakan tulis *nama lengkap*', $this->kirim("Assalamu'alaikum wr. wb. Hadir", ['from' => '628000000008']));
        $this->assertStringContainsString('silakan tulis *nama lengkap*', $this->kirim('Selamat malam 🙏 hadir', ['from' => '628000000007']));
        $this->assertStringContainsString('kirim kata *HADIR*', $this->kirim('Assalamualaikum, mohon maaf tidak bisa hadir', ['from' => '628000000009']));
    }

    public function test_balasan_telat_dua_jam_dengan_titik_tetap_melanjutkan_isian(): void
    {
        $this->kirim('HADIR');
        $this->kirim('Inge Sabrina');
        $this->travel(2)->hours();
        $this->assertSame("Silakan pilih *Desa* (balas *angka saja*):\n1. Desa Uji", $this->kirim('3.'));
        $this->kirim('1)');
        $this->assertStringContainsString("*Inge Sabrina* · MS · Kelompok Uji\n", $this->kirim('1'));
    }

    public function test_isian_konfirmasi_yang_selesai_sesudah_jam_hadir_tetap_konfirmasi(): void
    {
        $this->travelTo(Carbon::parse('2026-12-16 12:20:00', 'UTC'));
        $this->kirim('HADIR');
        $this->kirim('Budi Santoso');
        $this->travelTo(Carbon::parse('2026-12-16 12:35:00', 'UTC'));
        $this->assertStringContainsString('Konfirmasi tercatat', $this->kirim('4'));
        $this->assertNull(PesertaAcara::sole()->hadir_at);
        $this->assertStringContainsString('Kehadiran tercatat', $this->kirim('HADIR'));
    }

    public function test_cek_lokasi_memberi_jarak_tanpa_menulis_data(): void
    {
        $this->assertStringContainsString('kirim *lokasi*', $this->kirim('cek lokasi'));
        $this->assertStringContainsString('bisa daftar hadir ✅', $this->kirim('', self::LOKASI_DEKAT));
        $this->assertSame('Diabaikan', $this->kirim('', self::LOKASI_DEKAT)); // tanpa sesi: lokasi diabaikan
        $this->kirim('Cek Lokasi');
        $this->assertStringContainsString('di luar area', $this->kirim('', self::LOKASI_JAUH));
        $this->assertDatabaseCount('peserta_acaras', 0);
    }

    public static function jalurDiamAcara(): iterable
    {
        $isian = 'Lokasi diterima, tapi isian belum selesai. Balas pertanyaan terakhir dulu, lalu kirim lokasi lagi 🙏';
        $dibuka = 'Daftar hadir dibuka pukul 19.30 WIB, kirim *HADIR* lalu lokasi saat itu 🙏';
        $lokasi = "📍 Satu langkah lagi: kirim *lokasi* Bapak/Ibu saat ini.\n"
            .'Tekan 📎 (atau +) > *Lokasi* > *Kirim lokasi Anda saat ini*.';
        $sebelum = '2026-12-15 20:00';
        $konfirmasi = '2026-12-16 19:29';
        $hadir = '2026-12-16 19:30';
        $sesudah = '2026-12-17 00:00';

        foreach (['nama', 'peran', 'desa', 'kelompok'] as $langkah) {
            foreach ([$sebelum, $konfirmasi, $hadir] as $waktu) {
                yield "location {$langkah} {$waktu}" => ['location', $langkah, $waktu, $isian];
            }
        }
        yield 'lokasi hari sebelumnya' => ['location', null, $sebelum, 'Diabaikan'];
        yield 'lokasi sebelum buka' => ['location', null, $konfirmasi, $dibuka];
        yield 'lokasi sudah konfirmasi sebelum buka' => ['location', 'sudah', $konfirmasi, $dibuka];
        yield 'lokasi saklar mati' => ['location', null, $hadir, 'Untuk daftar hadir, kirim kata *HADIR* 🙏', false];
        yield 'lokasi tanpa peserta' => ['location', null, $hadir, 'Untuk daftar hadir, kirim kata *HADIR* dulu, lalu kirim lokasi 🙏'];
        yield 'lokasi sudah hadir' => ['location', 'sudah', $hadir, 'Diabaikan', true, true];
        yield 'lokasi sudah hadir saklar mati' => ['location', 'sudah', $hadir, 'Diabaikan', false, true];
        yield 'lokasi hari sesudah' => ['location', 'nama', $sesudah, 'Diabaikan'];
        yield 'lokasi pengirim kosong' => ['location', null, $hadir, 'Diabaikan', true, false, '', ''];

        foreach (['image', 'video', 'audio', 'ptt', 'document', 'unknown'] as $jenis) {
            yield "{$jenis} menunggu lokasi" => [$jenis, 'lokasi', $hadir, $lokasi];
            foreach ([null, 'nama', 'peran', 'desa', 'kelompok', 'sudah', 'cek'] as $langkah) {
                yield "{$jenis} langkah {$langkah}" => [$jenis, $langkah, $hadir, 'Diabaikan'];
            }
        }
        yield 'media hari sesudah' => ['image', 'lokasi', $sesudah, 'Diabaikan'];
        yield 'stiker menunggu lokasi' => ['sticker', 'lokasi', $hadir, 'Diabaikan'];
        yield 'stiker tanpa sesi' => ['sticker', null, $hadir, 'Diabaikan'];
        yield 'teks terima kasih' => ['text', null, $hadir, 'Diabaikan', true, false, 'terima kasih'];
        yield 'teks salam' => ['text', null, $hadir, 'Diabaikan', true, false, 'Assalamualaikum'];
        yield 'teks sudah' => ['text', 'sudah', $hadir, 'Diabaikan', true, false, 'sudah'];
        yield 'teks singkat lain' => ['text', 'sudah', $hadir, 'Diabaikan', true, false, 'Test'];
        yield 'teks bebas' => ['text', 'sudah', $hadir, AbsenAcaraWa::PESAN_BEBAS, true, false, 'Mohon ganti nama peserta'];
        yield 'teks hari sesudah' => ['text', 'nama', $sesudah, 'Diabaikan', true, false, 'HADIR'];
        yield 'teks pengirim kosong' => ['text', null, $hadir, 'Diabaikan', true, false, 'HADIR', ''];
    }

    #[DataProvider('jalurDiamAcara')]
    public function test_jalur_diam_bot_acara(string $jenis, ?string $langkah, string $waktu, string $harapan, bool $saklar = true,
        bool $sudahHadir = false, string $pesan = '', string $pengirim = self::NOMOR): void
    {
        $this->travelTo(Carbon::parse($waktu, 'Asia/Jakarta'));
        Setting::set(AbsenAcaraWa::SAKLAR_LOKASI, $saklar ? '1' : '0');
        if ($langkah !== null) {
            Cache::put('wa:acara:'.AbsenAcaraWa::acara()['kode'].':'.hash_hmac('sha256', $pengirim, config('app.key')), ['langkah' => $langkah], 10800);
        }
        if ($sudahHadir) {
            PesertaAcara::create(['acara' => AbsenAcaraWa::acara()['kode'], 'pengirim' => $pengirim, 'nama' => 'Budi Santoso', 'peran' => 'ppg', 'hadir_at' => now()]);
        }
        $payload = ['type' => $jenis, 'from' => $pengirim] + ($jenis === 'location' ? self::LOKASI_DEKAT : []);
        $balasan = $this->kirim($pesan, $payload);
        if ($harapan === 'Diabaikan') {
            $this->assertSame($jenis === 'text' && $pengirim !== '' ? 'Kirim panduan format' : 'Diabaikan', $balasan);
            Http::assertNothingSent();
        } else {
            $this->assertSame($harapan, $balasan);
            Http::assertSentCount(1);
            Http::assertSent(fn ($r) => $r['target'] === $pengirim && $r['message'] === $harapan);
            if ($harapan === AbsenAcaraWa::PESAN_BEBAS) {
                $this->assertSame('Kirim panduan format', $this->kirim($pesan, $payload));
                Http::assertSentCount(1);
            }
        }
        $this->assertDatabaseCount('peserta_acaras', $sudahHadir ? 1 : 0);
    }

    public function test_lokasi_tanpa_hadir_diproses_untuk_peserta_terkonfirmasi(): void
    {
        Setting::set(AbsenAcaraWa::SAKLAR_LOKASI, '1');
        $this->kirim('HADIR');
        $this->kirim('Budi Santoso');
        $this->kirim('4');
        $this->assertSame('Diabaikan', $this->kirim('', self::LOKASI_DEKAT)); // hari sebelum acara: diam

        $this->travelTo(Carbon::parse('2026-12-16 12:29:00', 'UTC'));
        $this->assertSame('Daftar hadir dibuka pukul 19.30 WIB, kirim *HADIR* lalu lokasi saat itu 🙏', $this->kirim('', self::LOKASI_DEKAT));

        $this->travelTo(Carbon::parse('2026-12-16 13:00:00', 'UTC'));
        $this->assertStringContainsString('dari tempat acara (batas 200 m)', $this->kirim('', self::LOKASI_JAUH));
        $this->assertNull(PesertaAcara::sole()->hadir_at);
        $this->assertStringContainsString('Kehadiran tercatat', $this->kirim('', self::LOKASI_DEKAT));
        $this->assertNotNull(PesertaAcara::sole()->hadir_lat);
        $this->assertSame('Diabaikan', $this->kirim('', self::LOKASI_DEKAT)); // sudah hadir: diam

        $this->assertStringContainsString('kirim kata *HADIR* dulu', $this->kirim('', self::LOKASI_DEKAT + ['from' => '628000000009']));
        $this->assertDatabaseCount('peserta_acaras', 1);
    }

    public function test_media_menunggu_lokasi_mendahului_bantuan_bot_laporan(): void
    {
        Setting::set(Setting::BOT_WA_AKTIF, '1');
        Setting::set(AbsenAcaraWa::SAKLAR_LOKASI, '1');
        $this->travelTo(Carbon::parse('2026-12-16 13:00:00', 'UTC'));
        $this->kirim('HADIR');
        $this->kirim('Budi Santoso');
        $lokasi = $this->kirim('4');
        $this->assertSame($lokasi, $this->kirim('', ['type' => 'image']));
        $this->assertSame($lokasi, $this->kirim('', ['type' => 'unknown']));
        $this->assertStringContainsString('Kehadiran tercatat', $this->kirim('', self::LOKASI_DEKAT));
        $this->assertSame('Diabaikan', $this->kirim('', ['type' => 'image']));
    }

    public function test_saklar_lokasi_diabaikan_bila_acara_tanpa_titik(): void
    {
        Setting::set(AbsenAcaraWa::SAKLAR_LOKASI, '1');
        Acara::query()->update(['lat' => null, 'lng' => null]);
        $this->travelTo(Carbon::parse('2026-12-16 13:00:00', 'UTC'));
        $this->kirim('HADIR');
        $this->kirim('Budi Santoso');
        $this->assertStringContainsString('Kehadiran tercatat', $this->kirim('4'));
        $this->assertNotNull(PesertaAcara::sole()->hadir_at);
    }

    public function test_saklar_lokasi_menahan_daftar_hadir_sampai_lokasi_di_area(): void
    {
        Setting::set(AbsenAcaraWa::SAKLAR_LOKASI, '1');
        $this->kirim('HADIR');
        $this->kirim('Budi Santoso');
        $this->assertStringContainsString('Konfirmasi tercatat', $this->kirim('4')); // konfirmasi tak perlu lokasi

        $this->travelTo(Carbon::parse('2026-12-16 13:00:00', 'UTC'));
        $this->assertStringContainsString('kirim *lokasi*', $this->kirim('HADIR'));
        $this->assertStringContainsString('kirim *lokasi*', $this->kirim('sudah di lokasi'));
        $this->assertStringContainsString('dari tempat acara (batas 200 m)', $this->kirim('', self::LOKASI_JAUH));
        $this->assertNull(PesertaAcara::sole()->hadir_at);
        $this->assertStringContainsString('Kehadiran tercatat', $this->kirim('', self::LOKASI_DEKAT));
        $this->assertNotNull(PesertaAcara::sole()->hadir_at);
        $this->assertSame([-7.8449, 112.0647], [PesertaAcara::sole()->hadir_lat, PesertaAcara::sole()->hadir_lng]);
        $html = app(RekapAcaraPdf::class)->tampilan(now('Asia/Jakarta'))->render();
        $this->assertStringContainsString('https://maps.google.com/?q=-7.8449,112.0647', $html);
        $this->assertMatchesRegularExpression('/lokasi ±\d+ m/', $html);

        // Datang tanpa konfirmasi: data ditahan di sesi sampai lokasi lolos.
        $baru = ['from' => '628000000002'];
        $this->kirim('HADIR', $baru);
        $this->kirim('Siti Aminah', $baru);
        $this->kirim('3', $baru);
        $this->kirim('1', $baru);
        $this->assertStringContainsString('kirim *lokasi*', $this->kirim('1', $baru));
        $this->kirim('', self::LOKASI_JAUH + $baru);
        $this->assertDatabaseMissing('peserta_acaras', ['pengirim' => $baru['from']]);
        $this->assertStringContainsString('kirim *lokasi*', $this->kirim('HADIR', $baru)); // tak mengulang isian
        $this->assertStringContainsString("*Siti Aminah* · MS · Kelompok Uji\n", $this->kirim('', self::LOKASI_DEKAT + $baru));
        $this->assertDatabaseHas('peserta_acaras', [
            'pengirim' => $baru['from'], 'peran' => 'ms', 'kelompok_id' => $this->kelompok->id, 'konfirmasi_at' => null,
        ]);
    }

    public function test_ubah_tetap_jalan_setelah_sesi_cache_habis(): void
    {
        $this->kirim('HADIR');
        $this->kirim('Budi Santoso');
        $this->kirim('4');
        Cache::flush();

        $this->assertStringContainsString('silakan tulis *nama lengkap*', $this->kirim('ubah'));
    }

    public function test_lid_disimpan_dan_dipakai_sebagai_tujuan_balasan(): void
    {
        $lid = '123456789012345@lid';
        $this->kirim('HADIR', ['from' => $lid]);
        $this->kirim('Budi Santoso', ['from' => $lid]);
        $balasan = $this->kirim('4', ['from' => $lid]);

        $this->assertDatabaseHas('peserta_acaras', ['pengirim' => $lid]);
        Http::assertSent(fn ($request) => $request['target'] === $lid && $request['message'] === $balasan);
    }

    public function test_sesi_laporan_koordinator_bisa_dilanjutkan_setelah_konfirmasi_acara(): void
    {
        Setting::set(Setting::BOT_WA_AKTIF, '1');
        KoordinatorWa::create(['kelompok_id' => $this->kelompok->id, 'no_hp' => self::NOMOR, 'nama' => 'Budi Santoso']);

        $this->assertStringContainsString('Laporan bulan apa?', $this->kirim('1'));
        $this->kirim('HADIR');
        $this->kirim('Budi Santoso');
        $this->assertStringContainsString('Konfirmasi tercatat', $this->kirim('4'));
        $this->assertStringContainsString('Pilih jenjang', $this->kirim('1'));
        $this->assertStringContainsString('Nama guru/pengajar', $this->kirim('1'));
        foreach (['Guru Uji', '12', '4', '10', '-', '-', '-', '-', '1', '-', '-'] as $jawaban) {
            $balasan = $this->kirim($jawaban);
        }
        $this->assertStringContainsString('ubah 4', $balasan);
        $this->assertStringContainsString('Jumlah santri', $this->kirim('ubah 2'));
        $this->assertStringContainsString('Santri: 11', $this->kirim('11'));
        $this->assertDatabaseCount('peserta_acaras', 1);
    }

    public function test_jawaban_tidak_valid_batal_grup_dan_deduplikasi(): void
    {
        $this->assertSame('Diabaikan', $this->kirim('HADIR', ['group' => '120000@g.us']));
        Http::assertNothingSent();
        $this->assertSame('Kirim panduan format', $this->kirim('Budi Santoso'));

        $this->kirim('HADIR', ['message_id' => 'pesan-ulang']);
        $this->assertSame('Diabaikan', $this->kirim('HADIR', ['message_id' => 'pesan-ulang']));
        $this->assertSame('Mohon tulis *nama lengkap* Bapak/Ibu (3–100 huruf):', $this->kirim('B 19'));
        $this->assertSame('Mohon tulis *nama lengkap* Bapak/Ibu (3–100 huruf):', $this->kirim(str_repeat('a', 101)));
        $this->assertStringContainsString('satu nama saja', $this->kirim("-Budi Santoso\n-Siti Aminah"));
        $this->assertSame(self::PERAN, $this->kirim('Budi Santoso'));
        $this->assertSame("Pilihan belum sesuai 🙏 Mohon balas *angka saja* sesuai daftar.\n\n".self::PERAN, $this->kirim('5'));
        $this->assertSame('Pengisian dibatalkan 🙏 Kirim *HADIR* bila ingin mengulang.', $this->kirim('batal'));
        $this->assertSame('Kirim panduan format', $this->kirim('4'));
        $this->assertDatabaseCount('peserta_acaras', 0);
    }

    public function test_menu_materi_memuat_lima_tautan_termasuk_panduan_raport(): void
    {
        $menu = $this->kirim('materi');

        $this->assertSame(5, preg_match_all('/^\d\. .+\nhttps:\/\/\S+$/m', $menu));
        $this->assertStringEndsWith("/storage/materi/panduan-raport.pdf\n\nTekan link di atas untuk membuka materinya.", $menu);
        $this->assertSame($menu, $this->kirim('Link'));
    }

    public function test_kata_raport_dibalas_panduan_raport_saja(): void
    {
        foreach (['raport', 'Rapor', 'nilai', 'nilai raport', 'Hasil akhir', 'panduan raport'] as $kata) {
            $balasan = $this->kirim($kata);
            $this->assertStringStartsWith('Panduan mengisi nilai raport', $balasan);
            $this->assertStringContainsString('/storage/materi/panduan-raport.pdf', $balasan);
            $this->assertStringNotContainsString('khot-pegon', $balasan);
        }
        $this->assertStringNotContainsString('panduan-raport', $this->kirim('nilai 80'));
    }

    public function test_rekap_mengirim_pdf_ke_pengirim_asli_dan_membatasi_pengiriman(): void
    {
        $lid = '123456789012345@lid';
        $asal = ['from' => $lid, 'message_id' => 'rekap-1'];
        $this->assertSame('Diabaikan', $this->kirim('rekap', ['group' => '120000@g.us']));
        $this->assertSame('Rekap sedang disiapkan', $this->kirim("  ReKaP\tAbSeNsI  ", $asal));
        $this->assertSame('Diabaikan', $this->kirim('rekap', $asal));
        $this->assertSame('Rekap baru saja dikirim, coba lagi sebentar ya 🙏', $this->kirim('rekap', ['from' => $lid]));

        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => $request['target'] === $lid
            && $request['type'] === 'document'
            && $request['mimetype'] === 'application/pdf'
            && $request['filename'] === 'rekap-absensi-16des-0812.pdf'
            && $request['caption'] === 'Konfirmasi 0 orang · Hadir 0 orang · Kelompok lengkap 0/1'
            && str_starts_with(base64_decode($request['base64'], true), '%PDF-'));

        $this->travel(60)->seconds();
        $this->assertSame('Rekap sedang disiapkan', $this->kirim('rekap pdf', ['from' => $lid]));
        Http::assertSentCount(3);
    }

    public function test_rekap_di_luar_jendela_dan_pesan_yang_tidak_cocok_mengikuti_alur_lama(): void
    {
        $this->travelTo(Carbon::parse('2026-12-12 23:59:59', 'Asia/Jakarta'));
        $this->assertSame('Kirim panduan format', $this->kirim('rekap absen'));
        $this->travelTo(Carbon::parse('2026-12-23 23:59:59', 'Asia/Jakarta'));
        $this->assertSame('Kirim panduan format', $this->kirim('rekap acara ini'));
        $this->assertSame('Rekap sedang disiapkan', $this->kirim('rekap acara'));
        $this->travelTo(Carbon::parse('2026-12-24 00:00:00', 'Asia/Jakarta'));
        $this->assertSame('Kirim panduan format', $this->kirim('rekap'));
        $this->assertCount(1, Http::recorded(fn ($request) => $request['type'] === 'document'));
    }

    public function test_rekap_tidak_mengubah_sesi_pendaftaran(): void
    {
        $this->kirim('hadir');
        $this->assertSame('Rekap sedang disiapkan', $this->kirim('rekap'));
        $this->assertSame(self::PERAN, $this->kirim('Budi Santoso'));
        $this->assertStringContainsString('Konfirmasi tercatat', $this->kirim('4'));
        $this->assertSame('Budi Santoso', PesertaAcara::sole()->nama);
    }

    public function test_rekap_bisa_diulang_setelah_gateway_gagal(): void
    {
        Http::swap(new Factory);
        Http::fake(['https://wa.example.test/api/send' => Http::sequence()
            ->push(['success' => false], 500)
            ->push(['success' => true])
            ->push(['success' => true])]);

        $this->assertSame('Rekap sedang disiapkan', $this->kirim('rekap'));
        Http::assertSent(fn ($request) => $request['type'] === 'text'
            && $request['target'] === self::NOMOR
            && $request['message'] === 'Rekap gagal dikirim. Coba lagi ya 🙏');
        $this->assertSame('Rekap sedang disiapkan', $this->kirim('rekap'));
        $this->assertCount(2, Http::recorded(fn ($request) => $request['type'] === 'document'));
    }

    public function test_tampilan_rekap_mengamankan_nama_dan_menghitung_orang(): void
    {
        $nama = '<script>Nama & Uji</script>';
        foreach (['koordinator', 'mt', 'ms', 'ppg'] as $i => $peran) {
            PesertaAcara::create([
                'acara' => AbsenAcaraWa::acara()['kode'],
                'nama' => $nama,
                'peran' => $peran,
                'pengirim' => self::NOMOR.$i,
                'kelompok_id' => $peran === 'ppg' ? null : $this->kelompok->id,
                'konfirmasi_at' => now(),
                'hadir_at' => $peran === 'mt' ? '2026-12-16 12:42:00' : null,
            ]);
        }
        $rekap = app(RekapAcaraPdf::class);
        $sebelum = $rekap->tampilan(now('Asia/Jakarta'));
        $sesudah = $rekap->tampilan(Carbon::parse('2026-12-16 20:00:00', 'Asia/Jakarta'));
        $this->assertSame('1/1', $sebelum->getData()['ringkasan']['Kelompok lengkap']);
        $this->assertSame([
            'Konfirmasi' => '4 orang',
            'Hadir' => '1 orang',
            'Kelompok lengkap' => '0/1',
        ], $sesudah->getData()['ringkasan']);
        $html = $sesudah->render();
        $this->assertStringNotContainsString(self::NOMOR, $html);
        $this->assertStringNotContainsString($nama, $html);
        $this->assertSame(4, substr_count($html, e($nama)));
        $this->assertStringContainsString('Hadir 19:42', $html);
    }
}
