<?php

namespace App\Support;

use App\Console\Commands\IngatkanLaporan;
use App\Models\Jamaah;
use App\Models\Kelompok;
use App\Models\KoordinatorWa;
use App\Models\Setting;
use App\Models\LaporanBulanan;
use App\Models\LaporanMunaqosah;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

class BotLaporanWa
{
    public const MUNAQOSAH = 'munaq(?:osyah|osah|asah|osoh)';

    /** "La niki pak udah laporan", "laporan sampun masuk". */
    private const SUDAH_LAPOR = '/\b(?:sudah|sdh|udah|udh|dah|uwis|wis|sampun|mpun)\b.*\b(?:me|di)?lapor(?:an|kan)?\b|\b(?:me|di)?lapor(?:an|kan)?\b.*\b(?:sudah|sdh|udah|udh|dah|uwis|wis|sampun|mpun)\b/s';

    private const ISIAN = [
        1 => ['jumlah_santri', 'Santri'],
        2 => ['guru_nama', 'Guru'],
        3 => ['pertemuan_terlaksana', 'Pertemuan'],
        4 => ['rata_hadir', 'Rata hadir'],
        5 => ['persen_materi', 'Materi'],
        6 => ['nilai_rata', 'Nilai rata'],
        7 => ['jumlah_tuntas', 'Tuntas'],
        8 => ['lulus_munaqosah', 'Lulus munaqosah'],
        9 => ['kendala', 'Kendala'],
        10 => ['uraian', 'Uraian'],
        11 => ['tindak_lanjut', 'Tindak lanjut'],
    ];

    private const MAKS_PERTEMUAN = 31;

    private const BOLEH_DILEWATI = 'Kelas tanpa santri boleh dilewati.';

    private const PILIHAN_REVISI = "Mau revisi yang mana?\n1. Laporan bulanan\n2. Hasil munaqosah\n\nBalas angka 1 atau 2.";

    public function __construct(private SimpanLaporanBulanan $simpan, private BotMunaqosahWa $munaqosah) {}

    /** @param Collection<int, KoordinatorWa> $daftar */
    public function balas(Collection $daftar, string $pesan): string
    {
        $kunci = self::kunci($daftar->first()->no_hp);

        return Cache::lock($kunci.':lock', 15)->block(5,
            fn () => $this->proses($daftar, $kunci, $pesan));
    }

    public static function lupakanSesi(string $nomor): void
    {
        Cache::forget(self::kunci($nomor));
    }

    private static function kunci(string $nomor): string
    {
        return 'wa:laporan:'.hash_hmac('sha256', $nomor, config('app.key'));
    }

