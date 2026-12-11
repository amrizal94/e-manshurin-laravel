<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Jamaah;
use App\Models\Kelompok;
use App\Models\LaporanBulanan;
use App\Models\User;
use App\Support\SimpanLaporanBulanan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Laporan bulanan Form 4: satu per kelompok x jenjang x bulan.
 *
 * Angka kelas (jumlah santri, nilai rata-rata, tuntas, halaman dinilai) diusulkan dari penilaian tersimpan bulan itu;
 * guru boleh mengubahnya. Membaca mengikuti cakupan akun; menulis hanya akun kelompoknya atau akun pusat.
 * Pengiriman ke spreadsheet bukan di sini (kolom sheet_* hanya dibaca untuk status kirim).
 */
class LaporanBulananController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $data = $request->validate([
            'kelompok_id' => ['nullable', 'integer'],
            'jenjang' => ['required', Rule::in(array_keys(Jamaah::JENJANG))],
            'bulan' => ['required', 'date_format:Y-m'],
        ]);
        $user = $request->user();
        $kelompokId = $this->kelompokId($data, $user);
        abort_unless(Kelompok::visibleTo($user)->whereKey($kelompokId)->exists(), 403, 'Kelompok ini di luar cakupan akun.');

        return $this->ok($this->bentuk($kelompokId, $data['jenjang'], $this->awalBulan($data['bulan'])));
    }

    public function update(Request $request, SimpanLaporanBulanan $simpan): JsonResponse
    {
        $data = $request->validate([
            'kelompok_id' => ['nullable', 'integer'],
            'jenjang' => ['required', Rule::in(array_keys(Jamaah::JENJANG))],
            'bulan' => ['required', 'date_format:Y-m'],
            'guru_nama' => ['required', 'string', 'max:255'],
            'jumlah_santri' => ['required', 'integer', 'between:0,1000'],
            'pertemuan_terlaksana' => ['required', 'integer', 'between:0,100'],
            'rata_hadir' => ['required', 'numeric', 'min:0', 'lte:jumlah_santri'],
            'persen_materi' => ['nullable', 'numeric', 'between:0,100'],
            'nilai_rata' => ['nullable', 'numeric', 'between:0,100'],
            'jumlah_tuntas' => ['nullable', 'integer', 'min:0', 'lte:jumlah_santri'],
            'lulus_munaqosah' => ['nullable', 'integer', 'min:0', 'lte:jumlah_santri'],
            'kendala' => ['required', Rule::in(LaporanBulanan::KENDALA)],
            'uraian' => ['nullable', 'string', 'max:2000'],
            'tindak_lanjut' => ['nullable', 'string', 'max:2000'],
        ]);

        $user = $request->user();
        $kelompokId = $this->kelompokId($data, $user);
        abort_unless($this->bolehUbah($user, $kelompokId), 403, 'Hanya akun kelompok ini yang bisa mengisi laporan.');
        if (! Kelompok::whereKey($kelompokId)->exists()) {
            throw ValidationException::withMessages(['kelompok_id' => 'Kelompok tidak ditemukan.']);
        }

        $awal = $this->awalBulan($data['bulan']);
        $simpan->simpan($kelompokId, $data['jenjang'], $awal, $data, $user->id);

        return $this->ok($this->bentuk($kelompokId, $data['jenjang'], $awal));
    }

    public function daftar(Request $request): JsonResponse
    {
        $data = $request->validate(['bulan' => ['required', 'date_format:Y-m']]);

        $urutJenjang = array_flip(array_keys(Jamaah::JENJANG)); // urutan kelas, bukan abjad (paud_tk dulu)
        $daftar = LaporanBulanan::whereIn('kelompok_id', Kelompok::visibleTo($request->user())->select('id'))
            ->whereDate('bulan', $this->awalBulan($data['bulan'])->toDateString())
            ->with('kelompok:id,nama')->get()
            ->sortBy([
                fn ($a, $b) => strcmp($a->kelompok->nama, $b->kelompok->nama),
                fn ($a, $b) => ($urutJenjang[$a->jenjang] ?? 99) <=> ($urutJenjang[$b->jenjang] ?? 99),
            ])
            ->values();

        return $this->ok($daftar->map(fn (LaporanBulanan $l) => [
            'id' => $l->id,
            'kelompok' => ['id' => $l->kelompok_id, 'nama' => $l->kelompok->nama],
            'jenjang' => $l->jenjang,
            'guru_nama' => $l->guru_nama,
            'jumlah_santri' => $l->jumlah_santri,
            'nilai_rata' => $this->angka($l->nilai_rata),
            'updated_at' => $l->updated_at->toIso8601String(),
            'status_kirim' => $this->statusKirim($l),
        ]));
    }

    /** Bentuk data satu laporan: yang tersimpan, atau usulan bila belum ada. */
    private function bentuk(int $kelompokId, string $jenjang, Carbon $awal): array
    {
        $usulan = SimpanLaporanBulanan::usulan($kelompokId, $jenjang, $awal);
        $laporan = LaporanBulanan::where('kelompok_id', $kelompokId)->where('jenjang', $jenjang)
            ->whereDate('bulan', $awal->toDateString())->first();

        $dasar = [
            'id' => $laporan?->id,
            'tersimpan' => (bool) $laporan,
            'kelompok_id' => $kelompokId,
            'jenjang' => $jenjang,
            'bulan' => $awal->format('Y-m'),
            'tahun_pelajaran' => SimpanLaporanBulanan::tahunPelajaran($awal),
        ];
        $halaman = ['halaman_dinilai' => $usulan['halaman_dinilai']];
        $usulanRingkas = [
            'jumlah_santri' => $usulan['jumlah_santri'],
            'nilai_rata' => $usulan['nilai_rata'],
            'jumlah_tuntas' => $usulan['jumlah_tuntas'],
        ];

        if (! $laporan) {
            return $dasar + [
                'tanggal_lapor' => now(config('app.zona_lokal'))->toDateString(),
                'guru_nama' => null,
                'jumlah_santri' => $usulan['jumlah_santri'],
                'pertemuan_terlaksana' => null,
                'rata_hadir' => null,
                'persen_materi' => null,
                'nilai_rata' => $usulan['nilai_rata'],
                'jumlah_tuntas' => $usulan['jumlah_tuntas'],
                'lulus_munaqosah' => null,
                'kendala' => null,
                'uraian' => null,
                'tindak_lanjut' => null,
            ] + $halaman + [
                'status_kirim' => ['status' => 'belum', 'kirim_at' => null, 'galat' => null],
                'usulan' => $usulanRingkas,
            ];
        }

        return $dasar + [
            'tanggal_lapor' => $laporan->updated_at->copy()->setTimezone(config('app.zona_lokal'))->toDateString(),
            'guru_nama' => $laporan->guru_nama,
            'jumlah_santri' => $laporan->jumlah_santri,
            'pertemuan_terlaksana' => $laporan->pertemuan_terlaksana,
            'rata_hadir' => $this->angka($laporan->rata_hadir),
            'persen_materi' => $this->angka($laporan->persen_materi),
            'nilai_rata' => $this->angka($laporan->nilai_rata),
            'jumlah_tuntas' => $laporan->jumlah_tuntas,
            'lulus_munaqosah' => $laporan->lulus_munaqosah,
            'kendala' => $laporan->kendala,
            'uraian' => $laporan->uraian,
            'tindak_lanjut' => $laporan->tindak_lanjut,
        ] + $halaman + [
            'status_kirim' => $this->statusKirim($laporan),
            'usulan' => $usulanRingkas,
        ];
    }

    /** Terkirim bila kirim terakhir tidak lebih lama dari ubahan terakhir; sisanya gagal (ada galat) atau menunggu. */
    private function statusKirim(LaporanBulanan $l): array
    {
        $status = match (true) {
            $l->sheet_kirim_at && $l->sheet_kirim_at->gte($l->updated_at) => 'terkirim',
            (bool) $l->sheet_galat => 'gagal',
            default => 'menunggu',
        };

        return [
            'status' => $status,
            'kirim_at' => $l->sheet_kirim_at?->toIso8601String(),
            'galat' => $l->sheet_galat ?: null,
        ];
    }

    private function awalBulan(string $bulan): Carbon
    {
        return Carbon::createFromFormat('!Y-m', $bulan);
    }

    /** Kelompok yang dimaksud: kiriman klien, atau kelompok akun itu sendiri. Akun tanpa kelompok wajib mengirimnya. */
    private function kelompokId(array $data, User $user): int
    {
        $id = $data['kelompok_id'] ?? $user->kelompok_id;
        if (! $id) {
            throw ValidationException::withMessages(['kelompok_id' => 'Pilih kelompoknya.']);
        }

        return (int) $id;
    }

    /** Akun kelompok: kelompoknya sendiri. Akun pusat (tanpa cakupan): semua. Akun desa/daerah: hanya membaca. */
    private function bolehUbah(User $user, ?int $kelompokId): bool
    {
        return $user->kelompok_id
            ? $user->kelompok_id == $kelompokId
            : ! $user->desa_id && ! $user->daerah_id;
    }

    /** Cast decimal model berupa string ("72.3"); JSON harus number. */
    private function angka(mixed $nilai): ?float
    {
        return $nilai === null ? null : (float) $nilai;
    }

    private function ok(mixed $data): JsonResponse
    {
        return response()->json(['success' => true, 'message' => 'OK', 'data' => $data]);
    }
}
