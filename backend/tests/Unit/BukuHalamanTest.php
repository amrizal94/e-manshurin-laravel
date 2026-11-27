<?php

namespace Tests\Unit;

use App\Support\BukuHalaman;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Daftar halaman buku Caberawit asli (resources/buku), bukan fixture. */
class BukuHalamanTest extends TestCase
{
    private const TOTAL = [1 => 164, 2 => 165, 3 => 166, 4 => 169, 5 => 181, 6 => 181];

    private function muat(int $n): array
    {
        $berkas = resource_path("buku/caberawit_{$n}.json");
        $this->assertFileExists($berkas);
        $data = json_decode(file_get_contents($berkas), true);
        $this->assertIsArray($data, "caberawit_{$n}.json bukan JSON sah");

        return $data;
    }

    public static function kelas(): array
    {
        return array_map(fn ($n) => [$n], array_keys(self::TOTAL));
    }

    #[DataProvider('kelas')]
    public function test_berkas_sah_dan_total_cocok_kaki_pdf(int $n): void
    {
        $data = $this->muat($n);
        $this->assertSame(self::TOTAL[$n], $data['total_halaman']);
        $this->assertSame(self::TOTAL[$n], (new BukuHalaman)->total("caberawit_{$n}"));
        $this->assertNotEmpty($data['halaman']);
    }

    #[DataProvider('kelas')]
    public function test_halaman_naik_tanpa_dobel_dan_dalam_rentang(int $n): void
    {
        $data = $this->muat($n);
        $sebelum = 0;
        foreach ($data['halaman'] as $h) {
            $this->assertIsInt($h['halaman']);
            $this->assertGreaterThan($sebelum, $h['halaman'], "halaman tidak naik ketat di {$h['halaman']}");
            $this->assertLessThanOrEqual($data['total_halaman'], $h['halaman']);
            $sebelum = $h['halaman'];
        }
    }

    #[DataProvider('kelas')]
    public function test_tiap_bagian_punya_kode_dan_judul_wajar(int $n): void
    {
        foreach ($this->muat($n)['halaman'] as $h) {
            $this->assertNotEmpty($h['bagian'], "halaman {$h['halaman']} tanpa bagian");
            foreach ($h['bagian'] as $b) {
                $this->assertMatchesRegularExpression('/^[A-Z]$/', $b['kode'], "kode hal {$h['halaman']}");
                $this->assertNotSame('', trim($b['judul']), "judul kosong hal {$h['halaman']}");
                $this->assertLessThanOrEqual(80, mb_strlen($b['judul']), "judul terlalu panjang hal {$h['halaman']}");
            }
        }
    }

    public function test_kelas_1_halaman_15_memuat_penerapan_doa(): void
    {
        $bagian = (new BukuHalaman)->bagian('caberawit_1', 15);
        $this->assertContains(['kode' => 'D', 'judul' => 'Penerapan Doa & Asmaul Husna'], $bagian);
    }

    public function test_judul_aspek_berkode_dan_dipotong_80(): void
    {
        $this->assertSame('D. Penerapan Doa', BukuHalaman::judul(['kode' => 'D', 'judul' => 'Penerapan Doa']));
        $this->assertSame('Tanpa kode', BukuHalaman::judul(['judul' => 'Tanpa kode']));
        $this->assertSame(80, mb_strlen(BukuHalaman::judul(['kode' => 'A', 'judul' => str_repeat('é', 100)])));
    }

    /** Dicocokkan manual ke teks PDF. */
    public static function halamanPilihan(): array
    {
        return [
            // dibuka ekor bagian B (Ujian khot) dari halaman sebelumnya, lalu kepala C dan kotaknya
            'k1 hal 14 ekor B + C' => ['caberawit_1', 14, [['B', 'Menulis Khot'], ['C', 'Hafalan Surat 3 ayat · Makkiyah']]],
            'k1 hal 18 dua kotak' => ['caberawit_1', 18, [['G', 'Pengetahuan & Kefahaman'], ['H', 'Praktik Ibadah']]],
            'k2 hal 15 ekor C + D' => ['caberawit_2', 15, [['C', 'Hafalan Surat 8 ayat · Makkiyah'], ['D', 'Penerapan Doa & Asmaul Husna']]],
            'k5 hal 16 dua kotak' => ['caberawit_5', 16, [['E', 'Penerapan Doa'], ['F', 'Hafalan Dalil']]],
            'k6 hal 27 ekor B + C' => ['caberawit_6', 27, [['B', "Makna Al Qur'an (Pegon)"], ['C', 'Makna Al Hadits (Pegon)']]],
        ];
    }

    #[DataProvider('halamanPilihan')]
    public function test_halaman_pilihan(string $jenjang, int $halaman, array $harapan): void
    {
        $bagian = (new BukuHalaman)->bagian($jenjang, $halaman);
        $this->assertSame(
            array_map(fn ($b) => ['kode' => $b[0], 'judul' => $b[1]], $harapan),
            $bagian,
        );
    }
}
