<?php

namespace App\Console\Commands;

use App\Models\Kelompok;
use App\Models\LaporanMunaqosah;
use App\Models\Setting;
use App\Support\RekapMunaqosah;
use App\Support\SheetsMonev;
use Generator;
use Illuminate\Console\Command;
use Throwable;

class KirimMunaqosahMonev extends Command
{
    protected $signature = 'monev:munaqosah';

    protected $description = 'Tulis ulang tab Rekap Munaqosah di spreadsheet Monev';

    public function handle(SheetsMonev $sheets): int
    {
        if (Setting::get('gladi') !== null) {
            $this->info('mode gladi: Monev ditahan');

            return self::SUCCESS;
        }

        try {
            $sheets->tulisMunaqosah($this->baris());
        } catch (Throwable $e) {
            $pesan = str_replace((string) config('services.monev.sheet_id'), '…', $e->getMessage());
            $this->error('Gagal mengirim rekap munaqosah ke Monev: '.$pesan);

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function baris(): Generator
    {
        yield RekapMunaqosah::KOLOM;

        $kelompok = RekapMunaqosah::kelompok(Kelompok::query());
        $periode = LaporanMunaqosah::distinct()->get(['tahun_pelajaran', 'semester'])->toBase()
            ->map(fn ($l) => ['tahun_pelajaran' => $l->tahun_pelajaran, 'semester' => (int) $l->semester])
            ->push(RekapMunaqosah::berjalan())->unique()->sortBy([['tahun_pelajaran', 'desc'], ['semester', 'desc']]);
        foreach ($periode as $p) {
            yield from RekapMunaqosah::rincian(RekapMunaqosah::hitung($kelompok, $p));
        }
    }
}
