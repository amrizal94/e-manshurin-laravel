<?php

namespace Tests\Feature;

use App\Models\Daerah;
use App\Models\Desa;
use App\Models\Jamaah;
use App\Models\Kelompok;
use App\Models\LaporanBulanan;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\PendingCommand;
use Tests\TestCase;

/** monev:kirim: Google palsu lewat Http::fake, tidak ada panggilan sungguhan. */
class KirimMonevTest extends TestCase
{
    use RefreshDatabase;

    private Desa $desa;

    private Kelompok $sadon;

    /** Isi A8:S300 yang dijawab batchGet (semua tab). */
    private array $isi = [];

    /** Bila diisi: callable(string $tab): ?PromiseInterface|Response, null = jawab biasa. */
    private $jawabBaca = null;

    private int $statusTulis = 200;

    private string $badanTulis = '{"totalUpdatedCells":15}';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-08-02 18:30:00', 'UTC'));
        config(['services.monev.sheet_id' => 'SID']);
        Cache::put('monev.google_token', 'tok', 86400 * 30); // lama: tes memajukan waktu berhari-hari

        $daerah = Daerah::create(['nama' => 'Kediri Selatan 1']);
        $this->desa = Desa::create(['daerah_id' => $daerah->id, 'nama' => 'Kresek Selatan']);
        $this->sadon = Kelompok::create(['desa_id' => $this->desa->id, 'nama' => 'Sadon']);

