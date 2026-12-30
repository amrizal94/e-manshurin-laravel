<?php

namespace App\Support;

use App\Models\Kelompok;
use App\Models\KoordinatorWa;
use App\Models\LaporanMunaqosah;

/**
 * Menu 4 bot koordinator: lapor hasil munaqosah (lembar Rekap Hasil Munaqosah) per jenjang & semester.
 * Sesi dipegang BotLaporanWa (langkah 'mq' lalu 'mq_ringkasan'); kelas ini hanya isi pertanyaan & simpan.
 */
class BotMunaqosahWa
{
    private const LABEL = [1 => 'Semester', 2 => 'Jenjang', 3 => 'Peserta', 4 => 'Lulus', 5 => 'Mengulang', 6 => 'Tidak hadir', 7 => 'Catatan'];

    /** @param array{semester: int, jenjang: string, tp: string}|null $saran semester & jenjang yang sudah diketahui */
    public function mulai(array &$sesi, ?array $saran = null): string
    {
        $sesi['langkah'] = 'mq';
        $sesi['mq'] = $saran
            ? ['no' => 3, 'data' => ['semester' => $saran['semester'], 'jenjang' => $saran['jenjang']], 'ubah' => false, 'tp' => $saran['tp']]
            : ['no' => 1, 'data' => [], 'ubah' => false];

        return $this->pertanyaan($sesi);
    }

    public function isi(array &$sesi, string $pesan): string
    {
        $no = $sesi['mq']['no'];
        $d = &$sesi['mq']['data'];
        $pesan = trim($pesan);

        if ($no === 1) {
            $pesan = preg_replace('/^(semester|smt)\s+/i', '', $pesan);
            if (! in_array($pesan, ['1', '2'], true)) {
                return $this->galat($sesi, 'Balas 1 atau 2.');
            }
            $d['semester'] = (int) $pesan;
        } elseif ($no === 2) {
            $jenjang = BotLaporanWa::pilihan(LaporanMunaqosah::JENJANG, $pesan);
            if (! $jenjang) {
                return $this->galat($sesi, 'Balas angka 1 sampai '.count(LaporanMunaqosah::JENJANG).'.');
            }
            $d['jenjang'] = $jenjang;
        } elseif ($no <= 6) {
            if (! ctype_digit($pesan) || strlen($pesan) > 3) {
                return $this->galat($sesi, 'Balas dengan angka.');
            }
            $n = (int) $pesan;
            $sisa = $no === 3 ? 999 : $d['peserta'] - ($no >= 5 ? $d['lulus'] : 0) - ($no === 6 ? $d['mengulang'] : 0);
            if ($no === 6 && $n !== $sisa) {
                $total = $d['lulus'] + $d['mengulang'] + $n;

                return "Maaf, jumlah tidak cocok: {$d['lulus']} lulus + {$d['mengulang']} mengulang + {$n} tidak hadir = {$total}"
                    ." (peserta: {$d['peserta']}). ".$this->pertanyaan($sesi);
            }
            if ($n > $sisa) {
                return $this->galat($sesi, "Tidak boleh lebih dari {$sisa}.");
            }
            $d[[3 => 'peserta', 4 => 'lulus', 5 => 'mengulang', 6 => 'tidak_hadir'][$no]] = $n;
        } else {
            $d['catatan'] = $pesan === '-' ? null : mb_substr($pesan, 0, 500);
        }

        // Sesudah "ubah N" lanjut berurutan (angka 3-6 saling bergantung) sampai ringkasan.
        if ($no === 7 || ($sesi['mq']['ubah'] && $no <= 2)) {
            $sesi['langkah'] = 'mq_ringkasan';

            return $this->ringkasan($sesi);
        }
        $sesi['mq']['no'] = $no + 1;

        return $this->pertanyaan($sesi);
    }

