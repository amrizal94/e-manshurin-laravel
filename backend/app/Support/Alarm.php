<?php

namespace App\Support;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Alarm ke admin lewat WA (device lain) dan Telegram: jalur yang tidak ikut mati waktu WA E-Manshurin mati.
 * Tetap masuk log supaya jejaknya ada meski bot belum dikonfigurasi. Tidak pernah melempar.
 */
class Alarm
{
    public static function kirim(string $pesan): void
    {
        Log::error($pesan);

        $admin = config('services.wa.kabar_admin');
        $kunci = config('services.wa.kabar_api_key');
        if ($admin && $kunci && ! WaGateway::kirim($admin, $pesan, $kunci)) {
            Log::warning('Alarm WA ke admin gagal terkirim.');
        }

        $token = config('services.telegram.bot_token');
        $chatId = config('services.telegram.chat_id');

        if (! $token || ! $chatId) {
            return;
        }

        try {
            Http::timeout(10)->post("https://api.telegram.org/bot{$token}/sendMessage", [
                'chat_id' => $chatId,
                'text' => $pesan,
            ]);
        } catch (\Throwable $e) {
            // Pesan galat sambungan memuat URL lengkap, termasuk token bot: jangan sampai ke log.
            Log::warning('Alarm Telegram gagal: '.str_replace($token, '***', $e->getMessage()));
        }
    }
}
