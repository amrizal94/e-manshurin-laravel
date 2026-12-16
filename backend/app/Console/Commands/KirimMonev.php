<?php

namespace App\Console\Commands;

use App\Models\LaporanBulanan;
use App\Models\Setting;
use App\Support\SheetsMonev;
use Illuminate\Console\Command;
use Illuminate\Http\Client\RequestException;
use Throwable;

/**
 * Mengirim laporan bulanan yang baru/berubah ke spreadsheet Monev (satu baris per laporan).
 *
 * Laporan dianggap perlu dikirim bila belum pernah terkirim atau diubah sesudah kirim terakhir.
 * Satu laporan gagal tidak menghentikan yang lain; yang gagal dicoba lagi di putaran berikutnya.
 */
class KirimMonev extends Command
{
    public const PER_PUTARAN = 25;

    protected $signature = 'monev:kirim';

    protected $description = 'Mengirim laporan bulanan yang baru atau berubah ke spreadsheet Monev';

    public function handle(SheetsMonev $monev): int
    {
        if (Setting::get('gladi') !== null) {
            $this->info('mode gladi: Monev ditahan');

            return self::SUCCESS;
        }

        $terkirim = 0;
        $gagal = 0;

        $laporan = LaporanBulanan::with('kelompok')
            ->where(fn ($q) => $q->whereNull('sheet_kirim_at')->orWhereColumn('sheet_kirim_at', '<', 'updated_at'))
            // Kuota Sheets 60 baca + 60 tulis per menit per akun; tiap laporan = 1 baca + 1 tulis. Yang pernah gagal
            // (tab tak ada, penuh) di belakang supaya tidak menghabiskan jatah laporan baru tiap menit.
            ->orderByRaw('sheet_galat is not null')->orderBy('id')
            ->limit(self::PER_PUTARAN)
            ->get();

        foreach ($laporan as $l) {
            // Diambil sebelum menulis: bila laporan diubah selagi terkirim, updated_at di DB sudah lebih baru
            // dan putaran berikutnya mengirimnya ulang.
            $dimuat = $l->updated_at;
            $tab = 'Kel. '.$l->kelompok->nama;

            try {
                $baris = $monev->baris($tab, $l);
                if ($baris === null) {
                    $l->sheet_galat = "tab {$tab} penuh (baris 8–300)";
                    $gagal++;
                } else {
                    $monev->tulis($tab, $baris, $l);
                    $l->sheet_baris = $baris;
                    $l->sheet_galat = null;
                    $l->sheet_kirim_at = $dimuat;
                    $terkirim++;
                }
            } catch (RequestException $e) {
                // Google menjawab 400 "Unable to parse range" bila tab tidak ada; 400 lain galat biasa.
                $ada = ! ($e->response->status() === 400 && str_contains($e->response->body(), 'Unable to parse range'));
                // Pesan RequestException sudah dipotong Laravel (body 120 huruf); kolomnya text.
                $l->sheet_galat = $ada ? $e->getMessage() : "tab {$tab} tidak ada";
                $gagal++;
            } catch (Throwable $e) {
                // Galat sambungan memuat URL berisi ID spreadsheet; kolom ini tampil di web akun kelompok.
                $l->sheet_galat = str_replace((string) config('services.monev.sheet_id'), '…', $e->getMessage());
                $gagal++;
            }

            // updated_at tidak boleh ikut naik: laporan akan terkirim ulang tiap menit dan tanggal lapor berubah.
            $l->timestamps = false;
            $l->saveQuietly();
        }

        $this->info("terkirim {$terkirim}, gagal {$gagal}");

        return self::SUCCESS;
    }
}
