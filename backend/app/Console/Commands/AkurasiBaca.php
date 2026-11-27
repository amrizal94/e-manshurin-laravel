<?php

namespace App\Console\Commands;

use App\Models\Penilaian;
use App\Support\BahanLatih;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * Ketepatan berjalan pembaca lembar: bacaan dibandingkan dengan yang akhirnya disimpan guru, per bulan.
 *
 * Hanya penilaian tersimpan yang pernah dibaca (hasil_baca terisi). foto_path tidak disaring: T11 bisa
 * sudah menghapus fotonya, bacaannya tetap sah dibandingkan.
 */
class AkurasiBaca extends Command
{
    protected $signature = 'kurikulum:akurasi-baca {--bulan= : Format YYYY-MM, kosong = bulan ini}';

    protected $description = 'Ketepatan pembaca lembar nilai: bacaan vs nilai tersimpan, per bulan';

    public function handle(): int
    {
        $bulan = $this->option('bulan') ?: now()->format('Y-m');
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) $bulan)) {
            $this->error('Format --bulan harus YYYY-MM, mis. 2026-11.');

            return self::FAILURE;
        }

        $awal = Carbon::createFromFormat('!Y-m', $bulan);

        // whereDate, bukan where: sqlite menyimpan date sebagai "Y-m-d 00:00:00".
        $daftar = Penilaian::where('status', 'tersimpan')->whereNotNull('hasil_baca')
            ->whereDate('tanggal', '>=', $awal->toDateString())
            ->whereDate('tanggal', '<', $awal->copy()->addMonth()->toDateString())
            ->with('nilais')->orderBy('id')->get();

        $bagian = $benar = $ragu = $halamanBenar = 0;
        foreach ($daftar as $p) {
            $pasangan = BahanLatih::pasangan($p);
            foreach (array_values($p->hasil_baca['bagian'] ?? []) as $i => $b) {
                $bagian++;
                $benar += ($b['nilai'] ?? null) !== null && ($b['nilai'] ?? null) === ($pasangan[$i] ?? null);
                $ragu += ($b['yakin'] ?? null) !== true;
            }
            $halamanBenar += ($p->hasil_baca['halaman'] ?? null) === $p->halaman; // tersimpan = halaman selalu terisi
        }
        // Satu listing, bukan per penilaian. Nama "<id>_<urutan>_<nilai>.png": awalan id persis (1 tidak mengenai 12).
        $ids = $daftar->pluck('id')->flip();
        $latih = collect(Storage::disk('local')->files('latih'))
            ->filter(fn (string $f) => isset($ids[(int) explode('_', basename($f))[0]]))->count();

        if ($bagian === 0) {
            $this->info("Belum ada penilaian ber-foto tersimpan untuk bulan {$bulan}.");

            return self::SUCCESS;
        }

        $this->info("Bulan {$bulan}: {$daftar->count()} penilaian ber-foto tersimpan, {$bagian} bagian");
        $this->line('Nilai benar tanpa koreksi: '.$this->persen($benar, $bagian));
        $this->line('Ragu: '.$this->persen($ragu, $bagian));
        $this->line('Halaman benar: '.$this->persen($halamanBenar, $daftar->count()));
        $this->line("Berkas latih: {$latih}");

        return self::SUCCESS;
    }

    private function persen(int $x, int $dari): string
    {
        return number_format($x / $dari * 100, 1, ',', '.')."% ({$x}/{$dari})";
    }
}
