<?php

namespace App\Support;

use App\Models\Penilaian;
use Illuminate\Support\Facades\Storage;

/**
 * Bahan latih pengenal angka: potongan kotak Nilai dari foto, diberi label nilai yang disimpan guru.
 *
 * Disimpan di latih/<penilaian_id>_<urutan>_<nilai>.png (disk local). Folder ini tidak ikut dihapus
 * bersama foto penilaian (HapusFotoPenilaian tidak menyentuhnya).
 */
class BahanLatih
{
    /**
     * Nilai tersimpan untuk tiap bagian bacaan (indeks sama dengan bagian), atau null bila tak pasti.
     *
     * ponytail: pasangan hanya sah bila jumlah bagian bacaan == jumlah nilai tersimpan. Bila beda (guru
     * menambah/menghapus baris) urutannya tak bisa dipercaya, jadi semua null: bahan latih berlabel
     * salah lebih buruk daripada tidak ada.
     *
     * @return array<int, int|null>
     */
    public static function pasangan(Penilaian $penilaian): array
    {
        $bagian = array_values($penilaian->hasil_baca['bagian'] ?? []);
        $nilai = $penilaian->nilais->sortBy('id')->pluck('nilai')->values()->all();
        $sama = count($bagian) === count($nilai);

        return array_map(fn ($i) => $sama ? (int) $nilai[$i] : null, array_keys($bagian));
    }

    /** Memotong tiap kotak bacaan dari foto dan menyimpannya. Mengembalikan jumlah berkas ditulis. */
    public static function simpan(Penilaian $penilaian): int
    {
        $disk = Storage::disk('local');
        $bagian = array_values($penilaian->hasil_baca['bagian'] ?? []);
        if (! $penilaian->foto_path || ! $bagian || ! $disk->exists($penilaian->foto_path)) {
            return 0;
        }
        $gambar = @imagecreatefromstring($disk->get($penilaian->foto_path));
        if (! $gambar) {
            return 0;
        }

        $nilai = self::pasangan($penilaian);
        $hasil = [];
        foreach ($bagian as $i => $b) {
            if (($nilai[$i] ?? null) === null || ! ($png = self::potong($gambar, $b['kotak'] ?? null))) {
                continue;
            }
            $hasil["latih/{$penilaian->id}_{$i}_{$nilai[$i]}.png"] = $png;
        }

        // Tulis terakhir: simpan ulang mengganti berkas lama. Awalan "{id}_" persis (id 1 tidak mengenai id 12);
        // glob, bukan files(): folder ini tumbuh ±25 ribu berkas/bulan per 1.000 santri.
        $disk->delete(array_map(fn (string $f) => 'latih/'.basename($f), glob($disk->path("latih/{$penilaian->id}_*.png")) ?: []));
        foreach ($hasil as $path => $png) {
            $disk->put($path, $png);
        }

        return count($hasil);
    }

    /** PNG abu-abu 8-bit kotak + 20% tiap sisi, dipangkas ke gambar; null bila kotak tak sah. */
    private static function potong(\GdImage $gambar, mixed $kotak): ?string
    {
        if (! is_array($kotak) || count($kotak) !== 4) { // isi bukan angka = TypeError, ditangkap PenilaianController
            return null;
        }
        [$x1, $y1, $x2, $y2] = array_map(fn ($v) => (int) round($v), array_values($kotak));
        $lebar = $x2 - $x1;
        $tinggi = $y2 - $y1;
        $a = max(0, (int) round($x1 - $lebar * 0.2));
        $b = max(0, (int) round($y1 - $tinggi * 0.2));
        $c = min(imagesx($gambar), (int) round($x2 + $lebar * 0.2));
        $d = min(imagesy($gambar), (int) round($y2 + $tinggi * 0.2));
        // Menjorok keluar foto (perkiraan kotak angka tak terbaca, ax2 + 4t) = dipangkas, justru bahan latih terpenting.
        // Terbalik, lebar/tinggi 0, atau seluruhnya di luar foto = potongan kosong.
        if ($c <= $a || $d <= $b) {
            return null;
        }

        $potong = imagecrop($gambar, ['x' => $a, 'y' => $b, 'width' => $c - $a, 'height' => $d - $b]);
        if (! $potong || ! imagefilter($potong, IMG_FILTER_GRAYSCALE)) {
            return null;
        }

        // Palet 256 abu eksak (imagetruecolortopalette mewarnai sedikit); potongan kecil, loop piksel murah.
        $abu = imagecreate($c - $a, $d - $b);
        for ($k = 0; $k < 256; $k++) {
            imagecolorallocate($abu, $k, $k, $k);
        }
        for ($y = 0; $y < $d - $b; $y++) {
            for ($x = 0; $x < $c - $a; $x++) {
                imagesetpixel($abu, $x, $y, imagecolorat($potong, $x, $y) & 0xFF);
            }
        }

        ob_start();
        $ok = imagepng($abu);
        $png = ob_get_clean();

        return $ok && $png !== '' ? $png : null;
    }
}
