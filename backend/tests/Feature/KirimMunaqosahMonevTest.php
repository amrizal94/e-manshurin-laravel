<?php

namespace Tests\Feature;

use App\Models\Daerah;
use App\Models\Desa;
use App\Models\Kelompok;
use App\Models\LaporanMunaqosah;
use App\Support\SheetsMonev;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class KirimMunaqosahMonevTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://sheets.googleapis.com/v4/spreadsheets/SID';

    private Kelompok $sadon;

    private array $tab = [
        ['properties' => ['sheetId' => 8, 'title' => 'Kel. Sadon']],
        ['properties' => ['sheetId' => 4, 'title' => 'Rekap Munaqosah Lama']],
    ];

    private array $tulis = [];

    private int $status = 200;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-31 18:00:00', 'UTC'));
        config(['services.monev.sheet_id' => 'SID']);
        Cache::put('monev.google_token', 'tok', 3600);
        $daerah = Daerah::create(['nama' => 'Kediri']);
        $desa = Desa::create(['daerah_id' => $daerah->id, 'nama' => 'Sekar']);
        $this->sadon = Kelompok::create(['desa_id' => $desa->id, 'nama' => 'Sadon']);

        Http::preventStrayRequests();
        Http::fake(function (Request $r) {
            $this->assertTrue($r->hasHeader('Authorization', 'Bearer tok'));
            if ($r->method() === 'GET') {
                $this->assertSame(self::URL.'?fields=sheets.properties', $r->url());

                return Http::response(['sheets' => $this->tab]);
            }
            $this->assertSame('POST', $r->method());
            $this->assertSame(self::URL.':batchUpdate', $r->url());
            $this->tulis[] = json_decode($r->body(), true, flags: JSON_THROW_ON_ERROR)['requests'];

            return Http::response([], $this->status);
        });
    }

    private function lapor(string $tp, int $semester): LaporanMunaqosah
    {
        return LaporanMunaqosah::create([
            'kelompok_id' => $this->sadon->id, 'tahun_pelajaran' => $tp, 'semester' => $semester,
            'jenjang' => 'caberawit_1', 'peserta' => 5, 'lulus' => 4, 'mengulang' => 1,
            'tidak_hadir' => 0, 'catatan' => '=1+2',
        ]);
    }

    public function test_buat_sekali_semua_periode_dan_kelompok_lalu_pakai_lagi_saat_menyusut(): void
    {
        $lama = $this->lapor('2025/2026', 2);
        $this->lapor('2026/2027', 1);
        $this->lapor('2026/2027', 2);
        Kelompok::create(['desa_id' => $this->sadon->desa_id, 'nama' => 'Wetan']);
        $desa = Desa::create(['daerah_id' => $this->sadon->desa->daerah_id, 'nama' => 'Barat']);
        Kelompok::create(['desa_id' => $desa->id, 'nama' => 'Z']);
        $this->artisan('monev:munaqosah')->assertExitCode(0);
        Http::assertSentCount(2);
        $this->assertCount(2, $this->tulis[0]);
        $tab = $this->tulis[0][0]['addSheet']['properties'];
        $this->assertSame('Rekap Munaqosah', $tab['title']);
        $this->assertNotContains($tab['sheetId'], [4, 8]);
        $this->assertSame(['rowCount' => 64, 'columnCount' => 13], $tab['gridProperties']);
        $isi = $this->tulis[0][1]['updateCells'];
        $this->assertSame($tab['sheetId'], $isi['range']['sheetId']);
        $rows = $isi['rows'];
        $this->assertCount(64, $rows);
        $nilai = fn (int $i) => array_map(fn ($sel) => $sel['userEnteredValue']['stringValue']
            ?? $sel['userEnteredValue']['numberValue'] ?? null, $rows[$i]['values']);
        $this->assertSame([
            'Tahun Pelajaran', 'Semester', 'Desa', 'Kelompok', 'Jenjang', 'Status Jenjang', 'Peserta',
            'Lulus', 'Mengulang', 'Tidak Hadir', 'Catatan', 'Status Kelompok', 'Diperbarui',
        ], $nilai(0));
        $this->assertSame([
            '2026/2027', 2, 'Barat', 'Z', 'PAUD-TK', 'Belum lapor', null, null, null, null, null, 'Belum lapor', null,
        ], $nilai(1));
        $this->assertSame([
            '2026/2027', 2, 'Sekar', 'Sadon', 'Kelas 1', 'Sudah lapor', 5, 4, 1, 0, '=1+2', 'Sebagian', '01/01/2027 01:00:00',
        ], $nilai(9));
        $this->assertSame(['stringValue' => '=1+2'], $rows[9]['values'][10]['userEnteredValue']);
        $this->assertSame(['numberValue' => 0], $rows[9]['values'][9]['userEnteredValue']);
        $this->assertSame('Wetan', $nilai(15)[3]);
        $this->assertSame(['2026/2027', 1], array_slice($nilai(22), 0, 2));
        $this->assertSame(['2025/2026', 2], array_slice($nilai(43), 0, 2));
        $this->assertSame('Kelas 6', $nilai(63)[4]);

        $this->tab[] = ['properties' => $tab];
        $lama->delete();
        $this->artisan('monev:munaqosah')->assertExitCode(0);
        Http::assertSentCount(4);
        $this->assertCount(1, $this->tulis[1]);
        $ulang = $this->tulis[1][0]['updateCells'];
        $this->assertCount(43, $ulang['rows']);
        $this->assertSame('userEnteredValue', $ulang['fields']);
        $this->assertSame([
            'sheetId' => $tab['sheetId'], 'startRowIndex' => 0, 'endRowIndex' => 64,
            'startColumnIndex' => 0, 'endColumnIndex' => 13,
        ], $ulang['range']);
    }

    public function test_perluas_tab_dan_ulangi_setelah_galat_termasuk_periode_berjalan_tanpa_laporan(): void
    {
        $this->tab[] = ['properties' => [
            'sheetId' => 0, 'title' => 'Rekap Munaqosah', 'gridProperties' => ['rowCount' => 8, 'columnCount' => 10],
        ]];
        $this->lapor('2025/2026', 1);
        $this->status = 503;
        $this->artisan('monev:munaqosah')->expectsOutputToContain('503')->assertExitCode(1);
        $this->status = 200;
        $this->artisan('monev:munaqosah')->assertExitCode(0);
        $this->assertSame($this->tulis[0], $this->tulis[1]);
        $this->assertCount(2, $this->tulis[1]);
        $this->assertSame([
            'sheetId' => 0, 'gridProperties' => ['rowCount' => 15, 'columnCount' => 13],
        ], $this->tulis[1][0]['updateSheetProperties']['properties']);
        $isi = $this->tulis[1][1]['updateCells'];
        $this->assertSame(0, $isi['range']['sheetId']);
        $this->assertCount(15, $isi['rows']);
        $this->assertSame('2026/2027', $isi['rows'][1]['values'][0]['userEnteredValue']['stringValue']);
    }

    public function test_galat_sambungan_tidak_mencetak_id_spreadsheet(): void
    {
        $this->mock(SheetsMonev::class)->shouldReceive('tulisMunaqosah')->once()
            ->andThrow(new ConnectionException('Gagal menyambung ke '.self::URL));

        $this->artisan('monev:munaqosah')->expectsOutputToContain('spreadsheets/…')
            ->doesntExpectOutputToContain('SID')->assertExitCode(1);
    }

    public function test_gladi_tidak_membaca_laporan_atau_memanggil_google(): void
    {
        $this->artisan('gladi mulai')->assertExitCode(0);
        DB::enableQueryLog();
        $this->artisan('monev:munaqosah')->expectsOutput('mode gladi: Monev ditahan')->assertExitCode(0);
        $this->assertStringNotContainsString('laporan_munaqosahs', implode(' ', array_column(DB::getQueryLog(), 'query')));
        Http::assertNothingSent();
    }

    public function test_jadwal_tanpa_tumpang_tindih(): void
    {
        $acara = collect(app(Schedule::class)->events())->first(fn ($e) => str_ends_with($e->command, ' monev:munaqosah'));
        $this->assertSame('*/15 * * * *', $acara->expression);
        $this->assertTrue($acara->withoutOverlapping);
        $this->assertSame(10, $acara->expiresAt);
    }
}
