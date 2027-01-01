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
        unset($sesi['berubah']);
        $sesi['langkah'] = 'mq';
        $sesi['mq'] = $saran
            ? ['no' => 3, 'data' => ['semester' => $saran['semester'], 'jenjang' => $saran['jenjang']], 'ubah' => false, 'tp' => $saran['tp']]
            : ['no' => 1, 'data' => [], 'ubah' => false];

        return $this->pertanyaan($sesi);
    }

    public function isi(Kelompok $kelompok, array &$sesi, string $pesan): string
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
            // Sudah pernah dilapor: tampilkan isinya, cukup ubah nomor yang salah.
            if (! $sesi['mq']['ubah'] && $lama = $this->tersimpan($kelompok, $sesi)) {
                unset($sesi['berubah']);
                $d = array_merge($d, $lama->only(['peserta', 'lulus', 'mengulang', 'tidak_hadir', 'catatan']));
                $sesi['mq']['lama'] = true;
                $sesi['langkah'] = 'mq_ringkasan';

                return $this->ringkasan($sesi, $kelompok);
            }
        } elseif ($no <= 5) {
            if (preg_match('/^ubah\s*([34])$/iD', $pesan, $m) && (int) $m[1] < $no) {
                $sesi['mq']['no'] = (int) $m[1];

                return $this->pertanyaan($sesi);
            }
            $pesan = $no === 3 && BotLaporanWa::nihil($pesan) ? '0' : BotLaporanWa::tanpaSatuan($pesan);
            if (! ctype_digit($pesan) || strlen($pesan) > 3) {
                return $this->galat($sesi, 'Balas dengan angka.');
            }
            $n = (int) $pesan;
            $sisa = $no === 3 ? 999 : $d['peserta'] - ($no === 5 ? $d['lulus'] : 0);
            if ($n > $sisa) {
                return $this->galat($sesi, "Tidak boleh lebih dari {$sisa}.\nKalau jumlah pesertanya salah, balas *ubah 3*.");
            }
            $d[[3 => 'peserta', 4 => 'lulus', 5 => 'mengulang'][$no]] = $n;
            if ($no === 3 && $n === 0) {
                $d['lulus'] = $d['mengulang'] = 0;
                $no = 5;
            }
        } elseif ($no === 7) {
            $d['catatan'] = BotLaporanWa::kosong($pesan) ? null : mb_substr($pesan, 0, 500);
        }

        if ($no >= 3) {
            $sesi['berubah'] = true;
        }
        if ($no === 5 || $no === 6) { // Sesi lama bisa masih menunggu jawaban 6.
            $d['tidak_hadir'] = $d['peserta'] - $d['lulus'] - $d['mengulang'];
            $no = 6;
            if ($d['peserta'] === 0) { // tidak ada yang perlu dicatat
                $d['catatan'] ??= null;
                $no = 7;
            }
        }
        if ($no === 7 || ($sesi['mq']['ubah'] && ($no <= 2 || $no === 6))) {
            $sesi['langkah'] = 'mq_ringkasan';
            $timpa = $no <= 2 && $this->tersimpan($kelompok, $sesi)
                ? '⚠️ '.LaporanMunaqosah::JENJANG[$d['jenjang']]." Semester {$d['semester']} sudah pernah dilapor. Balas *ya* = laporan lama diganti.\n\n" : '';

            return $timpa.$this->ringkasan($sesi);
        }
        $sesi['mq']['no'] = $no + 1;

        return $this->pertanyaan($sesi);
    }

    public function periksa(KoordinatorWa $koordinator, Kelompok $kelompok, array &$sesi, string $perintah): string
    {
        if (preg_match('/^(?:ubah\s*)?([1-7])$/D', $perintah, $m)) {
            $no = (int) $m[1];
            $sesi['langkah'] = 'mq';
            $sesi['mq']['no'] = $no === 6 ? 3 : $no;
            $sesi['mq']['ubah'] = true;
            if (isset($sesi['mq']['lama']) && $no <= 2) {
                // Ganti semester/jenjang = buka laporan lain, bukan menyalin angka laporan ini ke sana.
                $sesi['mq']['ubah'] = false;
                $sesi['mq']['data'] = $no === 2 ? ['semester' => $sesi['mq']['data']['semester']] : [];
                unset($sesi['mq']['lama'], $sesi['berubah']);
            }

            return ($no === 6 ? "Tidak hadir dihitung otomatis dari peserta, lulus, dan mengulang.\n\n" : '')
                .$this->pertanyaan($sesi);
        }
        if ($perintah !== 'ya' && $this->belumDiubah($sesi)) {
            return "Belum terbaca 🙏\n\n".$this->ringkasan($sesi, $kelompok);
        }
        if ($perintah !== 'ya') {
            return "Belum terbaca 🙏 Balas *ya* untuk simpan, atau *ubah 4*.\n\n".$this->ringkasan($sesi, $kelompok);
        }

        $d = $sesi['mq']['data'];
        $tp = $this->tahunPelajaran($sesi);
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
            ."3 Peserta {$d['peserta']} · 4 Lulus {$d['lulus']} · 5 Mengulang {$d['mengulang']} · 6 Tidak hadir {$d['tidak_hadir']}"
            .($this->belumDiubah($sesi) ? '' : ' (otomatis)')."\n"
            .'7 Catatan: '.($d['catatan'] ?? '-')."\n"
            .($this->belumDiubah($sesi)
                ? "\nLaporan ini sudah tersimpan. Kalau sudah benar, ketik *menu*.\nKalau ada yang salah, balas *ubah* dan nomornya, contoh: *ubah 4*."
                : 'Balas *ya* untuk simpan, atau *ubah 4* untuk memperbaiki isian nomor 4.');
    }

    private function belumDiubah(array $sesi): bool
    {
        return isset($sesi['mq']['lama']) && ! $sesi['mq']['ubah'];
    }

    private function tahunPelajaran(array $sesi): string
    {
        return $sesi['mq']['tp'] ?? SimpanLaporanBulanan::tahunPelajaran(now(config('app.zona_lokal'))->startOfMonth());
    }

    private function tersimpan(Kelompok $kelompok, array $sesi): ?LaporanMunaqosah
    {
        return LaporanMunaqosah::where([
            'kelompok_id' => $kelompok->id, 'tahun_pelajaran' => $this->tahunPelajaran($sesi),
            'semester' => $sesi['mq']['data']['semester'], 'jenjang' => $sesi['mq']['data']['jenjang'],
        ])->first();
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

    public function pertanyaan(array $sesi): string
    {
        $no = $sesi['mq']['no'];
        $jenjang = LaporanMunaqosah::JENJANG[$sesi['mq']['data']['jenjang'] ?? ''] ?? '';
        $teks = match ($no) {
            1 => 'Laporan hasil munaqosah *Semester* berapa? (1 atau 2)',
            2 => 'Pilih *jenjang* ('.collect(array_values(LaporanMunaqosah::JENJANG))->map(fn ($j, $i) => ($i + 1).' '.$j)->implode(', ').')',
            3 => "Jumlah peserta munaqosah *{$jenjang}*?\nJika tidak ada peserta, balas 0.",
            4 => 'Jumlah santri *lulus*?',
            5 => 'Jumlah santri *mengulang*?',
            6, 7 => 'Kendala/catatan singkat? (balas *tidak ada* bila kosong)',
        };

        return '['.min($no, 6)."/6] {$teks}";
    }

    private function galat(array $sesi, string $galat): string
    {
        return "Belum terbaca 🙏 {$galat}\n\n".$this->pertanyaan($sesi);
    }
}
