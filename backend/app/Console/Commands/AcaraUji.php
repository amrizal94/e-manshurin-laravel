<?php

namespace App\Console\Commands;

use App\Models\PesertaAcara;
use App\Support\AbsenAcaraWa;
use App\Support\RekapAcaraPdf;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;

class AcaraUji extends Command
{
    protected $signature = 'acara:uji {--pada= : Tanggal dan waktu WIB} {--pdf : Kirim PDF ke nomor bot sendiri}';

    protected $description = 'Uji daftar hadir WA dan rekap acara aktif';

    private const PENGIRIM = 'uji-acara-cli';

    public function handle(AbsenAcaraWa $bot, RekapAcaraPdf $pdf): int
    {
        $awal = Carbon::getTestNow();
        $acara = AbsenAcaraWa::acara();
        if ($acara === null) {
            $this->error('Belum ada acara.');

            return self::FAILURE;
        }
        $zona = config('app.zona_lokal');
        $peserta = PesertaAcara::where('pengirim', self::PENGIRIM);

        try {
            $buka = Carbon::parse($acara['tanggal'].' '.$acara['hadir_mulai'], $zona);
            $pada = $this->option('pada') ? Carbon::parse($this->option('pada'), $zona) : $buka->copy()->addMinute();
            Carbon::setTestNow($buka->subMinutes(10)->utc());
            $this->line('Sebelum dibuka: '.now($zona).' WIB');
            $this->line((string) $bot->balas(self::PENGIRIM, 'HADIR'));

            Carbon::setTestNow($pada->utc());
            $this->line('Waktu uji: '.now($zona).' WIB');
            if (! $this->daftar($bot, $acara)) {
                $this->error('Kehadiran belum tercatat.');

                return self::FAILURE;
            }

            $orang = (clone $peserta)->where('acara', $acara['kode'])->firstOrFail();
            $this->line("peran={$orang->peran} kelompok_id={$orang->kelompok_id} hadir_at={$orang->hadir_at}");
            $this->line('PDF tersedia: '.(RekapAcaraPdf::tersedia() ? 'ya' : 'tidak'));
            $view = $pdf->tampilan(now($zona));
            $data = $view->getData();
            $this->line('Slot: '.json_encode($data['slot']));
            $this->line('Ringkasan: '.json_encode($data['ringkasan']));
            $this->line('HTML memuat Uji Perintah: '.(str_contains($view->render(), 'Uji Perintah') ? 'ya' : 'tidak'));

            return $this->option('pdf') ? $this->kirimPdf($pdf) : self::SUCCESS;
        } finally {
            Carbon::setTestNow($awal);
            Cache::forget('wa:acara:'.$acara['kode'].':'.hash_hmac('sha256', self::PENGIRIM, config('app.key')));
            $this->line('Peserta uji dihapus: '.$peserta->delete());
        }
    }

    private function daftar(AbsenAcaraWa $bot, array $acara): bool
    {
        $this->line((string) $bot->balas(self::PENGIRIM, 'HADIR'));
        $pesan = $bot->balas(self::PENGIRIM, 'Uji Perintah');
        for ($i = 0; $i < 10 && $pesan !== null; $i++) {
            $this->line($pesan);
            if (str_contains($pesan, 'Kehadiran tercatat')) {
                return true;
            }
            if (str_contains($pesan, '*lokasi*')) {
                if ($acara['lokasi'] === null) {
                    return false;
                }
                [$lat, $lng] = $acara['lokasi'];
                $this->line((string) $bot->lokasi(self::PENGIRIM, $lat + 0.06, $lng));
                $pesan = $bot->lokasi(self::PENGIRIM, $lat, $lng);

                continue;
            }
            $jawab = match (true) {
                str_contains($pesan, 'pilih peran') => (string) (array_search('mt', array_keys(PesertaAcara::PERAN), true) + 1),
                str_contains($pesan, 'pilih *Desa*'), str_contains($pesan, 'pilih *Kelompok*') => '1',
                default => null,
            };
            if ($jawab === null) {
                return false;
            }
            $pesan = $bot->balas(self::PENGIRIM, $jawab);
        }

        return false;
    }

    private function kirimPdf(RekapAcaraPdf $pdf): int
    {
        $dokumen = 0;
        $gagal = false;
        Http::globalRequestMiddleware(function (RequestInterface $request) use (&$dokumen, &$gagal) {
            $body = json_decode((string) $request->getBody(), true);
            $type = $body['type'] ?? '';
            if ($type === 'document') {
                $dokumen++;
            }
            if ($type === 'text' && str_contains($body['message'] ?? '', 'Rekap gagal')) {
                $gagal = true;
            }
            $this->line(sprintf('type=%s filename=%s caption=%s ukuran=%d byte', $type, $body['filename'] ?? '', $body['caption'] ?? '', strlen(base64_decode($body['base64'] ?? ''))));

            return $request;
        });

        $mulai = hrtime(true);
        $pdf->kirim(config('services.wa.healthcheck_target'), self::PENGIRIM, 'uji');
        $sukses = $dokumen === 1 && ! $gagal;
        $this->line(sprintf('PDF %s (%.2f detik)', $sukses ? 'sukses' : 'GAGAL', (hrtime(true) - $mulai) / 1e9));

        return $sukses ? self::SUCCESS : self::FAILURE;
    }
}
