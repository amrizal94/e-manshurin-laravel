<?php

namespace App\Support;

use App\Models\LaporanMunaqosah;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class RekapMunaqosah
{
    public const KOLOM = [
        'Tahun Pelajaran', 'Semester', 'Desa', 'Kelompok', 'Jenjang', 'Status Jenjang',
        'Peserta', 'Lulus', 'Mengulang', 'Tidak Hadir', 'Catatan', 'Status Kelompok', 'Diperbarui',
    ];

    public static function berjalan(): array
    {
        $awal = now(config('app.zona_lokal'))->startOfMonth();

        return [
            'tahun_pelajaran' => SimpanLaporanBulanan::tahunPelajaran($awal),
            // Januari masih Semester 1: laporan yang menyusul tetap tampil.
            'semester' => $awal->month >= 7 || $awal->month === 1 ? 1 : 2,
        ];
    }

    /** Jumlah jenjang yang sudah lapor munaqosah pada semester bulan laporan itu. */
    public static function jenjangMasuk(int $kelompokId, Carbon $bulan): int
    {
        return LaporanMunaqosah::where('kelompok_id', $kelompokId)
            ->where('tahun_pelajaran', SimpanLaporanBulanan::tahunPelajaran($bulan))
            ->where('semester', $bulan->month >= 7 ? 1 : 2)->count();
    }

    public static function kelompok(Builder $cakupan): Collection
    {
        return $cakupan->whereHas('desa', fn ($q) => $q->whereNotIn('nama', ['PUTRA', 'PUTRI']))
            ->with('desa:id,nama')->get(['id', 'desa_id', 'nama'])
            ->map(fn ($k) => [
                'id' => $k->id, 'nama' => $k->nama, 'desa_id' => $k->desa_id, 'desa' => $k->desa->nama,
            ])->sortBy([['desa'], ['nama'], ['id']])->values();
    }

    /** Selalu mulai dari kelompok dan tujuh jenjang bot, termasuk yang tidak punya baris laporan. */
    public static function hitung(Collection $kelompok, array $periode): array
    {
        $laporan = LaporanMunaqosah::whereIn('kelompok_id', $kelompok->pluck('id'))
            ->where($periode)->get()->groupBy('kelompok_id');
        $angka = ['peserta', 'lulus', 'mengulang', 'tidak_hadir'];
        $ringkasan = [
            'kelompok' => $kelompok->count(), 'lengkap' => 0, 'sebagian' => 0, 'belum_lapor' => 0,
        ] + array_fill_keys($angka, 0);
        $baris = [];
        foreach ($kelompok as $k) {
            $masuk = $laporan->get($k['id'], collect())->keyBy('jenjang');
            $belum = [];
            $rincian = [];
            foreach (LaporanMunaqosah::JENJANG as $kode => $nama) {
                $l = $masuk->get($kode);
                if (! $l) {
                    $belum[] = $nama;
                }
                $detail = [
                    'jenjang' => $nama, 'status' => $l ? 'Sudah lapor' : 'Belum lapor',
                    'catatan' => $l?->catatan,
                    'diperbarui' => $l?->updated_at?->copy()->setTimezone(config('app.zona_lokal'))->format('d/m/Y H:i:s'),
                ];
                foreach ($angka as $kolom) {
                    $detail[$kolom] = $l ? (int) $l->$kolom : null;
                    $ringkasan[$kolom] += $detail[$kolom] ?? 0;
                }
                $rincian[] = $detail;
            }
            $jumlah = count(LaporanMunaqosah::JENJANG) - count($belum);
            [$kunci, $status] = match ($jumlah) {
                0 => ['belum_lapor', 'Belum lapor'],
                count(LaporanMunaqosah::JENJANG) => ['lengkap', 'Lengkap'],
                default => ['sebagian', 'Sebagian'],
            };
            $ringkasan[$kunci]++;
            $baris[] = $k + compact('status', 'jumlah', 'belum', 'rincian');
        }

        return $periode + compact('ringkasan', 'baris');
    }

    /** Kolom dan tipe nilai yang sama untuk Excel dan Monev. */
    public static function rincian(array $rekap): Generator
    {
        foreach ($rekap['baris'] as $k) {
            foreach ($k['rincian'] as $r) {
                yield [
                    $rekap['tahun_pelajaran'], $rekap['semester'], $k['desa'], $k['nama'], $r['jenjang'],
                    $r['status'], $r['peserta'], $r['lulus'], $r['mengulang'], $r['tidak_hadir'],
                    $r['catatan'], $k['status'], $r['diperbarui'],
                ];
            }
        }
    }
}
