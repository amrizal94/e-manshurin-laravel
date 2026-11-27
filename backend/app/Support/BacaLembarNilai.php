<?php

namespace App\Support;

use App\Models\Penilaian;
use GdImage;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Membaca foto halaman buku. Dipanggil di defer() sesudah POST menjawab 202. Tidak pernah melempar.
 *
 * hasil_baca = keluaran backend/ocr/baca_halaman.py (PRD §7) dengan yang diterapkan di sini menimpa/menambah:
 * halaman (dari jalan mana pun), halaman_yakin, halaman_dari (kaki|judul|teman|null), bagian[].judul,
 * bagian[].yakin, buku_beda {total_terbaca, total_buku}|null. PenilaianController membaca halaman, halaman_yakin,
 * total_halaman, bagian[{judul, nilai, yakin}], buku_beda.
 * Semua perubahan status bersyarat `membaca`: isi manual yang disimpan guru selagi foto dibaca tidak ditimpa.
 */
class BacaLembarNilai
{
    /** Pesan ke guru di kolom galat (status gagal). */
    public const GALAT = [
        'pembaca_mati' => 'Pembaca foto sedang tidak tersedia. Isi manual dulu, admin sudah diberi tahu.',
        'bukan_lembar_nilai' => 'Foto ini tidak terbaca sebagai halaman buku ber-Nilai. Foto ulang halamannya, atau isi manual.',
        'foto_rusak' => 'Foto tidak bisa dibuka. Foto ulang halamannya, atau isi manual.',
    ];

    public const SISI_MAKS = 2400;

    // ponytail: pool php-fpm emanshurin (www) pm.max_children = 5 (dicek 27 Nov), tiap pembaca ±2,5 dtk + ±400 MB.
    // Slot hanya membatasi CPU/RAM; worker yang menunggu tetap tertahan. Tambah worker pool bila foto beruntun.
    public const SLOT = 4;

    /** Batas menunggu slot kosong; lewat = baca tanpa slot daripada gagal (kunci kedaluwarsa sendiri 90 dtk). */
    public int $tungguSlot = 120;

    public function __construct(private BukuHalaman $buku) {}

    public function baca(Penilaian $penilaian): void
    {
        try {
            $jalur = Storage::disk('local')->path($penilaian->foto_path);
            if (! $this->luruskan($jalur)) {
                $this->tandai($penilaian, ['status' => 'gagal', 'galat' => self::GALAT['foto_rusak']]);

                return;
            }
            $this->terapkan($penilaian, $this->jalankan($jalur));
        } catch (Throwable $e) {
            $this->pembacaMati($penilaian, $e);
        }
    }

    public function terapkan(Penilaian $penilaian, array $keluaran): void
    {
        $this->tandai($penilaian, $this->olah($penilaian, $keluaran));
    }

    /** Keluaran pembaca → halaman + judul bagian + peringatan (PRD §7, tiga jalan halaman). Tanpa menulis (T14). */
    public function olah(Penilaian $penilaian, array $keluaran): array
    {
        if (($keluaran['jenis_lembar'] ?? null) === 'bukan_lembar_nilai') {
            return ['status' => 'gagal', 'galat' => self::GALAT['bukan_lembar_nilai'], 'hasil_baca' => $keluaran];
        }

        $jenjang = $penilaian->jenjang;
        $totalBuku = $this->buku->total($jenjang);
        $kaki = $keluaran['halaman'] ?? null;
        $kakiYakin = ($keluaran['halaman_yakin'] ?? false) === true;
        $totalBaca = $keluaran['total_halaman'] ?? null;
        $judul = $this->buku->cariJudul($jenjang, $keluaran['teks'] ?? []);

        [$halaman, $yakin, $dari] = match (true) {
            $kaki && $kakiYakin && $totalBaca === $totalBuku => [$kaki, true, 'kaki'], // pembaca: halaman selalu + total
            count($judul) === 1 => [$judul[0], true, 'judul'],
            (bool) $kaki => [$kaki, false, 'kaki'],
            default => [$h = $this->halamanTeman($penilaian), false, $h ? 'teman' : null],
        };

        $daftar = $halaman ? $this->buku->bagian($jenjang, $halaman) : null;
        $bagian = $keluaran['bagian'] ?? [];
        // Jumlah kotak beda dari daftar = urutan bisa bergeser, jadi judul ke-n belum tentu milik nilai ke-n.
        $geser = $daftar !== null && count($daftar) !== count($bagian);
        foreach ($bagian as $i => &$b) {
            $d = $daftar[$i] ?? null;
            $b['judul'] = $d
                ? BukuHalaman::judul($d)
                : ($halaman ? "Hal. {$halaman} bagian ".($i + 1) : 'Bagian '.($i + 1));
            if ($geser) {
                $b['yakin'] = false;
            }
        }
        unset($b);

        return ['status' => 'perlu_cek', 'galat' => null, 'hasil_baca' => [
            ...$keluaran,
            'halaman' => $halaman,
            'halaman_yakin' => $yakin,
            'halaman_dari' => $dari,
            'bagian' => $bagian,
            'buku_beda' => $kakiYakin && $totalBuku && $totalBaca && $totalBaca !== $totalBuku
                ? ['total_terbaca' => $totalBaca, 'total_buku' => $totalBuku] : null,
        ]];
    }

