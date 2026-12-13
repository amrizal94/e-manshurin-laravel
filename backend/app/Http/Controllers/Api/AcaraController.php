<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Daerah;
use App\Models\Kelompok;
use App\Models\PesertaAcara;
use App\Models\User;
use App\Support\AbsenAcaraWa;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;

class AcaraController extends Controller
{
    private const SLOT = ['koordinator' => 'Koordinator GG', 'mt_ms' => 'MT/MS'];

    public function rekap(Request $request): JsonResponse
    {
        $data = $this->data($request->user());
        $orang = fn (PesertaAcara $peserta) => $peserta->only(['nama', 'peran', 'konfirmasi_at', 'hadir_at']);

        $data['kelompok'] = $data['kelompok']->map(function (array $kelompok) use ($orang) {
            foreach (array_keys(self::SLOT) as $slot) {
                $kelompok[$slot] = $kelompok[$slot]->map($orang);
            }

            return $kelompok;
        });
        $data['ppg'] = $data['ppg']->map($orang);

        return response()->json(['success' => true, 'message' => 'OK', 'data' => $data]);
    }

    public function ekspor(Request $request): Response
    {
        $data = $this->data($request->user());
        $csv = fopen('php://temp', 'r+');
        fputcsv($csv, ['desa', 'kelompok', 'slot', 'peran', 'nama', 'nomor', 'konfirmasi (WIB)', 'hadir (WIB)'], escape: '', eol: "\r\n");

        foreach ($data['kelompok'] as $kelompok) {
            foreach (self::SLOT as $slot => $label) {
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
            'Content-Disposition' => 'attachment; filename="absensi-'.AbsenAcaraWa::ACARA['kode'].'.csv"',
        ]);
    }

    private function data(User $user): array
    {
        $daerah = Daerah::where('nama', AbsenAcaraWa::ACARA['daerah'])->value('id');
        $kelompoks = Kelompok::visibleTo($user)->whereRelation('desa', 'daerah_id', $daerah)->with('desa:id,nama')->orderBy('nama')->orderBy('id')
            ->get(['id', 'desa_id', 'nama'])->sortBy('desa.nama', SORT_NATURAL | SORT_FLAG_CASE)->values();
        $peserta = PesertaAcara::where('acara', AbsenAcaraWa::ACARA['kode'])->orderBy('nama')->orderBy('id');
        $perKelompok = (clone $peserta)->whereIn('kelompok_id', $kelompoks->pluck('id'))->get()->groupBy('kelompok_id');

        return [
            'acara' => Arr::only(AbsenAcaraWa::ACARA, ['nama', 'tanggal']),
            'kelompok' => $kelompoks->map(function (Kelompok $kelompok) use ($perKelompok) {
                $orang = $perKelompok->get($kelompok->id, collect());

                return [
                    'id' => $kelompok->id,
                    'desa' => $kelompok->desa->nama,
                    'nama' => $kelompok->nama,
                    'koordinator' => $orang->where('peran', 'koordinator')->values(),
                    'mt_ms' => $orang->whereIn('peran', ['mt', 'ms'])->values(),
                ];
            }),
            'ppg' => $user->desa_id || $user->kelompok_id || ($user->daerah_id && (int) $user->daerah_id !== (int) $daerah) ? collect() : $peserta->where('peran', 'ppg')->get(),
        ];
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