    private function proses(Collection $daftar, string $kunci, string $pesan): string
    {
        $sesi = Cache::get($kunci, []);
        $perintah = strtolower($pesan);

        if ($perintah === 'batal') {
            Cache::forget($kunci);

            return 'Sesi dibatalkan. Ketik *menu* untuk mulai.';
        }

        $sekarang = now()->timestamp;
        $jeda = $sekarang - ($sesi['waktu'] ?? $sekarang);
        $berubah = ! empty($sesi['berubah']) && in_array($sesi['langkah'], ['isian', 'ringkasan', 'mq', 'mq_ringkasan'], true);
        if ($jeda >= 86400 || (! $berubah && $jeda >= 1800)) {
            $sesi = [];
        }
        $menuKedua = $jeda < 1800 && ! empty($sesi['konfirmasi_menu']);
        unset($sesi['konfirmasi_menu']);

        // Cek mandiri: semua kelompok nomor ini sekaligus, isian yang sedang berjalan tidak terganggu.
        if (preg_match('/^rekap\s+(?:hasil\s+)?'.self::MUNAQOSAH.'$/D', $perintah)) {
            if ($sesi) {
                Cache::put($kunci, $sesi, 86400 - $jeda);
            }

            return Kelompok::findMany($daftar->pluck('kelompok_id'))->map(fn ($k) => $this->munaqosah->rekap($k))->implode("\n\n")
                ."\n\nMelengkapi atau membetulkan: ketik *menu*, lalu pilih *4*.";
        }

        // Merasa sudah lapor: jawab dengan keadaannya. Di tengah isian kalimat ini bisa jadi jawaban, jangan dicegat.
        if (! in_array($sesi['langkah'] ?? '', ['isian', 'ringkasan', 'timpa', 'mq', 'mq_ringkasan'], true)
            && preg_match(self::SUDAH_LAPOR, $perintah)) {
            Cache::forget($kunci); // supaya *1* di balasan ini selalu berarti lapor bulanan

            return $this->statusLapor(Kelompok::findMany($daftar->pluck('kelompok_id')));
        }

        $koordinator = $daftar->firstWhere('id', $sesi['koordinator'] ?? null);
        $sesi['waktu'] = $sekarang;
        if ($koordinator && $berubah) {
            $ringkasan = in_array($sesi['langkah'], ['ringkasan', 'mq_ringkasan'], true);
            $peringatan = $perintah === 'menu' && ! $menuKedua;
            if ($peringatan || ($jeda >= 1800 && $perintah !== 'menu' && ! ($ringkasan && $perintah === 'ya'))) {
                $kelompok = Kelompok::findOrFail($koordinator->kelompok_id);
                $jenjang = str_starts_with($sesi['langkah'], 'mq')
                    ? LaporanMunaqosah::JENJANG[$sesi['mq']['data']['jenjang']]
                    : Jamaah::JENJANG[$sesi['jenjang']];
                $sesi['konfirmasi_menu'] = $peringatan;
                Cache::put($kunci, $sesi, 86400);
                if ($peringatan && $ringkasan) {
                    return "⚠️ Laporan *{$jenjang}* BELUM TERSIMPAN.\nKalau isian ini mau dibuang, ketik *menu* sekali lagi.\n\nBalas *ya* untuk menyimpan.";
                }
                $lanjut = match ($sesi['langkah']) {
                    'isian' => $this->pertanyaan($sesi),
                    'ringkasan' => $this->ringkasan($kelompok, $sesi),
                    'mq' => $this->munaqosah->pertanyaan($sesi),
                    'mq_ringkasan' => $this->munaqosah->ringkasan($sesi),
                };

                return $peringatan
                    ? "⚠️ Isian *{$jenjang}* BELUM TERSIMPAN.\nKalau mau dibuang, ketik *menu* sekali lagi.\n\nUntuk melanjutkan, jawab:\n{$lanjut}"
                    : "📝 Isian *{$jenjang}* ({$kelompok->nama}) belum tersimpan, kita lanjutkan ya.\n\n{$lanjut}";
            }
        }
        if ($daftar->count() > 1 && ($perintah === 'menu' || ! $koordinator)) {
            $ids = $daftar->pluck('id')->all();
            $memilih = $perintah !== 'menu' && ($sesi['pilihan'] ?? null) === $ids;
            $koordinator = $memilih && ctype_digit($pesan) ? $daftar->get((int) $pesan - 1) : null;
            if (! $koordinator) {
                Cache::put($kunci, ['pilihan' => $ids, 'waktu' => $sekarang], 86400);
                $pilihan = $this->pilihanKelompok($daftar);

                return $memilih ? $this->galat($pilihan, 'Nomor kelompok tidak valid.') : $pilihan;
            }
            $perintah = 'menu';
        }

        $koordinator ??= $daftar->first();
        $kelompok = Kelompok::findOrFail($koordinator->kelompok_id);
        $sesiBaru = ($sesi['koordinator'] ?? null) !== $koordinator->id;
        if (! $sesiBaru && in_array($sesi['langkah'], ['menu', 'jenjang'], true)
            && preg_match('/^(?:lapor(?:an)?\s+(?:hasil\s+)?)?'.self::MUNAQOSAH.'$/D', $perintah)) {
            $balasan = $this->munaqosah->mulai($sesi, $sesi['mq_saran'] ?? null);
            Cache::put($kunci, $sesi, 86400);

            return $balasan;
        }
        if ($sesiBaru || $sesi['langkah'] === 'menu') {
            $perintah = match ($perintah) {
                'lapor bulanan' => '1',
                'revisi laporan' => '2',
                'rekap', 'rekap kelompok saya' => '3',
                default => preg_match('/^(?:lapor(?:an)?\s+(?:hasil\s+)?)?'.self::MUNAQOSAH.'$/D', $perintah) ? '4' : $perintah,
            };
        }
        if ($sesiBaru) {
            // Angka menu juga bisa langsung dikirim, misalnya setelah menerima pengingat.
            $perintah = in_array($perintah, ['1', '2', '3', '4'], true) ? $perintah : 'menu';
        }
        if ($perintah === 'menu' || $sesiBaru) {
            $sesi = ['koordinator' => $koordinator->id, 'langkah' => 'menu'];
        }

        if (in_array($sesi['langkah'], ['ringkasan', 'mq_ringkasan'], true) && preg_match('/^(ubah(?:\s+n)?|n)$/D', $perintah)) {
            Cache::put($kunci, $sesi, 86400);

            return "Nomor isiannya belum ada 🙏\nTulis *ubah* dan nomornya, contoh: *ubah 4*.";
        }

        $balasan = $perintah === 'menu' ? $this->menu($kelompok, $daftar->count() > 1) : match ($sesi['langkah']) {
            'menu' => $this->pilihMenu($kelompok, $sesi, $perintah),
            'revisi' => $this->pilihRevisi($sesi, $perintah),
            'bulan' => $this->pilihBulan($kelompok, $sesi, $perintah),
            'jenjang' => $this->pilihJenjang($kelompok, $sesi, $perintah),
            'timpa' => $perintah === 'ya'
                ? $this->mulaiIsian($kelompok, $sesi)
                : $this->galat($this->konfirmasiTimpa($sesi), 'Balas *ya* atau *menu*.'),
            'isian' => $this->isi($kelompok, $sesi, $pesan),
            'ringkasan' => $this->periksa($kelompok, $sesi, $perintah),
            'lanjut' => $this->lanjut($kelompok, $sesi, $perintah),
            'mq' => $this->munaqosah->isi($kelompok, $sesi, $pesan),
            'mq_ringkasan' => $this->munaqosah->periksa($koordinator, $kelompok, $sesi, $perintah),
        };
        $sesi['waktu'] = $sekarang;
        Cache::put($kunci, $sesi, 86400);

        return $balasan;
    }

