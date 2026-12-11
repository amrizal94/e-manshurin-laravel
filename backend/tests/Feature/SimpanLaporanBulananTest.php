<?php

namespace Tests\Feature;

use App\Models\Daerah;
use App\Models\Desa;
use App\Models\Kelompok;
use App\Models\LaporanBulanan;
use App\Support\SimpanLaporanBulanan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class SimpanLaporanBulananTest extends TestCase
{
    use RefreshDatabase;

    private function simpan(array $tambahan = [], string $bulan = '2026-11-01', ?int $kelompokId = null): LaporanBulanan
    {
        if ($kelompokId === null) {
            $daerah = Daerah::create(['nama' => 'Daerah Rekaan']);
            $desa = Desa::create(['nama' => 'Desa Rekaan', 'daerah_id' => $daerah->id]);
            $kelompokId = Kelompok::create(['nama' => 'Kelompok Rekaan', 'desa_id' => $desa->id])->id;
        }

        return (new SimpanLaporanBulanan)->simpan($kelompokId, 'caberawit_1', Carbon::parse($bulan), $tambahan + [
            'guru_nama' => 'Guru Rekaan',
            'jumlah_santri' => 10,
            'pertemuan_terlaksana' => 4,
            'rata_hadir' => 8,
            'kendala' => LaporanBulanan::KENDALA[0],
        ], null);
    }

    public function test_membuat_laporan_tanpa_akun_dan_mengubah_baris_yang_sama(): void
    {
        $this->freezeSecond();
        $awal = $this->simpan();
        $this->assertNull($awal->created_by);
        $this->assertSame('2026/2027', $awal->tahun_pelajaran);
        $this->assertSame('', $awal->uraian);
        $this->assertSame('', $awal->tindak_lanjut);
        $awal->update(['sheet_galat' => 'Galat rekaan']);

        $ubah = $this->simpan(['rata_hadir' => 9], kelompokId: $awal->kelompok_id);
        $this->assertSame($awal->id, $ubah->id);
        $this->assertSame('9.0', $ubah->fresh()->rata_hadir);
        $this->assertNull($ubah->sheet_galat);
        $this->assertTrue($ubah->updated_at->equalTo($awal->updated_at->copy()->addSecond()));
        $this->assertDatabaseCount('laporan_bulanans', 1);
    }

    public function test_menolak_munaqosah_di_luar_juni_dan_desember(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Lulus munaqosah hanya diisi pada laporan bulan Desember dan Juni.');

        $this->simpan(['lulus_munaqosah' => 0]);
    }
}
