<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Satu halaman buku satu santri (jamaah_id + halaman), dari foto atau isi manual. */
#[Fillable([
    'kelompok_id', 'jenjang', 'tanggal', 'guru_nama', 'foto_path', 'status', 'hasil_baca',
    'galat', 'token_masuk', 'token_keluar', 'created_by', 'jamaah_id', 'halaman',
])]
class Penilaian extends Model
{
    public const STATUS = ['membaca', 'perlu_cek', 'tersimpan', 'gagal'];

    protected function casts(): array
    {
        return [
            'tanggal' => 'date',
            'hasil_baca' => 'array',
            'token_masuk' => 'integer',
            'token_keluar' => 'integer',
            'halaman' => 'integer',
        ];
    }

    public function jamaah(): BelongsTo
    {
        return $this->belongsTo(Jamaah::class);
    }

    public function kelompok(): BelongsTo
    {
        return $this->belongsTo(Kelompok::class);
    }

    public function pembuat(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function nilais(): HasMany
    {
        return $this->hasMany(PenilaianNilai::class);
    }
}