    private function statusLapor(Collection $kelompok): string
    {
        $bulan = now(config('app.zona_lokal'))->startOfMonth()->subMonth();
        $semua = count(LaporanMunaqosah::JENJANG);
        $tagih = $tagihMunaqosah = $adaMunaqosah = false;
        $bagian = [];
        foreach ($kelompok as $k) {
            $k->setRelation('laporanBulanan', $this->laporan($k, $bulan)->values());
            $bulanan = $k->laporanBulanan->count();
            $kurang = $bulanan ? IngatkanLaporan::kurang($k, $bulan) : [];
            $tagih = $tagih || ! $bulanan || $kurang;
            $baris = ["📋 *{$k->nama}*"];
            $munaqosah = RekapMunaqosah::jenjangMasuk($k->id, $bulan);
            if ($munaqosah || in_array($bulan->month, [6, 12], true)) {
                $adaMunaqosah = true;
                $tagihMunaqosah = $tagihMunaqosah || $munaqosah < $semua;
                $baris[] = match (true) {
                    $munaqosah >= $semua => '✅ Hasil munaqosah: sudah lengkap',
                    $munaqosah > 0 => "⏳ Hasil munaqosah: baru {$munaqosah} dari {$semua} jenjang",
                    default => '❌ Hasil munaqosah: belum masuk',
                };
            }
            $baris[] = match (true) {
                ! $bulanan => "❌ Laporan bulanan {$this->namaBulan($bulan)}: belum masuk",
                $kurang !== [] => "⏳ Laporan bulanan {$this->namaBulan($bulan)}: masuk {$bulanan} jenjang, belum ".implode(', ', $kurang),
                default => "✅ Laporan bulanan {$this->namaBulan($bulan)}: sudah masuk {$bulanan} jenjang",
            };
            $bagian[] = implode("\n", $baris);
        }

        if (! $tagih && ! $tagihMunaqosah) {
            return implode("\n\n", $bagian)."\n\nTerima kasih 🙏 Ketik *menu* untuk pilihan lain.";
        }

        return implode("\n\n", $bagian)."\n\n"
            .($adaMunaqosah ? "Laporan bulanan dan hasil munaqosah dilaporkan terpisah 🙏\n\n" : '')
            .match (true) {
                $kelompok->count() > 1 => 'Ketik *menu* untuk melapor.',
                $tagih => 'Balas *1* untuk mengisi laporan bulanan.',
                default => 'Balas *4* untuk mengisi hasil munaqosah.',
            };
    }

    private function pilihanKelompok(Collection $daftar): string
    {
        $kelompok = Kelompok::with('desa')->findMany($daftar->pluck('kelompok_id'))->keyBy('id');
        $jumlah = $kelompok->countBy('nama');
        $teks = "Pilih kelompok:\n";
        foreach ($daftar as $i => $koordinator) {
            $k = $kelompok[$koordinator->kelompok_id];
            $desa = $jumlah[$k->nama] > 1 ? " ({$k->desa->nama})" : '';
            $teks .= ($i + 1).". {$k->nama}{$desa}\n";
        }

        return $teks."\nBalas angka sesuai kelompok.";
    }

    private function menu(Kelompok $kelompok, bool $banyak = false): string
    {
        return "Assalamualaikum 🙏 *E-Manshurin*\nKelompok: *{$kelompok->nama}*\n\n"
            .($banyak ? "Ketik *menu* untuk ganti kelompok.\n" : '')
            ."Balas angka:\n1. Lapor bulanan\n2. Revisi laporan\n3. Rekap kelompok saya\n4. Lapor hasil munaqosah";
    }