    /** Orientasi EXIF + kecilkan bila sisi panjang > $sisi, simpan menimpa sebagai JPEG (kotak pembaca = berkas ini). */
    public function luruskan(string $jalur, int $sisi = self::SISI_MAKS): bool
    {
        $gambar = self::gambar($jalur);
        if (! $gambar) {
            return false;
        }

        $lebar = imagesx($gambar);
        $tinggi = imagesy($gambar);
        if (max($lebar, $tinggi) > $sisi) {
            $skala = $sisi / max($lebar, $tinggi);
            $gambar = imagescale($gambar, (int) round($lebar * $skala), (int) round($tinggi * $skala));
        }

        return imagejpeg($gambar, $jalur, 85);
    }

    /** Foto → gambar GD tegak menurut orientasi EXIF, null bila tak bisa dibuka. */
    public static function gambar(string $jalur): ?GdImage
    {
        $isi = @file_get_contents($jalur);
        $gambar = $isi ? @imagecreatefromstring($isi) : false;
        if (! $gambar) {
            return null;
        }

        // ponytail: hanya putaran (3/6/8) yang dipakai kamera HP; cermin (2/4/5/7) dibiarkan
        $putar = [3 => 180, 6 => -90, 8 => 90][@exif_read_data($jalur)['Orientation'] ?? 1] ?? 0;

        return $putar ? imagerotate($gambar, $putar, 0) : $gambar;
    }

    public function jalankan(string $jalur): array
    {
        $slot = $this->slot();
        try {
            $hasil = Process::timeout(60)->run([config('services.ocr.python'), base_path('ocr/baca_halaman.py'), $jalur]);
        } finally {
            $slot?->release();
        }

        $keluaran = $hasil->successful() ? json_decode($hasil->output(), true) : null;
        if (! is_array($keluaran)) {
            throw new RuntimeException('kode '.$hasil->exitCode().': '.mb_substr(trim($hasil->errorOutput() ?: $hasil->output()), -300));
        }

        return $keluaran;
    }

    private function slot(): ?Lock
    {
        $batas = microtime(true) + $this->tungguSlot;
        do {
            for ($i = 1; $i <= self::SLOT; $i++) {
                $kunci = Cache::lock("kurikulum:baca:{$i}", 90);
                if ($kunci->get()) {
                    return $kunci;
                }
            }
            usleep(250_000);
        } while (microtime(true) < $batas);

        return null;
    }

    /** Teman sekelas (kelompok + jenjang + tanggal sama) yang terakhir disimpan: guru biasanya menilai halaman sama. */
    private function halamanTeman(Penilaian $penilaian): ?int
    {
        return Penilaian::where('kelompok_id', $penilaian->kelompok_id)
            ->where('jenjang', $penilaian->jenjang)
            ->whereDate('tanggal', $penilaian->tanggal)
            ->where('jamaah_id', '<>', $penilaian->jamaah_id)
            ->whereNotNull('halaman') // terisi hanya saat Simpan
            ->orderByDesc('updated_at')->orderByDesc('id')
            ->value('halaman');
    }

    /** Pembaca tidak jalan (bukan foto buruk): guru diminta isi manual, bukan foto ulang; admin dialarm ≤ 1x/24 jam. */
    private function pembacaMati(Penilaian $penilaian, Throwable $e): void
    {
        try {
            Log::warning("Pembaca foto penilaian {$penilaian->id} gagal: {$e->getMessage()}");
            $this->tandai($penilaian, ['status' => 'gagal', 'galat' => self::GALAT['pembaca_mati']]);
            if (Cache::add('kurikulum:alarm-pembaca-mati', true, now()->addDay())) {
                Alarm::kirim("🔴 Pembaca foto Kurikulum E-Manshurin mati: {$e->getMessage()}\n"
                    .'Guru diminta isi manual. Alarm berikutnya paling cepat 24 jam lagi.');
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function tandai(Penilaian $penilaian, array $isi): void
    {
        if (isset($isi['hasil_baca'])) {
            $isi['hasil_baca'] = json_encode($isi['hasil_baca'], JSON_UNESCAPED_UNICODE);
        }
        Penilaian::whereKey($penilaian->id)->where('status', 'membaca')->update($isi);
    }
}
