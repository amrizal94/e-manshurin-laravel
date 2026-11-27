<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Nilai satu santri untuk satu aspek di satu lembar penilaian (10-100). */
#[Fillable(['penilaian_id', 'jamaah_id', 'aspek', 'nilai'])]
class PenilaianNilai extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return ['nilai' => 'integer'];
    }

    public function penilaian(): BelongsTo
    {
        return $this->belongsTo(Penilaian::class);
    }

    public function jamaah(): BelongsTo
    {
        return $this->belongsTo(Jamaah::class);
    }
}