    private function pilihMenu(Kelompok $kelompok, array &$sesi, string $pesan): string
    {
        if (! in_array($pesan, ['1', '2', '3', '4'], true)) {
            return $this->galat($this->menu($kelompok), 'Balas dengan angka 1 sampai 4.');
        }
        if ($pesan === '4') {
            return $this->munaqosah->mulai($sesi);
        }
        unset($sesi['mq_saran']); // milik laporan bulan sebelumnya

        $sekarang = now(config('app.zona_lokal'))->startOfMonth();
        $sesi['bulan_ini'] = $sekarang->format('Y-m');
        $sesi['bulan'] = $sekarang->subMonth()->format('Y-m');
        if ($pesan === '3') {
            // Rekap bulanan terakhir: ajakan "Balas *1*" di ujungnya hanya untuk laporan bulanan.
            return $this->munaqosah->rekap($kelompok)."\n\n".$this->rekap($kelompok, $this->bulan($sesi));
        }

        $sesi['revisi'] = $pesan === '2';
        // Belum pernah lapor munaqosah = tidak perlu ditanya jenis revisinya.
        if ($sesi['revisi'] && LaporanMunaqosah::where('kelompok_id', $kelompok->id)
            ->where('tahun_pelajaran', SimpanLaporanBulanan::tahunPelajaran(now(config('app.zona_lokal'))->startOfMonth()))->exists()) {
            $sesi['langkah'] = 'revisi';

            return self::PILIHAN_REVISI;
        }
        $sesi['langkah'] = 'bulan';

        return $this->pertanyaanBulan($sesi);
    }

    private function pilihRevisi(array &$sesi, string $pesan): string
    {
        if ($pesan === '2' || preg_match('/^(?:lapor(?:an)?\s+)?(?:hasil\s+)?'.self::MUNAQOSAH.'$/D', $pesan)) {
            return $this->munaqosah->mulai($sesi);
        }
        if (! in_array($pesan, ['1', 'bulanan', 'laporan bulanan'], true)) {
            return $this->galat(self::PILIHAN_REVISI, 'Balas dengan angka 1 atau 2.');
        }
        $sesi['langkah'] = 'bulan';

        return $this->pertanyaanBulan($sesi);
    }

    private function pertanyaanBulan(array $sesi): string
    {
        $lalu = $this->namaBulan($this->bulan($sesi));
        $ini = $this->namaBulan($this->bulan(['bulan' => $sesi['bulan_ini']]));

        $batas = Setting::get(Setting::BATAS_LAPOR_TGL, Setting::BAWAAN[Setting::BATAS_LAPOR_TGL]);

        return "📅 Laporan bulan apa? (batas lapor tgl {$batas})\n"
            ."1. {$lalu} (bulan lalu)\n2. {$ini} (bulan ini)";
    }

    private function pilihBulan(Kelompok $kelompok, array &$sesi, string $pesan): string
    {
        if (! in_array($pesan, ['1', '2'], true)) {
            return $this->galat($this->pertanyaanBulan($sesi), 'Balas dengan angka 1 atau 2.');
        }

        if ($pesan === '2') {
            $sesi['bulan'] = $sesi['bulan_ini'];
        }

        return $this->daftarJenjang($kelompok, $sesi, $this->laporan($kelompok, $this->bulan($sesi)));
    }

    private function daftarJenjang(Kelompok $kelompok, array &$sesi, Collection $laporan): string
    {
        $bulan = $this->namaBulan($this->bulan($sesi));
        if ($sesi['revisi'] && $laporan->isEmpty()) {
            $sesi['langkah'] = 'lanjut';

            return "Belum ada laporan bulan {$bulan} untuk dikoreksi. Balas *1* untuk mulai lapor.";
        }

        $sesi['langkah'] = 'jenjang';
        $baris = ["📚 *{$kelompok->nama} · {$bulan}*", ...($sesi['revisi'] ? [] : [self::BOLEH_DILEWATI]), 'Pilih jenjang (balas angka 1-17):'];
        foreach (array_keys(Jamaah::JENJANG) as $i => $jenjang) {
            $ada = $laporan->has($jenjang);
            if (! $sesi['revisi'] || $ada) {
                $baris[] = ($i + 1).'. '.Jamaah::JENJANG[$jenjang].($ada ? ' ✅' : '');
            }
        }

        return implode("\n", $baris);
    }

    private function pilihJenjang(Kelompok $kelompok, array &$sesi, string $pesan): string
    {
        $laporan = $this->laporan($kelompok, $this->bulan($sesi));
        $jenjang = self::pilihan(Jamaah::JENJANG, $pesan);
        if (! $jenjang || ($sesi['revisi'] && ! $laporan->has($jenjang))) {
            return $this->galat($this->daftarJenjang($kelompok, $sesi, $laporan), 'Balas dengan angka dari daftar.');
        }

        $sesi['jenjang'] = $jenjang;
        if ($sesi['revisi']) {
            unset($sesi['berubah']);
            $sesi['data'] = $laporan[$jenjang]->only(array_column($this->isian($sesi), 0));
            $sesi['langkah'] = 'ringkasan';

            return $this->ringkasan($kelompok, $sesi);
        }

        if ($laporan->has($jenjang)) {
            $sesi['langkah'] = 'timpa';

            return $this->konfirmasiTimpa($sesi);
        }

        return $this->mulaiIsian($kelompok, $sesi);
    }

