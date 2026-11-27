<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Jamaah;
use App\Models\Kelompok;
use App\Models\LaporanBulanan;
use App\Models\Penilaian;
use App\Models\PenilaianNilai;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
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
    /** Nilai rata-rata santri minimal ini = tuntas. */
    private const BATAS_TUNTAS = 70;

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

    public function update(Request $request): JsonResponse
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
        if (($data['lulus_munaqosah'] ?? null) !== null && ! in_array($awal->month, [12, 6], true)) {
            throw ValidationException::withMessages([
                'lulus_munaqosah' => 'Lulus munaqosah hanya diisi pada laporan bulan Desember dan Juni.',
            ]);
        }

        $isi = [
            'tahun_pelajaran' => $this->tahunPelajaran($awal),
            'guru_nama' => $data['guru_nama'],
            'jumlah_santri' => $data['jumlah_santri'],
            'pertemuan_terlaksana' => $data['pertemuan_terlaksana'],
            'rata_hadir' => $data['rata_hadir'],
            'persen_materi' => $data['persen_materi'] ?? null,
            'nilai_rata' => $data['nilai_rata'] ?? null,
            'jumlah_tuntas' => $data['jumlah_tuntas'] ?? null,
            'lulus_munaqosah' => $data['lulus_munaqosah'] ?? null,
            'kendala' => $data['kendala'],
            'uraian' => $data['uraian'] ?? '', // kolom NOT NULL; ConvertEmptyStringsToNull mengubah '' jadi null
            'tindak_lanjut' => $data['tindak_lanjut'] ?? '',
            // Galat kiriman versi lama bukan status versi ini; ikut membuat simpan ulang isi sama tetap dikirim lagi.
            'sheet_galat' => null,
        ];

        // whereDate: sqlite (tes) menyimpan "2026-11-01 00:00:00".
        $cari = fn () => LaporanBulanan::where('kelompok_id', $kelompokId)->where('jenjang', $data['jenjang'])
            ->whereDate('bulan', $awal->toDateString())->first();
        $laporan = $cari();
        if (! $laporan) {
            try {
                LaporanBulanan::create($isi + [
                    'kelompok_id' => $kelompokId,
                    'jenjang' => $data['jenjang'],
                    'bulan' => $awal->toDateString(),
                    'created_by' => $user->id,
                ]);

                return $this->ok($this->bentuk($kelompokId, $data['jenjang'], $awal));
            } catch (UniqueConstraintViolationException) {
                // PUT pertama serentak (klien mengulang selagi yang pertama jalan): yang kalah jadi ubah, bukan 500.
                $laporan = $cari();
            }
        }

        // monev:kirim menandai terkirim dengan updated_at yang dimuatnya, dan kolomnya per detik: ubahan di detik
        // yang sama akan terbaca "terkirim" padahal belum. Jadi updated_at tiap ubahan wajib naik minimal 1 detik.
        $laporan->fill($isi);
        $laporan->updated_at = max(now(), $laporan->updated_at->copy()->addSecond());
        $laporan->save();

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
        $usulan = $this->usulan($kelompokId, $jenjang, $awal);
        $laporan = LaporanBulanan::where('kelompok_id', $kelompokId)->where('jenjang', $jenjang)
            ->whereDate('bulan', $awal->toDateString())->first();

        $dasar = [
            'id' => $laporan?->id,
            'tersimpan' => (bool) $laporan,
            'kelompok_id' => $kelompokId,
            'jenjang' => $jenjang,
            'bulan' => $awal->format('Y-m'),
            'tahun_pelajaran' => $this->tahunPelajaran($awal),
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

    /** Hitungan dari penilaian tersimpan kelompok + jenjang + bulan itu. */
    private function usulan(int $kelompokId, string $jenjang, Carbon $awal): array
    {
        $jumlahSantri = Jamaah::where('kelompok_id', $kelompokId)->where('jenjang', $jenjang)->where('aktif', true)->count();

        // whereDate, bukan where: sqlite (tes) menyimpan "2026-11-01 00:00:00", yang lebih besar dari "2026-11-01".
        $penilaian = Penilaian::where('status', 'tersimpan')->where('kelompok_id', $kelompokId)->where('jenjang', $jenjang)
            ->whereDate('tanggal', '>=', $awal->toDateString())
            ->whereDate('tanggal', '<', $awal->copy()->addMonth()->toDateString());

        $halaman = (clone $penilaian)->whereNotNull('halaman')->distinct()->orderBy('halaman')->pluck('halaman')
            ->map(fn ($h) => (int) $h)->values()->all();

        // Rata-rata per santri atas semua nilainya, lalu rata-rata dari rata-rata itu (santri dengan lebih banyak nilai tidak lebih berbobot).
        $rataSantri = PenilaianNilai::whereIn('penilaian_id', (clone $penilaian)->select('id'))->get(['jamaah_id', 'nilai'])
            ->groupBy('jamaah_id')->map(fn ($baris) => $baris->avg('nilai'));

        return [
            'jumlah_santri' => $jumlahSantri,
            'nilai_rata' => $rataSantri->isEmpty() ? null : round($rataSantri->avg(), 1),
            'jumlah_tuntas' => $rataSantri->isEmpty() ? null : $rataSantri->filter(fn ($r) => $r >= self::BATAS_TUNTAS)->count(),
            'halaman_dinilai' => $halaman,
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

    /** Tahun pelajaran Juli-Juni: Juli 2026 sampai Juni 2027 = "2026/2027". */
    private function tahunPelajaran(Carbon $awal): string
    {
        $mulai = $awal->month >= 7 ? $awal->year : $awal->year - 1;

        return $mulai.'/'.($mulai + 1);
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
