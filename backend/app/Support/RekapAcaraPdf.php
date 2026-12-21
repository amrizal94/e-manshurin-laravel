<?php

namespace App\Support;

use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Throwable;

class RekapAcaraPdf
{
    public static function tersedia(?string $kode = null): bool
    {
        $acara = AbsenAcaraWa::acara($kode);
        if ($acara === null) {
            return false;
        }
        $zona = config('app.zona_lokal');
        $hari = now($zona)->toDateString();
        $akhir = Carbon::parse($acara['tanggal'], $zona)->addDays(7)->toDateString();

        return $hari >= $acara['konfirmasi_mulai'] && $hari <= $akhir;
    }

    public function tampilan(Carbon $dibuat, ?string $kode = null): View
    {
        $data = RekapAcara::data(kode: $kode);
        $kelompok = $data['kelompok'];
        $acara = $data['acara'];
        $kolom = RekapAcara::slot($acara);
        $slot = array_keys($kolom);
        // Daftar hadir baru dibuka pukul hadir_mulai; sebelumnya "lengkap" = semua slot terkonfirmasi.
        $hariAcara = $acara !== null && ($dibuat->toDateString() > $acara['tanggal']
            || ($dibuat->toDateString() === $acara['tanggal'] && $dibuat->format('H:i') >= $acara['hadir_mulai']));
        $perDesa = $kelompok->map(function (array $baris) use ($slot, $hariAcara) {
            $slotHadir = 0;
            $slotTerisi = 0;
            foreach ($slot as $kunci) {
                $slotHadir += (int) $baris[$kunci]->contains(fn ($orang) => $orang->hadir_at !== null);
                $slotTerisi += (int) $baris[$kunci]->isNotEmpty();
            }
            $baris['lengkap'] = ($hariAcara ? $slotHadir : $slotTerisi) === count($slot);

            return $baris;
        })->groupBy('desa_id');

        $desa = $data['desa']->map(function ($desa) use ($perDesa) {
            $daftar = $perDesa->get($desa->id, collect());

            return ['nama' => $desa->nama, 'kelompok' => $daftar, 'lengkap' => $daftar->where('lengkap', true)->count()];
        });
        // Ringkasan = jumlah ORANG (permintaan panitia 16 Des), bukan slot kelompok; termasuk pengurus PPG.
        $orang = $kelompok->flatMap(fn (array $baris) => collect($slot)->flatMap(fn ($kunci) => $baris[$kunci]))->concat($data['ppg']);
        $ringkasan = [
            'Konfirmasi' => $orang->whereNotNull('konfirmasi_at')->count().' orang',
            'Hadir' => $orang->whereNotNull('hadir_at')->count().' orang',
            'Kelompok lengkap' => $desa->sum('lengkap').'/'.$kelompok->count(),
        ];

        if (($acara['konfirmasi'] ?? true) === false) {
            unset($ringkasan['Konfirmasi']);
        }

        return view('pdf.rekap-absensi', [
            'nama' => $acara['nama'] ?? 'Belum ada acara',
            'tanggal' => $acara ? Carbon::parse($acara['tanggal'])->locale('id')->translatedFormat('l, j F Y') : '',
            'acara' => $acara,
            'dibuat' => $dibuat->copy()->locale('id')->translatedFormat('j M Y H:i').' WIB',
            'zona' => $dibuat->getTimezone()->getName(),
            'ringkasan' => $ringkasan,
            'desa' => $desa,
            'slot' => $kolom,
            'ppg' => $data['ppg'],
        ]);
    }

    public function kirim(string $target, string $kunci, string $token, ?string $kode = null): void
    {
        try {
            $dibuat = now(config('app.zona_lokal'));
            $view = $this->tampilan($dibuat, $kode);
            $data = $view->getData();
            $pdf = new Dompdf(new Options(['isRemoteEnabled' => false, 'fontCache' => storage_path('framework/cache')]));
            $pdf->setPaper('A4', 'portrait');
            $pdf->loadHtml($view->render(), 'UTF-8');
            $pdf->render();
            $pdf->getCanvas()->page_script(function ($halaman, $jumlah, $canvas, $fontMetrics) use ($data) {
                $font = $fontMetrics->getFont('DejaVu Sans');
                $teks = "Dibuat {$data['dibuat']}  |  Halaman {$halaman} dari {$jumlah}";
                $lebar = $fontMetrics->getTextWidth($teks, $font, 8);
                $canvas->text($canvas->get_width() - 28.35 - $lebar, $canvas->get_height() - 23, $teks, $font, 8, [0.3, 0.34, 0.39]);
            });
            $caption = collect($data['ringkasan'])->map(fn ($angka, $label) => "{$label} {$angka}")->implode(' · ');

            $tanggal = $data['acara'] ? strtolower(Carbon::parse($data['acara']['tanggal'])->locale('id')->translatedFormat('jM')) : 'kosong';
            if (WaGateway::kirimDokumen($target, $pdf->output(), 'rekap-absensi-'.$tanggal.'-'.$dibuat->format('Hi').'.pdf', $caption)) {
                return;
            }
        } catch (Throwable $e) {
            report($e);
        }

        if (Cache::get($kunci) === $token) {
            Cache::forget($kunci);
        }
        WaGateway::kirim($target, 'Rekap gagal dikirim. Coba lagi ya 🙏');
    }
}
