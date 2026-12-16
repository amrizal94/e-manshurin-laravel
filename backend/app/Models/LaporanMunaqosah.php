<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** Rekap hasil munaqosah (lembar "Rekap Hasil Munaqosah"): satu per kelompok x tahun pelajaran x semester x jenjang. */
#[Fillable([
    'kelompok_id', 'koordinator_wa_id', 'tahun_pelajaran', 'semester', 'jenjang',
    'peserta', 'lulus', 'mengulang', 'tidak_hadir', 'catatan',
])]
class LaporanMunaqosah extends Model
{
    /** Jenjang munaqosah Caberawit, urut nomor pilihan di bot. */
    public const JENJANG = [
        'paud_tk' => 'PAUD-TK',
        'caberawit_1' => 'Kelas 1',
        'caberawit_2' => 'Kelas 2',
        'caberawit_3' => 'Kelas 3',
        'caberawit_4' => 'Kelas 4',
        'caberawit_5' => 'Kelas 5',
        'caberawit_6' => 'Kelas 6',
    ];
}
