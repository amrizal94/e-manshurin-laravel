<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/** Laporan bulanan Form 4: satu per kelompok x jenjang x bulan, satu baris di tab "Kel. <kelompok>". */
#[Fillable([
    'kelompok_id', 'jenjang', 'bulan', 'tahun_pelajaran', 'guru_nama', 'jumlah_santri',
    'pertemuan_terlaksana', 'rata_hadir', 'persen_materi', 'nilai_rata', 'jumlah_tuntas',
    'lulus_munaqosah', 'kendala', 'uraian', 'tindak_lanjut', 'sheet_baris', 'sheet_kirim_at',
    'sheet_galat', 'created_by',
])]
class LaporanBulanan extends Model
{
    /** Pilihan "kendala utama" di Form 4; teksnya sama persis dengan yang dipakai spreadsheet. */
    public const KENDALA = [
        'Tidak ada kendala',
        'Kehadiran santri rendah',
        'Kekurangan guru / pengajar',
        'Waktu KBM terbatas',
        'Sarana / tempat belajar',
        'Buku / materi belum tersedia',
        'Kemampuan santri sangat beragam',
        'Dukungan orang tua kurang',
        'Media / HP / internet terbatas',
        'Santri sibuk sekolah / kegiatan lain',
        'Lainnya',
    ];

    protected function casts(): array
    {
        return [
            'bulan' => 'date',
            'jumlah_santri' => 'integer',
            'pertemuan_terlaksana' => 'integer',
            'rata_hadir' => 'decimal:1',
            'persen_materi' => 'decimal:2',
            'nilai_rata' => 'decimal:1',
            'jumlah_tuntas' => 'integer',
            'lulus_munaqosah' => 'integer',
            'sheet_baris' => 'integer',
            'sheet_kirim_at' => 'datetime',
        ];
    }

    public function scopeUntukBulan(Builder $query, Carbon $awal): Builder
    {
        return $query->whereDate('bulan', $awal->toDateString());
    }

    public function kelompok(): BelongsTo
    {
        return $this->belongsTo(Kelompok::class);
    }

    public function pembuat(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
