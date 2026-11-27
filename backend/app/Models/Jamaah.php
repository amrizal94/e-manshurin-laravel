<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

#[Fillable([
    'kelompok_id', 'nama_lengkap', 'nama_panggilan', 'jenis_kelamin',
    'tempat_lahir', 'tanggal_lahir', 'alamat', 'no_hp', 'kategori_usia',
    'pekerjaan', 'status_mubaligh', 'pengurus_4s', 'status_kk', 'kode_keluarga',
    'kepala_keluarga_id', 'aktif', 'keterangan_tidak_aktif', 'jenjang',
])]
class Jamaah extends Model
{
    use LogsActivity;

    protected $table = 'jamaahs';

    protected $appends = ['usia'];

    /** Jenjang kelas mengaji: kunci -> label persis tab "Daftar" spreadsheet Monev. */
    public const JENJANG = [
        'paud_tk' => 'PAUD-TK',
        'caberawit_1' => 'Caberawit Kelas 1',
        'caberawit_2' => 'Caberawit Kelas 2',
        'caberawit_3' => 'Caberawit Kelas 3',
        'caberawit_4' => 'Caberawit Kelas 4',
        'caberawit_5' => 'Caberawit Kelas 5',
        'caberawit_6' => 'Caberawit Kelas 6',
        'praremaja_1' => 'Pra Remaja SMP 1',
        'praremaja_2' => 'Pra Remaja SMP 2',
        'praremaja_3' => 'Pra Remaja SMP 3',
        'remaja_1' => 'Remaja SMA 1',
        'remaja_2' => 'Remaja SMA 2',
        'remaja_3' => 'Remaja SMA 3',
        'usman_1' => 'Pra Nikah 1',
        'usman_2' => 'Pra Nikah 2',
        'usman_3' => 'Pra Nikah 3',
        'usman_4' => 'Pra Nikah 4',
    ];

    /** Kategori usia -> jenjang yang boleh dipilih. Kategori di luar daftar (menikah, ...) tanpa jenjang. */
    public const JENJANG_PER_KATEGORI = [
        'paud_tk' => ['paud_tk'],
        'caberawit' => ['caberawit_1', 'caberawit_2', 'caberawit_3', 'caberawit_4', 'caberawit_5', 'caberawit_6'],
        'praremaja' => ['praremaja_1', 'praremaja_2', 'praremaja_3'],
        'remaja' => ['remaja_1', 'remaja_2', 'remaja_3'],
        'usman' => ['usman_1', 'usman_2', 'usman_3', 'usman_4'],
    ];

    public function getActivitylogOptions(): LogOptions
    {
        // jenjang dicatat nilai lama/barunya: kenaikan kelas harus bisa ditelusuri.
        return LogOptions::defaults()->logOnly(['jenjang'])->logOnlyDirty()->logExcept(['updated_at']);
    }

    protected function casts(): array
    {
        return [
            'tanggal_lahir' => 'date',
            'status_mubaligh' => 'boolean',
            'pengurus_4s' => 'boolean',
            'aktif' => 'boolean',
        ];
    }

    protected function usia(): Attribute
    {
        return Attribute::get(fn () => $this->tanggal_lahir?->age);
    }

    /**
     * Kode keluarga selalu huruf besar dan tanpa spasi tepi: "kk-01" dan "KK-01" harus
     * jadi satu keluarga, bukan dua yang kelihatan sama di layar tapi tidak pernah ketemu.
     * Impor mengerjakan ini sendiri — insert() massal melewati mutator.
     */
    protected function kodeKeluarga(): Attribute
    {
        return Attribute::set(fn (?string $nilai) => trim((string) $nilai) === '' ? null : mb_strtoupper(trim((string) $nilai)));
    }

    public function kelompok(): BelongsTo
    {
        return $this->belongsTo(Kelompok::class);
    }

    public function kepalaKeluarga(): BelongsTo
    {
        return $this->belongsTo(self::class, 'kepala_keluarga_id');
    }

    public function anggotaKeluarga(): HasMany
    {
        return $this->hasMany(self::class, 'kepala_keluarga_id');
    }

    public function photos(): HasMany
    {
        return $this->hasMany(JamaahPhoto::class);
    }

    /**
     * Penanda keluarga: dua jamaah berkunci sama dianggap serumah.
     *
     * Kepala keluarganya yang jadi patokan, bukan barisnya sendiri — anggota yang belum
     * diberi kode tapi sudah menunjuk kepala keluarga harus tetap masuk kelompok yang
     * sama dengan kepalanya yang sudah berkode.
     *
     * Kepalanya diminta dari pemanggil, bukan diambil lewat relasi, supaya menghitung
     * kunci untuk seribu baris tidak jadi seribu query.
     */
    public function kunciKeluarga(?self $kepala = null): string
    {
        $inti = $kepala ?? $this;

        return $inti->kode_keluarga !== null ? 'kode:'.$inti->kode_keluarga : 'id:'.$inti->id;
    }

    /**
     * Jamaah yang belum tersambung ke keluarga mana pun — daftar kerja pendataan KK.
     *
     * Kepala keluarga tidak ikut: dia memang rujukan keluarganya sendiri, bukan orang
     * yang tertinggal.
     */
    public function scopeBelumMasukKeluarga(Builder $query): Builder
    {
        return $query->whereNull('kode_keluarga')
            ->whereNull('kepala_keluarga_id')
            ->where(fn (Builder $q) => $q->whereNull('status_kk')->orWhere('status_kk', '!=', 'kepala_keluarga'));
    }

    /**
     * Seisi keluarga satu jamaah — termasuk dirinya sendiri.
     *
     * Keluarga bisa dikenali dari dua sisi: kode keluarga (jalur impor) atau rujukan
     * kepala keluarga (jalur form). Keduanya dipakai sekaligus supaya data lama yang
     * belum punya kode tetap ketemu keluarganya tanpa perlu dimigrasi dulu.
     */
    public function scopeSekeluargaDengan(Builder $query, self $jamaah): Builder
    {
        $kepalaId = $jamaah->status_kk === 'kepala_keluarga' ? $jamaah->id : $jamaah->kepala_keluarga_id;

        return $query->where(fn (Builder $q) => $q
            ->where('id', $jamaah->id)
            ->when($jamaah->kode_keluarga, fn (Builder $w, string $kode) => $w->orWhere('kode_keluarga', $kode))
            ->when($kepalaId, fn (Builder $w, int $id) => $w->orWhere('id', $id)->orWhere('kepala_keluarga_id', $id)));
    }

    /**
     * Batasi query ke wilayah struktur milik user (super admin lihat semua).
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if ($user->kelompok_id) {
            return $query->where('kelompok_id', $user->kelompok_id);
        }
        if ($user->desa_id) {
            return $query->whereHas('kelompok', fn ($q) => $q->where('desa_id', $user->desa_id));
        }
        if ($user->daerah_id) {
            return $query->whereHas('kelompok.desa', fn ($q) => $q->where('daerah_id', $user->daerah_id));
        }

        return $query;
    }
}