    private function konfirmasiTimpa(array $sesi): string
    {
        $jenjang = Jamaah::JENJANG[$sesi['jenjang']];
        $bulan = $this->namaBulan($this->bulan($sesi));

        return "⚠️ Laporan *{$jenjang}* bulan {$bulan} sudah ada. Isi ulang dan timpa?\nBalas *ya* atau *menu*.";
    }

    private function mulaiIsian(Kelompok $kelompok, array &$sesi): string
    {
        unset($sesi['berubah']);
        $sesi['langkah'] = 'isian';
        $sesi['nomor'] = 1;
        $sesi['ubah'] = false;
        $sesi['data'] = [];
        // Guru & pertemuan sering sama antar kelas: tawarkan isian kelas yang terakhir dilaporkan bulan itu.
        $sesi['salin'] = $kelompok->laporanBulanan()->untukBulan($this->bulan($sesi))
            ->where('jumlah_santri', '>', 0)->where('jenjang', '!=', $sesi['jenjang'])
            ->latest('updated_at')->latest('id')->first()?->only(['guru_nama', 'pertemuan_terlaksana']) ?? [];
        if (($sesi['salin']['pertemuan_terlaksana'] ?? 0) > self::MAKS_PERTEMUAN) {
            unset($sesi['salin']['pertemuan_terlaksana']);
        }
        if (! preg_match('/\pL/u', $sesi['salin']['guru_nama'] ?? '')) {
            unset($sesi['salin']['guru_nama']);
        }
        $sesi['usulan'] = SimpanLaporanBulanan::usulan($kelompok->id, $sesi['jenjang'], $this->bulan($sesi));

        return $this->pertanyaan($sesi);
    }

    private function pertanyaan(array $sesi): string
    {
        $isian = $this->isian($sesi);
        $nomor = $sesi['nomor'];
        $urutan = array_search($nomor, array_keys($isian), true) + 1;
        $total = count($isian);
        $jenjang = Jamaah::JENJANG[$sesi['jenjang']];
        $santri = $sesi['data']['jumlah_santri'] ?? 0;
        $usulan = $sesi['usulan'] ?? [];
        $teks = match ($nomor) {
            1 => "Jumlah santri *{$jenjang}*?".(($usulan['jumlah_santri'] ?? 0) > 0
                ? " (usulan sistem: {$usulan['jumlah_santri']} — balas angka itu bila sama)" : ' (balas *0* bila belum ada santri)'),
            2 => "Nama guru/pengajar *{$jenjang}*?",
            3 => "Berapa kali pertemuan *{$jenjang}* selama bulan {$this->namaBulan($this->bulan($sesi))} saja?",
            4 => "Rata-rata santri hadir tiap pertemuan, berapa orang? (tidak boleh lebih dari {$santri})",
            5 => 'Persen materi tercapai? (0-100, balas *belum ada* bila belum ada)',
            6 => 'Nilai rata-rata santri? (0-100, balas *belum ada* bila belum ada)'.(isset($usulan['nilai_rata'])
                ? " [usulan dari aplikasi: {$usulan['nilai_rata']}]" : ''),
            7 => 'Berapa santri yang tuntas? (balas *belum ada* bila belum ada)'.(isset($usulan['jumlah_tuntas'])
                ? " [usulan: {$usulan['jumlah_tuntas']}]" : ''),
            8 => 'Berapa santri lulus munaqosah?',
            9 => "Kendala utama? Balas angka:\n".collect(LaporanBulanan::KENDALA)
                ->map(fn ($kendala, $i) => ($i + 1).' '.str_replace(' / ', '/', $kendala))->implode(' · '),
            10 => 'Uraian singkat kendala/kegiatan? (balas *tidak ada* bila kosong; maks 2000 huruf)',
            11 => 'Tindak lanjut yang direncanakan? (balas *tidak ada* bila kosong)',
        };

        if ($sesi['revisi']) {
            $nilai = $this->nilaiTampil($sesi['data'][$isian[$nomor][0]] ?? null);
            $teks .= " (sekarang: {$nilai}, balas titik . untuk tetap)";
        } elseif (isset($sesi['salin'][$isian[$nomor][0]])) {
            $teks .= " (balas titik *.* bila sama: {$sesi['salin'][$isian[$nomor][0]]})";
        }

        return "[{$urutan}/{$total}] {$teks}";
    }

