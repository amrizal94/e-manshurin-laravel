<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PesertaAcara;
use App\Support\AbsenAcaraWa;
use App\Support\RekapAcara;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class AcaraController extends Controller
{
    public function rekap(Request $request): JsonResponse
    {
        $data = RekapAcara::data($request->user());
        $data['acara']['konfirmasi'] = (bool) (AbsenAcaraWa::acara()['konfirmasi'] ?? true);
        $data['slot'] = collect(RekapAcara::slot())->map(fn ($label, $key) => compact('key', 'label'))->values();
        $orang = fn (PesertaAcara $peserta) => $peserta->only(['nama', 'peran', 'konfirmasi_at', 'hadir_at']);

        $data['kelompok'] = $data['kelompok']->map(function (array $kelompok) use ($orang) {
            foreach (array_keys(RekapAcara::SLOT) as $slot) {
                $kelompok[$slot] = $kelompok[$slot]->map($orang);
            }

            return $kelompok;
        });
        $data['ppg'] = $data['ppg']->map($orang);

        return response()->json(['success' => true, 'message' => 'OK', 'data' => $data]);
    }

    public function ekspor(Request $request): Response
    {
        $data = RekapAcara::data($request->user());
        $csv = fopen('php://temp', 'r+');
        fputcsv($csv, ['desa', 'kelompok', 'slot', 'peran', 'nama', 'nomor', 'konfirmasi (WIB)', 'hadir (WIB)'], escape: '', eol: "\r\n");

        foreach ($data['kelompok'] as $kelompok) {
            foreach (RekapAcara::slot() as $slot => $label) {
                $pesertaSlot = $kelompok[$slot];
                foreach ($pesertaSlot->isEmpty() ? [null] : $pesertaSlot as $peserta) {
                    $this->tulisBaris($csv, $kelompok['desa'], $kelompok['nama'], $label, $peserta);
                }
            }
        }
        foreach ($data['ppg'] as $peserta) {
            $this->tulisBaris($csv, '', '', 'PPG', $peserta);
        }

        rewind($csv);
        $isi = "\u{FEFF}sep=,\r\n".stream_get_contents($csv);
        fclose($csv);

        return response($isi, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="absensi-'.AbsenAcaraWa::acara()['kode'].'.csv"',
        ]);
    }

    private function tulisBaris($csv, string $desa, string $kelompok, string $slot, ?PesertaAcara $peserta): void
    {
        $nama = $peserta?->nama ?? '';
        // Excel dapat membaca masukan peserta sebagai rumus meskipun fputcsv mengapitnya dengan kutip.
        if (preg_match('/^[=+@\t\r-]/', $nama)) {
            $nama = "'".$nama;
        }

        $zona = config('app.zona_lokal');
        fputcsv($csv, [
            $desa,
            $kelompok,
            $slot,
            PesertaAcara::PERAN[$peserta?->peran] ?? '',
            $nama,
            $peserta ? "\t{$peserta->pengirim}" : '', // tab: Excel tak mengubah nomor jadi 6,28E+12
            $peserta?->konfirmasi_at?->setTimezone($zona)->format('Y-m-d H:i'),
            $peserta?->hadir_at?->setTimezone($zona)->format('Y-m-d H:i'),
        ], escape: '', eol: "\r\n");
    }
}
