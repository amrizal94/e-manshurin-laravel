<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['kode', 'nama', 'daerah_id', 'konfirmasi_mulai', 'tanggal', 'hadir_mulai', 'lat', 'lng', 'radius_m', 'konfirmasi', 'peran', 'penutup'])]
class Acara extends Model
{
    protected $table = 'acaras';

    protected function casts(): array
    {
        return ['tanggal' => 'date', 'konfirmasi_mulai' => 'date', 'konfirmasi' => 'boolean', 'lat' => 'float', 'lng' => 'float'];
    }

    public function daerah(): BelongsTo
    {
        return $this->belongsTo(Daerah::class);
    }
}
