<?php

namespace App\Support;

use App\Models\Jamaah;
use App\Models\LaporanBulanan;
use App\Models\Penilaian;
use App\Models\PenilaianNilai;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class SimpanLaporanBulanan
{
    /** Nilai rata-rata santri minimal ini = tuntas. */
    private const BATAS_TUNTAS = 70;

    public function simpan(int $kelompokId, string $jenjang, Carbon $awal, array $data, ?int $createdBy): LaporanBulanan
    {
        if (($data['lulus_munaqosah'] ?? null) !== null && ! in_array($awal->month, [12, 6], true)) {
            throw ValidationException::withMessages([
                'lulus_munaqosah' => 'Lulus munaqosah hanya diisi pada laporan bulan Desember dan Juni.',
            ]);
        }

        $isi = [
            'tahun_pelajaran' => self::tahunPelajaran($awal),
            'guru_nama' => $data['guru_nama'],
            'jumlah_santri' => $data['jumlah_santri'],
            'pertemuan_terlaksana' => $data['pertemuan_terlaksana'],
            'rata_hadir' => $data['rata_hadir'],
            'persen_materi' => $data['persen_materi'] ?? null,
            'nilai_rata' => $data['nilai_rata'] ?? null,
            'jumlah_tuntas' => $data['jumlah_tuntas'] ?? null,
            'lulus_munaqosah' => $data['lulus_munaqosah'] ?? null,
            'kendala' => $data['kendala'],
            'uraian' => $data['uraian'] ?? '', // kolom NOT NULL; ConvertEmptyStringsToNull mengubah '' jadi null
            'tindak_lanjut' => $data['tindak_lanjut'] ?? '',
            // Galat kiriman versi lama bukan status versi ini; ikut membuat simpan ulang isi sama tetap dikirim lagi.
            'sheet_galat' => null,
        ];

        // whereDate: sqlite (tes) menyimpan "2026-11-01 00:00:00".
        $cari = fn () => LaporanBulanan::where('kelompok_id', $kelompokId)->where('jenjang', $jenjang)
            ->whereDate('bulan', $awal->toDateString())->first();
        $laporan = $cari();
        if (! $laporan) {
            try {
                return LaporanBulanan::create($isi + [
                    'kelompok_id' => $kelompokId,
                    'jenjang' => $jenjang,
                    'bulan' => $awal->toDateString(),
                    'created_by' => $createdBy,
                ]);
            } catch (UniqueConstraintViolationException $e) {
                // PUT pertama serentak (klien mengulang selagi yang pertama jalan): yang kalah jadi ubah, bukan 500.
                $laporan = $cari() ?? throw $e;
            }
        }

        // monev:kirim menandai terkirim dengan updated_at yang dimuatnya, dan kolomnya per detik: ubahan di detik
        // yang sama akan terbaca "terkirim" padahal belum. Jadi updated_at tiap ubahan wajib naik minimal 1 detik.
        $laporan->fill($isi);
        $laporan->updated_at = max(now(), $laporan->updated_at->copy()->addSecond());
        $laporan->save();

        return $laporan;
    }

    /** Hitungan dari penilaian tersimpan kelompok + jenjang + bulan itu. */
    public static function usulan(int $kelompokId, string $jenjang, Carbon $awal): array
    {
        $jumlahSantri = Jamaah::where('kelompok_id', $kelompokId)->where('jenjang', $jenjang)->where('aktif', true)->count();

        // whereDate, bukan where: sqlite (tes) menyimpan "2026-11-01 00:00:00", yang lebih besar dari "2026-11-01".
        $penilaian = Penilaian::where('status', 'tersimpan')->where('kelompok_id', $kelompokId)->where('jenjang', $jenjang)
            ->whereDate('tanggal', '>=', $awal->toDateString())
            ->whereDate('tanggal', '<', $awal->copy()->addMonth()->toDateString());

        $halaman = (clone $penilaian)->whereNotNull('halaman')->distinct()->orderBy('halaman')->pluck('halaman')
            ->map(fn ($h) => (int) $h)->values()->all();

        // Rata-rata per santri atas semua nilainya, lalu rata-rata dari rata-rata itu (santri dengan lebih banyak nilai tidak lebih berbobot).
        $rataSantri = PenilaianNilai::whereIn('penilaian_id', (clone $penilaian)->select('id'))->get(['jamaah_id', 'nilai'])
            ->groupBy('jamaah_id')->map(fn ($baris) => $baris->avg('nilai'));

        return [
            'jumlah_santri' => $jumlahSantri,
            'nilai_rata' => $rataSantri->isEmpty() ? null : round($rataSantri->avg(), 1),
            'jumlah_tuntas' => $rataSantri->isEmpty() ? null : $rataSantri->filter(fn ($r) => $r >= self::BATAS_TUNTAS)->count(),
            'halaman_dinilai' => $halaman,
        ];
    }

    /** Tahun pelajaran Juli-Juni: Juli 2026 sampai Juni 2027 = "2026/2027". */
    public static function tahunPelajaran(Carbon $awal): string
    {
        $mulai = $awal->month >= 7 ? $awal->year : $awal->year - 1;

        return $mulai.'/'.($mulai + 1);
    }
}
