<?php

namespace App\Support;

/** Hitungan murni rekap kurikulum (tanpa query): kategori nilai, gabungan laporan berbobot, rata-rata santri. */
class RekapKurikulum
{
    /** Nilai rata-rata santri minimal ini = tuntas. */
    public const BATAS_TUNTAS = 70;

    /** >= 85 sangat_baik, >= 75 baik, >= 60 cukup, lainnya perlu_perhatian; tanpa nilai = null. */
    public static function kategori(?float $nilai): ?string
    {
        return match (true) {
            $nilai === null => null,
            $nilai >= 85 => 'sangat_baik',
            $nilai >= 75 => 'baik',
            $nilai >= 60 => 'cukup',
            default => 'perlu_perhatian',
        };
    }

    /** {nilai, kategori}; kategori dari nilai yang sudah dibulatkan 1 desimal, supaya yang tampil = yang dilabeli. */
    public static function angka(?float $nilai): array
    {
        $bulat = $nilai === null ? null : round($nilai, 1);

        return ['nilai' => $bulat, 'kategori' => self::kategori($bulat)];
    }

    /**
     * Gabung laporan bulanan jadi rata-rata berbobot jumlah_santri.
     *
     * @param  iterable<array{jumlah_santri: mixed, rata_hadir: mixed, persen_materi: mixed, nilai_rata: mixed, jumlah_tuntas: mixed}>  $laporan
     * @return array{hadir: ?float, materi: ?float, nilai_rata: ?float, tuntas: ?float}
     */
    public static function gabungLaporan(iterable $laporan): array
    {
        $santri = 0.0;
        $hadir = 0.0;
        $materi = ['atas' => 0.0, 'bobot' => 0.0];
        $nilai = ['atas' => 0.0, 'bobot' => 0.0];
        $tuntas = ['atas' => 0.0, 'bobot' => 0.0];

        foreach ($laporan as $l) {
            // ponytail: laporan 0 santri tak perlu dilewati: validasi menjamin rata_hadir & jumlah_tuntas <= jumlah_santri
            // (jadi 0), bobotnya 0, dan bagi nol dijaga di akhir.
            $n = (float) $l['jumlah_santri'];
            $santri += $n;
            $hadir += (float) $l['rata_hadir'];
            if ($l['persen_materi'] !== null) {
                $materi['atas'] += (float) $l['persen_materi'] * $n;
                $materi['bobot'] += $n;
            }
            if ($l['nilai_rata'] !== null) {
                $nilai['atas'] += (float) $l['nilai_rata'] * $n;
                $nilai['bobot'] += $n;
            }
            if ($l['jumlah_tuntas'] !== null) {
                $tuntas['atas'] += (float) $l['jumlah_tuntas'] * 100;
                $tuntas['bobot'] += $n;
            }
        }

        $bagi = fn (array $x) => $x['bobot'] > 0 ? $x['atas'] / $x['bobot'] : null;

        return [
            'hadir' => $santri > 0 ? $hadir * 100 / $santri : null,
            'materi' => $bagi($materi),
            'nilai_rata' => $bagi($nilai),
            'tuntas' => $bagi($tuntas),
        ];
    }

    /**
     * Rata-rata mingguan dari nilai mentah: rata-rata per santri dulu, lalu rata-rata dari rata-rata itu;
     * tuntas = persen santri dengan rata >= BATAS_TUNTAS dari santri yang dinilai.
     *
     * @param  iterable<array{jamaah_id: mixed, nilai: mixed}>  $nilai
     * @return array{nilai_rata: ?float, tuntas: ?float}
     */
    public static function rataSantri(iterable $nilai): array
    {
        $per = [];
        foreach ($nilai as $n) {
            $per[$n['jamaah_id']][] = (float) $n['nilai'];
        }
        if (! $per) {
            return ['nilai_rata' => null, 'tuntas' => null];
        }

        $rata = array_map(fn (array $x) => array_sum($x) / count($x), $per);
        $tuntas = count(array_filter($rata, fn ($r) => $r >= self::BATAS_TUNTAS));

        return [
            'nilai_rata' => array_sum($rata) / count($rata),
            'tuntas' => $tuntas * 100 / count($rata),
        ];
    }
}
