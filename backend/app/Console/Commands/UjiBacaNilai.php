<?php

namespace App\Console\Commands;

use App\Models\Jamaah;
use App\Models\Penilaian;
use App\Support\BacaLembarNilai;
use App\Support\BukuHalaman;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Throwable;

/**
 * Uji akurasi pembaca pada foto contoh (T14, PRD §2-2, §9-1): tiap <nama>.jpg + <nama>.kunci.json
 * ({halaman, nilai: [int|null] urut dari atas, jenjang?}) dibaca seperti aplikasi, lalu dibandingkan dengan kunci.
 *
 * Foto contoh berisi tulisan santri: jalankan di server pada folder 700 sementara, hapus folder sesudahnya.
 * Tidak menulis DB. Salinan kerja di <folder>/.uji-tmp, dihapus di akhir.
 */
class UjiBacaNilai extends Command
{
    protected $signature = 'kurikulum:uji-baca {folder : Berisi <nama>.jpg + <nama>.kunci.json}
        {--jenjang=caberawit_1 : Jenjang bila kunci tidak menyebutnya}
        {--sisi=* : Sisi panjang foto yang dibaca (bawaan 2400 dan 1600)}
        {--tanpa-pindai : Lewati pembanding pemindai tepi halaman}';

    protected $description = 'Uji akurasi pembaca lembar nilai pada foto contoh + kunci jawaban';

    public function handle(BacaLembarNilai $pembaca, BukuHalaman $buku): int
    {
        $folder = rtrim((string) $this->argument('folder'), '/\\');
        if (! is_dir($folder)) {
            $this->error("Folder {$folder} tidak ada.");

            return self::FAILURE;
        }

        // Validasi semua kunci dulu: kunci salah ketik ketahuan sebelum menunggu belasan detik per foto.
        $contoh = [];
        $salah = [];
        foreach (scandir($folder) as $berkas) {
            if (! preg_match('/^(.+)\.jpe?g$/i', $berkas, $m)) {
                continue;
            }
            $kunci = json_decode((string) @file_get_contents("{$folder}/{$m[1]}.kunci.json"), true);
            $jenjang = is_array($kunci) ? ($kunci['jenjang'] ?? $this->option('jenjang')) : null;
            if (! is_array($kunci) || ! is_int($kunci['halaman'] ?? null) || ! is_array($kunci['nilai'] ?? null)
                || ! array_is_list($kunci['nilai'])
                || array_filter($kunci['nilai'], fn ($n) => $n !== null && ! is_int($n))
                || ! is_string($jenjang) || ! isset(Jamaah::JENJANG[$jenjang]) || $buku->total($jenjang) === null) {
                $salah[] = $berkas;

                continue;
            }
            $contoh[] = ['nama' => $berkas, 'foto' => "{$folder}/{$berkas}", 'jenjang' => $jenjang] + $kunci;
        }
        if ($salah) {
            $this->error('Kunci tidak ada / salah bentuk ({"halaman": 15, "nilai": [87, null]}, jenjang dikenal): '
                .implode(', ', $salah));

            return self::FAILURE;
        }
        if (! $contoh) {
            $this->error("Tidak ada foto .jpg di {$folder}.");

            return self::FAILURE;
        }

        $varian = [];
        foreach (array_map('intval', $this->option('sisi') ?: [2400, 1600]) as $sisi) {
            $varian[] = [$sisi, false];
            if (! $this->option('tanpa-pindai')) {
                $varian[] = [$sisi, true];
            }
        }

        $tmp = "{$folder}/.uji-tmp";
        File::ensureDirectoryExists($tmp, 0700);
        try {
            $ringkas = [];
            foreach ($varian as $i => [$sisi, $pindai]) {
                $nama = $sisi.($pindai ? ' + pindai' : '');
                $this->info("Membaca {$nama}...");
                $hasil = array_map(fn ($c) => $this->baca($pembaca, $c, $sisi, $pindai, $tmp), $contoh);
                if ($i === 0) {
                    $utama = $hasil;
                    $this->rincian($hasil);
                }
                $ringkas[$nama] = $this->ringkas($hasil);
            }
        } finally {
            File::deleteDirectory($tmp);
        }

        $this->laporan($ringkas, $utama);

        return self::SUCCESS;
    }

