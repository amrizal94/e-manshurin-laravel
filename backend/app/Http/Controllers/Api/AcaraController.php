<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Acara;
use App\Models\Daerah;
use App\Models\PesertaAcara;
use App\Support\RekapAcara;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AcaraController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => Acara::with('daerah')->withCount('peserta')->orderByDesc('tanggal')->orderByDesc('id')->get()->map($this->baris(...)),
            'meta' => [
                'wa_hadir' => 'https://wa.me/'.config('services.wa.healthcheck_target').'?text=HADIR',
                'daerah' => Daerah::orderBy('nama')->get(['id', 'nama']),
            ],
        ]);
    }

    private function baris(Acara $acara): array
    {
        $hari = now(config('app.zona_lokal'))->toDateString();
        $tanggal = $acara->tanggal->toDateString();
        $mulai = $acara->konfirmasi_mulai->toDateString();

        return $acara->only(['kode', 'nama', 'daerah_id', 'hadir_mulai', 'konfirmasi', 'peran', 'lat', 'lng', 'radius_m', 'penutup']) + [
            'daerah' => $acara->daerah?->nama,
            'peserta' => $acara->peserta_count ?? $acara->peserta()->count(),
            'tanggal' => $tanggal,
            'konfirmasi_mulai' => $mulai,
            'status' => $hari > $tanggal ? 'lewat' : ($hari < $mulai ? 'akan_datang' : 'berjalan'),
        ];
    }

    private function validasi(Request $request, ?Acara $acara = null): array
    {
        $data = $request->validate([
            'nama' => 'required|string|max:150',
            'daerah_id' => 'required|integer|exists:daerahs,id',
            // Bot hanya melayani satu acara per hari (AbsenAcaraWa::acara()); yang kedua akan diabaikan diam-diam.
            // Yang sudah lewat terkunci, jadi salah tanggal harus ditahan di sini.
            'tanggal' => ['bail', 'required', 'date', 'after_or_equal:'.now(config('app.zona_lokal'))->toDateString(), function (string $kolom, string $nilai, \Closure $gagal) use ($acara) {
                $lain = Acara::whereDate('tanggal', Carbon::parse($nilai)->toDateString())->whereKeyNot($acara?->id)->value('nama');
                if ($lain !== null) {
                    $gagal("Tanggal ini sudah dipakai acara \"{$lain}\". Bot hanya melayani satu acara per hari.");
                }
            }],
            'konfirmasi' => 'required|boolean',
            'konfirmasi_mulai' => $request->boolean('konfirmasi') ? 'required|date|before_or_equal:tanggal' : 'exclude',
            'hadir_mulai' => 'required|date_format:H:i',
            'peran' => 'nullable|in:mt',
            'lat' => 'required|numeric|between:-90,90',
            'lng' => 'required|numeric|between:-180,180',
            'radius_m' => 'sometimes|required|integer|between:50,1000',
            'penutup' => 'nullable|string|max:500',
        ], [
            'required' => ':attribute wajib diisi.',
            'string' => ':attribute harus berupa teks.',
            'max' => ':attribute maksimal :max karakter.',
            'exists' => 'Daerah tidak ditemukan.',
            'date' => ':attribute harus berupa tanggal yang sah.',
            'boolean' => 'Pilihan konfirmasi tidak sah.',
            'after_or_equal' => 'Tanggal acara sudah lewat.',
            'before_or_equal' => 'Tanggal acara tidak boleh sebelum mulai konfirmasi.',
            'date_format' => 'Jam harus dalam format jam dan menit.',
            'in' => 'Pilihan peran tidak sah.',
            'numeric' => 'Titik lokasi tidak sah.',
            'lat.between' => 'Titik lokasi tidak sah.',
            'lng.between' => 'Titik lokasi tidak sah.',
            'daerah_id.integer' => 'Pilihan daerah tidak sah.',
            'radius_m.integer' => 'Jarak harus berupa bilangan bulat.',
            'radius_m.between' => 'Jarak harus antara 50 dan 1000 meter.',
        ], [
            'nama' => 'Nama acara', 'daerah_id' => 'Daerah', 'tanggal' => 'Tanggal acara',
            'konfirmasi_mulai' => 'Mulai konfirmasi', 'hadir_mulai' => 'Jam buka daftar hadir',
            'lat' => 'Titik lokasi', 'lng' => 'Titik lokasi', 'radius_m' => 'Jarak', 'penutup' => 'Pesan penutup',
        ]);
        if (! $request->boolean('konfirmasi')) {
            $data['konfirmasi_mulai'] = $data['tanggal'];
        }

        return $data;
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validasi($request);
        $tanggal = Carbon::parse($data['tanggal'])->toDateString();
        $nama = Str::slug($data['nama']) ?: 'acara';
        for ($i = 1; ; $i++) {
            $akhiran = '-'.$tanggal.($i === 1 ? '' : '-'.$i);
            $kode = rtrim(substr($nama, 0, 50 - strlen($akhiran)), '-').$akhiran;
            $acara = Acara::firstOrCreate(['kode' => $kode], $data + ['radius_m' => 200]);
            if ($acara->wasRecentlyCreated) {
                break;
            }
        }

        return response()->json(['success' => true, 'data' => $this->baris($acara)], 201);
    }

    /** Acara lewat = arsip rekap: tidak diubah, tidak dihapus. */
    private function tolakLewat(Acara $acara): void
    {
        if ($acara->tanggal->toDateString() < now(config('app.zona_lokal'))->toDateString()) {
            throw ValidationException::withMessages(['acara' => 'Acara yang sudah lewat tidak bisa diubah atau dihapus.']);
        }
    }

    public function update(Request $request, Acara $acara): JsonResponse
    {
        $this->tolakLewat($acara);
        $acara->update($this->validasi($request, $acara));

        return response()->json(['success' => true, 'data' => $this->baris($acara->refresh())]);
    }

    /** `peserta` = jumlah orang yang tampil di dialog konfirmasi; berubah sejak itu = ditolak, bukan ikut terhapus diam-diam. */
    public function destroy(Request $request, Acara $acara): JsonResponse
    {
        $data = $request->validate(['peserta' => 'required|integer']);

        DB::transaction(function () use ($request, $acara, $data) {
            $acara = Acara::with('daerah')->lockForUpdate()->findOrFail($acara->id);
            $this->tolakLewat($acara);
            $baris = $this->baris($acara);
            // Yang dibandingkan jumlah baris yang benar-benar terhapus: pendaftar yang masuk di sela-sela pun membatalkan transaksi.
            if ($acara->peserta()->delete() !== (int) $data['peserta']) {
                throw ValidationException::withMessages(['peserta' => 'Jumlah peserta baru saja berubah. Ketuk Hapus acara lagi untuk melihat jumlah terbaru.']);
            }
            $acara->delete();
            activity()->causedBy($request->user())->withProperties($baris)->log('Acara dihapus');
        });

        return response()->json(['success' => true, 'message' => 'Acara dihapus', 'data' => null]);
    }

    public function titik(Request $request): JsonResponse
    {
        $url = $request->query('url');
        $hostDiizinkan = ['maps.app.goo.gl', 'goo.gl', 'google.com', 'www.google.com', 'maps.google.com'];
        $batas = microtime(true) + 5;
        for ($i = 0; $i <= 5; $i++) {
            try {
                $uri = new Uri(is_string($url) ? $url : '');
            } catch (\InvalidArgumentException) {
                $uri = new Uri;
            }
            if (! in_array($uri->getHost(), $hostDiizinkan, true) || ! in_array($uri->getScheme(), ['https', 'http'], true)
                || $uri->getUserInfo() !== '' || $uri->getPort() !== null) {
                throw ValidationException::withMessages(['url' => 'Link bukan link Google Maps.']);
            }

            $angka = '(-?\d+(?:\.\d+)?)';
            $teks = urldecode((string) $uri);
            // Titik yang dijatuhkan sendiri di Maps dibagikan sebagai /maps/search/<lat>,+<lng>.
            foreach (["/!3d{$angka}!4d{$angka}/", "/@{$angka},{$angka}/", "/[?&](?:q|ll|query)={$angka},\s*{$angka}/", "#/maps/(?:search|place)/{$angka},\s*{$angka}#"] as $pola) {
                if (preg_match($pola, $teks, $cocok)) {
                    $lat = (float) $cocok[1];
                    $lng = (float) $cocok[2];
                    if (abs($lat) <= 90 && abs($lng) <= 180) {
                        return response()->json(compact('lat', 'lng'));
                    }
                }
            }
            if (preg_match('/!1s0x([0-7][0-9a-f]{15}):0x/', $teks, $cocok)) {
                return response()->json($this->titikDariIdTempat($cocok[1]) + ['perkiraan' => true]);
            }
            $sisa = $batas - microtime(true);
            if ($i === 5 || $sisa <= 0) {
                break;
            }
            try {
                $res = Http::withoutRedirecting()->timeout($sisa)->get((string) $uri);
                $lokasi = $res->header('Location');
                if (! $res->redirect() || ! $lokasi) {
                    break;
                }
                $url = (string) UriResolver::resolve($uri, new Uri($lokasi));
            } catch (ConnectionException|\InvalidArgumentException) {
                break;
            }
        }

        throw ValidationException::withMessages(['url' => 'Titik tidak terbaca dari link ini.']);
    }

    /**
     * Link tempat dari HP tidak memuat titik, hanya ID tempat; bagian depannya = sel peta S2 (Hilbert, 30 tingkat).
     * Isi halaman Maps jangan dipakai: titik di sana = lokasi server peminta.
     * ponytail: format ID tidak resmi, umumnya meleset puluhan meter tapi pernah 4,8 km (21 Des 2026), jadi selalu
     * ditandai perkiraan dan dicek pengguna di peta; butuh pasti = Google Places API.
     */
    private function titikDariIdTempat(string $hex): array
    {
        $id = hexdec($hex);
        $sisi = $id >> 61; // 0-3 saja (regex); sisi 4-5 = Amerika & Antartika
        $arah = $sisi & 1;
        $i = $j = 0;
        for ($k = 29; $k >= 0; $k--) {
            $pos = ($id >> (2 * $k + 1)) & 3;
            $ij = [[0, 1, 3, 2], [0, 2, 3, 1], [3, 2, 0, 1], [3, 1, 0, 2]][$arah][$pos];
            $i = $i << 1 | $ij >> 1;
            $j = $j << 1 | $ij & 1;
            $arah ^= [1, 0, 0, 3][$pos];
        }
        $uv = function (int $n): float {
            $s = ($n + 0.5) / 2 ** 30;

            return $s >= 0.5 ? (4 * $s ** 2 - 1) / 3 : (1 - 4 * (1 - $s) ** 2) / 3;
        };
        [$u, $v] = [$uv($i), $uv($j)];
        [$x, $y, $z] = [[1, $u, $v], [-$u, 1, $v], [-$u, -$v, 1], [-1, -$v, -$u]][$sisi];

        return ['lat' => round(rad2deg(atan2($z, hypot($x, $y))), 6), 'lng' => round(rad2deg(atan2($y, $x)), 6)];
    }

    public function rekap(Request $request): JsonResponse
    {
        $kode = $request->validate(['acara' => 'sometimes|nullable|string'])['acara'] ?? null;
        $data = RekapAcara::data($request->user(), $kode);
        $data['slot'] = collect(RekapAcara::slot($data['acara']))->map(fn ($label, $key) => compact('key', 'label'))->values();
        $data['acara'] = $data['acara'] ? Arr::only($data['acara'], ['nama', 'tanggal', 'konfirmasi'])
            : ['nama' => 'Belum ada acara', 'tanggal' => null, 'konfirmasi' => false];
        $orang = fn (PesertaAcara $peserta) => $peserta->only(['nama', 'peran', 'konfirmasi_at', 'hadir_at']);

        $data['kelompok'] = $data['kelompok']->map(function (array $kelompok) use ($orang) {
            foreach (array_keys(RekapAcara::SLOT) as $slot) {
                $kelompok[$slot] = $kelompok[$slot]->map($orang);
            }

            return $kelompok;
        });
        $data['ppg'] = $data['ppg']->map($orang);

        return response()->json(['success' => true, 'message' => 'OK', 'data' => $data]);
    }

    public function ekspor(Request $request): Response
    {
        $kode = $request->validate(['acara' => 'sometimes|nullable|string'])['acara'] ?? null;
        $data = RekapAcara::data($request->user(), $kode);
        $csv = fopen('php://temp', 'r+');
        fputcsv($csv, ['desa', 'kelompok', 'slot', 'peran', 'nama', 'nomor', 'konfirmasi (WIB)', 'hadir (WIB)'], escape: '', eol: "\r\n");

        $slots = RekapAcara::slot($data['acara']);
        foreach ($data['kelompok'] as $kelompok) {
            foreach ($slots as $slot => $label) {
                $pesertaSlot = $kelompok[$slot];
                foreach ($pesertaSlot->isEmpty() ? [null] : $pesertaSlot as $peserta) {
                    $this->tulisBaris($csv, $kelompok['desa'], $kelompok['nama'], $label, $peserta);
                }
            }
        }
        foreach ($data['ppg'] as $peserta) {
            $this->tulisBaris($csv, '', '', 'PPG', $peserta);
        }

        rewind($csv);
        $isi = "\u{FEFF}sep=,\r\n".stream_get_contents($csv);
        fclose($csv);

        return response($isi, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="absensi-'.($data['acara']['kode'] ?? 'kosong').'.csv"',
        ]);
    }

    private function tulisBaris($csv, string $desa, string $kelompok, string $slot, ?PesertaAcara $peserta): void
    {
        $nama = $peserta?->nama ?? '';
        // Excel dapat membaca masukan peserta sebagai rumus meskipun fputcsv mengapitnya dengan kutip.
        if (preg_match('/^[=+@\t\r-]/', $nama)) {
            $nama = "'".$nama;
        }

        $zona = config('app.zona_lokal');
        fputcsv($csv, [
            $desa,
            $kelompok,
            $slot,
            PesertaAcara::PERAN[$peserta?->peran] ?? '',
            $nama,
            $peserta ? "\t{$peserta->pengirim}" : '', // tab: Excel tak mengubah nomor jadi 6,28E+12
            $peserta?->konfirmasi_at?->setTimezone($zona)->format('Y-m-d H:i'),
            $peserta?->hadir_at?->setTimezone($zona)->format('Y-m-d H:i'),
        ], escape: '', eol: "\r\n");
    }
}
