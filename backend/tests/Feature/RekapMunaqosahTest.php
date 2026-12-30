<?php

namespace Tests\Feature;

use App\Models\Daerah;
use App\Models\Desa;
use App\Models\Kelompok;
use App\Models\LaporanMunaqosah;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use OpenSpout\Reader\XLSX\Reader;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class RekapMunaqosahTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/kurikulum/munaqosah';

    private Desa $desa;

    private Kelompok $luar;

    private array $kelompok = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-06-30 18:00:00', 'UTC')); // 1 Juli WIB
        $daerah = Daerah::create(['nama' => 'Kediri']);
        $this->desa = Desa::create(['daerah_id' => $daerah->id, 'nama' => 'Sekar']);
        $lain = Desa::create(['daerah_id' => $daerah->id, 'nama' => 'Lain']);
        $this->luar = Kelompok::create(['desa_id' => $lain->id, 'nama' => 'Luar']);
        $this->lapor($this->luar, 'paud_tk', 99);
        $this->lapor($this->luar, 'paud_tk', 99, '2023/2024');
        foreach ([0, 1, 6, 7] as $n) {
            $k = Kelompok::create(['desa_id' => $this->desa->id, 'nama' => "K$n"]);
            $this->kelompok[$n] = $k;
            foreach (array_slice(array_keys(LaporanMunaqosah::JENJANG), 0, $n) as $kode) {
                $this->lapor($k, $kode, $n === 1 ? 0 : 5);
            }
        }
        $user = User::factory()->create(['desa_id' => $this->desa->id]);
        $user->assignRole(Role::findOrCreate('absensi'));
        $this->actingAs($user);
    }

    private function lapor(Kelompok $k, string $kode, int $n, string $tp = '2026/2027', int $semester = 1): void
    {
        LaporanMunaqosah::updateOrCreate([
            'kelompok_id' => $k->id, 'tahun_pelajaran' => $tp, 'semester' => $semester, 'jenjang' => $kode,
        ], [
            'peserta' => $n, 'lulus' => $n ? $n - 2 : 0, 'mengulang' => $n ? 1 : 0,
            'tidak_hadir' => $n ? 1 : 0, 'catatan' => '=1+2',
        ]);
    }

    public function test_semua_kelompok_nol_sebagian_lengkap_dan_lapor_ulang(): void
    {
        $this->lapor($this->kelompok[6], 'paud_tk', 8);
        DB::enableQueryLog();
        $data = $this->getJson(self::URL)->assertOk()->json('data');
        $this->assertCount(2, collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'laporan_munaqosahs')));
        $this->assertSame([
            'kelompok' => 4, 'lengkap' => 1, 'sebagian' => 2, 'belum_lapor' => 1,
            'peserta' => 68, 'lulus' => 42, 'mengulang' => 13, 'tidak_hadir' => 13,
        ], $data['ringkasan']);
        $baris = $data['baris'];
        $this->assertSame([0, 1, 6, 7], array_column($baris, 'jumlah'));
        $this->assertSame(['Belum lapor', 'Sebagian', 'Sebagian', 'Lengkap'], array_column($baris, 'status'));
        foreach ($baris as $k) {
            $this->assertSame(array_slice(array_values(LaporanMunaqosah::JENJANG), $k['jumlah']), $k['belum']);
        }
        $this->assertNull($baris[0]['rincian'][0]['peserta']);
        $this->assertSame(0, $baris[1]['rincian'][0]['peserta']);
        $this->assertSame('01/07/2026 01:00:00', $baris[1]['rincian'][0]['diperbarui']);
        $this->getJson('/api/dashboard')->assertOk()->assertJsonPath('data.munaqosah', [
            'tahun_pelajaran' => '2026/2027', 'semester' => 1, 'kelompok' => 4, 'lengkap' => 1, 'belum_lengkap' => 3,
        ]);
    }

    public function test_periode_dan_pilihan_dibatasi_wilayah(): void
    {
        $this->lapor($this->kelompok[0], 'paud_tk', 12, '2025/2026');
        $this->lapor($this->kelompok[0], 'paud_tk', 9, '2026/2027', 2);
        $this->getJson(self::URL)->assertOk()->assertJsonPath('data.pilihan_tp', ['2026/2027', '2025/2026'])
            ->assertJsonCount(4, 'data.pilihan_kelompok')->assertJsonMissing(['nama' => 'Luar'])
            ->assertJsonPath('data.baris.0.jumlah', 0);
        $this->getJson(self::URL.'?tahun_pelajaran=2025%2F2026&semester=1')->assertOk()
            ->assertJsonPath('data.ringkasan.peserta', 12);
        $this->getJson(self::URL.'?tahun_pelajaran=2024%2F2025')->assertOk()
            ->assertJsonPath('data.pilihan_tp', ['2026/2027', '2025/2026', '2024/2025']);
        $this->travelTo(Carbon::parse('2026-12-31 18:00:00', 'UTC')); // 1 Januari WIB
        $this->getJson(self::URL)->assertOk()->assertJsonPath('data.semester', 1);
        $this->travelTo(Carbon::parse('2027-01-31 18:00:00', 'UTC')); // 1 Februari WIB = semester 2
        $this->getJson(self::URL)->assertOk()->assertJsonPath('data.semester', 2)->assertJsonPath('data.ringkasan.peserta', 9);
        $this->getJson('/api/dashboard')->assertOk()->assertJsonPath('data.munaqosah.semester', 2)
            ->assertJsonPath('data.munaqosah.lengkap', 0);
        $this->getJson(self::URL.'?semester=3')->assertUnprocessable();
        $this->getJson(self::URL.'/ekspor?tahun_pelajaran=..')->assertUnprocessable();
    }

    public function test_filter_desa_dan_kelompok_tidak_memperluas_cakupan(): void
    {
        foreach (['desa_id='.$this->luar->desa_id, 'kelompok_id='.$this->luar->id] as $filter) {
            $this->getJson(self::URL.'?'.$filter)->assertOk()->assertJsonCount(0, 'data.baris')
                ->assertJsonPath('data.ringkasan.peserta', 0);
        }
        $user = User::factory()->create(['daerah_id' => $this->desa->daerah_id]);
        $user->assignRole('absensi');
        $this->actingAs($user)->getJson(self::URL.'?desa_id='.$this->desa->id)->assertOk()
            ->assertJsonCount(4, 'data.baris')->assertJsonCount(5, 'data.pilihan_kelompok');
        $this->getJson(self::URL.'?kelompok_id='.$this->luar->id)->assertOk()
            ->assertJsonCount(1, 'data.baris')->assertJsonPath('data.ringkasan.peserta', 99);
    }

    public function test_kelompok_desa_putra_dan_putri_dikecualikan(): void
    {
        foreach (['PUTRA', 'PUTRI'] as $nama) {
            $desa = Desa::create(['daerah_id' => $this->desa->daerah_id, 'nama' => $nama]);
            $kelompok = Kelompok::create(['desa_id' => $desa->id, 'nama' => "K $nama"]);
            $this->lapor($kelompok, 'paud_tk', 100);
        }
        $user = User::factory()->create(['daerah_id' => $this->desa->daerah_id]);
        $user->assignRole('absensi');
        $this->actingAs($user)->getJson(self::URL)->assertOk()
            ->assertJsonCount(5, 'data.baris')->assertJsonCount(5, 'data.pilihan_kelompok')
            ->assertJsonMissing(['desa' => 'PUTRA'])->assertJsonMissing(['desa' => 'PUTRI'])
            ->assertJsonPath('data.ringkasan.kelompok', 5)
            ->assertJsonPath('data.ringkasan.peserta', 164);
    }

    private function excel(string $filter = ''): array
    {
        $isi = $this->get(self::URL.'/ekspor'.$filter)->assertOk()
            ->assertDownload('munaqosah-2026-2027-semester-1.xlsx')->streamedContent();
        $file = tempnam(sys_get_temp_dir(), 'xlsx');
        file_put_contents($file, $isi);
        // Reader menebak ulang tipe dari awalan "=". Periksa langsung apakah ada rumus di XML.
        $zip = new \ZipArchive;
        $zip->open($file);
        $this->assertStringNotContainsString('<f>', $zip->getFromName('xl/worksheets/sheet2.xml'));
        $zip->close();
        $reader = new Reader;
        $reader->open($file);
        $hasil = [];
        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $hasil[$sheet->getName()][] = array_map(fn ($v) => $v === '' ? null : $v, $row->toArray());
                }
            }
        } finally {
            $reader->close();
            unset($sheet, $reader);
            gc_collect_cycles(); // Lepaskan pegangan XMLReader sebelum menghapus berkas di Windows.
            unlink($file);
        }

        return $hasil;
    }

    public function test_excel_sesuai_api_termasuk_nol_kosong_dan_teks(): void
    {
        $excel = $this->excel();
        $this->assertSame(['Status Kelompok', 'Rincian'], array_keys($excel));
        $this->assertCount(5, $excel['Status Kelompok']);
        $this->assertCount(29, $excel['Rincian']);
        $data = $this->getJson(self::URL)->assertOk()->json('data');
        foreach ($data['baris'] as $i => $k) {
            $this->assertSame([
                $k['desa'], $k['nama'], ...array_column($k['rincian'], 'status'),
                $k['jumlah'].'/7', $k['status'], implode(', ', $k['belum']) ?: null,
            ], $excel['Status Kelompok'][$i + 1]);
            foreach ($k['rincian'] as $j => $r) {
                $this->assertSame([
                    '2026/2027', 1, $k['desa'], $k['nama'], $r['jenjang'], $r['status'],
                    $r['peserta'], $r['lulus'], $r['mengulang'], $r['tidak_hadir'], $r['catatan'],
                    $k['status'], $r['diperbarui'],
                ], $excel['Rincian'][1 + $i * 7 + $j]);
            }
        }
        $this->assertCount(1, $this->excel('?kelompok_id='.$this->luar->id)['Rincian']);
        $this->assertCount(8, $this->excel('?kelompok_id='.$this->kelompok[1]->id)['Rincian']);
    }
}
