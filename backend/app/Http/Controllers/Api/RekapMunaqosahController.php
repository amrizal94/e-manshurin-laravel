<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Kelompok;
use App\Models\LaporanMunaqosah;
use App\Support\RekapMunaqosah;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\StreamedResponse;

class RekapMunaqosahController extends Controller
{
    private function data(Request $request, bool $pilihan = false): array
    {
        $filter = $request->validate([
            'tahun_pelajaran' => ['nullable', 'string', 'regex:~^\d{4}/\d{4}$~D'],
            'semester' => ['nullable', 'integer', 'in:1,2'],
            'desa_id' => ['nullable', 'integer', 'min:1'],
            'kelompok_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $kini = RekapMunaqosah::berjalan();
        $periode = [
            'tahun_pelajaran' => $filter['tahun_pelajaran'] ?? $kini['tahun_pelajaran'],
            'semester' => (int) ($filter['semester'] ?? $kini['semester']),
        ];
        $cakupan = RekapMunaqosah::kelompok(Kelompok::visibleTo($request->user()));
        $kelompok = $cakupan;
        if (isset($filter['desa_id'])) {
            $kelompok = $kelompok->where('desa_id', $filter['desa_id']);
        }
        if (isset($filter['kelompok_id'])) {
            $kelompok = $kelompok->where('id', $filter['kelompok_id']);
        }

        $data = RekapMunaqosah::hitung($kelompok, $periode);
        if ($pilihan) {
            $data['pilihan_kelompok'] = $cakupan;
            $data['pilihan_tp'] = LaporanMunaqosah::whereIn('kelompok_id', $cakupan->pluck('id'))
                ->distinct()->pluck('tahun_pelajaran')->push($kini['tahun_pelajaran'], $periode['tahun_pelajaran'])->unique()->sortDesc()->values();
        }

        return $data;
    }

    public function index(Request $request): JsonResponse
    {
        return response()->json(['success' => true, 'message' => 'OK', 'data' => $this->data($request, true)]);
    }

    public function ekspor(Request $request): StreamedResponse
    {
        $data = $this->data($request);
        $tp = str_replace('/', '-', $data['tahun_pelajaran']);

        return response()->streamDownload(function () use ($data) {
            $opsi = new Options;
            $opsi->setColumnWidthForRange(18, 1, 10);
            $opsi->setColumnWidth(36, 11, 12);
            $opsi->setColumnWidth(23, 13);
            $writer = new Writer($opsi);
            $writer->openToFile('php://output');
            // OpenSpout mengenali awalan "=" sebagai rumus, termasuk pada nama dan catatan.
            $tulis = fn (array $nilai) => $writer->addRow(new Row(array_map(
                fn ($v) => is_string($v) ? new StringCell($v, null) : Cell::fromValue($v), $nilai
            )));
            $writer->getCurrentSheet()->setName('Status Kelompok');
            $jenjang = array_values(LaporanMunaqosah::JENJANG);
            $tulis(['Desa', 'Kelompok', ...$jenjang, 'Progres', 'Status Kelompok', 'Jenjang Belum']);
            foreach ($data['baris'] as $k) {
                $tulis([
                    $k['desa'], $k['nama'], ...array_column($k['rincian'], 'status'),
                    $k['jumlah'].'/'.count($jenjang), $k['status'], implode(', ', $k['belum']),
                ]);
            }

            $writer->addNewSheetAndMakeItCurrent()->setName('Rincian');
            $tulis(RekapMunaqosah::KOLOM);
            foreach (RekapMunaqosah::rincian($data) as $baris) {
                $tulis($baris);
            }
            $writer->close();
        }, "munaqosah-{$tp}-semester-{$data['semester']}.xlsx", [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }
}