        Http::fake([
            'sheets.googleapis.com/*values:batchGet*' => function (Request $r) {
                if ($this->jawabBaca !== null && ($j = ($this->jawabBaca)($this->tabDari($r))) !== null) {
                    return $j;
                }

                return Http::response(['valueRanges' => [['values' => $this->isi]]]);
            },
            'sheets.googleapis.com/*values:batchUpdate' => fn () => Http::response($this->badanTulis, $this->statusTulis),
        ]);
    }

    private function tabDari(Request $r): string
    {
        preg_match("/ranges='(.+)'!/", urldecode($r->url()), $m);

        return $m[1];
    }

    private function laporan(array $ubah = [], ?Kelompok $kelompok = null): LaporanBulanan
    {
        return LaporanBulanan::create(array_merge([
            'kelompok_id' => ($kelompok ?? $this->sadon)->id, 'jenjang' => 'caberawit_3', 'bulan' => '2026-07-01',
            'tahun_pelajaran' => '2026/2027', 'guru_nama' => 'Ust. Ahmad', 'jumlah_santri' => 20,
            'pertemuan_terlaksana' => 8, 'rata_hadir' => 17.5, 'persen_materi' => 86, 'nilai_rata' => 78,
            'jumlah_tuntas' => 16, 'kendala' => 'Waktu KBM terbatas', 'uraian' => 'KBM 2x sepekan',
            'tindak_lanjut' => 'Tambah hari Ahad',
        ], $ubah));
    }

    /** Baris tab milik laporan() bawaan; kunci di B, C, F, guru di G. */
    private function barisLaporan(array $ubah = []): array
    {
        return array_replace(['03/08/2026', 'Juli', '2026/2027', 'Wonokasian', 'Sadon',
            Jamaah::JENJANG['caberawit_3'], 'Ust. Ahmad'], $ubah);
    }

    /** Isi tab: $n baris pertama terisi 'x', lalu $tambahan (urut) tepat sesudahnya. */
    private function isiTab(int $n, array $tambahan = []): array
    {
        return array_merge(array_fill(0, $n, ['x']), $tambahan);
    }

    private function kirim(): PendingCommand
    {
        return $this->artisan('monev:kirim');
    }

    private function permintaan(string $jenis)
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), $jenis))->map(fn ($p) => $p[0])->values();
    }

    private function rentangTulis(int $i = 0): array
    {
        return array_column($this->permintaan('batchUpdate')[$i]->data()['data'], 'range');
    }

    public function test_laporan_baru_terkirim_ke_baris_kosong_pertama(): void
    {
        $l = $this->laporan();
        $sebelum = $l->fresh()->updated_at->toDateTimeString();
        $this->travel(3)->days();
        $this->isi = $this->isiTab(3); // A8-A10 terisi

        $this->kirim()->expectsOutput('terkirim 1, gagal 0')->assertExitCode(0);

        $this->assertCount(1, $this->permintaan('batchUpdate'));
        $this->assertSame("'Kel. Sadon'!A11:C11", $this->rentangTulis()[0]);
        $l = $l->fresh();
        $this->assertSame(11, $l->sheet_baris);
        $this->assertNull($l->sheet_galat);
        $this->assertSame($sebelum, $l->updated_at->toDateTimeString());
        $this->assertSame($sebelum, $l->sheet_kirim_at->toDateTimeString());
    }

    public function test_dua_kali_tanpa_perubahan_putaran_kedua_nol_http(): void
    {
        $this->laporan();
        $this->kirim()->expectsOutput('terkirim 1, gagal 0')->assertExitCode(0);
        $setelahPertama = Http::recorded()->count();
        $this->assertGreaterThan(0, $setelahPertama);

        $this->travel(1)->minutes();
        $this->kirim()->expectsOutput('terkirim 0, gagal 0')->assertExitCode(0);

        $this->assertSame($setelahPertama, Http::recorded()->count());
    }

    public function test_laporan_diubah_menulis_ulang_di_baris_tersimpan_walau_guru_beda(): void
    {
        $l = $this->laporan();
        $this->isi = $this->isiTab(3);
        $this->kirim()->assertExitCode(0);
        $this->assertSame(11, $l->fresh()->sheet_baris);

        $this->travel(1)->hours();
        $l->fresh()->update(['guru_nama' => 'Ust. Baru']);
        // baris 11 sudah berisi laporan ini, tetapi dengan nama guru yang lama
        $this->isi = $this->isiTab(3, [$this->barisLaporan(['6' => 'Ust. Lama'])]);
        $this->kirim()->expectsOutput('terkirim 1, gagal 0')->assertExitCode(0);

        $this->assertCount(2, $this->permintaan('batchUpdate'));
        $this->assertSame("'Kel. Sadon'!A11:C11", $this->rentangTulis(1)[0]);
        $l = $l->fresh();
        $this->assertSame(11, $l->sheet_baris);
        $this->assertSame($l->updated_at->toDateTimeString(), $l->sheet_kirim_at->toDateTimeString());
    }

    public function test_baris_tersimpan_milik_laporan_lain_cari_ulang_barisnya(): void
    {
        $l = $this->laporan(['sheet_baris' => 11]);
        // baris 11 kini laporan bulan lain; laporan ini bergeser ke baris 14
        $this->isi = $this->isiTab(3, [$this->barisLaporan([1 => 'Juni']), ['x'], ['x'], $this->barisLaporan()]);

        $this->kirim()->expectsOutput('terkirim 1, gagal 0')->assertExitCode(0);

        $this->assertSame("'Kel. Sadon'!A14:C14", $this->rentangTulis()[0]);
        $this->assertSame(14, $l->fresh()->sheet_baris);
    }

    public function test_kunci_tak_ada_di_mana_pun_pakai_baris_kosong_pertama(): void
    {
        $l = $this->laporan(['sheet_baris' => 11]);
        $this->isi = $this->isiTab(3, [$this->barisLaporan([1 => 'Juni'])]); // baris 11 = laporan lain, 12 kosong

        $this->kirim()->assertExitCode(0);

        $this->assertSame("'Kel. Sadon'!A12:C12", $this->rentangTulis()[0]);
        $this->assertSame(12, $l->fresh()->sheet_baris);
    }

    public function test_gagal_tulis_menyimpan_galat_lalu_terkirim_di_percobaan_berikutnya(): void
    {
        $l = $this->laporan();
        $sebelum = $l->fresh()->updated_at->toDateTimeString();
        $this->travel(1)->minutes();
        $this->statusTulis = 500;
        $this->badanTulis = '{"error":{"message":"boom"}}';

        $this->kirim()->expectsOutput('terkirim 0, gagal 1')->assertExitCode(0);

        $g = $l->fresh();
        $this->assertNotNull($g);
        $this->assertNotEmpty($g->sheet_galat);
        $this->assertLessThanOrEqual(500, mb_strlen($g->sheet_galat));
        $this->assertNull($g->sheet_kirim_at);
        $this->assertSame($sebelum, $g->updated_at->toDateTimeString());

        $this->statusTulis = 200;
        $this->badanTulis = '{"totalUpdatedCells":15}';
        $this->travel(1)->minutes();
        $this->kirim()->expectsOutput('terkirim 1, gagal 0')->assertExitCode(0);

        $g = $l->fresh();
        $this->assertNull($g->sheet_galat);
        $this->assertSame($sebelum, $g->sheet_kirim_at->toDateTimeString());
        $this->assertSame($sebelum, $g->updated_at->toDateTimeString());
    }

    /** Galat sambungan memuat URL berisi ID spreadsheet; sheet_galat tampil di web akun kelompok, jadi ID-nya dibuang. */
    public function test_galat_sambungan_disimpan_tanpa_id_spreadsheet(): void
    {
        config(['services.monev.sheet_id' => '1AbcRahasiaSheet']);
        $l = $this->laporan();
        $url = 'https://sheets.googleapis.com/v4/spreadsheets/1AbcRahasiaSheet/values:batchGet';
        $this->jawabBaca = fn () => Create::rejectionFor(new ConnectException(
            "cURL error 28: Operation timed out for {$url}", new \GuzzleHttp\Psr7\Request('GET', $url)));

        $this->kirim()->expectsOutput('terkirim 0, gagal 1')->assertExitCode(0);

        $this->assertSame('cURL error 28: Operation timed out for https://sheets.googleapis.com/v4/spreadsheets/…/values:batchGet',
            $l->fresh()->sheet_galat);
    }

    public function test_sheet_id_kosong_menyimpan_galat_tanpa_http(): void
    {
        $l = $this->laporan();
        config(['services.monev.sheet_id' => '']);

        $this->kirim()->expectsOutput('terkirim 0, gagal 1')->assertExitCode(0);

        $this->assertSame('MONEV_SHEET_ID kosong', $l->fresh()->sheet_galat);
        $this->assertSame(0, Http::recorded()->count());
    }

    public function test_tab_tidak_ada_galat_persis_dan_tidak_menulis(): void
    {
        $l = $this->laporan();
        $this->jawabBaca = fn () => Http::response(['error' => [
            'code' => 400, 'message' => "Unable to parse range: 'Kel. Sadon'!A8:S300", 'status' => 'INVALID_ARGUMENT',
        ]], 400);

        $this->kirim()->expectsOutput('terkirim 0, gagal 1')->assertExitCode(0);

        $g = $l->fresh();
        $this->assertSame('tab Kel. Sadon tidak ada', $g->sheet_galat);
        $this->assertNull($g->sheet_kirim_at);
        $this->assertCount(0, $this->permintaan('batchUpdate'));
    }

    public function test_400_dengan_pesan_lain_bukan_tab_tidak_ada(): void
    {
        $l = $this->laporan();
        $this->jawabBaca = fn () => Http::response(['error' => ['code' => 400, 'message' => 'Quota habis']], 400);

        $this->kirim()->expectsOutput('terkirim 0, gagal 1')->assertExitCode(0);

        $galat = $l->fresh()->sheet_galat;
        $this->assertNotEmpty($galat);
        $this->assertStringContainsString('400', $galat);
        $this->assertNotSame('tab Kel. Sadon tidak ada', $galat);
        $this->assertCount(0, $this->permintaan('batchUpdate'));
    }

    public function test_500_berisi_teks_unable_to_parse_range_bukan_tab_tidak_ada(): void
    {
        $l = $this->laporan();
        $this->jawabBaca = fn () => Http::response(['error' => ['message' => 'Unable to parse range']], 500);

        $this->kirim()->expectsOutput('terkirim 0, gagal 1')->assertExitCode(0);

        $galat = $l->fresh()->sheet_galat;
        $this->assertNotEmpty($galat);
        $this->assertNotSame('tab Kel. Sadon tidak ada', $galat);
    }

    public function test_tab_penuh(): void
    {
        $l = $this->laporan();
        $this->isi = array_fill(0, 293, ['x']); // baris 8..300

        $this->kirim()->expectsOutput('terkirim 0, gagal 1')->assertExitCode(0);

        $g = $l->fresh();
        $this->assertSame('tab Kel. Sadon penuh (baris 8–300)', $g->sheet_galat);
        $this->assertNull($g->sheet_kirim_at);
        $this->assertCount(0, $this->permintaan('batchUpdate'));
    }

    public function test_satu_kelompok_gagal_tidak_menghentikan_yang_lain(): void
    {
        $mangurejo = Kelompok::create(['desa_id' => $this->desa->id, 'nama' => 'Mangurejo Barat']);
        $pertama = $this->laporan(); // Sadon, id lebih kecil: diproses lebih dulu
        $kedua = $this->laporan([], $mangurejo);
        $this->assertLessThan($kedua->id, $pertama->id);
        $this->jawabBaca = fn (string $tab) => $tab === 'Kel. Sadon'
            ? Http::response(['error' => ['code' => 400, 'message' => 'Unable to parse range: x']], 400)
            : null;

        $this->kirim()->expectsOutput('terkirim 1, gagal 1')->assertExitCode(0);

        $this->assertSame('tab Kel. Sadon tidak ada', $pertama->fresh()->sheet_galat);
        $this->assertNull($pertama->fresh()->sheet_kirim_at);
        $this->assertNotNull($kedua->fresh()->sheet_kirim_at);
        $this->assertNull($kedua->fresh()->sheet_galat);

        $baca = $this->permintaan('batchGet')->map(fn ($r) => $this->tabDari($r))->all();
        $this->assertSame(['Kel. Sadon', 'Kel. Mangurejo Barat'], $baca);
        $this->assertCount(1, $this->permintaan('batchUpdate'));
        $this->assertSame("'Kel. Mangurejo Barat'!A8:C8", $this->rentangTulis()[0]);
    }

    public function test_batas_sheet_kirim_at_sama_dengan_updated_at_dilewati(): void
    {
        $jenjang = ['caberawit_1', 'caberawit_2', 'caberawit_3', 'caberawit_4', 'caberawit_5'];
        // 1 terkirim (sama persis), 2 satu detik lebih lama (diproses), 3 belum pernah, 4 terkirim, 5 lebih lama
        $l = array_map(fn ($j) => $this->laporan(['jenjang' => $j]), $jenjang);
        $this->travel(1)->hours();
        $tetapkan = function (LaporanBulanan $x, int $geser) {
            $x = $x->fresh();
            $kirim = $x->updated_at->copy()->subSeconds($geser);
            $x->timestamps = false; // updated_at harus tetap, itu yang dibandingkan
            $x->forceFill(['sheet_kirim_at' => $kirim])->saveQuietly();
        };
        $tetapkan($l[0], 0);
        $tetapkan($l[1], 1);
        $tetapkan($l[3], 0);
        $tetapkan($l[4], 1);

        $this->kirim()->expectsOutput('terkirim 3, gagal 0')->assertExitCode(0);

        $this->assertCount(3, $this->permintaan('batchGet'));
        $label = fn (int $i) => "'".Jamaah::JENJANG[$jenjang[$i]];
        $ditulis = $this->permintaan('batchUpdate')->map(fn ($r) => $r->data()['data'][1]['values'][0][0])->all();
        $this->assertSame([$label(1), $label(2), $label(4)], $ditulis);
        // yang sudah terkirim tidak disentuh
        $this->assertNull($l[0]->fresh()->sheet_baris);
        $this->assertNull($l[3]->fresh()->sheet_baris);
    }

    public function test_dijadwalkan_tiap_menit_tanpa_tumpang_tindih(): void
    {
        $acara = collect(app(Schedule::class)->events())
            ->first(fn ($e) => preg_match('/\smonev:kirim$/', $e->command) === 1);

        $this->assertNotNull($acara, 'monev:kirim tidak terjadwal');
        $this->assertSame('* * * * *', $acara->expression);
        $this->assertTrue($acara->withoutOverlapping);
        $this->assertSame(10, $acara->expiresAt); // bawaan 1440: putaran mati menahan kiriman seharian
    }

    public function test_satu_putaran_paling_banyak_25_laporan_dan_yang_pernah_gagal_di_belakang(): void
    {
        // 25 laporan gagal lama (id kecil) lalu 1 laporan baru: yang baru tetap terkirim di putaran ini.
        foreach (range(1, 25) as $i) {
            $this->laporan(['bulan' => Carbon::parse('2024-01-01')->addMonths($i)->toDateString(), 'sheet_galat' => 'galat lama']);
        }
        $baru = $this->laporan();

        $this->kirim()->expectsOutput('terkirim 25, gagal 0')->assertExitCode(0);

        $this->assertCount(25, $this->permintaan('batchGet'));
        $this->assertNotNull($baru->fresh()->sheet_kirim_at);
        $this->assertSame(1, LaporanBulanan::whereNull('sheet_kirim_at')->count());
    }
}
