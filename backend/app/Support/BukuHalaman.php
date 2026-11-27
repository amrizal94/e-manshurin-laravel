<?php

namespace App\Support;

/**
 * Daftar halaman buku per jenjang: `resources/buku/<jenjang>.json`
 * `{total_halaman, halaman: [{halaman, bagian: [{kode, judul}]}]}` (bagian = yang punya kotak Nilai, urut dari atas).
 * Berkas tidak ada = semua jawaban kosong/null; jenjang itu tetap bisa dinilai dengan judul "Hal. n bagian i".
 */
class BukuHalaman
{
    private string $folder;

    private array $muatan = [];

    public function __construct(?string $folder = null)
    {
        $this->folder = $folder ?? resource_path('buku');
    }

    public function total(string $jenjang): ?int
    {
        return $this->muat($jenjang)['total_halaman'] ?? null;
    }

    /** Bagian halaman itu, urut dari atas; null bila halamannya tidak ada di daftar. */
    public function bagian(string $jenjang, int $halaman): ?array
    {
        foreach ($this->muat($jenjang)['halaman'] ?? [] as $h) {
            if ($h['halaman'] === $halaman) {
                return $h['bagian'];
            }
        }

        return null;
    }

    /** Judul aspek tersimpan: "A. Membaca (Tilawaty)", dipotong ke batas aspek PUT. */
    public static function judul(array $bagian): string
    {
        return mb_substr(implode('. ', array_filter([$bagian['kode'] ?? null, $bagian['judul']])), 0, 80);
    }

    /** Semua halaman jenjang itu: [halaman => [judul, ...]], untuk layar cek saat halaman diketik / diubah. */
    public function semuaJudul(string $jenjang): array
    {
        $hasil = [];
        foreach ($this->muat($jenjang)['halaman'] ?? [] as $h) {
            $hasil[$h['halaman']] = array_map(self::judul(...), $h['bagian']);
        }

        return $hasil;
    }

    /**
     * Halaman yang judul bagiannya termuat di teks hasil baca. Judul yang ada di lebih dari satu halaman diabaikan
     * (tidak menunjuk satu halaman). Dibandingkan tanpa huruf besar, tanda baca, dan spasi: OCR sering menempelkan
     * kata ("Asmaul Husna1-22").
     */
    public function cariJudul(string $jenjang, array $teks): array
    {
        $teks = array_map($this->ringkas(...), $teks);
        $halamanJudul = [];
        foreach ($this->muat($jenjang)['halaman'] ?? [] as $h) {
            foreach ($h['bagian'] as $b) {
                $halamanJudul[$this->ringkas($b['judul'])][$h['halaman']] = true;
            }
        }

        $hasil = [];
        foreach ($halamanJudul as $judul => $halaman) {
            // ponytail: judul pendek ("Doa") terlalu mudah termuat di teks lain, tidak dipakai
            if (count($halaman) !== 1 || mb_strlen($judul) < 8) {
                continue;
            }
            foreach ($teks as $t) {
                if (str_contains($t, $judul)) {
                    $hasil[array_key_first($halaman)] = true;
                }
            }
        }

        return array_keys($hasil);
    }

    private function ringkas(string $s): string
    {
        return preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($s));
    }

    /** $jenjang = kunci Jamaah::JENJANG (divalidasi Rule::in saat penilaian dibuat), aman jadi nama berkas. */
    private function muat(string $jenjang): array
    {
        return $this->muatan[$jenjang] ??= is_file($berkas = "{$this->folder}/{$jenjang}.json")
            ? (json_decode(file_get_contents($berkas), true) ?? [])
            : [];
    }
}
