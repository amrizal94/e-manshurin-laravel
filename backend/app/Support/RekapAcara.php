<?php

namespace App\Support;

use App\Models\Daerah;
use App\Models\Desa;
use App\Models\Kelompok;
use App\Models\PesertaAcara;
use App\Models\User;

class RekapAcara
{
    public const SLOT = ['koordinator' => 'Koordinator GG', 'mt_ms' => 'MT/MS'];

    public static function slot(?array $acara): array
    {
        return $acara === null ? [] : ($acara['peran'] === 'mt' ? ['mt_ms' => 'MT'] : self::SLOT);
    }

    public static function data(?User $user = null, ?string $kode = null): array
    {
        $acara = AbsenAcaraWa::acara($kode);
        if ($acara === null) {
            return ['acara' => null, 'kelompok' => collect(), 'ppg' => collect()]
                + ($user ? [] : ['desa' => collect()]);
        }
        $daerah = $acara['daerah'] === null ? null : Daerah::where('nama', $acara['daerah'])->value('id');
        $kelompoks = ($user ? Kelompok::visibleTo($user) : Kelompok::query())->whereRelation('desa', 'daerah_id', $daerah)->with('desa:id,nama')->orderBy('nama')->orderBy('id')
            ->get(['id', 'desa_id', 'nama'])->sortBy('desa.nama', SORT_NATURAL | SORT_FLAG_CASE)->values();
        $peserta = PesertaAcara::where('acara', $acara['kode'])->orderBy('nama')->orderBy('id');
        if (! $user) {
            $peserta->select(['nama', 'peran', 'kelompok_id', 'konfirmasi_at', 'hadir_at', 'hadir_lat', 'hadir_lng']);
        }

        $perKelompok = (clone $peserta)->whereIn('kelompok_id', $kelompoks->pluck('id'))->get()->groupBy('kelompok_id');

        $data = [
            'acara' => $acara,
            'kelompok' => $kelompoks->map(function (Kelompok $kelompok) use ($perKelompok, $user) {
                $orang = $perKelompok->get($kelompok->id, collect());

                return ($user ? [] : ['desa_id' => $kelompok->desa_id]) + [
                    'id' => $kelompok->id,
                    'desa' => $kelompok->desa->nama,
                    'nama' => $kelompok->nama,
                    'koordinator' => $orang->where('peran', 'koordinator')->values(),
                    'mt_ms' => $orang->whereIn('peran', ['mt', 'ms'])->values(),
                ];
            }),
            'ppg' => $user && ($user->desa_id || $user->kelompok_id || ($user->daerah_id && (int) $user->daerah_id !== (int) $daerah)) ? collect() : $peserta->where('peran', 'ppg')->get(),
        ];
        if (! $user) {
            $data['desa'] = Desa::where('daerah_id', $daerah)->get(['id', 'nama'])->sortBy('nama', SORT_NATURAL | SORT_FLAG_CASE);
        }

        return $data;
    }
}
