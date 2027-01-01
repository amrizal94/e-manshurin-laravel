<?php

namespace Tests\Feature;

use App\Models\Absensi;
use App\Models\Daerah;
use App\Models\Desa;
use App\Models\Jamaah;
use App\Models\Kegiatan;
use App\Models\Kelompok;
use App\Models\KoordinatorWa;
use App\Models\LaporanBulanan;
use App\Models\LaporanMunaqosah;
use App\Models\Setting;
use App\Models\User;
use App\Support\BotLaporanWa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BotLaporanWaTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'secret-bot-test';
    private const NOMOR = '628000000001';

    private Kelompok $kelompok;
    private int $idPesan = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // Sudah 1 Januari di zona lokal, masih Desember di UTC.
        $this->travelTo(Carbon::parse('2026-12-31 18:00:00', 'UTC'));
        config([
            'app.zona_lokal' => 'Asia/Jakarta',
            'services.wa.device_api_key' => self::SECRET,
            'services.wa.gateway_url' => 'https://wa.example.test',
        ]);
        Http::fake(['https://wa.example.test/api/send' => Http::response(['success' => true])]);
        Setting::set(Setting::BOT_WA_AKTIF, '1');

        $daerah = Daerah::create(['nama' => 'Daerah Uji']);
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

    private function koordinator(): void
    {
        KoordinatorWa::create(['kelompok_id' => $this->kelompok->id, 'no_hp' => self::NOMOR, 'nama' => 'Koordinator Uji']);
    }

    private function duaKelompok(string $nama = 'Kedua'): Kelompok
    {
        $this->koordinator();
        $desa = Desa::create(['daerah_id' => $this->kelompok->desa->daerah_id, 'nama' => 'Desa Lain']);
        $kedua = Kelompok::create(['desa_id' => $desa->id, 'nama' => $nama]);
        $kedua->forceFill(['kode_daftar' => 'KEDUA2', 'kode_daftar_kedaluwarsa_at' => now()->addDay()])->save();
        $balasan = $this->kirim('daftar KEDUA2');
        $this->assertStringContainsString('2 kelompok', $balasan);
        $this->assertStringContainsString('*menu*, nanti bot akan menanyakan kelompoknya', $balasan);

        return $kedua;
    }

    public function test_menu_ganti_kelompok_dan_laporan_bulanan_terpisah(): void
    {
        $kedua = $this->duaKelompok();
        foreach ([2 => $kedua, 1 => $this->kelompok] as $angka => $kelompok) {
            $this->assertStringContainsString("1. Kelompok Uji\n2. Kedua", $this->kirim('menu'));
            $this->assertStringContainsString("Kelompok: *{$kelompok->nama}*", $this->kirim((string) $angka));
            foreach (['1', '1', '1', '12', "Guru {$angka}", '4', '10', '85', '-', '9', '7', '3', '-', 'Evaluasi'] as $jawaban) {
                $this->kirim($jawaban);
            }
            $this->assertStringContainsString('tersimpan', $this->kirim('ya'));
            $this->assertDatabaseHas('laporan_bulanans', ['kelompok_id' => $kelompok->id, 'guru_nama' => "Guru {$angka}"]);
            $this->assertDatabaseCount('laporan_bulanans', $angka === 2 ? 1 : 2);
        }
    }

    public function test_angka_awal_dan_pilihan_salah_sebelum_munaqosah_kelompok_kedua(): void
    {
        $kedua = $this->duaKelompok();
        $pilihan = $this->kirim('2');
        $this->assertStringEndsWith("1. Kelompok Uji\n2. Kedua\n\nBalas angka sesuai kelompok.", $pilihan);
        $galat = $this->kirim('3');
        $this->assertStringStartsWith('Belum terbaca', $galat);
        $this->assertStringEndsWith($pilihan, $galat);
        $this->kirim('2');
        $this->travel(31)->minutes();
        $this->assertSame($pilihan, $this->kirim('4'));
        foreach (['2', '4', '1', '2', '5', '4', '1', 'Catatan', 'ya'] as $jawaban) {
            $this->kirim($jawaban);
        }
        $this->assertDatabaseCount('laporan_munaqosahs', 1);
        $this->assertDatabaseHas('laporan_munaqosahs', [
            'kelompok_id' => $kedua->id, 'koordinator_wa_id' => $kedua->koordinatorWa()->sole()->id,
        ]);
    }

    public function test_daftar_kelompok_kedua_membuang_sesi_kelompok_pertama(): void
    {
        $this->koordinator();
        $this->kirim('menu');
        $kedua = Kelompok::create(['desa_id' => $this->kelompok->desa_id, 'nama' => 'Kedua']);
        $kedua->forceFill(['kode_daftar' => 'KEDUA2', 'kode_daftar_kedaluwarsa_at' => now()->addDay()])->save();
        $this->kirim('daftar KEDUA2');
        $this->assertStringContainsString('Pilih kelompok:', $this->kirim('1'));
    }

    public function test_nama_kembar_dan_koordinator_dihapus_di_tengah_sesi(): void
    {
        $kedua = $this->duaKelompok('Kelompok Uji');
        $this->assertStringContainsString("1. Kelompok Uji (Desa Uji)\n2. Kelompok Uji (Desa Lain)", $this->kirim('halo'));
        $this->kirim('2');
        $this->kirim('4');
        $kedua->koordinatorWa()->delete();
        $this->assertStringContainsString('1. Desember 2026', $this->kirim('1'));
    }

    public function test_pilihan_diperbarui_jika_nomor_koordinator_berubah(): void
    {
        $this->duaKelompok();
        $ketiga = Kelompok::create(['desa_id' => $this->kelompok->desa_id, 'nama' => 'Ketiga']);
        KoordinatorWa::create(['kelompok_id' => $ketiga->id, 'no_hp' => self::NOMOR, 'nama' => 'Koordinator Uji']);
        $this->assertStringContainsString('3. Ketiga', $this->kirim('menu'));
        $this->kelompok->koordinatorWa()->update(['no_hp' => '628000000002']);
        $this->assertStringContainsString("1. Kedua\n2. Ketiga", $this->kirim('1'));
        $this->assertStringContainsString('Kelompok: *Kedua*', $this->kirim('1'));
    }

    private function santri(string $jenjang): Jamaah
    {
        return Jamaah::create([
            'kelompok_id' => $this->kelompok->id,
            'nama_lengkap' => 'Santri Uji',
            'jenis_kelamin' => 'L',
            'kategori_usia' => 'caberawit',
            'aktif' => true,
            'jenjang' => $jenjang,
        ]);
    }

    private function mulaiLapor(string $bulan = '1'): string
    {
        $this->kirim('menu');
        $pilihan = $this->kirim('1');
        $this->assertStringContainsString('1. Desember 2026 (bulan lalu)', $pilihan);
        $this->assertStringContainsString('2. Januari 2027 (bulan ini)', $pilihan);
        $this->assertStringContainsString('17. Pra Nikah 4', $this->kirim($bulan));

        return $this->kirim('1');
    }

    public function test_lapor_desember_sampai_tersimpan_dan_terlihat_di_rekap(): void
    {
        $this->koordinator();
        $this->santri('paud_tk');
        $this->santri('caberawit_1');

        $this->assertSame('[1/11] Jumlah santri *PAUD-TK*? (usulan sistem: 1 — balas angka itu bila sama)', $this->mulaiLapor());
        $this->assertSame('[2/11] Nama guru/pengajar *PAUD-TK*?', $this->kirim('12'));
        foreach (['Pengajar Uji', '4', '10,5', '85,5', '-', '9'] as $jawaban) {
            $berikut = $this->kirim($jawaban);
        }
        $this->assertSame('[8/11] Berapa santri lulus munaqosah?', $berikut);
        $this->assertStringContainsString('[9/11] Kendala utama?', $this->kirim('7'));
        $this->kirim('3');
        $this->kirim('-');
        $ringkasan = $this->kirim('Evaluasi Uji');
        $this->assertStringContainsString('8 Lulus munaqosah: 7', $ringkasan);
        $this->assertDatabaseCount('laporan_bulanans', 0);
        $this->assertStringEndsWith('Balas *ya* untuk kirim, *batal* untuk membatalkan, atau *ubah 4* untuk memperbaiki isian nomor 4.', $ringkasan);
        $this->cekUbah();
        $hasil = $this->kirim('ya');
        $this->assertStringContainsString('✅ Laporan *PAUD-TK* Desember 2026 tersimpan.', $hasil);
        $this->assertStringContainsString("Belum dilapor:\n2. Caberawit Kelas 1", $hasil);
        $this->assertStringEndsWith('Balas angkanya untuk lanjut, atau *menu*.', $hasil);

        $laporan = LaporanBulanan::sole();
        $this->assertSame('2026-12-01', $laporan->bulan->toDateString());
        $this->assertSame($this->kelompok->id, $laporan->kelompok_id);
        $this->assertSame('paud_tk', $laporan->jenjang);
        $this->assertSame('Pengajar Uji', $laporan->guru_nama);
        $this->assertSame(12, $laporan->jumlah_santri);
        $this->assertSame(4, $laporan->pertemuan_terlaksana);
        $this->assertSame('10.5', $laporan->rata_hadir);
        $this->assertSame('85.50', $laporan->persen_materi);
        $this->assertNull($laporan->nilai_rata);
        $this->assertSame(9, $laporan->jumlah_tuntas);
        $this->assertSame(7, $laporan->lulus_munaqosah);
        $this->assertSame(LaporanBulanan::KENDALA[2], $laporan->kendala);
        $this->assertSame('', $laporan->uraian);
        $this->assertSame('Evaluasi Uji', $laporan->tindak_lanjut);

        $this->assertStringContainsString('Isi ulang dan timpa?', $this->kirim('1'));
        $this->kirim('menu');
        $this->assertSame("📊 *Munaqosah Kelompok Uji · Semester 1*\n❌ Belum lapor: PAUD-TK, Kelas 1, Kelas 2, Kelas 3, Kelas 4, Kelas 5, Kelas 6\n\n"
            ."📊 *Kelompok Uji · Desember 2026*\n✅ PAUD-TK: hadir 10,5/12, materi 85,5%\n"
            ."❌ Belum lapor: Caberawit Kelas 1\nTerlapor 1 dari 2 jenjang aktif.", $this->kirim('3'));
    }

    public function test_bulan_biasa_sepuluh_pertanyaan_dan_jawaban_salah_diulang(): void
    {
        $this->koordinator();
        $pertanyaan = $this->mulaiLapor('2');
        $this->assertSame('[1/10] Jumlah santri *PAUD-TK*? (balas *0* bila belum ada santri)', $pertanyaan);
        $this->assertStringContainsString($pertanyaan, $this->kirim('1001'));
        $pertanyaan = $this->kirim('10');
        $this->assertStringStartsWith('[2/10] Nama guru', $pertanyaan);
        $this->assertStringContainsString($pertanyaan, $this->kirim('0'));
        $this->assertStringContainsString('[3/10]', $this->kirim('Pengajar Uji'));
        $pertanyaan = $this->kirim('4');
        $this->assertStringContainsString($pertanyaan, $this->kirim('10,1'));
        $this->assertStringContainsString('[5/10]', $this->kirim('9,5'));
        $this->assertStringContainsString('[6/10]', $this->kirim('-'));
        $this->assertStringContainsString('[7/10]', $this->kirim('-'));
        $pertanyaan = $this->kirim('-');
        $this->assertStringStartsWith('[8/10] Kendala utama?', $pertanyaan);
        $this->assertStringContainsString($pertanyaan, $this->kirim('12'));
        $this->assertStringContainsString('[9/10] Uraian', $this->kirim('1'));
        $this->assertStringContainsString('[10/10] Tindak lanjut', $this->kirim('-'));
        $this->assertStringNotContainsString('Lulus munaqosah', $this->kirim('-'));
        $this->assertStringContainsString('Belum terbaca', $this->kirim('ubah 8'));
        $this->kirim('ubah 1');
        $this->kirim('9');
        $this->assertStringContainsString('Rata hadir melebihi jumlah santri', $this->kirim('ya'));
        $this->assertDatabaseCount('laporan_bulanans', 0);
        $this->kirim('ubah 4');
        $this->kirim('9');
        $this->kirim('ya');

        $laporan = LaporanBulanan::sole();
        $this->assertSame('2027-01-01', $laporan->bulan->toDateString());
        $this->assertSame(9, $laporan->jumlah_santri);
        $this->assertNull($laporan->lulus_munaqosah);
    }

    public function test_revisi_memuat_data_lama_dan_titik_mempertahankan_isian(): void
    {
        $this->koordinator();
        $laporan = LaporanBulanan::create([
            'kelompok_id' => $this->kelompok->id, 'jenjang' => 'caberawit_1', 'bulan' => '2026-12-01',
            'tahun_pelajaran' => '2026/2027', 'guru_nama' => 'Pengajar Awal', 'jumlah_santri' => 8,
            'pertemuan_terlaksana' => 3, 'rata_hadir' => 7, 'kendala' => LaporanBulanan::KENDALA[0],
            'uraian' => '', 'tindak_lanjut' => '',
        ]);

        $this->kirim('2');
        $jenjang = $this->kirim('1');
        $this->assertStringContainsString('2. Caberawit Kelas 1 ✅', $jenjang);
        $this->assertStringNotContainsString('1. PAUD-TK', $jenjang);
        $this->assertStringContainsString('Belum terbaca', $this->kirim('1'));
        $this->assertStringContainsString('2 Guru: Pengajar Awal', $this->kirim('2'));
        $this->assertStringContainsString('sekarang: Pengajar Awal, balas titik . untuk tetap', $this->kirim('ubah 2'));
        $this->assertStringContainsString('2 Guru: Pengajar Awal', $this->kirim('.'));
        $this->kirim('ubah 2');
        $this->kirim('Pengajar Baru');
        $this->assertStringContainsString("1. PAUD-TK\n3. Caberawit Kelas 2", $this->kirim('ya'));
        $this->assertStringContainsString('Jumlah santri *PAUD-TK*', $this->kirim('1'));

        $this->assertSame('Pengajar Baru', $laporan->fresh()->guru_nama);
        $this->assertSame(8, $laporan->fresh()->jumlah_santri);
        $this->assertDatabaseCount('laporan_bulanans', 1);

        $this->kirim('menu');
        $this->kirim('2');
        $this->assertSame('Belum ada laporan bulan Januari 2027 untuk dikoreksi. Balas *1* untuk mulai lapor.', $this->kirim('2'));
        $this->assertStringContainsString('Kelompok Uji · Januari 2027', $this->kirim('1'));
    }

    public function test_grup_diabaikan_sebelum_deduplikasi_pesan(): void
    {
        $this->koordinator();
        $pesan = ['message_id' => 'pesan-sama'];

        $this->assertSame('Diabaikan', $this->kirim('1', $pesan + ['group' => 'grup-uji']));
        Http::assertNothingSent();
        $this->assertStringContainsString('📅 Laporan bulan apa?', $this->kirim('1', $pesan));
        $this->assertSame('Diabaikan', $this->kirim('1', $pesan));
        Http::assertSentCount(1);
        $this->assertStringContainsString('Pilih jenjang', $this->kirim('1'));
    }

    public function test_menu_4_lapor_hasil_munaqosah_sampai_tersimpan(): void
    {
        $this->koordinator();

        $this->assertStringContainsString('4. Lapor hasil munaqosah', $this->kirim('menu'));
        $this->assertStringContainsString('[1/6] Laporan hasil munaqosah *Semester*', $this->kirim('4'));
        $this->assertStringContainsString('Balas 1 atau 2.', $this->kirim('3'));
        $this->assertStringContainsString('[2/6] Pilih *jenjang* (1 PAUD-TK, 2 Kelas 1', $this->kirim('1'));
        $this->assertStringContainsString('[3/6] Jumlah peserta munaqosah *Kelas 1*?', $this->kirim('2'));
        $this->assertStringContainsString('[4/6]', $this->kirim('5'));
        $this->assertStringContainsString('Tidak boleh lebih dari 5.', $this->kirim('6'));
        $this->assertStringContainsString('[5/6]', $this->kirim('4'));
        $this->assertStringContainsString('[6/6]', $this->kirim('1'));
        $ringkasan = $this->kirim('Fatih hafalan perlu dibimbing');
        $this->assertStringContainsString('3 Peserta 5 · 4 Lulus 4 · 5 Mengulang 1 · 6 Tidak hadir 0 (otomatis)', $ringkasan);
        $this->assertStringContainsString('[2/6]', $this->kirim('ubah 2'));
        $this->assertStringContainsString('2 Kelas 2', $this->kirim('3'));
        $this->assertDatabaseCount('laporan_munaqosahs', 0);

        $this->assertStringEndsWith('Balas *ya* untuk simpan, atau *ubah 4* untuk memperbaiki isian nomor 4.', $ringkasan);
        $this->cekUbah();
        $hasil = $this->kirim('ya');
        $this->assertStringContainsString('laporan hasil munaqosah Kelas 2 Semester 1 kelompok Kelompok Uji tersimpan', $hasil);
        $this->assertStringContainsString("2. Kelas 1\n4. Kelas 3", $hasil);
        $this->assertStringContainsString('Laporan ini sudah tersimpan.', $this->kirim('3'));
        $this->assertDatabaseHas('laporan_munaqosahs', [
            'kelompok_id' => $this->kelompok->id, 'tahun_pelajaran' => '2026/2027', 'semester' => 1, 'jenjang' => 'caberawit_2',
            'peserta' => 5, 'lulus' => 4, 'mengulang' => 1, 'tidak_hadir' => 0, 'catatan' => 'Fatih hafalan perlu dibimbing',
        ]);
        $this->assertStringContainsString('Balas angka:', $this->kirim('menu'));
    }

    public function test_koordinator_cek_rekap_munaqosah_sendiri_tanpa_mengganggu_isian(): void
    {
        $kedua = $this->duaKelompok();
        $luar = Kelompok::create(['desa_id' => $kedua->desa_id, 'nama' => 'Rahasia']);
        foreach ([[$this->kelompok, 'paud_tk', 11, 10], [$this->kelompok, 'caberawit_2', 0, 0], [$luar, 'paud_tk', 99, 99]] as [$k, $jenjang, $peserta, $lulus]) {
            LaporanMunaqosah::create(['kelompok_id' => $k->id, 'tahun_pelajaran' => '2026/2027', 'semester' => 1, 'jenjang' => $jenjang,
                'peserta' => $peserta, 'lulus' => $lulus, 'mengulang' => 0, 'tidak_hadir' => $peserta - $lulus]);
        }
        $harapan = "📊 *Munaqosah Kelompok Uji · Semester 1*\n✅ PAUD-TK: peserta 11, lulus 10, mengulang 0, tidak hadir 1\n"
            ."✅ Kelas 2: tidak ada peserta\n❌ Belum lapor: Kelas 1, Kelas 3, Kelas 4, Kelas 5, Kelas 6\n\n"
            ."📊 *Munaqosah Kedua · Semester 1*\n❌ Belum lapor: PAUD-TK, Kelas 1, Kelas 2, Kelas 3, Kelas 4, Kelas 5, Kelas 6\n\n"
            .'Melengkapi atau membetulkan: ketik *menu*, lalu pilih *4*.';
        $this->assertSame($harapan, $this->kirim('Rekap munaqosah'));

        foreach (['menu', '1', '4', '1', '2'] as $pesan) {
            $this->kirim($pesan);
        }
        $this->assertSame($harapan, $this->kirim('rekap hasil munaqosyah'));
        $this->assertStringContainsString('[4/6]', $this->kirim('5'));
        $this->assertStringContainsString('BELUM TERSIMPAN', $this->kirim('menu'));
        $this->kirim('menu');
        $this->kirim('1');
        $this->assertStringContainsString('Munaqosah Kelompok Uji', $this->kirim('rekap'));
    }

    public function test_revisi_munaqosah_cukup_ubah_angka_yang_salah(): void
    {
        $this->koordinator();
        $this->kirim('menu');
        $this->assertStringContainsString('Laporan bulan apa?', $this->kirim('2'));
        foreach ([['caberawit_4', 6, 6], ['caberawit_5', 3, 3]] as [$jenjang, $peserta, $lulus]) {
            LaporanMunaqosah::create(['kelompok_id' => $this->kelompok->id, 'tahun_pelajaran' => '2026/2027', 'semester' => 1, 'jenjang' => $jenjang,
                'peserta' => $peserta, 'lulus' => $lulus, 'mengulang' => 0, 'tidak_hadir' => 0, 'catatan' => 'Catatan lama']);
        }
        $this->kirim('menu');
        $this->assertSame("Mau revisi yang mana?\n1. Laporan bulanan\n2. Hasil munaqosah\n\nBalas angka 1 atau 2.", $this->kirim('2'));
        $this->assertStringContainsString('Balas dengan angka 1 atau 2.', $this->kirim('7'));
        $this->assertStringContainsString('[1/6]', $this->kirim('2'));
        $this->kirim('1');
        $tampil = $this->kirim('5');
        $this->assertStringNotContainsString('(otomatis)', $tampil);
        $this->assertStringContainsString('3 Peserta 6 · 4 Lulus 6 · 5 Mengulang 0 · 6 Tidak hadir 0', $tampil);
        $this->assertStringContainsString('Laporan ini sudah tersimpan. Kalau sudah benar, ketik *menu*.', $tampil);
        $this->assertStringNotContainsString('Balas *ya*', $tampil.$this->kirim('halo'));

        $this->assertStringContainsString('[4/6]', $this->kirim('ubah 4'));
        $this->kirim('5');
        $ringkasan = $this->kirim('0');
        $this->assertStringContainsString('4 Lulus 5 · 5 Mengulang 0 · 6 Tidak hadir 1', $ringkasan);
        $this->assertStringContainsString('7 Catatan: Catatan lama', $ringkasan);
        $this->assertStringContainsString('tersimpan', $this->kirim('ya'));
        $this->assertDatabaseHas('laporan_munaqosahs', ['jenjang' => 'caberawit_4', 'peserta' => 6, 'lulus' => 5, 'tidak_hadir' => 1, 'catatan' => 'Catatan lama']);

        // Ganti jenjang dari laporan tersimpan membuka laporan jenjang itu, angkanya tidak tersalin.
        $this->kirim('5');
        $this->assertStringContainsString('[2/6]', $this->kirim('ubah 2'));
        $this->assertStringContainsString('3 Peserta 3 · 4 Lulus 3', $this->kirim('6'));
        $this->kirim('ubah 2');
        $this->assertStringContainsString('[3/6] Jumlah peserta munaqosah *Kelas 6*?', $this->kirim('7'));
        $this->assertDatabaseCount('laporan_munaqosahs', 2);

        // Isian baru yang dipindah ke jenjang yang sudah dilapor: diperingatkan sebelum menimpa.
        foreach (['2', '2', '0', '-'] as $pesan) {
            $this->kirim($pesan);
        }
        $this->kirim('ubah 2');
        $this->assertStringStartsWith('⚠️ Kelas 5 Semester 1 sudah pernah dilapor. Balas *ya* = laporan lama diganti.', $this->kirim('6'));

        $this->assertStringContainsString('BELUM TERSIMPAN', $this->kirim('menu'));
        $this->kirim('menu');
        $this->kirim('2');
        $this->assertStringContainsString('Laporan bulan apa?', $this->kirim('1'));
    }

    private function isiPaud(): string
    {
        foreach (['5', 'Pengajar Uji', '4', '4', '90', '80', '4', '2', '1', '-', '-'] as $jawaban) {
            $this->kirim($jawaban);
        }

        return $this->kirim('ya');
    }

    public function test_sesudah_laporan_desember_diingatkan_dan_langsung_isi_munaqosah(): void
    {
        $this->koordinator();
        $this->mulaiLapor();
        $hasil = $this->isiPaud();
        $this->assertStringContainsString('Hasil munaqosah PAUD-TK belum dilaporkan. Balas *munaqosah*', $hasil);
        $this->assertStringEndsWith('Balas angkanya untuk lanjut, atau *menu*.', $hasil);

        $this->assertStringStartsWith('[3/6] Jumlah peserta munaqosah *PAUD-TK*?', $this->kirim('Munaqosah'));
        foreach (['5', '2', '3', '-'] as $jawaban) {
            $this->kirim($jawaban);
        }
        $this->assertStringContainsString('PAUD-TK Semester 1', $this->kirim('ya'));
        $this->assertDatabaseHas('laporan_munaqosahs', [
            'tahun_pelajaran' => '2026/2027', 'semester' => 1, 'jenjang' => 'paud_tk', 'peserta' => 5, 'lulus' => 2,
        ]);

        // Sudah dilapor: lapor ulang bulanan tidak mengingatkan lagi, kata munaqosah tetap membuka menu biasa.
        $this->kirim('menu');
        $this->kirim('1');
        $this->kirim('1');
        $this->kirim('1');
        $this->kirim('ya');
        $this->assertStringNotContainsString('belum dilaporkan', $this->isiPaud());
        $this->assertStringStartsWith('[1/6]', $this->kirim('munaqosah'));
    }

    public function test_bulan_biasa_dan_jenjang_remaja_tidak_diingatkan_munaqosah(): void
    {
        $this->koordinator();
        $this->mulaiLapor();
        $this->kirim('menu');
        $this->kirim('1');
        $this->kirim('1');
        $this->assertStringContainsString('Pra Remaja SMP 1', $this->kirim('8'));
        $this->assertStringNotContainsString('belum dilaporkan', $this->isiPaud());

        $this->kirim('menu');
        $this->kirim('1');
        $this->kirim('2');
        $this->kirim('1');
        foreach (['5', 'Pengajar Uji', '4', '4', '90', '80', '4', '1', '-', '-'] as $jawaban) {
            $this->kirim($jawaban);
        }
        $hasil = $this->kirim('ya');
        $this->assertStringContainsString('Januari 2027 tersimpan', $hasil);
        $this->assertStringNotContainsString('belum dilaporkan', $hasil);
    }

    public function test_angka_dengan_nama_pilihan_dan_angka_saja_di_ringkasan(): void
    {
        $this->koordinator();
        $this->kirim('menu');
        $this->kirim('4');
        $this->kirim('1');
        $this->assertStringContainsString('Belum terbaca', $this->kirim('1 Kelas 1'));
        $this->assertStringContainsString('*PAUD-TK*', $this->kirim('1 PAUD - TK'));
        $this->assertSame('caberawit_1', BotLaporanWa::pilihan(\App\Models\Jamaah::JENJANG, '2. Caberawit'));
        $this->assertNull(BotLaporanWa::pilihan(\App\Models\Jamaah::JENJANG, '2 1'));
        foreach (['5', '2', '3', 'kehadiran'] as $jawaban) {
            $this->kirim($jawaban);
        }
        $this->assertStringContainsString('[6/6]', $this->kirim('7'));
        $this->assertStringContainsString('7 Catatan: alat tulis', $this->kirim('alat tulis'));
        $this->assertStringContainsString('Belum terbaca', $this->kirim('8'));

        $this->kirim('batal');
        $this->assertStringContainsString('*Caberawit Kelas 1*', $this->ulangJenjang('2 Kelas 1'));
        foreach (['5', 'Pengajar Uji', '4', '4', '90', '80', '4', '2', '1', '-', '-'] as $jawaban) {
            $this->kirim($jawaban);
        }
        $this->assertStringStartsWith('[1/11]', $this->kirim('1'));
    }

    private function ulangJenjang(string $pilihan): string
    {
        $this->kirim('menu');
        $this->kirim('1');
        $this->kirim('1');

        return $this->kirim($pilihan);
    }

    public function test_nomor_tidak_terdaftar_hanya_menerima_panduan_izin(): void
    {
        $this->mock(BotLaporanWa::class)->shouldNotReceive('balas');
        foreach (['menu', 'Lapor'] as $pesan) {
            $this->assertStringContainsString('belum terdaftar sebagai koordinator kelompok', $this->kirim($pesan));
        }
        Http::assertSentCount(2);
        $this->assertSame('Kirim panduan format', $this->kirim('1')); // tanpa huruf = diam
        $this->assertStringContainsString('Pesan ini belum dikenali', $this->kirim('batal'));

        Http::assertSentCount(3); // bantuan umum sekali per nomor per hari (U31)
    }

    public function test_saklar_bot_mati_membalas_persis_seperti_sebelum_fitur_ada(): void
    {
        Setting::set(Setting::BOT_WA_AKTIF, '0');
        $this->kelompok->forceFill(['kode_daftar' => 'UJIABC'])->save();
        $this->koordinator();
        $this->mock(BotLaporanWa::class)->shouldNotReceive('balas');

        foreach (['menu', 'daftar UJIABC', 'halo'] as $pesan) {
            $this->assertSame('Kirim panduan format', $this->kirim($pesan));
        }

        Http::assertNothingSent(); // panduan dibisukan sementara
        $this->assertDatabaseCount('koordinator_was', 1);
    }

    public function test_pengirim_berbasis_lid_bisa_daftar_dan_memakai_bot(): void
    {
        $lid = '123456789012345@lid';
        $this->kelompok->forceFill(['kode_daftar' => 'UJIABC'])->save();

        $this->assertStringContainsString('terdaftar sebagai koordinator', $this->kirim('daftar UJIABC', ['from' => $lid]));
        $this->assertSame($lid, KoordinatorWa::sole()->no_hp);
        $this->assertStringContainsString('1. Lapor bulanan', $this->kirim('menu', ['from' => $lid]));
        Http::assertSent(fn ($request) => $request['target'] === $lid);
    }

    public function test_izin_tetap_diproses_untuk_nomor_koordinator(): void
    {
        $this->koordinator();
        $santri = $this->santri('caberawit_1');
        $santri->update(['no_hp' => self::NOMOR]);
        Kegiatan::create([
            'nama' => 'Pengajian Uji', 'jenis_pengajian' => 'caberawit',
            'kelompok_id' => $this->kelompok->id, 'tanggal' => now('Asia/Jakarta')->toDateString(),
            'created_by' => User::factory()->create()->id,
        ]);

        $this->mulaiLapor();
        Setting::set(Setting::BOT_WA_AKTIF, '0');
        $this->kirim('IZIN sakit');
        $this->assertSame('izin', Absensi::sole()->status);
        $this->assertSame('sakit', Absensi::sole()->keterangan);
        Setting::set(Setting::BOT_WA_AKTIF, '1');
        $this->assertStringContainsString('[2/11] Nama guru', $this->kirim('5'));
    }

    public function test_menu_kedua_sesudah_jeda_lama_diperingatkan_lagi(): void
    {
        $this->koordinator();
        foreach (['menu', '4', '1', '2', '7'] as $pesan) {
            $this->kirim($pesan);
        }
        $this->assertStringContainsString('BELUM TERSIMPAN', $this->kirim('menu'));
        $this->travel(40)->minutes();
        $this->assertStringContainsString('BELUM TERSIMPAN', $this->kirim('menu'));
        $this->assertStringContainsString('Balas angka:', $this->kirim('menu'));
    }

    /** Percakapan nyata 1 Jan 2027: enam kelas hilang karena ringkasan dibalas "Menu". */
    public function test_ringkasan_dibalas_menu_lalu_ya_tetap_tersimpan(): void
    {
        $this->koordinator();
        foreach (['menu', '4', '1', 'Kelas 1', '4 anak', '5', '3', '1', 'Yg mengulang baru ikut ngaji', 'Menu', 'ya'] as $pesan) {
            $this->kirim($pesan);
        }
        $this->assertDatabaseHas('laporan_munaqosahs', ['jenjang' => 'caberawit_1', 'peserta' => 4, 'lulus' => 3, 'mengulang' => 1, 'tidak_hadir' => 0]);
    }

    public function test_kode_huruf_semua_tanpa_kata_daftar_diterima(): void
    {
        KoordinatorWa::query()->delete();
        $this->kelompok->forceFill(['kode_daftar' => 'XUHLZK', 'kode_daftar_kedaluwarsa_at' => now()->addDay()])->save();
        $this->assertStringContainsString('terdaftar sebagai koordinator', $this->kirim('xuhlzk'));
        $this->assertDatabaseCount('koordinator_was', 1);
    }

    public function test_pilihan_jenjang_dengan_nama_tanpa_angka(): void
    {
        foreach (['Kelas 1', 'caberawit kelas 1', '2'] as $teks) {
            $this->assertSame('caberawit_1', BotLaporanWa::pilihan(\App\Models\Jamaah::JENJANG, $teks));
        }
        $this->assertNull(BotLaporanWa::pilihan(\App\Models\Jamaah::JENJANG, 'Kelas 1-2'));
    }

    public function test_daftar_memeriksa_kode_kedaluwarsa_dan_nomor_duplikat(): void
    {
        $this->kelompok->forceFill(['kode_daftar' => 'UJIABC', 'kode_daftar_kedaluwarsa_at' => now()->subSecond()])->save();
        $galat = 'Kode daftar tidak dikenal atau sudah kedaluwarsa. Minta kode baru ke pengurus desa.';

        $this->assertSame($galat, $this->kirim('daftar SALAHX'));
        $this->assertSame($galat, $this->kirim('daftar UJIABC'));
        $this->assertDatabaseCount('koordinator_was', 0);

        $this->kelompok->forceFill(['kode_daftar_kedaluwarsa_at' => now()->addDay()])->save();
        $this->assertSame('✅ Nomor ini terdaftar sebagai koordinator *Kelompok Uji*. Ketik *menu* untuk mulai.',
            $this->kirim('Daftar ujiabc', ['from' => '0800-000-0001']));
        $this->assertSame(self::NOMOR, KoordinatorWa::sole()->no_hp);
        $this->assertSame('Nomor ini sudah terdaftar di *Kelompok Uji*. Ketik *menu*.', $this->kirim('daftar UJIABC'));
        $this->assertDatabaseCount('koordinator_was', 1);
        Setting::set(Setting::BOT_WA_AKTIF, '1');
        $this->assertStringContainsString('Kelompok: *Kelompok Uji*', $this->kirim('menu'));
    }

    public function test_saklar_bot_mengunci_percakapan_koordinator_sampai_diaktifkan(): void
    {
        $this->koordinator();
        Setting::where('key', Setting::BOT_WA_AKTIF)->delete();

        $this->assertSame('Kirim panduan format', $this->kirim('1'));
        Http::assertNothingSent(); // panduan dibisukan sementara

        Setting::set(Setting::BOT_WA_AKTIF, '1');
        Setting::set(Setting::PENGINGAT_NOMOR_UJI, '628000000099');
        $this->assertStringContainsString('batas lapor tgl 3', $this->kirim('1'));
        Setting::set(Setting::BATAS_LAPOR_TGL, '5');
        $this->kirim('menu');
        $this->assertStringContainsString('batas lapor tgl 5', $this->kirim('1'));
    }

    public function test_sesi_kedaluwarsa_setelah_tiga_puluh_menit_diam_dan_bisa_dibatalkan(): void
    {
        $this->koordinator();
        $this->mulaiLapor();
        $this->travel(30)->minutes();
        $this->assertStringContainsString('1. Lapor bulanan', $this->kirim('Guru'));
        $this->mulaiLapor();
        $this->travel(29)->minutes();
        $this->assertStringContainsString('[2/11] Nama guru', $this->kirim('5'));
        $this->travel(29)->minutes();
        $this->assertStringContainsString('[3/11] Berapa kali pertemuan', $this->kirim('Pengajar Uji'));
        $this->travel(30)->minutes();
        $this->assertStringContainsString('[3/11]', $this->kirim('5'));
        $this->travel(25)->hours();
        $this->assertStringContainsString('1. Lapor bulanan', $this->kirim('5'));

        $this->mulaiLapor();
        $this->assertSame('Sesi dibatalkan. Ketik *menu* untuk mulai.', $this->kirim('batal'));
        $this->assertStringContainsString('1. Lapor bulanan', $this->kirim('Pengajar Uji'));
        $this->assertDatabaseCount('laporan_bulanans', 0);
    }

    public function test_isian_bulanan_dilanjutkan_dan_menu_tidak_langsung_membuang(): void
    {
        $this->koordinator();
        $this->mulaiLapor();
        foreach (['2 sampai 3 anak', '5 anak anak'] as $salah) {
            $this->assertStringStartsWith('Belum terbaca', $this->kirim($salah));
        }
        $this->kirim('5 santri');
        $this->assertStringContainsString('Belum terbaca', $this->kirim('belum ada'));
        $tanya = $this->kirim('Guru Uji');
        $this->assertStringEndsWith($tanya, $this->kirim('menu'));
        $this->travel(29)->minutes();
        $this->kirim('rekap munaqosah');
        $this->travel(2)->minutes();
        $this->assertSame("📝 Isian *PAUD-TK* (Kelompok Uji) belum tersimpan, kita lanjutkan ya.\n\n".$tanya, $this->kirim('1'));
        foreach (['20 sampai 21', 'tidak ada'] as $salah) {
            $this->assertStringStartsWith('Belum terbaca', $this->kirim($salah));
        }
        foreach (['20 pertemuan', '4,5 orang', 'BLM ADA.', 'kosong', 'belum ada', '2 anak', '1', 'ga ada', 'tdk ada'] as $isi) {
            $ringkasan = $this->kirim($isi);
        }
        $this->assertStringContainsString('3 Pertemuan: 20', $ringkasan);
        $this->assertStringContainsString('5 Materi: -', $ringkasan);
        $this->assertStringContainsString('Laporan *PAUD-TK* BELUM TERSIMPAN', $this->kirim('menu'));
        $this->travel(20)->hours();
        $this->assertStringContainsString('tersimpan', $this->kirim('ya'));
        $this->assertDatabaseHas('laporan_bulanans', ['jumlah_santri' => 5, 'uraian' => '', 'tindak_lanjut' => '']);

        foreach (['menu', '2', '1', 'paud-tk', 'ubah 2', '.'] as $isi) {
            $hasil = $this->kirim($isi);
        }
        $this->assertStringContainsString('Guru Uji', $hasil);
        $this->assertStringContainsString('1. Lapor bulanan', $this->kirim('menu'));
    }

    public function test_menu_dua_kali_berturut_turut_baru_ganti_kelompok(): void
    {
        $this->duaKelompok();
        foreach (['menu', '2', 'laporan hasil munaqosah', '1', 'Kelas 1', '5 siswa'] as $isi) {
            $this->kirim($isi);
        }
        $this->assertStringContainsString('Isian *Kelas 1* BELUM TERSIMPAN', $this->kirim('menu'));
        $this->kirim('rekap munaqosah');
        $this->assertStringContainsString('[4/6]', $this->kirim('menu'));
        $this->assertStringStartsWith('Pilih kelompok:', $this->kirim('menu'));
        $this->assertDatabaseCount('laporan_munaqosahs', 0);
    }

    public function test_koreksi_peserta_dan_tidak_hadir_otomatis(): void
    {
        $this->koordinator();
        $this->kirim('laporan munaqosah');
        $this->kirim('1');
        $this->assertStringContainsString('Belum terbaca', $this->kirim('Kelas 1-2'));
        $this->assertStringContainsString('balas 0.', $this->kirim('Kelas 1'));
        $this->kirim('3 anak');
        $this->assertStringContainsString('balas *ubah 3*', $this->kirim('4'));
        $this->assertStringStartsWith('[3/6]', $this->kirim('ubah 3'));
        $this->kirim('8');
        $this->kirim('3');
        $this->assertStringStartsWith('[4/6]', $this->kirim('ubah 4'));
        $this->kirim('4 orang');
        $this->assertStringStartsWith('[6/6]', $this->kirim('1 murid'));
        $hasil = $this->kirim('Gak ada.');
        $this->assertStringContainsString('6 Tidak hadir 3 (otomatis)', $hasil);
        $this->assertStringContainsString('7 Catatan: -', $hasil);
        $this->assertStringContainsString("mengulang.\n\n[3/6]", $this->kirim('ubah 6'));
        $this->kirim('6');
        $this->kirim('4');
        $this->assertStringContainsString('6 Tidak hadir 1 (otomatis)', $this->kirim('1'));
        $this->assertStringContainsString('BELUM TERSIMPAN', $this->kirim('menu'));
        $this->assertStringContainsString('tersimpan', $this->kirim('ya'));
        $this->kirim('paud-tk');
        $this->assertStringContainsString("3 Peserta 0 · 4 Lulus 0 · 5 Mengulang 0 · 6 Tidak hadir 0 (otomatis)\n7 Catatan: -", $this->kirim('Tidak ada peserta'));
    }

    private function cekUbah(): void
    {
        foreach (['ubah', 'ubah N', 'n'] as $pesan) {
            $this->assertSame("Nomor isiannya belum ada 🙏\nTulis *ubah* dan nomornya, contoh: *ubah 4*.", $this->kirim($pesan));
        }
    }

    public function test_materi_dan_petunjuk_munaqosah(): void
    {
        foreach (['soal', 'kisi', 'kisi-kisi', 'KISI KISI', 'soal munaqosyah', 'materi munaqasah', 'kisi-kisi munaqosoh', 'kisi munaqosah'] as $kata) {
            $this->assertStringEndsWith('Tekan link di atas untuk membuka materinya.', $this->kirim($kata));
        }
        $this->assertStringNotContainsString('https://', $this->kirim('minta soal'));
        $this->assertSame("2. Video 29 karakter\nhttps://s.id/video29k", $this->kirim('2'));
        $this->assertStringNotContainsString('https://', $this->kirim('2', ['from' => '628111111111']));
        $this->travel(31)->minutes();
        $this->assertStringNotContainsString('https://', $this->kirim('2'));
        foreach (['munaqosah', 'lapor munaqosyah', 'lapor hasil munaqasah', 'MUNAQOSOH'] as $kata) {
            $this->assertStringEndsWith('Kalau mencari materi atau soal, ketik *materi*.', $this->kirim($kata));
        }
        $this->koordinator();
        $this->kirim('materi');
        $this->assertStringContainsString('Laporan bulan apa', $this->kirim('1'));
    }

    public function test_alias_menu_dan_lanjut_lama(): void
    {
        $this->koordinator();
        foreach (['lapor bulanan', 'revisi laporan'] as $kata) {
            $this->assertStringContainsString('Laporan bulan apa', $this->kirim($kata));
            $this->kirim('menu');
        }
        $this->assertStringContainsString('Desember 2026', $this->kirim('rekap kelompok saya'));
        foreach (['munaqosah' => 'semester 1', 'lapor munaqosah' => 'semester 2', 'lapor hasil munaqosah' => 'smt 1'] as $kata => $semester) {
            $this->kirim('batal');
            $this->assertStringContainsString('[1/6]', $this->kirim($kata));
            $this->assertStringContainsString('[2/6]', $this->kirim($semester));
        }
        cache()->put('wa:laporan:'.hash_hmac('sha256', self::NOMOR, config('app.key')), [
            'koordinator' => KoordinatorWa::sole()->id, 'langkah' => 'lanjut', 'bulan' => '2026-12',
        ], 1800);
        $this->assertStringContainsString('Pilih jenjang', $this->kirim('1'));
    }

    public function test_jenjang_lengkap_kembali_ke_menu(): void
    {
        $this->koordinator();
        $selesai = 'Semua jenjang sudah dilapor. Ketik *menu* untuk kembali.';
        foreach (array_slice(array_keys(Jamaah::JENJANG), 1) as $kode) {
            LaporanBulanan::create([
                'kelompok_id' => $this->kelompok->id, 'jenjang' => $kode, 'bulan' => '2026-12-01',
                'tahun_pelajaran' => '2026/2027', 'guru_nama' => 'Guru', 'jumlah_santri' => 8,
                'pertemuan_terlaksana' => 3, 'rata_hadir' => 7, 'kendala' => LaporanBulanan::KENDALA[0],
                'uraian' => '', 'tindak_lanjut' => '',
            ]);
        }
        foreach (['1', '1', '1', '12', 'Guru Uji', '4', '10', '85', '-', '9', '7', '3', '-', 'Evaluasi'] as $pesan) {
            $this->kirim($pesan);
        }
        $this->assertStringEndsWith($selesai, $this->kirim('ya'));
        $this->assertStringContainsString('[1/6]', $this->kirim('4'));
        $this->kirim('semester 2');
        foreach (range(1, 7) as $angka) {
            $this->assertStringContainsString('[3/6]', $this->kirim((string) $angka));
            foreach (['0', 'ya'] as $pesan) {
                $hasil = $this->kirim($pesan);
            }
        }
        $this->assertStringEndsWith($selesai, $hasil);
        $this->assertStringContainsString('Laporan bulan apa', $this->kirim('1'));
    }

    public function test_rekap_tanpa_data_jenjang_tidak_menulis_nol_dari_nol(): void
    {
        $this->koordinator();
        $this->kirim('menu');
        $kosong = $this->kirim('3');
        $this->assertStringNotContainsString('0 dari 0', $kosong);
        $this->assertStringContainsString('Belum ada laporan bulan', $kosong);
        $this->assertStringEndsWith('Balas *1* untuk mulai lapor.', $kosong);
        $this->assertStringContainsString('Laporan bulan apa?', $this->kirim('1'));
    }

    public function test_merasa_sudah_lapor_dijawab_dengan_keadaan_dua_laporan(): void
    {
        $this->koordinator();
        foreach (array_keys(LaporanMunaqosah::JENJANG) as $jenjang) {
            LaporanMunaqosah::create(['kelompok_id' => $this->kelompok->id, 'tahun_pelajaran' => '2026/2027', 'semester' => 1, 'jenjang' => $jenjang,
                'peserta' => 1, 'lulus' => 1, 'mengulang' => 0, 'tidak_hadir' => 0]);
        }
        $harapan = "📋 *Kelompok Uji*\n✅ Hasil munaqosah: sudah lengkap\n❌ Laporan bulanan Desember 2026: belum masuk\n\n"
            ."Laporan bulanan dan hasil munaqosah dilaporkan terpisah 🙏\n\nBalas *1* untuk mengisi laporan bulanan.";
        $this->assertSame($harapan, $this->kirim('La Niki pak udah laporan'));
        $this->kirim('1');
        $this->kirim('1'); // sedang memilih jenjang
        $this->assertSame($harapan, $this->kirim('Laporan sampun masuk pak'));
        $this->assertStringContainsString('Laporan bulan apa?', $this->kirim('1'));

        // Di tengah isian kalimat yang sama adalah jawaban.
        $this->kirim('1');
        $this->kirim('1');
        $this->kirim('3');
        $this->assertStringContainsString('[3/11]', $this->kirim('Bu Sudah Laporan'));

        $this->assertStringContainsString('BELUM TERSIMPAN', $this->kirim('menu'));
        $this->kirim('menu');
        LaporanBulanan::create([
            'kelompok_id' => $this->kelompok->id, 'jenjang' => 'paud_tk', 'bulan' => '2026-12-01',
            'tahun_pelajaran' => '2026/2027', 'guru_nama' => 'Guru', 'jumlah_santri' => 8,
            'pertemuan_terlaksana' => 3, 'rata_hadir' => 7, 'kendala' => LaporanBulanan::KENDALA[0],
            'uraian' => '', 'tindak_lanjut' => '',
        ]);
        $this->assertStringContainsString('masuk 1 jenjang, belum Kelas 1,', $this->kirim('sudah lapor'));
        LaporanMunaqosah::query()->update(['peserta' => 0, 'lulus' => 0]);
        $this->assertStringEndsWith('Terima kasih 🙏 Ketik *menu* untuk pilihan lain.', $this->kirim('sudah lapor'));
        LaporanMunaqosah::where('jenjang', 'paud_tk')->delete();
        $this->assertStringEndsWith('Balas *4* untuk mengisi hasil munaqosah.', $this->kirim('sudah dilaporkan pak'));
        $this->assertStringContainsString('[1/6]', $this->kirim('4'));
        $this->kirim('batal');
        $this->assertStringStartsWith('Assalamualaikum', $this->kirim('belum lapor'));

        $this->travelTo(Carbon::parse('2027-03-02 01:00:00', 'UTC'));
        $this->assertSame("📋 *Kelompok Uji*\n❌ Laporan bulanan Februari 2027: belum masuk\n\nBalas *1* untuk mengisi laporan bulanan.", $this->kirim('sudah lapor'));
    }

    /** Percakapan nyata 1 Jan 2027: 14 pesan untuk satu kelas yang tidak ada santrinya. */
    public function test_kelas_tanpa_santri_cukup_nol_lalu_ya(): void
    {
        $this->koordinator();
        $this->kirim('1');
        $this->assertStringContainsString("Kelas tanpa santri boleh dilewati.\nPilih jenjang", $this->kirim('1'));
        $this->kirim('3');
        $ringkasan = "📝 *Periksa dulu*\nKelompok Uji · Caberawit Kelas 2 · Desember 2026\n*Belum ada santri.*\n\nSalah ketik? Balas *ubah 1*.\n\nBalas *ya* untuk menyimpan.";
        $this->assertSame($ringkasan, $this->kirim('Tidak ada'));
        $this->assertStringContainsString('Balas *ya* atau *ubah 1*.', $this->kirim('tidak'));
        $this->assertStringStartsWith('[1/11]', $this->kirim('ubah 1'));
        $this->assertStringStartsWith('[2/11]', $this->kirim('4')); // ternyata ada santri: lanjut bertanya
        $this->assertStringContainsString('BELUM TERSIMPAN', $this->kirim('menu'));
        $this->kirim('menu');
        foreach (['1', '1', '3'] as $pesan) {
            $this->kirim($pesan);
        }
        $this->assertSame($ringkasan, $this->kirim('belum ada santri'));
        $this->assertStringEndsWith("Kelas tanpa santri boleh dilewati.\nBalas angkanya untuk lanjut, atau *menu*.", $this->kirim('ya'));
        $this->assertDatabaseHas('laporan_bulanans', [
            'jenjang' => 'caberawit_2', 'jumlah_santri' => 0, 'guru_nama' => '-', 'pertemuan_terlaksana' => 0,
            'persen_materi' => null, 'kendala' => LaporanBulanan::KENDALA[0], 'uraian' => 'Belum ada santri',
        ]);

        // Revisi: kosong menjadi ada santri = sisanya ditanyakan; ada menjadi kosong = angka lama dibuang.
        foreach (['menu', '2', '1', '3', 'ubah 1', '4'] as $pesan) {
            $hasil = $this->kirim($pesan);
        }
        $this->assertSame('[2/11] Nama guru/pengajar *Caberawit Kelas 2*?', $hasil);
        foreach (['Pengajar Uji', '4', '3', '90', '80', '4', '2', '1', '-', '-', 'ya'] as $pesan) {
            $this->kirim($pesan);
        }
        $this->assertDatabaseHas('laporan_bulanans', ['jenjang' => 'caberawit_2', 'jumlah_santri' => 4, 'guru_nama' => 'Pengajar Uji']);
        foreach (['menu', '2', '1', '3', 'ubah 1', '0', 'ya'] as $pesan) {
            $this->kirim($pesan);
        }
        $this->assertDatabaseHas('laporan_bulanans', ['jumlah_santri' => 0, 'nilai_rata' => null, 'jumlah_tuntas' => null, 'lulus_munaqosah' => null]);
        $this->assertDatabaseCount('laporan_bulanans', 1);
    }

    public function test_sesi_urutan_lama_menanyakan_jumlah_santri_yang_belum_terisi(): void
    {
        $this->koordinator();
        $this->mulaiLapor();
        $kunci = 'wa:laporan:'.hash_hmac('sha256', self::NOMOR, config('app.key'));
        $sesi = cache()->get($kunci);
        cache()->put($kunci, ['nomor' => 2, 'data' => ['guru_nama' => 'Pengajar Uji'], 'berubah' => true] + $sesi, 1800);
        $this->assertStringStartsWith('[1/11] Jumlah santri', $this->kirim('5'));
        $this->assertStringStartsWith('[2/11]', $this->kirim('5'));
    }

    public function test_guru_dan_pertemuan_kelas_sebelumnya_cukup_titik(): void
    {
        $this->koordinator();
        $this->mulaiLapor();
        $tanya = $this->kirim('5');
        $this->assertStringNotContainsString('titik', $tanya);
        $this->assertStringContainsString('Isi nama guru.', $this->kirim('.'));
        $this->kirim('Nia');
        $galat = $this->kirim('100');
        $this->assertStringContainsString('angka 0 sampai 31. Hitung pertemuan bulan Desember 2026 saja, bukan satu semester.', $galat);
        foreach (['24', '4', '90', '80', '4', '2', '1', '-', '-', 'ya', 'menu', '1', '1', '2'] as $pesan) {
            $this->kirim($pesan);
        }
        $this->assertStringEndsWith('(balas titik *.* bila sama: Nia)', $this->kirim('3'));
        $this->assertStringEndsWith('(balas titik *.* bila sama: 24)', $this->kirim('.'));
        $this->assertStringNotContainsString('titik', $this->kirim('.'));
        $this->assertStringContainsString('Belum terbaca', $this->kirim('.'));
        foreach (['3', '90', '80', '3', '2', '1', '-', '-', 'ya'] as $pesan) {
            $this->kirim($pesan);
        }
        $this->assertDatabaseHas('laporan_bulanans', ['jenjang' => 'caberawit_1', 'guru_nama' => 'Nia', 'pertemuan_terlaksana' => 24]);

        LaporanBulanan::query()->update(['pertemuan_terlaksana' => 100]);
        $this->kirim('3');
        $this->kirim('3');
        $this->assertSame('[3/11] Berapa kali pertemuan *Caberawit Kelas 2* selama bulan Desember 2026 saja?', $this->kirim('.'));
    }
}
