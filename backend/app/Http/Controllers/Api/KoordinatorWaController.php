<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Kelompok;
use App\Models\KoordinatorWa;
use App\Support\NomorWa;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class KoordinatorWaController extends Controller
{
    private const ABJAD_KODE = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public function index(Request $request, Kelompok $kelompok): JsonResponse
    {
        $this->pastikanCakupan($request, $kelompok);

        return $this->ok($this->kode($kelompok) + [
            'koordinator' => KoordinatorWa::where('kelompok_id', $kelompok->id)->orderBy('nama')->orderBy('id')->get(),
        ]);
    }

    public function store(Request $request, Kelompok $kelompok): JsonResponse
    {
        $this->pastikanCakupan($request, $kelompok);

        return $this->ok($this->tambah($kelompok, $request->only('no_hp', 'nama')), 201);
    }

    public function update(Request $request, Kelompok $kelompok, int $koordinator): JsonResponse
    {
        $this->pastikanCakupan($request, $kelompok);
        $orang = KoordinatorWa::where('kelompok_id', $kelompok->id)->findOrFail($koordinator);
        $orang->update($request->validate(['nama' => ['required', 'string', 'max:255']]));

        return $this->ok($orang);
    }

    public function destroy(Request $request, Kelompok $kelompok, int $koordinator): JsonResponse
    {
        $this->pastikanCakupan($request, $kelompok);
        KoordinatorWa::where('kelompok_id', $kelompok->id)->findOrFail($koordinator)->delete();

        return $this->ok(null);
    }

    public function buatKode(Request $request, Kelompok $kelompok): JsonResponse
    {
        $this->pastikanCakupan($request, $kelompok);
        $data = $request->validate(['kedaluwarsa_at' => ['nullable', 'date', 'after:now']]);

        for ($i = 0; $i < 10; $i++) {
            try {
                $hasil = DB::transaction(function () use ($kelompok, $data) {
                    $terkunci = Kelompok::whereKey($kelompok->id)->lockForUpdate()->firstOrFail();
                    $kode = '';
                    for ($j = 0; $j < 6; $j++) {
                        $kode .= self::ABJAD_KODE[random_int(0, strlen(self::ABJAD_KODE) - 1)];
                    }
                    if ($kode === $terkunci->kode_daftar) {
                        return null;
                    }

                    $terkunci->kode_daftar = $kode;
                    $terkunci->kode_daftar_kedaluwarsa_at = isset($data['kedaluwarsa_at'])
                        ? Carbon::parse($data['kedaluwarsa_at'])->setTimezone(config('app.timezone'))
                        : null;
                    $terkunci->save();

                    return $this->kode($terkunci);
                });

                if ($hasil !== null) {
                    return $this->ok($hasil);
                }
            } catch (UniqueConstraintViolationException) {
                // Kode sudah dipakai kelompok lain. Coba lagi.
            }
        }

        abort(503, 'Gagal membuat kode daftar. Silakan coba lagi.');
    }

    public function tempel(Request $request): JsonResponse
    {
        $data = $request->validate(['teks' => ['required', 'string', 'max:50000']]);
        $masuk = 0;
        $gagal = [];

        foreach (preg_split('/\r\n|\r|\n/', $data['teks']) as $i => $baris) {
            if (trim($baris) === '') {
                continue;
            }

            try {
                $kolom = array_map('trim', explode(',', $baris, 3));
                if (count($kolom) !== 3) {
                    throw ValidationException::withMessages(['teks' => 'Gunakan format nama kelompok, nomor, nama.']);
                }
                [$namaKelompok, $noHp, $nama] = $kolom;
                $kelompoks = Kelompok::visibleTo($request->user())->where('nama', $namaKelompok)->get()
                    ->filter(fn (Kelompok $kelompok) => $kelompok->nama === $namaKelompok);
                if ($kelompoks->count() !== 1) {
                    throw ValidationException::withMessages(['kelompok' => $kelompoks->isEmpty()
                        ? 'Kelompok tidak ditemukan dalam cakupan akun.'
                        : 'Nama kelompok cocok dengan lebih dari satu kelompok. Tambahkan lewat kelompok yang dimaksud.']);
                }

                $this->tambah($kelompoks->first(), ['no_hp' => $noHp, 'nama' => $nama]);
                $masuk++;
            } catch (ValidationException $e) {
                $gagal[] = ['baris' => $i + 1, 'pesan' => collect($e->errors())->flatten()->first()];
            }
        }

        return $this->ok(['masuk' => $masuk, 'gagal' => $gagal]);
    }

    private function tambah(Kelompok $kelompok, array $data): KoordinatorWa
    {
        $data = Validator::make($data, [
            'nama' => ['required', 'string', 'max:255'],
            'no_hp' => ['required', 'string', 'max:50', 'regex:/^\+?[0-9 -]+$/D'],
        ], ['no_hp.regex' => 'Format nomor HP tidak valid.'])->validate();
        $data['no_hp'] = NomorWa::normalisasi($data['no_hp']);
        if (! preg_match('/^628[0-9]{7,12}$/D', $data['no_hp'])) {
            throw ValidationException::withMessages(['no_hp' => 'Masukkan nomor HP Indonesia yang valid.']);
        }

        try {
            return KoordinatorWa::create($data + ['kelompok_id' => $kelompok->id]);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['no_hp' => 'Nomor HP sudah terdaftar di kelompok ini.']);
        }
    }

    private function pastikanCakupan(Request $request, Kelompok $kelompok): void
    {
        abort_unless(Kelompok::visibleTo($request->user())->whereKey($kelompok->id)->exists(), 403);
    }

    private function kode(Kelompok $kelompok): array
    {
        return [
            'kode_daftar' => $kelompok->kode_daftar,
            'kedaluwarsa_at' => $kelompok->kode_daftar_kedaluwarsa_at?->toIso8601String(),
        ];
    }

    private function ok(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'message' => 'OK', 'data' => $data], $status);
    }
}
