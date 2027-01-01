<?php

namespace App\Console\Commands;

use App\Models\Jamaah;
use App\Models\Kegiatan;
use App\Models\Kelompok;
use App\Models\LaporanMunaqosah;
use App\Models\Setting;
use App\Support\NomorWa;
use App\Support\RekapMunaqosah;
use App\Support\SimpanLaporanBulanan;
use App\Support\WaGateway;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class IngatkanLaporan extends Command
{
    protected $signature = 'laporan:ingatkan';

    protected $description = 'Ingatkan koordinator WA kelompok yang belum mengirim laporan bulanan';

    public function handle(): int
    {
        $setelan = Setting::semua();
        if ($setelan[Setting::PENGINGAT_AKTIF] !== '1' || $setelan[Setting::BOT_WA_AKTIF] !== '1') {
            return self::SUCCESS;
        }

        $sekarang = Kegiatan::sekarangLokal();
        $tanggal = array_map('intval', explode(',', $setelan[Setting::PENGINGAT_TANGGAL]));
        if (! in_array($sekarang->day, $tanggal, true) || $sekarang->format('H:i') < $setelan[Setting::PENGINGAT_JAM]) {
            return self::SUCCESS;
        }

        $nomorUji = $setelan[Setting::PENGINGAT_NOMOR_UJI];
        $uji = $nomorUji !== '';
        if ($uji && ($nomorUji = NomorWa::normalisasi($nomorUji)) === '') {
            $this->error('Nomor WA uji tidak valid.');

            return self::FAILURE;
        }

        $bulan = $sekarang->copy()->startOfMonth()->subMonth();
        $namaBulan = $bulan->locale('id')->translatedFormat('F Y');
        $periode = $bulan->format('Y-m');
        $hari = $sekarang->toDateString();
        $template = $setelan[$sekarang->day === max($tanggal) ? Setting::PENGINGAT_TEKS_AKHIR : Setting::PENGINGAT_TEKS];

        $batas = $setelan[Setting::BATAS_LAPOR_TGL];
        // Yang baru lapor sebagian diingatkan mulai tanggal kedua: di tanggal pertama mereka masih mengisi.
        $ingatkanSebagian = count($tanggal) === 1 || $sekarang->day !== min($tanggal);

        $kelompok = Kelompok::withWhereHas('koordinatorWa')
            ->with(['laporanBulanan' => fn ($query) => $query->untukBulan($bulan)])
            ->lazyById();

        foreach ($kelompok as $grup) {
            if ($grup->laporanBulanan->isEmpty()) {
                $pesan = strtr($template, [
                    '{kelompok}' => $grup->nama,
                    '{bulan}' => $namaBulan,
                    '{batas}' => $batas,
                ]);
                // Yang sudah lapor munaqosah mengira laporan bulanannya ikut beres: akui dulu, baru tagih.
                if ($masuk = RekapMunaqosah::jenjangMasuk($grup->id, $bulan)) {
                    $semua = count(LaporanMunaqosah::JENJANG);
                    $terima = 'Hasil munaqosah sudah kami terima'.($masuk < $semua ? " {$masuk} dari {$semua} jenjang" : '').", terima kasih.\n\n";
                    $pesan = preg_replace('/^([^\n]{0,40}?🙏)\s*/u', '$1 '.$terima, $pesan, 1, $adaSalam);
                    $pesan = $adaSalam ? $pesan : $terima.$pesan;
                }
            } elseif ($ingatkanSebagian && $kurang = self::kurang($grup, $bulan)) {
                $pesan = "Assalamualaikum 🙏 Laporan bulanan {$namaBulan} kelompok *{$grup->nama}* sudah masuk {$grup->laporanBulanan->count()} jenjang, terima kasih.\n"
                    .'Yang belum: '.implode(', ', $kurang).'.'
                    .($sekarang->day <= (int) $batas ? "\nBatas lapor tgl {$batas}." : '')
                    ."\n\nBalas *1* untuk melanjutkan.";
            } else {
                continue;
            }

            $tujuan = $uji ? ["uji:{$grup->id}" => $nomorUji] : $grup->koordinatorWa->pluck('no_hp', 'id');
            foreach ($tujuan as $penerima => $nomor) {
                // Gateway bisa menerima pesan meski responsnya gagal. Simpan kunci untuk
                // semua percobaan agar scheduler tidak mengirim ulang pada hari yang sama.
                if (! Cache::add("laporan:ingatkan:{$penerima}:{$periode}:{$hari}", true, now()->addDays(2))) {
                    continue;
                }

                if (! WaGateway::kirim($nomor, $uji ? '[UJI] '.$pesan : $pesan)) {
                    Log::warning('Gagal mengirim pengingat laporan WA.', [
                        'kelompok_id' => $grup->id,
                        'penerima' => $penerima,
                        'periode' => $periode,
                    ]);
                }
            }
        }

        return self::SUCCESS;
    }

    /** Jenjang yang diketahui ada santrinya (data jamaah atau peserta munaqosah) tetapi belum dilaporkan bulan ini. */
    public static function kurang(Kelompok $kelompok, Carbon $bulan): array
    {
        $ada = Jamaah::where('kelompok_id', $kelompok->id)->where('aktif', true)->whereNotNull('jenjang')->distinct()->pluck('jenjang')
            ->merge(LaporanMunaqosah::where('kelompok_id', $kelompok->id)->where('peserta', '>', 0)
                ->where('tahun_pelajaran', SimpanLaporanBulanan::tahunPelajaran($bulan))->pluck('jenjang'))
            ->diff($kelompok->laporanBulanan->pluck('jenjang'));

        return str_replace('Caberawit ', '', array_values(array_intersect_key(Jamaah::JENJANG, $ada->flip()->all())));
    }
}
