<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['acara', 'pengirim', 'nama', 'peran', 'kelompok_id', 'konfirmasi_at', 'hadir_at'])]
class PesertaAcara extends Model
{
    protected $table = 'peserta_acaras';

    public const PERAN = [
        'koordinator' => 'Koordinator guru generus',
        'mt' => 'MT',
        'ms' => 'MS',
        'ppg' => 'Pengurus PPG',
    ];

    protected function casts(): array
    {
        return ['konfirmasi_at' => 'datetime', 'hadir_at' => 'datetime'];
    }

    public function kelompok(): BelongsTo
    {
        return $this->belongsTo(Kelompok::class);
    }
}