    private function isi(Kelompok $kelompok, array &$sesi, string $pesan): string
    {
        $nomor = $sesi['nomor'];
        $isian = $this->isian($sesi);
        $kolom = $isian[$nomor][0];
        $santriLama = $sesi['data']['jumlah_santri'] ?? null;
        if ($nomor > 1 && $santriLama === null) { // sesi dari urutan lama (guru dulu)
            $sesi['nomor'] = 1;

            return $this->pertanyaan($sesi);
        }

        if (! ($sesi['revisi'] && $pesan === '.')) {
            if ($pesan === '.' && isset($sesi['salin'][$kolom])) {
                $pesan = (string) $sesi['salin'][$kolom];
            }
            [$nilai, $galat] = $this->validasi($sesi, $pesan);
            if ($galat !== null) {
                return $this->galat($this->pertanyaan($sesi), $galat);
            }
            $sesi['data'][$kolom] = $nilai;
            $sesi['berubah'] = true;
            if ($nomor === 1 && $nilai === 0) {
                // Kolom wajib tetap terisi; sisanya tidak perlu ditanyakan.
                $sesi['data'] = [
                    'jumlah_santri' => 0, 'guru_nama' => '-', 'pertemuan_terlaksana' => 0, 'rata_hadir' => 0,
                    'kendala' => LaporanBulanan::KENDALA[0], 'uraian' => 'Belum ada santri',
                ];
                $sesi['langkah'] = 'ringkasan';

                return $this->ringkasan($kelompok, $sesi);
            }
            if ($nomor === 1 && $santriLama === 0) {
                // Dari kosong menjadi ada santri: isian lainnya belum pernah dijawab.
                $sesi['data'] = ['jumlah_santri' => $nilai];
                $sesi['ubah'] = $sesi['revisi'] = false;
            }
        }

        $urutan = array_keys($isian);
        $berikut = $urutan[array_search($nomor, $urutan, true) + 1] ?? null;
        if (! $sesi['ubah'] && $berikut !== null) {
            $sesi['nomor'] = $berikut;

            return $this->pertanyaan($sesi);
        }

        $sesi['langkah'] = 'ringkasan';

        return $this->ringkasan($kelompok, $sesi);
    }

    public static function tanpaSatuan(string $pesan): string
    {
        return preg_replace('/(?<=\d)\s*(?:pertemuan|kali|x|santri|anak|orang|murid|siswa|%|persen)$/iD', '', $pesan);
    }

    public static function kosong(string $pesan): bool
    {
        return $pesan === '-' || preg_match('/^(?:(?:belum|blm|tidak|tdk|gak|ga)\s+ada|kosong)\.?$/iD', $pesan);
    }

    /** Jawaban jumlah yang berarti nol: "tidak ada", "belum ada santri". */
    public static function nihil(string $pesan): bool
    {
        return self::kosong(preg_replace('/\s+(?:santri|murid|siswa|anak|peserta)(?:nya)?\.?$/iD', '', $pesan));
    }

    private function validasi(array $sesi, string $pesan): array
    {
        $nomor = $sesi['nomor'];
        if ($nomor === 1 && self::nihil($pesan)) {
            return [0, null];
        }
        if ($nomor === 1 || ($nomor >= 3 && $nomor <= 8)) {
            $pesan = self::tanpaSatuan($pesan);
        }
        if ($nomor === 2 && (self::kosong($pesan) || ! preg_match('/\pL/u', $pesan))) {
            return [null, 'Isi nama guru.'];
        }
        if (in_array($nomor, [5, 6, 7, 10, 11], true) && self::kosong($pesan)) {
            return [null, null];
        }

        if (in_array($nomor, [2, 10, 11], true)) {
            $maks = $nomor === 2 ? 255 : 2000;

            return [$pesan, $pesan !== '' && mb_strlen($pesan) <= $maks
                ? null : "Isi teks paling banyak {$maks} huruf."];
        }

        $maks = match ($nomor) {
            1 => 1000,
            3 => self::MAKS_PERTEMUAN,
            4, 7, 8 => $sesi['data']['jumlah_santri'],
            9 => 11,
            default => 100,
        };
        $min = $nomor === 9 ? 1 : 0;
        $desimal = in_array($nomor, [4, 5, 6], true);
        $format = $desimal ? '/^\d+(?:[.,]\d+)?$/D' : '/^\d+$/D';
        $nilai = str_replace(',', '.', $pesan);
        if (! preg_match($format, $pesan) || $nilai < $min || $nilai > $maks) {
            return [null, "Balas dengan angka {$min} sampai {$maks}.".($nomor === 3 ? " Hitung pertemuan bulan {$this->namaBulan($this->bulan($sesi))} saja, bukan satu semester." : '')];
        }

        return [match (true) {
            $nomor === 9 => LaporanBulanan::KENDALA[(int) $nilai - 1],
            $desimal => (float) $nilai,
            default => (int) $nilai,
        }, null];
    }

