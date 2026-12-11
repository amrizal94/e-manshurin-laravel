<?php

namespace App\Console\Commands;

use App\Models\Kegiatan;
use App\Models\Kelompok;
use App\Models\Setting;
use App\Support\NomorWa;
use App\Support\WaGateway;
use Illuminate\Console\Command;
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

        $kelompok = Kelompok::withWhereHas('koordinatorWa')
            ->whereDoesntHave('laporanBulanan', fn ($query) => $query->untukBulan($bulan))
            ->lazyById();

        foreach ($kelompok as $grup) {
            $pesan = strtr($template, [
                '{kelompok}' => $grup->nama,
                '{bulan}' => $namaBulan,
                '{batas}' => $setelan[Setting::BATAS_LAPOR_TGL],
            ]);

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
}
