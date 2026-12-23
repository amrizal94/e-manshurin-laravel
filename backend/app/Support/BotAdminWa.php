<?php

namespace App\Support;

use App\Models\Kelompok;
use App\Models\LaporanBulanan;
use App\Models\LaporanMunaqosah;
use App\Models\Setting;
use Illuminate\Support\Collection;

class BotAdminWa
{
    public function balas(string $nomor, string $pesan, bool $koordinator): ?string
    {
        $perintah = strtolower($pesan);
        $rekap = match ($perintah) {
            'rekap laporan', 'rekap bulanan', 'rekap laporan bulanan' => '1',
            default => preg_match('/^rekap\s+'.BotLaporanWa::MUNAQOSAH.'$/D', $perintah) ? '2' : null,
        };
        if ($nomor === '' || ($koordinator && ! $rekap)) {
            return null;
        }

        $admin = json_decode(Setting::get(Setting::WA_ADMIN, ''));
        $daerah = is_object($admin) ? ($admin->{$nomor} ?? null) : null;
        if (! is_int($daerah) || $daerah < 1) {
            return null;
        }

        $pilihan = $rekap ?? $perintah;
        if (! in_array($pilihan, ['1', '2', 'lalu'], true)) {
            return "Assalamualaikum 🙏 *E-Manshurin* · Admin\n1. Rekap laporan bulanan\n2. Rekap munaqosah\nBalas angka 1 atau 2.";
        }

        $kelompok = RekapMunaqosah::kelompok(Kelompok::whereHas('desa', fn ($q) => $q->where('daerah_id', $daerah)));

        return $pilihan === '2' ? $this->munaqosah($kelompok) : $this->bulanan($kelompok, $pilihan === 'lalu');
    }

    private function bulanan(Collection $kelompok, bool $lalu): string
    {
        $bulan = now(config('app.zona_lokal'))->startOfMonth();
        if ($lalu) {
            $bulan->subMonth();
        }
        $masuk = LaporanBulanan::untukBulan($bulan)->whereIn('kelompok_id', $kelompok->pluck('id'))
            ->distinct()->pluck('kelompok_id')->flip();
        $baris = $kelompok->map(fn ($k) => $k + ['jumlah' => (int) $masuk->has($k['id'])]);
        $nama = $bulan->locale('id')->translatedFormat('F Y');

        return "📊 *Laporan bulanan · {$nama}*\nSudah lapor: {$masuk->count()} dari {$kelompok->count()} kelompok"
            .$this->perDesa($baris, 1)."\n\n"
            .($lalu ? 'Ketik *menu* untuk kembali.' : 'Balas *lalu* untuk bulan lalu, atau *menu*.');
    }

    private function munaqosah(Collection $kelompok): string
    {
        $rekap = RekapMunaqosah::hitung($kelompok, RekapMunaqosah::berjalan());
        $r = $rekap['ringkasan'];

        return "📊 *Munaqosah · Semester {$rekap['semester']}*\n"
            ."Lengkap {$r['lengkap']} · sebagian {$r['sebagian']} · belum {$r['belum_lapor']} (dari {$r['kelompok']} kelompok)\n"
            ."Peserta {$r['peserta']} · lulus {$r['lulus']} · mengulang {$r['mengulang']} · tidak hadir {$r['tidak_hadir']}"
            .$this->perDesa(collect($rekap['baris']), count(LaporanMunaqosah::JENJANG))
            ."\n\nRincian ada di web: Kurikulum > Munaqosah.";
    }

    private function perDesa(Collection $baris, int $target): string
    {
        $teks = '';
        foreach ($baris->groupBy('desa_id') as $desa) {
            $status = ['✅' => [], '🟡' => [], '❌' => []];
            foreach ($desa as $k) {
                $n = $k['jumlah'];
                $ikon = $n === 0 ? '❌' : ($n === $target ? '✅' : '🟡');
                $status[$ikon][] = $k['nama'].($n && $target > 1 ? " ({$n}/{$target})" : '');
            }
            $sudah = $desa->count() - count($status['❌']);
            $teks .= "\n\n*{$desa->first()['desa']} {$sudah}/{$desa->count()}*";
            foreach ($status as $ikon => $nama) {
                if ($nama) {
                    $teks .= "\n{$ikon} ".implode(', ', $nama);
                }
            }
        }

        return $teks;
    }
}
