<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Jamaah;
use App\Models\Kelompok;
use App\Models\Penilaian;
use App\Models\User;
use App\Support\BacaLembarNilai;
use App\Support\BahanLatih;
use App\Support\BukuHalaman;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Penilaian halaman buku per santri: guru memotret halaman (atau isi manual), mengecek bacaan, menyimpan.
 *
 * Membaca daftar mengikuti cakupan akun. Menulis dan membuka foto hanya akun kelompok penilaian itu atau akun
 * pusat (tanpa cakupan): foto memuat tulisan tangan anak, akun desa/daerah cukup melihat angkanya.
 */
class PenilaianController extends Controller
{
    /** Bahan daftar santri: tiap santri + penilaiannya hari itu + halaman terakhir yang tersimpan. */
    public function santri(Request $request): JsonResponse
    {
        $data = $request->validate([
            'jenjang' => ['required', Rule::in(array_keys(Jamaah::JENJANG))],
            'tanggal' => ['required', 'date_format:Y-m-d'],
        ]);

        $santri = Jamaah::visibleTo($request->user())->where('aktif', true)->where('jenjang', $data['jenjang'])
            ->orderBy('nama_lengkap')->get(['id', 'nama_lengkap']);
        $milik = Penilaian::whereIn('jamaah_id', $santri->pluck('id'))->where('jenjang', $data['jenjang']);

        // Urut naik lalu keyBy: yang tertinggal per santri = yang terbaru.
        $hariItu = (clone $milik)->whereDate('tanggal', $data['tanggal'])->orderBy('id')
            ->get(['id', 'jamaah_id', 'status'])->keyBy('jamaah_id');
        // ponytail: menarik semua halaman tersimpan sekelas (±160 x 20 santri); MAX per santri di SQL bila kelas jauh lebih besar.
        $terakhir = (clone $milik)->whereNotNull('halaman')->orderBy('tanggal')->orderBy('id')
            ->get(['id', 'jamaah_id', 'halaman', 'tanggal'])->keyBy('jamaah_id');

        return $this->ok($santri->map(fn (Jamaah $j) => [
            'id' => $j->id,
            'nama' => $j->nama_lengkap,
            'penilaian' => ($p = $hariItu->get($j->id)) ? ['id' => $p->id, 'status' => $p->status] : null,
            'halaman_terakhir' => ($t = $terakhir->get($j->id))
                ? ['nomor' => $t->halaman, 'tanggal' => $t->tanggal->toDateString()] : null,
        ]));
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'jenjang' => ['required', Rule::in(array_keys(Jamaah::JENJANG))],
            'bulan' => ['required', 'date_format:Y-m'],
        ]);
        $awal = Carbon::createFromFormat('!Y-m', $data['bulan']);

        // whereDate, bukan where: sqlite (tes) menyimpan "2026-11-01 00:00:00", yang lebih besar dari "2026-11-01".
        $daftar = $this->terlihat($request->user())->where('jenjang', $data['jenjang'])
            ->whereDate('tanggal', '>=', $awal->toDateString())
            ->whereDate('tanggal', '<', $awal->copy()->addMonth()->toDateString())
            ->with('jamaah:id,nama_lengkap', 'nilais:id,penilaian_id,aspek,nilai')
            ->orderBy('tanggal')->orderBy('id')->get();

        return $this->ok($daftar->map(fn (Penilaian $p) => [
            'id' => $p->id,
            'kelompok_id' => $p->kelompok_id,
            'tanggal' => $p->tanggal->toDateString(),
            'status' => $p->status,
            'halaman' => $p->halaman,
            'guru_nama' => $p->guru_nama,
            'santri' => $p->jamaah ? ['id' => $p->jamaah->id, 'nama' => $p->jamaah->nama_lengkap] : null,
            'nilai' => $p->nilais->map->only('aspek', 'nilai')->values(),
        ]));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'jenjang' => ['required', Rule::in(array_keys(Jamaah::JENJANG))],
            'tanggal' => ['required', 'date_format:Y-m-d'],
            'guru_nama' => ['required', 'string', 'max:255'],
            'jamaah_id' => ['required', 'integer'],
            'foto' => ['nullable', 'file', 'max:10240'],
        ], ['foto.max' => 'Foto lebih dari 10 MB.']);

        $user = $request->user();
        $jamaah = Jamaah::find($data['jamaah_id']);
        abort_unless($this->bolehUbah($user, $jamaah?->kelompok_id), 403, 'Hanya akun kelompok santri ini yang bisa menilai.');

        if (! $jamaah || ! $jamaah->aktif || $jamaah->jenjang !== $data['jenjang']) {
            throw ValidationException::withMessages([
                'jamaah_id' => 'Santri ini tidak aktif atau bukan '.Jamaah::JENJANG[$data['jenjang']].'.',
            ]);
        }

        // Dibaca dari isi berkas, bukan nama/ekstensinya: HEIC dari galeri iPhone tidak terbaca gd.
        $foto = $request->file('foto');
        $ukuran = $foto ? @getimagesize($foto->getRealPath()) : null;
        if ($foto && ! in_array($ukuran[2] ?? null, [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            throw ValidationException::withMessages(['foto' => 'Foto tidak terbaca. Kirim sebagai JPG.']);
        }
        // Web mengecilkan ke 2400 px sebelum mengirim. Berkas 10 MB bisa berdimensi raksasa (bom dekompresi) yang
        // menghabiskan memory_limit pembaca di defer(), lalu penilaiannya tertahan "membaca".
        if ($ukuran && max($ukuran[0], $ukuran[1]) > 2 * BacaLembarNilai::SISI_MAKS) {
            throw ValidationException::withMessages(['foto' => 'Foto terlalu besar. Kirim lewat aplikasi, atau kecilkan dulu.']);
        }

        $penilaian = DB::transaction(function () use ($data, $jamaah, $user, $foto) {
            $penilaian = Penilaian::create([
                'kelompok_id' => $jamaah->kelompok_id,
                'jamaah_id' => $jamaah->id,
                'jenjang' => $data['jenjang'],
                'tanggal' => $data['tanggal'],
                'guru_nama' => $data['guru_nama'],
                'status' => $foto ? 'membaca' : 'perlu_cek',
                'created_by' => $user->id,
            ]);

            if ($foto) {
                // Disk local = storage/app/private. PNG/WebP ikut bernama .jpg; pembaca (T10) menimpanya dengan JPEG.
                $path = $foto->storeAs('penilaian', "{$penilaian->id}.jpg", 'local')
                    ?: throw new RuntimeException('Foto gagal disimpan');
                $penilaian->update(['foto_path' => $path]);
            }

            return $penilaian;
        });

        if ($foto) {
            defer(fn () => app(BacaLembarNilai::class)->baca($penilaian));
        }

        return response()->json([
            'success' => true,
            'message' => $foto ? 'Foto sedang dibaca' : 'Penilaian dibuat, isi nilainya',
            'data' => ['id' => $penilaian->id, 'status' => $penilaian->status],
        ], $foto ? 202 : 201);
    }

    public function show(Request $request, Penilaian $penilaian, BukuHalaman $buku): JsonResponse
    {
        abort_unless($this->terlihat($request->user())->whereKey($penilaian->id)->exists(), 403);

        $penilaian->load('jamaah:id,nama_lengkap', 'nilais');
        $baca = $penilaian->hasil_baca;
        $halamanBaca = $baca['halaman'] ?? null;

        // halaman hanya terisi saat Simpan, jadi yang cocok di sini pasti penilaian tersimpan.
        $lama = $halamanBaca && $penilaian->jamaah_id
            ? Penilaian::where('jamaah_id', $penilaian->jamaah_id)->where('jenjang', $penilaian->jenjang)
                ->where('halaman', $halamanBaca)->whereKeyNot($penilaian->id)->with('nilais')->first()
            : null;

        return $this->ok([
            'id' => $penilaian->id,
            'status' => $penilaian->status,
            'galat' => $penilaian->galat,
            'jenjang' => $penilaian->jenjang,
            'tanggal' => $penilaian->tanggal->toDateString(),
            'guru_nama' => $penilaian->guru_nama,
            'ada_foto' => (bool) $penilaian->foto_path,
            'santri' => $penilaian->jamaah ? ['id' => $penilaian->jamaah->id, 'nama' => $penilaian->jamaah->nama_lengkap] : null,
            'halaman' => $penilaian->halaman,
            'nilai' => $penilaian->nilais->map->only('aspek', 'nilai')->values(),
            'hasil' => $baca === null ? null : [
                'halaman' => $halamanBaca,
                'halaman_yakin' => (bool) ($baca['halaman_yakin'] ?? false), // jalan 3 (kaki ragu / teman) = false
                'total_halaman' => $baca['total_halaman'] ?? null,
                'bagian' => array_map(fn (array $b) => [
                    'judul' => $b['judul'] ?? null,
                    'nilai' => $b['nilai'] ?? null,
                    'yakin' => (bool) ($b['yakin'] ?? false),
                ], $baca['bagian'] ?? []),
            ],
            'peringatan' => [
                'sudah_dinilai' => $lama ? [
                    'penilaian_id' => $lama->id,
                    'tanggal' => $lama->tanggal->toDateString(),
                    'nilai' => $lama->nilais->map->only('aspek', 'nilai')->values(),
                ] : null,
                'buku_beda' => $baca['buku_beda'] ?? null, // dihitung pembaca: ia yang memegang daftar halaman buku
            ],
            // Layar cek: halaman diketik / diubah = judul bagian dari daftar buku + peringatan "sudah dinilai" dihitung di HP.
            'buku' => [
                'total_halaman' => $buku->total($penilaian->jenjang),
                'judul' => (object) $buku->semuaJudul($penilaian->jenjang), // {halaman: [judul]}, {} bila berkas tak ada
            ],
            'tersimpan_lain' => $penilaian->jamaah_id
                ? Penilaian::where('jamaah_id', $penilaian->jamaah_id)->where('jenjang', $penilaian->jenjang)
                    ->whereNotNull('halaman')->whereKeyNot($penilaian->id)->with('nilais')->orderBy('halaman')->get()
                    ->map(fn (Penilaian $p) => [
                        'halaman' => $p->halaman,
                        'tanggal' => $p->tanggal->toDateString(),
                        'nilai' => $p->nilais->map->only('aspek', 'nilai')->values(),
                    ])
                : [],
        ]);
    }

    /** Simpan dari layar cek. Halaman sama yang sudah tersimpan untuk santri ini = diganti (remedial), bukan dirata-rata. */
    public function update(Request $request, Penilaian $penilaian): JsonResponse
    {
        abort_unless($this->bolehUbah($request->user(), $penilaian->kelompok_id), 403, 'Hanya akun kelompok santri ini yang bisa menilai.');

        $data = $request->validate([
            'halaman' => ['required', 'integer', 'between:1,999'],
            'nilai' => ['required', 'array'], // required sudah menolak []
            'nilai.*.aspek' => ['required', 'string', 'max:80', 'distinct'],
            'nilai.*.nilai' => ['required', 'integer', 'between:10,100'],
        ], [
            'halaman.between' => 'Halaman harus 1-999.',
            'nilai.*.nilai.between' => 'Nilai harus 10-100.',
            'nilai.*.aspek.distinct' => 'Ada bagian yang tercantum dua kali.',
        ]);

        $fotoLama = DB::transaction(function () use ($penilaian, $data) {
            $lama = Penilaian::where('jamaah_id', $penilaian->jamaah_id)->where('jenjang', $penilaian->jenjang)
                ->where('halaman', $data['halaman'])->whereKeyNot($penilaian->id)->get(['id', 'foto_path']);
            Penilaian::whereKey($lama->pluck('id'))->delete(); // nilainya ikut (FK cascade)

            $penilaian->nilais()->delete();
            $penilaian->nilais()->createMany(array_map(fn (array $n) => [
                'jamaah_id' => $penilaian->jamaah_id,
                'aspek' => $n['aspek'],
                'nilai' => $n['nilai'],
            ], $data['nilai']));
            $penilaian->update(['halaman' => $data['halaman'], 'status' => 'tersimpan']);

            return $lama->pluck('foto_path')->filter()->all();
        });

        // Sesudah commit: gagal di tengah transaksi tidak boleh sudah menghapus foto yang barisnya kembali.
        Storage::disk('local')->delete($fotoLama);

        // Bahan latih pengenal angka: gagal memotong tidak boleh mengubah jawaban.
        try {
            BahanLatih::simpan($penilaian->load('nilais'));
        } catch (Throwable $e) {
            report($e);
        }

        return response()->json([
            'success' => true,
            'message' => 'Nilai tersimpan',
            'data' => ['id' => $penilaian->id, 'status' => 'tersimpan', 'halaman' => $penilaian->halaman],
        ]);
    }

    public function foto(Request $request, Penilaian $penilaian): StreamedResponse
    {
        abort_unless($this->bolehUbah($request->user(), $penilaian->kelompok_id), 403, 'Foto hanya bisa dibuka akun kelompok santri ini.');
        abort_unless($penilaian->foto_path && Storage::disk('local')->exists($penilaian->foto_path), 404, 'Foto tidak ada.');

        // Hanya tajuk berkas yang dicek saat unggah; bila pembaca tak menimpanya dengan JPEG, isi lain bisa ikut.
        return Storage::disk('local')->response($penilaian->foto_path, null, [
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    private function terlihat(User $user): Builder
    {
        return Penilaian::whereIn('kelompok_id', Kelompok::visibleTo($user)->select('id'));
    }

    /** Akun kelompok: kelompoknya sendiri. Akun pusat (tanpa cakupan): semua. Akun desa/daerah: hanya membaca. */
    private function bolehUbah(User $user, ?int $kelompokId): bool
    {
        return $user->kelompok_id
            ? $user->kelompok_id == $kelompokId
            : ! $user->desa_id && ! $user->daerah_id;
    }

    private function ok(mixed $data): JsonResponse
    {
        return response()->json(['success' => true, 'message' => 'OK', 'data' => $data]);
    }
}