    private function ringkasan(Kelompok $kelompok, array $sesi): string
    {
        $jenjang = Jamaah::JENJANG[$sesi['jenjang']];
        $bulan = $this->namaBulan($this->bulan($sesi));
        if ($sesi['data']['jumlah_santri'] === 0) {
            return "📝 *Periksa dulu*\n{$kelompok->nama} · {$jenjang} · {$bulan}\n*Belum ada santri.*\n\n"
                ."Salah ketik? Balas *ubah 1*.\n\nBalas *ya* untuk menyimpan.";
        }
        $baris = ['📝 *Periksa dulu*', "{$kelompok->nama} · {$jenjang} · {$bulan}"];
        foreach ($this->isian($sesi) as $nomor => [$kolom, $label]) {
            $nilai = $this->nilaiTampil($sesi['data'][$kolom] ?? null);
            $baris[] = "{$nomor} {$label}: {$nilai}".($nomor === 5 && $nilai !== '-' ? '%' : '');
        }

        return implode("\n", $baris)
            ."\n\nBalas *ya* untuk kirim, *batal* untuk membatalkan, atau *ubah 4* untuk memperbaiki isian nomor 4.";
    }

    private function periksa(Kelompok $kelompok, array &$sesi, string $pesan): string
    {
        if (preg_match('/^(?:ubah\s*)?(\d+)$/D', $pesan, $m) && isset($this->isian($sesi)[(int) $m[1]])) {
            $sesi['nomor'] = $sesi['data']['jumlah_santri'] === 0 ? 1 : (int) $m[1];
            $sesi['ubah'] = true;
            $sesi['langkah'] = 'isian';

            return $this->pertanyaan($sesi);
        }

        if ($pesan !== 'ya') {
            return $this->galat($this->ringkasan($kelompok, $sesi), $sesi['data']['jumlah_santri'] === 0
                ? 'Balas *ya* atau *ubah 1*.' : 'Balas *ya*, *ubah 4*, atau *batal*.');
        }

        // Jumlah santri bisa dikurangi lewat "ubah 1" setelah jawaban lain terisi.
        foreach ([4, 7, 8] as $nomor) {
            $kolom = self::ISIAN[$nomor][0];
            if (($sesi['data'][$kolom] ?? 0) > $sesi['data']['jumlah_santri']) {
                $label = self::ISIAN[$nomor][1];

                return $this->galat($this->ringkasan($kelompok, $sesi),
                    "{$label} melebihi jumlah santri. Balas *ubah {$nomor}* untuk memperbaiki.");
            }
        }

        $bulan = $this->bulan($sesi);
        $this->simpan->simpan($kelompok->id, $sesi['jenjang'], $bulan, $sesi['data'], null);
        $kode = $sesi['jenjang'];
        $jenjang = Jamaah::JENJANG[$kode];
        $namaBulan = $this->namaBulan($bulan);
        $belum = array_diff_key(Jamaah::JENJANG, $this->laporan($kelompok, $bulan)->all());
        $sesi = ['koordinator' => $sesi['koordinator'], 'bulan' => $sesi['bulan'], 'revisi' => false,
            'langkah' => $belum ? 'jenjang' : 'menu'];
        $saran = $this->saranMunaqosah($kelompok, $kode, $bulan);
        if ($saran) {
            $sesi['mq_saran'] = $saran;
        }

        return "✅ Laporan *{$jenjang}* {$namaBulan} tersimpan. Jazakumullah khoiron 🙏\n\n"
            .($saran ? "🎓 Hasil munaqosah {$jenjang} belum dilaporkan. Balas *munaqosah* untuk mengisinya.\n\n" : '')
            .self::belumDilapor(Jamaah::JENJANG, $belum, self::BOLEH_DILEWATI."\n");
    }

    /** Isian awal menu munaqosah, atau null bila bulan/jenjang itu tak bermunaqosah atau hasilnya sudah dilapor. */
    private function saranMunaqosah(Kelompok $kelompok, string $jenjang, Carbon $bulan): ?array
    {
        $semester = [12 => 1, 6 => 2][$bulan->month] ?? null;
        if (! $semester || ! isset(LaporanMunaqosah::JENJANG[$jenjang])) {
            return null;
        }
        $tp = SimpanLaporanBulanan::tahunPelajaran($bulan);
        $ada = LaporanMunaqosah::where('kelompok_id', $kelompok->id)->where('tahun_pelajaran', $tp)
            ->where('semester', $semester)->where('jenjang', $jenjang)->exists();

        return $ada ? null : compact('semester', 'jenjang', 'tp');
    }

    /** Kode pilihan dari "2", "2." atau "2 Kelas 1"; teks di belakang angka harus cocok dengan pilihan nomor itu. */
    public static function pilihan(array $daftar, string $pesan): ?string
    {
        if (! preg_match('/^(\d{1,2})(?:[\s.):-]+(.*))?$/sD', trim($pesan), $m)) {
            $rapi = fn (string $teks) => preg_replace('/^caberawit|[^a-z0-9]/', '', strtolower($teks));
            foreach ($daftar as $kode => $nama) {
                if ($rapi(trim($pesan)) === $rapi($nama)) {
                    return $kode;
                }
            }

            return null;
        }
        $kode = array_keys($daftar)[(int) $m[1] - 1] ?? null;
        $rapi = fn (string $teks) => preg_replace('/[^a-z0-9]/', '', strtolower($teks));
        $teks = $rapi($m[2] ?? '');

        return $kode && ($teks === '' || (preg_match('/[a-z]/', $teks) && str_contains($rapi($daftar[$kode]), $teks)))
            ? $kode : null;
    }

