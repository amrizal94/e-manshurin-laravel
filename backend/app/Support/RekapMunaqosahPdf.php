<?php

namespace App\Support;

use Dompdf\Dompdf;
use Dompdf\Options;
use Throwable;

class RekapMunaqosahPdf
{
    public function kirim(string $target, array $rekap, string $caption, string $cadangan): void
    {
        try {
            $jam = now(config('app.zona_lokal'))->format('Hi');
            $nama = "rekap-munaqosah-semester-{$rekap['semester']}-{$jam}.pdf";
            if (WaGateway::kirimDokumen($target, $this->buat($rekap), $nama, $caption)) {
                return;
            }
        } catch (Throwable $e) {
            report($e);
        }

        WaGateway::kirim($target, $cadangan);
    }

    public function buat(array $rekap): string
    {
        $dibuat = now(config('app.zona_lokal'))->locale('id')->translatedFormat('j M Y H:i').' WIB';
        $pdf = new Dompdf(new Options(['isRemoteEnabled' => false, 'fontCache' => storage_path('framework/cache')]));
        $pdf->setPaper('A4', 'portrait');
        $pdf->loadHtml(view('pdf.rekap-munaqosah', compact('rekap', 'dibuat'))->render(), 'UTF-8');
        $pdf->render();
        $pdf->getCanvas()->page_script(function ($halaman, $jumlah, $canvas, $fontMetrics) {
            $font = $fontMetrics->getFont('DejaVu Sans');
            $teks = "Halaman {$halaman} dari {$jumlah}";
            $lebar = $fontMetrics->getTextWidth($teks, $font, 8);
            $canvas->text($canvas->get_width() - 28.35 - $lebar, $canvas->get_height() - 23, $teks, $font, 8, [0.3, 0.34, 0.39]);
        });

        return $pdf->output();
    }
}
