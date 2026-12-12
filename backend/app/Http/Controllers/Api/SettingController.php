<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Support\NomorWa;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SettingController extends Controller
{
    /**
     * Semua pengaturan sekaligus. Kiosk absen wajah ikut memanggil ini tiap menit
     * untuk teks suaranya, jadi role absensi boleh membaca — tapi tidak mengubah.
     */
    public function index(): JsonResponse
    {
        return response()->json(['success' => true, 'message' => 'OK', 'data' => Setting::semua()]);
    }

    public function update(Request $request, string $key): JsonResponse
    {
        // Setelan berlaku untuk semua wilayah: admin desa/kelompok tak boleh mengubahnya.
        $pengubah = $request->user();
        abort_unless($pengubah->hasRole('super_admin') || $pengubah->daerah_id, 403,
            'Pengaturan berlaku untuk semua; hanya super admin atau admin daerah yang boleh mengubah');
        abort_unless(array_key_exists($key, Setting::BAWAAN), 404);

        $tanggal = '(?:[1-9]|1[0-9]|2[0-8])';
        $aturan = match ($key) {
            Setting::BOT_WA_AKTIF, Setting::PENGINGAT_AKTIF => ['in:0,1'],
            Setting::PENGINGAT_TANGGAL => ["regex:/^{$tanggal}(?: *, *{$tanggal})*$/D"],
            Setting::PENGINGAT_JAM => ['date_format:H:i'],
            Setting::BATAS_LAPOR_TGL => ["regex:/^{$tanggal}$/D"],
            Setting::PENGINGAT_TEKS, Setting::PENGINGAT_TEKS_AKHIR => [
                'regex:/\{kelompok\}/', 'regex:/\{bulan\}/',
            ],
            Setting::PENGINGAT_NOMOR_UJI => [
                function (string $attribute, string $value, \Closure $fail): void {
                    if (! preg_match('/^\+?[0-9][0-9 ()-]*$/D', $value)
                        || ! preg_match('/^628[0-9]{7,12}$/D', NomorWa::normalisasi($value))) {
                        $fail('Nomor WA uji tidak valid.');
                    }
                },
            ],
            default => [],
        };
        $wajib = $key === Setting::PENGINGAT_NOMOR_UJI ? ['present', 'nullable'] : ['required'];
        $data = $request->validate(['value' => ['bail', ...$wajib, 'string', 'max:500', ...$aturan]]);
        $nilai = $data['value'] ?? '';
        Setting::set($key, $nilai);

        return response()->json([
            'success' => true,
            'message' => 'Pengaturan disimpan',
            'data' => [$key => $nilai],
        ]);
    }
}
