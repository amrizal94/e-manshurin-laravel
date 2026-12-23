<?php

namespace App\Console\Commands;

use App\Models\Kegiatan;
use App\Support\Alarm;
use App\Support\WaGateway;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;

/**
 * Deteksi device WA yang mati diam-diam: proses gateway tetap hidup dan dashboard
 * tetap hijau, tapi sesi device E-Manshurin sudah logout — izin lewat WA berhenti
 * dibalas tanpa ada yang tahu sampai jamaah mengeluh. Satu-satunya tes yang bisa
 * dipercaya adalah mengirim pesan sungguhan ke nomor device itu sendiri.
 *
 * Alarmnya lewat device WA lain/Telegram, bukan device ini: percuma mengabari lewat jalur yang sedang mati.
 */
class WaHealthcheck extends Command
{
    protected $signature = 'wa:healthcheck';

    protected $description = 'Kirim pesan tes ke nomor device sendiri; alarm ke admin kalau WA mati';

    private const FLAG_MATI = 'wa_gateway_down';

    private const FLAG_BERKAS = 'wa_gateway_berkas_macet';

    public function handle(): int
    {
        $target = config('services.wa.healthcheck_target');

        if (! $target || ! config('services.wa.device_api_key')) {
            $this->info('WA belum dikonfigurasi — healthcheck dilewati.');

            return self::SUCCESS;
        }

        $pesan = '✅ healthcheck ' . Kegiatan::sekarangLokal()->format('d/m H:i');

        // Sekali gagal belum tentu mati — gateway sesekali sibuk. Yang dilaporkan hanya
        // gagal dua kali berturut-turut.
        foreach ([0, 5] as $jeda) {
            if ($jeda) {
                Sleep::for($jeda)->seconds();
            }

            if (WaGateway::kirim($target, $pesan)) {
                if (Cache::pull(self::FLAG_MATI)) {
                    Alarm::kirim('✅ WA E-Manshurin PULIH (' . Kegiatan::sekarangLokal()->format('d/m H:i') . ').');
                }
                $this->info('Gateway sehat.');

                return $this->ujiBerkas($target);
            }
        }

        // Sekali per insiden: cron jalan tiap jam, alarm tiap jam cuma bikin diabaikan.
        if (! Cache::has(self::FLAG_MATI)) {
            Alarm::kirim('🔴 WA E-Manshurin DOWN (' . Kegiatan::sekarangLokal()->format('d/m H:i') . ").\n"
                . "Izin lewat WA tidak dicatat dan tidak dibalas. Cek dashboard gateway, mungkin perlu scan QR ulang:\n"
                . config('services.wa.gateway_url') . '/dashboard');
            Cache::put(self::FLAG_MATI, now()->toDateTimeString(), now()->addDay());
        }

        $this->error('Gateway tidak merespons.');

        return self::FAILURE;
    }

    /** Kejadian 16 Des 2026: teks jalan tapi kirim berkas (PDF rekap) macet sampai device di-restart. */
    private function ujiBerkas(string $target): int
    {
        // PDF ditulis langsung, bukan dompdf: scheduler jalan sebagai root dan cache font dompdf jadi milik root.
        $pdf = "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n"
            ."2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n"
            ."3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 200 100]>>endobj\n"
            ."trailer<</Root 1 0 R>>\n%%EOF\n";

        foreach ([0, 5] as $jeda) {
            if ($jeda) {
                Sleep::for($jeda)->seconds();
            }

            if (WaGateway::kirimDokumen($target, $pdf, 'uji-berkas.pdf', '')) {
                if (Cache::pull(self::FLAG_BERKAS)) {
                    Alarm::kirim('✅ Kirim berkas WA E-Manshurin PULIH (' . Kegiatan::sekarangLokal()->format('d/m H:i') . ').');
                }

                return self::SUCCESS;
            }
        }

        if (! Cache::has(self::FLAG_BERKAS)) {
            Alarm::kirim('⚠️ WA E-Manshurin macet kirim berkas (' . Kegiatan::sekarangLokal()->format('d/m H:i') . "), teks masih jalan.\n"
                . 'Buka panel WA gateway, kartu E-Manshurin, lalu tekan Restart.');
            Cache::put(self::FLAG_BERKAS, now()->toDateTimeString(), now()->addDay());
        }

        $this->error('Kirim berkas gagal.');

        return self::FAILURE;
    }
}
