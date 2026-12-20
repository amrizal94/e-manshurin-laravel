<?php

namespace App\Console\Commands;

use App\Models\Setting;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class Gladi extends Command
{
    protected $signature = 'gladi {aksi : mulai|selesai} {--coba}';

    protected $description = 'Semua laporan dan koordinator yang masuk selama gladi dianggap data gladi dan dihapus saat selesai';

    public function handle(): int
    {
        return match ($this->argument('aksi')) {
            'mulai' => $this->mulai(),
            'selesai' => $this->selesai(),
            default => $this->error('Aksi harus mulai atau selesai.') ?? self::INVALID,
        };
    }

    private function mulai(): int
    {
        $gladi = Setting::get('gladi');
        if ($gladi !== null) {
            $mulai = Carbon::parse(json_decode($gladi, true, flags: JSON_THROW_ON_ERROR)['mulai'])
                ->setTimezone(config('app.zona_lokal'))->format('d M H:i');
            $this->error("Mode gladi sudah aktif sejak {$mulai} WIB.");

            return self::FAILURE;
        }

        Setting::set('gladi', json_encode([
            'mulai' => now(config('app.timezone'))->toIso8601String(),
            'laporan_bulanan_id' => DB::table('laporan_bulanans')->max('id') ?? 0,
            'laporan_munaqosah_id' => DB::table('laporan_munaqosahs')->max('id') ?? 0,
            'koordinator_id' => DB::table('koordinator_was')->max('id') ?? 0,
            'kelompok_tanpa_kode' => DB::table('kelompoks')->whereNull('kode_daftar')->pluck('id'),
        ], JSON_THROW_ON_ERROR));
        $this->info('Mode gladi aktif: laporan tidak dikirim ke Monev. Sesudah gladi: php artisan gladi selesai');

        return self::SUCCESS;
    }

    private function selesai(): int
    {
        $gladi = Setting::get('gladi');
        if ($gladi === null) {
            $this->error('Mode gladi tidak aktif.');

            return self::FAILURE;
        }

        $awal = json_decode($gladi, true, flags: JSON_THROW_ON_ERROR);
        $coba = $this->option('coba');
        [$bulanan, $munaqosah, $koordinator, $kode, $diubah, $munaqosahDiubah] = DB::transaction(function () use ($awal, $coba) {
            $hapus = fn ($query) => $coba ? $query->count() : $query->delete();
            $bulanan = $hapus(DB::table('laporan_bulanans')->where('id', '>', $awal['laporan_bulanan_id']));
            $munaqosah = $hapus(DB::table('laporan_munaqosahs')->where('id', '>', $awal['laporan_munaqosah_id']));
            $koordinator = $hapus(DB::table('koordinator_was')->where('id', '>', $awal['koordinator_id']));

            $kelompok = DB::table('kelompoks')->whereIn('id', $awal['kelompok_tanpa_kode'])->whereNotNull('kode_daftar');
            $kode = $coba ? $kelompok->count() : $kelompok->update([
                'kode_daftar' => null,
                'kode_daftar_kedaluwarsa_at' => null,
            ]);

            // Laporan lama yang tertimpa jangan dikirim lagi agar angka asli di Sheets tetap utuh.
            $mulai = Carbon::parse($awal['mulai'])->setTimezone(config('app.timezone'));
            $diubah = DB::table('laporan_bulanans')->where('id', '<=', $awal['laporan_bulanan_id'])
                ->where('updated_at', '>=', $mulai)->orderBy('id')->pluck('id');
            $munaqosahDiubah = DB::table('laporan_munaqosahs')->where('id', '<=', $awal['laporan_munaqosah_id'])
                ->where('updated_at', '>=', $mulai)->orderBy('id')->pluck('id');
            if (! $coba) {
                DB::table('laporan_bulanans')->whereIn('id', $diubah)->update(['sheet_kirim_at' => DB::raw('updated_at')]);
                Setting::where('key', 'gladi')->delete();
            }

            return [$bulanan, $munaqosah, $koordinator, $kode, $diubah, $munaqosahDiubah];
        });

        $awalan = $coba ? '[coba] ' : '';
        if ($diubah->isNotEmpty()) {
            $this->warn("{$awalan}Peringatan: laporan id {$diubah->implode(',')} diubah selama gladi; minta kelompoknya lapor ulang.");
        }
        if ($munaqosahDiubah->isNotEmpty()) {
            $this->warn("{$awalan}Peringatan: laporan munaqosah id {$munaqosahDiubah->implode(',')} diubah selama gladi; minta kelompoknya lapor ulang.");
        }
        $this->info("{$awalan}Dihapus: {$bulanan} laporan bulanan, {$munaqosah} laporan munaqosah, {$koordinator} koordinator; kode dikosongkan {$kode} kelompok. Monev jalan lagi menit berikutnya.");

        return self::SUCCESS;
    }
}