    /** Satu foto satu varian → skor per bagian + halaman. */
    private function baca(BacaLembarNilai $pembaca, array $c, int $sisi, bool $pindai, string $tmp): array
    {
        $salinan = "{$tmp}/".pathinfo($c['nama'], PATHINFO_FILENAME).".{$sisi}.jpg";
        copy($c['foto'], $salinan);
        $mulai = microtime(true);
        $terpindai = false;
        $galat = null;
        $keluaran = null;
        try {
            if (! $pembaca->luruskan($salinan, $sisi)) {
                throw new \RuntimeException('foto tidak bisa dibuka');
            }
            $terpindai = $pindai && Process::timeout(60)
                ->run([config('services.ocr.python'), base_path('ocr/pindai.py'), $salinan, $salinan])->successful();
            $keluaran = $pembaca->jalankan($salinan);
        } catch (Throwable $e) {
            $galat = $e->getMessage();
        }
        $detik = microtime(true) - $mulai;

        $p = (new Penilaian)->forceFill(['jenjang' => $c['jenjang'], 'tanggal' => today()]);
        $baca = $keluaran ? ($pembaca->olah($p, $keluaran)['hasil_baca'] ?? []) : [];

        $bagian = $baca['bagian'] ?? [];
        $skor = ['bagian' => 0, 'benar' => 0, 'salah_yakin' => 0, 'ragu' => 0];
        for ($i = 0; $i < max(count($c['nilai']), count($bagian)); $i++) {
            $b = $bagian[$i] ?? null;
            // Kotak kosong di kunci (null) yang tak terbaca sama sekali = benar: aplikasi juga menyimpan tanpa nilai.
            $benar = $i < count($c['nilai']) && ($b['nilai'] ?? null) === $c['nilai'][$i];
            $yakin = ($b['yakin'] ?? null) === true;
            $skor['bagian']++;
            $skor['benar'] += $benar;
            $skor['salah_yakin'] += $yakin && ! $benar;
            $skor['ragu'] += ! $yakin;
        }
        $halaman = $baca['halaman'] ?? null;
        $halamanYakin = ($baca['halaman_yakin'] ?? null) === true;

        return $skor + [
            'nama' => $c['nama'],
            'foto' => $c['foto'],
            'kunci_halaman' => $c['halaman'],
            'kunci_nilai' => $c['nilai'],
            'halaman' => $halaman,
            'halaman_benar' => $halaman === $c['halaman'],
            'halaman_salah_yakin' => $halamanYakin && $halaman !== $c['halaman'],
            'dari' => $baca['halaman_dari'] ?? null,
            'nilai' => array_map(fn ($b) => ($b['nilai'] ?? '-').(($b['yakin'] ?? null) === true ? '' : '?'), $bagian),
            // Dasar ambang mutu foto (T12): halaman + semua nilai terbaca benar dan yakin.
            'terbaca_yakin' => $halamanYakin && $halaman === $c['halaman']
                && $skor['benar'] === $skor['bagian'] && $skor['ragu'] === 0,
            'terpindai' => $terpindai,
            'detik' => $detik,
            'galat' => $galat,
        ];
    }

    private function ringkas(array $hasil): array
    {
        $jumlah = fn (string $k) => array_sum(array_map(fn ($h) => (int) $h[$k], $hasil));
        $detik = array_column($hasil, 'detik');

        return [
            'foto' => count($hasil),
            'bagian' => $jumlah('bagian'),
            'benar' => $jumlah('benar'),
            'salah_yakin' => $jumlah('salah_yakin'),
            'ragu' => $jumlah('ragu'),
            'halaman_benar' => $jumlah('halaman_benar'),
            'halaman_salah_yakin' => $jumlah('halaman_salah_yakin'),
            'dari' => collect($hasil)->where('halaman_benar', true)->countBy(fn ($h) => $h['dari'] ?? 'tidak ada')->all(),
            'terpindai' => $jumlah('terpindai'),
            'galat' => count(array_filter(array_column($hasil, 'galat'))),
            'detik_rata' => array_sum($detik) / count($detik),
            'detik_maks' => max($detik),
        ];
    }

    private function rincian(array $hasil): void
    {
        $this->table(['Foto', 'Halaman (kunci)', 'Dari', 'Nilai (kunci)', 'Detik', 'Galat'], array_map(fn ($h) => [
            $h['nama'],
            ($h['halaman'] ?? '-')." ({$h['kunci_halaman']})",
            $h['dari'] ?? '-',
            implode(' ', $h['nilai']).' ('.implode(' ', array_map(fn ($n) => $n ?? '-', $h['kunci_nilai'])).')',
            number_format($h['detik'], 1),
            $h['galat'] ? mb_substr($h['galat'], 0, 60) : '',
        ], $hasil));
        $this->line('"?" = ragu (guru diminta cek).');
    }

