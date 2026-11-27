<?php

namespace App\Console\Commands;

use App\Models\Penilaian;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Menghapus foto lembar penilaian yang berumur lebih dari 6 bulan.
 *
 * Hanya berkas dan foto_path yang hilang; nilai, status, dan hasil baca tetap. Folder
 * latih/ (bahan latih) bukan foto penilaian, jadi tidak disentuh.
 */
class HapusFotoPenilaian extends Command
{
    protected $signature = 'kurikulum:hapus-foto';

    protected $description = 'Menghapus foto penilaian yang berumur lebih dari 6 bulan (nilainya tetap)';

    public function handle(): int
    {
        $batas = now()->subMonths(6);
        $jumlah = 0;

        Penilaian::whereNotNull('foto_path')
            ->where('created_at', '<', $batas)
            ->chunkById(100, function ($baris) use (&$jumlah) {
                foreach ($baris as $penilaian) {
                    // delete() pada berkas yang sudah tidak ada tidak galat; foto_path tetap dikosongkan.
                    Storage::disk('local')->delete($penilaian->foto_path);
                    $penilaian->update(['foto_path' => null]);
                    $jumlah++;
                }
            });

        $this->info("Foto penilaian dihapus: {$jumlah}");

        return self::SUCCESS;
    }
}