    public function periksa(KoordinatorWa $koordinator, Kelompok $kelompok, array &$sesi, string $perintah): string
    {
        if (preg_match('/^(?:ubah\s*)?([1-7])$/D', $perintah, $m)) {
            $sesi['langkah'] = 'mq';
            $sesi['mq']['no'] = (int) $m[1];
            $sesi['mq']['ubah'] = true;

            return $this->pertanyaan($sesi);
        }
        if ($perintah !== 'ya') {
            return "Belum terbaca 🙏 Balas *ya* untuk simpan, atau *ubah 4*.\n\n".$this->ringkasan($sesi, $kelompok);
        }

        $d = $sesi['mq']['data'];
        $tp = $sesi['mq']['tp'] ?? SimpanLaporanBulanan::tahunPelajaran(now(config('app.zona_lokal'))->startOfMonth());
        LaporanMunaqosah::updateOrCreate(
            ['kelompok_id' => $kelompok->id, 'tahun_pelajaran' => $tp, 'semester' => $d['semester'], 'jenjang' => $d['jenjang']],
            ['koordinator_wa_id' => $koordinator->id] + array_intersect_key($d, array_flip(['peserta', 'lulus', 'mengulang', 'tidak_hadir', 'catatan'])),
        );
        $masuk = LaporanMunaqosah::where('kelompok_id', $kelompok->id)
            ->where('tahun_pelajaran', $tp)->where('semester', $d['semester'])->pluck('jenjang');
        $belum = array_diff_key(LaporanMunaqosah::JENJANG, $masuk->flip()->all());
        $sesi = ['koordinator' => $koordinator->id, 'langkah' => 'menu'];
        if ($belum) {
            $sesi['langkah'] = 'mq';
            $sesi['mq'] = ['no' => 2, 'data' => ['semester' => $d['semester']], 'ubah' => false, 'tp' => $tp];
        }
        $jenjang = LaporanMunaqosah::JENJANG[$d['jenjang']];

        return "Alhamdulillah, laporan hasil munaqosah {$jenjang} Semester {$d['semester']} kelompok {$kelompok->nama} tersimpan. Terima kasih 🙏\n\n"
            .BotLaporanWa::belumDilapor(LaporanMunaqosah::JENJANG, $belum);
    }

    public function ringkasan(array $sesi, ?Kelompok $kelompok = null): string
    {
        $d = $sesi['mq']['data'];
        $nama = $kelompok ? " ({$kelompok->nama})" : '';

        return "*Ringkasan Hasil Munaqosah*{$nama}\n"
            ."1 Semester {$d['semester']} · 2 ".LaporanMunaqosah::JENJANG[$d['jenjang']]."\n"
            ."3 Peserta {$d['peserta']} · 4 Lulus {$d['lulus']} · 5 Mengulang {$d['mengulang']} · 6 Tidak hadir {$d['tidak_hadir']}\n"
            .'7 Catatan: '.($d['catatan'] ?? '-')."\n"
            .'Balas *ya* untuk simpan, atau *ubah 4* untuk memperbaiki isian nomor 4.';
    }

    /** Hasil munaqosah satu kelompok, supaya koordinator bisa memeriksa sendiri. */
    public function rekap(Kelompok $kelompok): string
    {
        $rekap = RekapMunaqosah::hitung(collect([['id' => $kelompok->id, 'nama' => $kelompok->nama]]), RekapMunaqosah::berjalan());
        $k = $rekap['baris'][0];
        $baris = ["📊 *Munaqosah {$kelompok->nama} · Semester {$rekap['semester']}*"];
        foreach ($k['rincian'] as $r) {
            if ($r['status'] !== 'Sudah lapor') {
                continue;
            }
            $baris[] = "✅ {$r['jenjang']}: ".($r['peserta'] === 0 ? 'tidak ada peserta'
                : "peserta {$r['peserta']}, lulus {$r['lulus']}, mengulang {$r['mengulang']}, tidak hadir {$r['tidak_hadir']}");
        }
        if ($k['belum']) {
            $baris[] = '❌ Belum lapor: '.implode(', ', $k['belum']);
        }

        return implode("\n", $baris);
    }

    private function pertanyaan(array $sesi): string
    {
        $no = $sesi['mq']['no'];
        $jenjang = LaporanMunaqosah::JENJANG[$sesi['mq']['data']['jenjang'] ?? ''] ?? '';
        $teks = match ($no) {
            1 => 'Laporan hasil munaqosah *Semester* berapa? (1 atau 2)',
            2 => 'Pilih *jenjang* ('.collect(array_values(LaporanMunaqosah::JENJANG))->map(fn ($j, $i) => ($i + 1).' '.$j)->implode(', ').')',
            3 => "Jumlah peserta munaqosah *{$jenjang}*?\nJika tidak ada peserta, isi 0 untuk keempat angka.",
            4 => 'Jumlah santri *lulus*?',
            5 => 'Jumlah santri *mengulang*?',
            6 => 'Jumlah santri *tidak hadir*?',
            7 => 'Kendala/catatan singkat? (balas - jika tidak ada)',
        };

        return "[{$no}/7] {$teks}";
    }

    private function galat(array $sesi, string $galat): string
    {
        return "Belum terbaca 🙏 {$galat}\n\n".$this->pertanyaan($sesi);
    }
}
