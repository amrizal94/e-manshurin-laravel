<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Desa;
use App\Models\Jamaah;
use App\Models\Kelompok;
use App\Models\LaporanBulanan;
use App\Models\Penilaian;
use App\Models\PenilaianNilai;
use App\Support\RekapKurikulum;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Rekap kurikulum (F4): per kelompok (akun kelompok/desa) atau per desa (akun daerah/pusat), periode bulan atau minggu.
 * Hanya membaca; cakupan mengikuti visibleTo. Hitungan murni ada di App\Support\RekapKurikulum.
 */
class RekapKurikulumController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'periode' => ['required', Rule::in(['bulan', 'minggu'])],
            'tanggal' => ['nullable', 'date_format:Y-m-d'],
            'jenjang' => ['nullable', Rule::in(array_keys(Jamaah::JENJANG))],
        ]);
        $user = $request->user();
        $jenjang = $data['jenjang'] ?? null;
        // Kosong = hari ini di zona lokal; dipegang sebagai tanggal polos supaya zona tak ikut menggeser.
        $tanggal = Carbon::createFromFormat('!Y-m-d', $data['tanggal'] ?? now(config('app.zona_lokal'))->toDateString());

        if ($data['periode'] === 'bulan') {
            $dari = $tanggal->copy()->startOfMonth();
            $sampai = $tanggal->copy()->endOfMonth()->startOfDay();
        } else {
            $dari = $tanggal->copy()->startOfWeek(Carbon::MONDAY)->startOfDay();
            $sampai = $tanggal->copy()->endOfWeek(Carbon::SUNDAY)->startOfDay();
        }

        // Baris: kelompok (akun kelompok/desa) atau desa yang menggabungkan kelompoknya (akun daerah/pusat).
        $tingkatKelompok = (bool) ($user->kelompok_id || $user->desa_id);
        if ($tingkatKelompok) {
            $baris = Kelompok::visibleTo($user)->orderBy('nama')->get(['id', 'nama'])
                ->map(fn ($k) => ['id' => $k->id, 'nama' => $k->nama, 'kelompok' => [$k->id]]);
        } else {
            $desas = Desa::visibleTo($user)->orderBy('nama')->get(['id', 'nama']);
            $perDesa = Kelompok::whereIn('desa_id', $desas->pluck('id'))->get(['id', 'desa_id'])
                ->groupBy('desa_id')->map(fn ($g) => $g->pluck('id')->all());
            $baris = $desas->map(fn ($d) => ['id' => $d->id, 'nama' => $d->nama, 'kelompok' => $perDesa[$d->id] ?? []]);
        }
        $semuaKelompok = $baris->pluck('kelompok')->flatten()->all();

        $hasil = $data['periode'] === 'bulan'
            ? $this->hitungBulan($baris, $semuaKelompok, $dari, $jenjang)
            : $this->hitungMinggu($baris, $semuaKelompok, $dari, $sampai, $jenjang);

        return $this->ok([
            'periode' => $data['periode'],
            'dari' => $dari->toDateString(),
            'sampai' => $sampai->toDateString(),
            'jenjang' => $jenjang,
            'tingkat' => $tingkatKelompok ? 'kelompok' : 'desa',
            'baris' => $hasil,
        ]);
    }

    public function santri(Request $request): JsonResponse
    {
        $data = $request->validate([
            'kelompok_id' => ['nullable', 'integer'],
            'jenjang' => ['required', Rule::in(array_keys(Jamaah::JENJANG))],
            'dari' => ['required', 'date_format:Y-m-d'],
            'sampai' => ['required', 'date_format:Y-m-d', 'after_or_equal:dari'],
        ]);
        $user = $request->user();
        $kelompokId = $data['kelompok_id'] ?? $user->kelompok_id;
        if (! $kelompokId) {
            throw ValidationException::withMessages(['kelompok_id' => 'Pilih kelompoknya.']);
        }
        $kelompok = Kelompok::visibleTo($user)->whereKey($kelompokId)->first();
        abort_unless($kelompok, 403, 'Kelompok ini di luar cakupan akun.');

        $penilaian = Penilaian::where('kelompok_id', $kelompok->id)->where('jenjang', $data['jenjang'])
            ->where('status', 'tersimpan')
            ->whereDate('tanggal', '>=', $data['dari'])->whereDate('tanggal', '<=', $data['sampai'])
            ->with('nilais')->orderBy('tanggal')->orderBy('id')->get();

        // Nilai per santri, per lembar (urut tanggal lalu id; nilai urut id).
        $riwayat = [];
        foreach ($penilaian as $p) {
            $perSantri = $p->nilais->sortBy('id')->groupBy('jamaah_id');
            foreach ($perSantri as $jamaahId => $nilais) {
                $riwayat[$jamaahId][] = [
                    'penilaian_id' => $p->id,
                    'tanggal' => $p->tanggal->toDateString(),
                    'halaman' => $p->halaman,
                    'guru_nama' => $p->guru_nama,
                    'rata' => round($nilais->avg('nilai'), 1),
                    'nilai' => $nilais->map(fn ($n) => ['aspek' => $n->aspek, 'nilai' => (int) $n->nilai])->values()->all(),
                ];
            }
        }

        $santri = Jamaah::where('kelompok_id', $kelompok->id)->where('jenjang', $data['jenjang'])->where('aktif', true)
            ->orWhereIn('id', array_keys($riwayat))
            ->orderBy('nama_lengkap')->orderBy('id')->get(['id', 'nama_lengkap']);

        $daftar = $santri->map(function ($j) use ($penilaian, $riwayat) {
            $nilai = $penilaian->flatMap->nilais->where('jamaah_id', $j->id)->pluck('nilai');
            $mentah = $nilai->isEmpty() ? null : $nilai->avg();
            $rata = $mentah === null ? null : round($mentah, 1);

            return [
                'id' => $j->id,
                'nama' => $j->nama_lengkap,
                'rata' => $rata,
                'kategori' => RekapKurikulum::kategori($rata),
                // Rata mentah, sama dengan hitungan tuntas minggu & usulan laporan (69,96 tampil 70,0 tapi belum tuntas).
                'tuntas' => $mentah === null ? null : $mentah >= RekapKurikulum::BATAS_TUNTAS,
                'riwayat' => $riwayat[$j->id] ?? [],
            ];
        })->values();

        return $this->ok([
            'kelompok' => ['id' => $kelompok->id, 'nama' => $kelompok->nama],
            'jenjang' => $data['jenjang'],
            'dari' => $data['dari'],
            'sampai' => $data['sampai'],
            'santri' => $daftar,
        ]);
    }

    /** Angka bulan dari laporan_bulanans + status lapor per baris. */
    private function hitungBulan($baris, array $kelompokIds, Carbon $awal, ?string $jenjang)
    {
        $laporan = LaporanBulanan::whereIn('kelompok_id', $kelompokIds)->whereDate('bulan', $awal->toDateString())
            ->when($jenjang, fn ($q) => $q->where('jenjang', $jenjang))
            ->get(['kelompok_id', 'jenjang', 'jumlah_santri', 'rata_hadir', 'persen_materi', 'nilai_rata', 'jumlah_tuntas'])
            ->groupBy('kelompok_id');

        // Pasangan (kelompok, jenjang) yang punya santri aktif = wajib lapor.
        $wajibSantri = Jamaah::whereIn('kelompok_id', $kelompokIds)->where('aktif', true)->whereNotNull('jenjang')
            ->when($jenjang, fn ($q) => $q->where('jenjang', $jenjang))
            ->distinct()->get(['kelompok_id', 'jenjang'])->groupBy('kelompok_id');

        return $baris->map(function ($b) use ($laporan, $wajibSantri) {
            $laporanBaris = collect($b['kelompok'])->flatMap(fn ($id) => $laporan[$id] ?? []);
            $pasanganLapor = $laporanBaris->map(fn ($l) => $l->kelompok_id.'|'.$l->jenjang)->unique();
            $pasanganWajib = collect($b['kelompok'])->flatMap(fn ($id) => $wajibSantri[$id] ?? [])
                ->map(fn ($j) => $j->kelompok_id.'|'.$j->jenjang)->merge($pasanganLapor)->unique();
            $wajib = $pasanganWajib->count();
            $lapor = $pasanganLapor->count();

            $hitung = RekapKurikulum::gabungLaporan($laporanBaris->map->only(
                ['jumlah_santri', 'rata_hadir', 'persen_materi', 'nilai_rata', 'jumlah_tuntas']
            ));

            return [
                'id' => $b['id'],
                'nama' => $b['nama'],
                'status_lapor' => match (true) {
                    $wajib === 0 => 'tanpa_santri',
                    $lapor === 0 => 'belum',
                    $lapor < $wajib => 'sebagian',
                    default => 'sudah',
                },
                'lapor' => $lapor,
                'wajib' => $wajib,
                'hadir' => RekapKurikulum::angka($hitung['hadir']),
                'materi' => RekapKurikulum::angka($hitung['materi']),
                'nilai_rata' => RekapKurikulum::angka($hitung['nilai_rata']),
                'tuntas' => RekapKurikulum::angka($hitung['tuntas']),
            ];
        })->values();
    }

    /** Angka minggu: hanya nilai rata-rata dan tuntas, dari nilai penilaian tersimpan. */
    private function hitungMinggu($baris, array $kelompokIds, Carbon $dari, Carbon $sampai, ?string $jenjang)
    {
        // whereDate: sqlite (tes) menyimpan "2026-11-23 00:00:00".
        $nilai = PenilaianNilai::join('penilaians', 'penilaians.id', '=', 'penilaian_nilais.penilaian_id')
            ->where('penilaians.status', 'tersimpan')
            ->whereIn('penilaians.kelompok_id', $kelompokIds)
            ->whereDate('penilaians.tanggal', '>=', $dari->toDateString())
            ->whereDate('penilaians.tanggal', '<=', $sampai->toDateString())
            ->when($jenjang, fn ($q) => $q->where('penilaians.jenjang', $jenjang))
            ->get(['penilaians.kelompok_id', 'penilaian_nilais.jamaah_id', 'penilaian_nilais.nilai'])
            ->groupBy('kelompok_id');

        $kosong = ['nilai' => null, 'kategori' => null];

        return $baris->map(function ($b) use ($nilai, $kosong) {
            $hitung = RekapKurikulum::rataSantri(
                collect($b['kelompok'])->flatMap(fn ($id) => $nilai[$id] ?? [])->map->only(['jamaah_id', 'nilai'])
            );

            return [
                'id' => $b['id'],
                'nama' => $b['nama'],
                'status_lapor' => null,
                'lapor' => null,
                'wajib' => null,
                'hadir' => $kosong,
                'materi' => $kosong,
                'nilai_rata' => RekapKurikulum::angka($hitung['nilai_rata']),
                'tuntas' => RekapKurikulum::angka($hitung['tuntas']),
            ];
        })->values();
    }

    private function ok(mixed $data): JsonResponse
    {
        return response()->json(['success' => true, 'message' => 'OK', 'data' => $data]);
    }
}