    private function laporan(array $ringkas, array $utama): void
    {
        $baris = [];
        foreach ($ringkas as $nama => $r) {
            $dari = collect($r['dari'])->map(fn ($n, $k) => "{$k} {$n}")->implode(', ');
            $baris[] = [
                $nama,
                $this->persen($r['benar'], $r['bagian']),
                $this->persen($r['salah_yakin'], $r['bagian']),
                $this->persen($r['ragu'], $r['bagian']),
                $this->persen($r['halaman_benar'], $r['foto']).($dari ? " ({$dari})" : ''),
                $r['halaman_salah_yakin'],
                number_format($r['detik_rata'], 1).' / '.number_format($r['detik_maks'], 1),
                str_contains($nama, 'pindai') ? "{$r['terpindai']}/{$r['foto']}" : '',
                $r['galat'],
            ];
        }
        $this->table(['Varian', 'Nilai benar', 'Salah-tapi-yakin', 'Ragu', 'Halaman benar (dari)',
            'Halaman salah-yakin', 'Detik rata/maks', 'Terpindai', 'Galat'], $baris);

        $pertama = reset($ringkas);
        $lolos = $pertama['bagian'] > 0 && $pertama['benar'] / $pertama['bagian'] >= 0.9
            && $pertama['salah_yakin'] / $pertama['bagian'] <= 0.02;
        $this->line(sprintf('%s (%s): %s', $lolos ? 'LOLOS' : 'TIDAK LOLOS', key($ringkas), $lolos
            ? '≥ 90% nilai benar dan ≤ 2% salah-tapi-yakin; cadangan Claude (T10c) tidak dibangun.'
            : 'butuh ≥ 90% nilai benar dan ≤ 2% salah-tapi-yakin; bila salah-tapi-yakin, naikkan YAKIN dulu (T14).'));

        foreach ($ringkas as $nama => $r) {
            $tanpa = $ringkas[str_replace(' + pindai', '', $nama)];
            if ($r === $tanpa || $r['bagian'] === 0 || $tanpa['bagian'] === 0) {
                continue;
            }
            $naik = ($r['halaman_benar'] - $tanpa['halaman_benar']) / $r['foto'] * 100;
            $layak = $naik >= 5 && $r['benar'] / $r['bagian'] >= $tanpa['benar'] / $tanpa['bagian'];
            $this->line(sprintf('Pemindai %s: halaman benar %+.1f poin, %s', $nama, $naik,
                $layak ? 'LAYAK dipasang ke baca_halaman.py.' : 'tidak dipasang (butuh ≥ +5 poin tanpa nilai turun).'));
        }

        $this->mutu($utama);
    }

    /** Kalibrasi AMBANG_TAJAM / AMBANG_TERANG web/lib/kualitasFoto.ts: rumus nilaiMutu() ditiru persis. */
    private function mutu(array $hasil): void
    {
        $baris = [];
        $yakin = [];
        foreach ($hasil as $h) {
            $m = self::nilaiMutu($h['foto']);
            $baris[] = [$h['nama'], $m ? round($m[0]) : '-', $m ? round($m[1]) : '-', $h['terbaca_yakin'] ? 'ya' : 'tidak'];
            if ($m && $h['terbaca_yakin']) {
                $yakin[] = $m;
            }
        }
        $this->table(['Foto', 'Ketajaman', 'Kecerahan', 'Terbaca yakin'], $baris);
        if (! $yakin) {
            $this->line('Ambang mutu: belum bisa diusulkan, tidak ada foto yang terbaca yakin.');

            return;
        }
        $this->line(sprintf('Usul ambang (terendah foto terbaca yakin − 10%%): AMBANG_TAJAM = %d, AMBANG_TERANG = %d',
            floor(min(array_column($yakin, 0)) * 0.9), floor(min(array_column($yakin, 1)) * 0.9)));
    }

    /**
     * [ketajaman, kecerahan] seperti nilaiMutu() di web/lib/kualitasFoto.ts: abu 0.299/0.587/0.114 pada salinan
     * sisi panjang 512 px, ragam Laplacian 4-tetangga piksel dalam. ponytail: GD bilinear ≈ kanvas browser, bukan
     * bit-sama; selisih kecil tertutup potongan 10% ambang.
     */
    public static function nilaiMutu(string $foto): ?array
    {
        $g = BacaLembarNilai::gambar($foto);
        if (! $g) {
            return null;
        }
        $skala = min(1, 512 / max(imagesx($g), imagesy($g)));
        $w = max(1, (int) round(imagesx($g) * $skala));
        $h = max(1, (int) round(imagesy($g) * $skala));
        $g = imagescale($g, $w, $h, IMG_BILINEAR_FIXED);

        $abu = [];
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $c = imagecolorat($g, $x, $y);
                $abu[] = 0.299 * (($c >> 16) & 0xFF) + 0.587 * (($c >> 8) & 0xFF) + 0.114 * ($c & 0xFF);
            }
        }
        $n = $jL = $jL2 = 0;
        for ($y = 1; $y < $h - 1; $y++) {
            for ($x = 1; $x < $w - 1; $x++) {
                $i = $y * $w + $x;
                $L = 4 * $abu[$i] - $abu[$i - $w] - $abu[$i + $w] - $abu[$i - 1] - $abu[$i + 1];
                $jL += $L;
                $jL2 += $L * $L;
                $n++;
            }
        }

        return [$n ? $jL2 / $n - ($jL / $n) ** 2 : 0, array_sum($abu) / ($w * $h)];
    }

    private function persen(int $x, int $dari): string
    {
        return $dari ? number_format($x / $dari * 100, 1, ',', '.')."% ({$x}/{$dari})" : '-';
    }
}
