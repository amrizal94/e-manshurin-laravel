<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// activitylog.delete_records_older_than_days cuma berlaku kalau perintah ini benar-benar jalan.
//
// --force wajib: perintah ini menghapus baris, jadi Laravel menuntut konfirmasi di
// produksi. Penjadwal tidak punya siapa-siapa untuk menjawab, jadi tiap malam perintahnya
// batal sendiri dengan exit code 1 — gagal tanpa ada yang melihat, dan tabelnya terus
// membesar. Ketahuan dari laravel.log, bukan dari keluhan siapa pun.
Schedule::command('activitylog:clean', ['--force'])->dailyAt('02:00');

// Tanpa ini jadwal rutin habis di ujung horizonnya dan pengajian mendadak tidak ada
// kegiatannya — kiosk diam, tidak ada yang bisa absen.
Schedule::command('kegiatan:generate')->dailyAt('01:00');

// Foto lembar nilai itu data pribadi anak; janji produknya dihapus sesudah 6 bulan. Tanpa
// jadwal ini foto menumpuk selamanya di disk dan janji itu tidak pernah ditepati.
Schedule::command('kurikulum:hapus-foto')->dailyAt('02:30');

// Laporan bulanan masuk ke spreadsheet Monev tanpa menunggu orang. withoutOverlapping: dua penulis
// bersamaan akan berebut baris kosong yang sama dan saling menimpa. Kunci 10 menit (bawaan 24 jam):
// putaran yang mati di tengah (reboot, deploy) tidak boleh menahan kiriman seharian.
Schedule::command('monev:kirim')->everyMinute()->withoutOverlapping(10);
Schedule::command('monev:munaqosah')->everyFifteenMinutes()->withoutOverlapping(10);
Schedule::command('laporan:ingatkan')->everyMinute()->withoutOverlapping();

// Device WA bisa logout diam-diam. Tanpa cek berkala, matinya baru ketahuan waktu ada
// jamaah mengeluh izinnya tidak dibalas.
Schedule::command('wa:healthcheck')->hourly()->withoutOverlapping();