    public static function belumDilapor(array $jenjang, array $belum, string $catatan = ''): string
    {
        if (! $belum) {
            return 'Semua jenjang sudah dilapor. Ketik *menu* untuk kembali.';
        }

        $baris = ['Belum dilapor:'];
        foreach (array_keys($jenjang) as $i => $kode) {
            if (isset($belum[$kode])) {
                $baris[] = ($i + 1).'. '.$belum[$kode];
            }
        }

        return implode("\n", $baris)."\n\n{$catatan}Balas angkanya untuk lanjut, atau *menu*.";
    }

    private function lanjut(Kelompok $kelompok, array &$sesi, string $pesan): string
    {
        $bulan = $this->bulan($sesi);
        if ($pesan !== '1') {
            $pertanyaan = ($sesi['revisi'] ?? false)
                ? 'Belum ada laporan bulan '.$this->namaBulan($bulan).' untuk dikoreksi. Balas *1* untuk mulai lapor.'
                : 'Lapor jenjang lain? Balas *1* (ya) atau *menu*.';

            return $this->galat($pertanyaan, 'Balas *1* atau *menu*.');
        }

        $sesi['revisi'] = false;

        return $this->daftarJenjang($kelompok, $sesi, $this->laporan($kelompok, $bulan));
    }

    private function rekap(Kelompok $kelompok, Carbon $bulan): string
    {
        $laporan = $this->laporan($kelompok, $bulan);
        $aktif = Jamaah::where('kelompok_id', $kelompok->id)->where('aktif', true)
            ->whereIn('jenjang', array_keys(Jamaah::JENJANG))->distinct()->pluck('jenjang');
        $jenjangAktif = array_intersect_key(Jamaah::JENJANG, array_fill_keys($aktif->all(), true));

        $baris = ["📊 *{$kelompok->nama} · ".$this->namaBulan($bulan).'*'];
        foreach (array_intersect_key(Jamaah::JENJANG, $laporan->all()) as $kode => $jenjang) {
            $l = $laporan[$kode];
            $materi = $l->persen_materi === null ? '-' : $this->nilaiTampil($l->persen_materi).'%';
            $baris[] = "✅ {$jenjang}: hadir ".$this->nilaiTampil($l->rata_hadir)."/{$l->jumlah_santri}, materi {$materi}";
        }

        $belum = array_diff_key($jenjangAktif, $laporan->all());
        if ($belum) {
            $baris[] = '❌ Belum lapor: '.implode(', ', $belum);
        }
        // Jenjang santri belum diisi di data jamaah: penyebutnya tidak diketahui, jangan tampil "0 dari 0".
        $baris[] = match (true) {
            $jenjangAktif !== [] => 'Terlapor '.(count($jenjangAktif) - count($belum)).' dari '.count($jenjangAktif).' jenjang aktif.',
            $laporan->isNotEmpty() => "Terlapor {$laporan->count()} jenjang.",
            default => 'Belum ada laporan bulan '.$this->namaBulan($bulan).". Balas *1* untuk mulai lapor.",
        };

        return implode("\n", $baris);
    }

    private function laporan(Kelompok $kelompok, Carbon $bulan): Collection
    {
        return $kelompok->laporanBulanan()->untukBulan($bulan)->get()->keyBy('jenjang');
    }

    private function isian(array $sesi): array
    {
        return in_array($this->bulan($sesi)->month, [6, 12], true)
            ? self::ISIAN : array_diff_key(self::ISIAN, [8 => true]);
    }

    private function bulan(array $sesi): Carbon
    {
        return Carbon::createFromFormat('!Y-m', $sesi['bulan'], config('app.zona_lokal'));
    }

    private function namaBulan(Carbon $bulan): string
    {
        return $bulan->locale('id')->translatedFormat('F Y');
    }

    private function nilaiTampil(mixed $nilai): string
    {
        if ($nilai === null || $nilai === '') {
            return '-';
        }

        // Kolom desimal terbaca "15.00": buang nol di belakang koma, dan pakai koma seperti ketikan koordinator.
        return is_numeric($nilai) && str_contains((string) $nilai, '.')
            ? str_replace('.', ',', rtrim(rtrim((string) $nilai, '0'), '.'))
            : (string) $nilai;
    }

    private function galat(string $pertanyaan, string $galat): string
    {
        return "Belum terbaca 🙏 {$galat}\n\n{$pertanyaan}";
    }
}
