<?php

use App\Http\Controllers\Api\AcaraController;
use App\Http\Controllers\Api\ActivityLogController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DaerahController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\DesaController;
use App\Http\Controllers\Api\FaceController;
use App\Http\Controllers\Api\ImporJamaahController;
use App\Http\Controllers\Api\JadwalRutinController;
use App\Http\Controllers\Api\JamaahController;
use App\Http\Controllers\Api\KegiatanController;
use App\Http\Controllers\Api\KelompokController;
use App\Http\Controllers\Api\KoordinatorWaController;
use App\Http\Controllers\Api\LaporanBulananController;
use App\Http\Controllers\Api\PenilaianController;
use App\Http\Controllers\Api\RekapController;
use App\Http\Controllers\Api\RekapKurikulumController;
use App\Http\Controllers\Api\RekapMunaqosahController;
use App\Http\Controllers\Api\SettingController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\WaController;
use App\Support\Materi;
use Illuminate\Support\Facades\Route;

Route::post('/auth/login', [AuthController::class, 'login']);

// Webhook dari WA Gateway (D:\Projects\wa) — tanpa sesi user, diverifikasi via HMAC signature
Route::middleware('wa.webhook')->post('/wa/webhook', [WaController::class, 'webhook']);

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::get('/dashboard', [DashboardController::class, 'index']);

    // Master struktur: hanya super admin & admin
    Route::middleware('role:super_admin|admin')->group(function () {
        Route::get('/acara', [AcaraController::class, 'index']);
        Route::get('/acara/rekap', [AcaraController::class, 'rekap']);
        Route::get('/acara/ekspor', [AcaraController::class, 'ekspor']);
        Route::apiResource('daerahs', DaerahController::class)->except('show');
        Route::apiResource('desas', DesaController::class)->except('show');
        Route::post('/koordinator-wa/tempel', [KoordinatorWaController::class, 'tempel']);
        Route::get('/kelompoks/{kelompok}/koordinator-wa', [KoordinatorWaController::class, 'index']);
        Route::post('/kelompoks/{kelompok}/koordinator-wa', [KoordinatorWaController::class, 'store']);
        Route::patch('/kelompoks/{kelompok}/koordinator-wa/{koordinator}', [KoordinatorWaController::class, 'update'])->whereNumber('koordinator');
        Route::delete('/kelompoks/{kelompok}/koordinator-wa/{koordinator}', [KoordinatorWaController::class, 'destroy'])->whereNumber('koordinator');
        Route::post('/kelompoks/{kelompok}/kode-daftar', [KoordinatorWaController::class, 'buatKode']);
        Route::apiResource('kelompoks', KelompokController::class)->except(['show', 'index']);
        Route::get('/jamaahs/impor/template', [ImporJamaahController::class, 'template']);
        Route::get('/jamaahs/impor/template-xlsx', [ImporJamaahController::class, 'templateXlsx']);
        Route::post('/jamaahs/impor/periksa', [ImporJamaahController::class, 'periksa']);
        Route::post('/jamaahs/impor', [ImporJamaahController::class, 'simpan']);
        Route::delete('/jamaahs/impor/{imporId}', [ImporJamaahController::class, 'batal']);
        // Sebelum apiResource: kalau tidak, "keluarga" dikira id jamaah dan selalu 404.
        Route::get('/jamaahs/keluarga', [JamaahController::class, 'keluarga']);
        // Sebelum apiResource: kalau sesudahnya, "foto-janggal" dibaca sebagai {jamaah}.
        Route::get('/jamaahs/foto-janggal', [FaceController::class, 'janggal']);
        Route::get('/jamaahs/ekspor', [JamaahController::class, 'ekspor']);
        Route::post('/jamaahs/sambung-keluarga', [JamaahController::class, 'sambungKeluarga']);
        // Sebelum apiResource: kalau sesudahnya, "jenjang" dibaca sebagai {jamaah}.
        Route::patch('/jamaahs/jenjang', [JamaahController::class, 'aturJenjang']);
        Route::apiResource('jamaahs', JamaahController::class);
        Route::post('/jamaahs/{jamaah}/photos', [JamaahController::class, 'storePhoto']);
        Route::delete('/jamaahs/{jamaah}/photos/{photo}', [JamaahController::class, 'destroyPhoto']);
        Route::post('/jamaahs/{jamaah}/face-enroll', [FaceController::class, 'enroll']);
        Route::apiResource('users', UserController::class)->except(['show']);
        // Jadwal rutin cuma diatur admin; kegiatan yang diterbitkannya dipakai semua role.
        Route::apiResource('jadwal-rutins', JadwalRutinController::class)->except('show')
            ->parameters(['jadwal-rutins' => 'jadwalRutin']);
    });

    // Kegiatan + absensi + rekap: semua role
    Route::middleware('role:super_admin|admin|absensi')->group(function () {
        // Daftar kelompok dalam cakupan akun (baca saja): akun absensi desa/pusat memilih kelompok di Laporan Bulanan.
        Route::get('/kelompoks', [KelompokController::class, 'index']);

        // Kiosk standby: kegiatan ditentukan dari jam, bukan dipilih di URL
        Route::get('/kegiatan-aktif', [KegiatanController::class, 'aktif']);
        Route::post('/absensi-wajah', [FaceController::class, 'identifyStandby']);

        Route::apiResource('kegiatans', KegiatanController::class);
        Route::get('/kegiatans/{kegiatan}/peserta', [KegiatanController::class, 'peserta']);
        Route::post('/kegiatans/{kegiatan}/absensi', [KegiatanController::class, 'storeAbsensi']);
        Route::patch('/kegiatans/{kegiatan}/libur', [KegiatanController::class, 'libur']);
        Route::post('/kegiatans/{kegiatan}/absensi-wajah', [FaceController::class, 'identify']);
        Route::get('/rekap', [RekapController::class, 'index']);
        Route::get('/rekap/ekspor', [RekapController::class, 'ekspor']);

        // Kurikulum: penilaian halaman buku. Controller membatasi lagi: menulis & foto hanya akun kelompoknya / pusat.
        Route::prefix('kurikulum/penilaian')->controller(PenilaianController::class)->group(function () {
            Route::get('/santri', 'santri'); // sebelum {penilaian}
            Route::get('/', 'index');
            Route::post('/', 'store');
            Route::get('/{penilaian}', 'show');
            Route::put('/{penilaian}', 'update');
            Route::get('/{penilaian}/foto', 'foto');
        });

        // Kurikulum: laporan bulanan Form 4. Controller membatasi lagi: menulis hanya akun kelompoknya / pusat.
        Route::prefix('kurikulum/laporan')->controller(LaporanBulananController::class)->group(function () {
            Route::get('/daftar', 'daftar'); // sebelum '/'
            Route::get('/', 'show');
            Route::put('/', 'update');
        });

        Route::prefix('kurikulum/munaqosah')->controller(RekapMunaqosahController::class)->group(function () {
            Route::get('/', 'index');
            Route::get('/ekspor', 'ekspor');
        });

        // Kurikulum: rekap per kelompok/desa, hanya membaca; cakupan lewat visibleTo.
        Route::prefix('kurikulum/rekap')->controller(RekapKurikulumController::class)->group(function () {
            Route::get('/santri', 'santri'); // sebelum '/'
            Route::get('/', 'index');
        });

        // Kurikulum: link materi & panduan, daftar yang sama dengan bot WA. Terbaru di atas.
        Route::get('/kurikulum/materi', fn () => response()->json([
            'success' => true, 'message' => 'Daftar materi', 'data' => array_reverse(Materi::DAFTAR),
        ]));
    });

    // Kiosk (role absensi) ikut membaca ini untuk teks suaranya; yang mengubah tetap admin.
    Route::middleware('role:super_admin|admin|absensi')->get('/settings', [SettingController::class, 'index']);
    Route::middleware('role:super_admin|admin')->put('/settings/{key}', [SettingController::class, 'update']);

    // Log aktivitas: audit trail, hanya super admin (data lintas seluruh wilayah)
    Route::middleware('role:super_admin')->group(function () {
        Route::post('/acara', [AcaraController::class, 'store']);
        Route::patch('/acara/{acara:kode}', [AcaraController::class, 'update']);
        Route::delete('/acara/{acara:kode}', [AcaraController::class, 'destroy']);
        Route::get('/acara/titik', [AcaraController::class, 'titik']);
        Route::get('/activity-logs', [ActivityLogController::class, 'index']);
    });
});
