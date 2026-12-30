<?php

namespace Tests\Feature;

use App\Models\Daerah;
use App\Models\Desa;
use App\Models\Kelompok;
use App\Models\LaporanBulanan;
use App\Models\LaporanMunaqosah;
use App\Models\Setting;
use App\Models\User;
use App\Support\BotAdminWa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class BotAdminWaTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'secret-bot-test';
    private const NOMOR = '628000000001';

    private Kelompok $kelompok;
    private int $idPesan = 0;
    private bool $terimaDokumen = true;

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
        Http::fake(['https://wa.example.test/api/send' => fn ($request) => Http::response([
            'success' => $request['type'] !== 'document' || $this->terimaDokumen,
        ])]);
        Setting::set(Setting::BOT_WA_AKTIF, '1');

        $daerah = Daerah::create(['nama' => 'Daerah Uji']);
        Setting::set(Setting::WA_ADMIN, json_encode([self::NOMOR => $daerah->id]));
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

    public function test_rekap_hanya_daerah_admin_dan_periode_berjalan(): void
    {
        $lain = Daerah::create(['nama' => 'Lain']);
        foreach ([[$lain->id, 'Luar'], [$this->kelompok->desa->daerah_id, 'PUTRA'], [$this->kelompok->desa->daerah_id, 'PUTRI']] as [$id, $nama]) {
            $desa = Desa::create(['daerah_id' => $id, 'nama' => $nama]);
            Kelompok::create(['desa_id' => $desa->id, 'nama' => 'Rahasia '.$nama]);
        }
        $kedua = Kelompok::create(['desa_id' => $this->kelompok->desa_id, 'nama' => 'Mawar']);
        Kelompok::create(['desa_id' => $this->kelompok->desa_id, 'nama' => 'Melati']);
        foreach (['paud_tk', 'caberawit_1'] as $kode) {
            LaporanBulanan::create([
                'kelompok_id' => $kedua->id, 'jenjang' => $kode, 'bulan' => '2027-01-01',
                'tahun_pelajaran' => '2026/2027', 'guru_nama' => 'Guru', 'jumlah_santri' => 8,
                'pertemuan_terlaksana' => 3, 'rata_hadir' => 7, 'kendala' => LaporanBulanan::KENDALA[0],
                'uraian' => '', 'tindak_lanjut' => '',
            ]);
        }
        $this->assertSame("📊 *Laporan bulanan · Desember 2026*\nSudah lapor: 0 dari 3 kelompok\n\n"
            ."*Desa Uji 0/3*\n❌ Kelompok Uji, Mawar, Melati\n\nKetik *menu* untuk kembali.", $this->kirim('lalu'));
        $this->kirim('materi');
        $this->assertSame("📊 *Laporan bulanan · Januari 2027*\nSudah lapor: 1 dari 3 kelompok\n\n"
            ."*Desa Uji 1/3*\n✅ Mawar\n❌ Kelompok Uji, Melati\n\nBalas *lalu* untuk bulan lalu, atau *menu*.", $this->kirim('1'));

        $this->travelTo(Carbon::parse('2027-01-31 18:00:00', 'UTC')); // 1 Februari WIB = semester 2
        foreach (array_keys(LaporanMunaqosah::JENJANG) as $kode) {
            foreach ([$this->kelompok, $kedua] as $k) {
                LaporanMunaqosah::create([
                    'kelompok_id' => $k->id, 'tahun_pelajaran' => '2026/2027', 'jenjang' => $kode,
                    'semester' => $k === $kedua && $kode !== 'paud_tk' ? 1 : 2,
                    'peserta' => 5, 'lulus' => 3, 'mengulang' => 1, 'tidak_hadir' => 1,
                ]);
            }
        }
        $this->assertSame("📊 *Munaqosah · Semester 2*\nLengkap 1 · sebagian 1 · belum 1 (dari 3 kelompok)\n"
            ."Peserta 40 · lulus 24 · mengulang 8 · tidak hadir 8\n\n*Desa Uji 2/3*\n"
            ."✅ Kelompok Uji (7/7)\n🟡 Mawar (1/7)\n❌ Melati\n\nRincian ada di web: Kurikulum > Munaqosah.\nBalas *semester 1* untuk semester 1, atau *menu*.", $this->kirim('2'));
    }

    public function test_munaqosah_hanya_mengirim_pdf(): void
    {
        $this->travelTo(Carbon::parse('2027-01-31 18:00:00', 'UTC')); // 1 Februari WIB = semester 2
        $this->kirim('2');

        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['target'] === self::NOMOR
            && $request['type'] === 'document' && ! isset($request['message'])
            && $request['mimetype'] === 'application/pdf'
            && $request['filename'] === 'rekap-munaqosah-semester-2-0100.pdf'
            && str_starts_with(base64_decode($request['base64'], true), '%PDF')
            && $request['caption'] === "📊 *Munaqosah · Semester 2*\nLengkap 0 · sebagian 0 · belum 1 (dari 1 kelompok)\n"
                ."Peserta 0 · lulus 0 · mengulang 0 · tidak hadir 0\n\nBalas *semester 1* untuk semester 1, atau *menu*.");
    }

    public function test_dokumen_ditolak_mengirim_teks_rekap(): void
    {
        $this->terimaDokumen = false;
        $teks = $this->kirim('semester 1');

        $this->assertStringContainsString("❌ Kelompok Uji", $teks);
        Http::assertSentCount(2);
        Http::assertSentInOrder([
            fn ($request) => $request['type'] === 'document',
            fn ($request) => $request['type'] === 'text' && $request['target'] === self::NOMOR && $request['message'] === $teks,
        ]);
    }

    public function test_laporan_bulanan_tetap_teks(): void
    {
        $teks = $this->kirim('1');
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['type'] === 'text' && $request['message'] === $teks);
    }

    public function test_nama_dan_catatan_di_pdf_di_escape(): void
    {
        $this->travelTo(Carbon::parse('2027-01-31 18:00:00', 'UTC')); // 1 Februari WIB = semester 2
        $this->kelompok->update(['nama' => '<b>Melati</b>']);
        LaporanMunaqosah::create([
            'kelompok_id' => $this->kelompok->id, 'tahun_pelajaran' => '2026/2027', 'semester' => 2,
            'jenjang' => 'paud_tk', 'peserta' => 1, 'lulus' => 1, 'mengulang' => 0, 'tidak_hadir' => 0,
            'catatan' => "<b>Uji</b>\nLanjut",
        ]);
        $bot = app(BotAdminWa::class);
        $bot->balas(self::NOMOR, 'rekap munaqosah', false);
        $html = view('pdf.rekap-munaqosah', ['rekap' => $bot->pdf['rekap'], 'dibuat' => ''])->render();

        $this->assertStringContainsString('&lt;b&gt;Melati&lt;/b&gt;', $html);
        $this->assertStringContainsString("&lt;b&gt;Uji&lt;/b&gt;<br />\nLanjut", $html);
    }

    public function test_jumlah_query_tetap(): void
    {
        $bot = app(BotAdminWa::class);
        DB::enableQueryLog();
        foreach (['1', '2'] as $angka) {
            DB::flushQueryLog();
            $bot->balas(self::NOMOR, $angka, false);
            $jumlah = count(DB::getQueryLog());
            Kelompok::create(['desa_id' => $this->kelompok->desa_id, 'nama' => 'Tambahan '.$angka]);
            DB::flushQueryLog();
            $bot->balas(self::NOMOR, $angka, false);
            $this->assertCount($jumlah, DB::getQueryLog());
        }
    }

    public function test_menu_admin_dan_peran_rangkap(): void
    {
        $this->assertStringEndsWith('Balas angka 1 atau 2.', $this->kirim('halo'));
        $this->kelompok->forceFill(['kode_daftar' => 'AB23CD'])->save();
        $this->kirim('daftar AB23CD');
        $this->assertStringContainsString('Laporan bulan apa', $this->kirim('1'));
        foreach (['rekap laporan', 'rekap bulanan', 'rekap laporan bulanan'] as $kata) {
            $this->assertStringContainsString('Sudah lapor:', $this->kirim($kata));
        }
        $this->assertStringContainsString('Munaqosah · Semester', $this->kirim('rekap munaqosah'));
        $this->assertStringContainsString('Pilih jenjang', $this->kirim('2'));
    }

    public function test_akses_ditolak_dan_pengaturan_tersembunyi(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin'));
        $this->actingAs($user)->getJson('/api/settings')->assertOk()->assertJsonMissingPath('data.wa_admin');
        $this->putJson('/api/settings/wa_admin', ['value' => '{}'])->assertNotFound();
        $this->assertStringNotContainsString('Sudah lapor:', $this->kirim('rekap laporan', ['from' => '628111111111']));
        Setting::set(Setting::BOT_WA_AKTIF, '0');
        $this->assertStringNotContainsString('Sudah lapor:', $this->kirim('1'));
        Setting::set(Setting::BOT_WA_AKTIF, '1');
        foreach (['{', '{}', '[]'] as $json) {
            Setting::set(Setting::WA_ADMIN, $json);
            $this->assertStringNotContainsString('Sudah lapor:', $this->kirim('1'));
        }
    }

    public function test_admin_memilih_semester_munaqosah(): void
    {
        // Laporan semester 1 terlambat masuk: Januari tetap semester 1, semester 2 mulai 1 Februari WIB.
        $tp = \App\Support\RekapMunaqosah::berjalan()['tahun_pelajaran'];
        LaporanMunaqosah::create(['kelompok_id' => $this->kelompok->id, 'tahun_pelajaran' => $tp, 'semester' => 1,
            'jenjang' => 'paud_tk', 'peserta' => 7, 'lulus' => 2, 'mengulang' => 5, 'tidak_hadir' => 0]);

        $this->assertStringContainsString('Semester 1*', $this->kirim('rekap munaqosah'));
        $this->travelTo(Carbon::parse('2027-01-31 16:59:00', 'UTC'));
        $this->assertStringContainsString('Semester 1*', $this->kirim('rekap munaqosah'));
        $this->travelTo(Carbon::parse('2027-01-31 18:00:00', 'UTC')); // 1 Februari WIB = semester 2
        $kini = $this->kirim('rekap munaqosah');
        $this->assertStringContainsString('Semester 2*', $kini);
        $this->assertStringContainsString('Peserta 0', $kini);
        $this->assertStringEndsWith('Balas *semester 1* untuk semester 1, atau *menu*.', $kini);

        $lalu = $this->kirim('Semester 1');
        $this->assertStringContainsString('Semester 1*', $lalu);
        $this->assertStringContainsString('Peserta 7 · lulus 2 · mengulang 5', $lalu);
        $this->assertStringEndsWith('Balas *semester 2* untuk semester 2, atau *menu*.', $lalu);

        $this->travelTo(Carbon::parse('2026-12-23 10:00:00', 'UTC'));
        $this->assertStringEndsWith('Kurikulum > Munaqosah.', $this->kirim('2'));
    }
}
