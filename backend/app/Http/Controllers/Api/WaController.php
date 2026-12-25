<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Absensi;
use App\Models\Jamaah;
use App\Models\Kegiatan;
use App\Models\Kelompok;
use App\Models\KoordinatorWa;
use App\Models\Setting;
use App\Support\AbsenAcaraWa;
use App\Support\BotAdminWa;
use App\Support\BotLaporanWa;
use App\Support\NomorWa;
use App\Support\RekapAcaraPdf;
use App\Support\RekapMunaqosahPdf;
use App\Support\WaGateway;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class WaController extends Controller
{
    private const FORMAT_BANTUAN = "Halo 👋 Untuk izin tidak hadir pengajian, kirim pesan dengan format:\n\n"
        . "izin (nama lengkap) (alasan)\n\n"
        . "Contoh:\n"
        . "izin Budi Santoso ada acara keluarga\n\n"
        . "Nama harus sama persis dengan yang terdaftar ya. Terima kasih 🙏";

    /**
     * Nama yang ditulis kena ke beberapa jamaah. Sengaja tidak menyebut nama-nama yang
     * cocok: pengirimnya bisa siapa saja, dan membalas daftar nama ke nomor asing berarti
     * membocorkan data jamaah ke orang yang cuma menebak-nebak nama.
     */
    private const NAMA_KEMBAR = "Ada lebih dari satu jamaah dengan nama itu, jadi izinnya belum bisa dicatat.\n\n"
        . "Tulis nama lengkapnya sesuai data, atau minta petugas kelompok yang mencatatkan izinnya. Terima kasih 🙏";

    private const MATERI = [
        1 => "1. Materi sosialisasi munaqosah dan raport Caberawit\nhttps://s.id/munaqqosyah",
        2 => "2. Video 29 karakter\nhttps://s.id/video29k",
        3 => "3. Kurikulum Generus Kediri Selatan 1\nhttps://s.id/kurtendik",
        4 => "4. Materi menulis khot & pegon munaqosah semester 1 (Kelas 1-3)\nhttps://emanshurin.kreasikaryaarjuna.co.id/storage/materi/khot-pegon.pdf",
        5 => "5. Panduan mengisi nilai raport Caberawit semester 1 (masa transisi)\nhttps://emanshurin.kreasikaryaarjuna.co.id/storage/materi/panduan-raport.pdf",
    ];

    private const TANPA_KODE = "Kodenya belum ditulis 🙏 Kode berisi 6 huruf/angka, minta ke pengurus desa.\n"
        .'Kirim seperti contoh ini: *daftar AB23CD*.';

    private const BELUM_TERDAFTAR = "Halo, nomor ini belum terdaftar sebagai koordinator kelompok 🙏\n"
        ."Kode daftar berisi 6 huruf/angka yang dibagikan pengurus desa (tiap kelompok berbeda).\n"
        ."Sesudah terdaftar nanti, cukup ketik *menu*.\n\n"
        .'Silakan kirim *daftar KODE* untuk mendaftar (contoh: *daftar AB23CD*).';

    private const BANTUAN = "Halo 🙏 Pesan ini belum dikenali. Foto/berkas tidak dibaca bot, laporan diisi lewat *menu*.\n"
        ."- *izin nama alasan* = izin tidak hadir pengajian (contoh: *izin Budi Santoso sakit*)\n"
        ."- *daftar KODE* = mendaftar sebagai koordinator kelompok\n"
        ."- *menu* = laporan bulanan & munaqosah (khusus koordinator terdaftar)\n"
        ."- *materi* = link materi sosialisasi munaqosah\n"
        ."- *raport* = panduan mengisi nilai raport\n"
        .'Silakan ketik salah satu pilihan di atas ya.';

    /**
     * Webhook dari WA Gateway (D:\Projects\wa) — event "message.received".
     */
    public function webhook(Request $request, BotLaporanWa $bot, AbsenAcaraWa $acara, BotAdminWa $admin): JsonResponse
    {
        $data = $request->validate([
            'event' => ['required', 'string'],
            'from' => ['nullable', 'string'],
            'type' => ['nullable', 'string'],
            'message' => ['nullable', 'string'],
        ]);

        $dari = $data['from'] ?? null;
        $jenis = $data['type'] ?? 'text';
        if ($data['event'] !== 'message.received' || ! $dari || ! in_array($jenis, ['text', 'location', 'image', 'video', 'audio', 'ptt', 'document', 'unknown'], true)
            || filled($request->input('group'))) {
            return response()->json(['success' => true, 'message' => 'Diabaikan']);
        }

        $nomor = NomorWa::idPengirim($dari);
        $media = ! in_array($jenis, ['text', 'location'], true);
        $menungguLokasi = $media && $acara->menungguLokasi($nomor);
        if ($media && ! $menungguLokasi && ($jenis === 'unknown' || ! $this->botAktif() || AbsenAcaraWa::hariAcara())) {
            return response()->json(['success' => true, 'message' => 'Diabaikan']);
        }

        $id = $request->input('message_id');
        if ((is_string($id) || is_int($id)) && filled($id)
            && ! Cache::add('wa:pesan:'.hash('sha256', (string) $id), true, 600)) {
            return response()->json(['success' => true, 'message' => 'Diabaikan']);
        }

        if ($jenis !== 'text') {
            if ($jenis === 'location') {
                $lat = $request->input('lat');
                $lng = $request->input('lng');
                $balasan = is_numeric($lat) && is_numeric($lng)
                    ? $acara->lokasi($nomor, (float) $lat, (float) $lng) : null;
            } elseif ($menungguLokasi) {
                $balasan = $acara->tanyaLokasi();
            } else {
                $balasan = $this->bantuan($nomor);
            }
            if ($balasan === null) {
                return response()->json(['success' => true, 'message' => 'Diabaikan']);
            }
            $this->balas($dari, $balasan);

            return response()->json(['success' => true, 'message' => $balasan]);
        }

        $pesan = trim($data['message'] ?? '');
        if (preg_match('/^rekap(\s+(pdf|absen|absensi|acara))?$/i', $pesan) && RekapAcaraPdf::tersedia()) {
            return $this->rekapAcara($dari);
        }

        $kunciMateri = 'wa:materi:'.hash_hmac('sha256', $nomor, config('app.key'));
        if (preg_match('/^(link|tautan|(?:materi|soal|kisi(?:[-\s]kisi)?)(?:\s+'.BotLaporanWa::MUNAQOSAH.')?)$/iD', $pesan)) {
            $menu = "Materi Sosialisasi Munaqosah & Raport 🙏\n\n".implode("\n\n", self::MATERI)
                ."\n\nTekan link di atas untuk membuka materinya.";
            $this->balas($dari, $menu);
            if ($nomor !== '') {
                Cache::put($kunciMateri, true, 30 * 60);
            }

            return response()->json(['success' => true, 'message' => $menu]);
        }

        if (preg_match('/^(?:(?:isi|nilai|panduan)\s+)?(?:rapor|raport|nilai|hasil akhir)$/iD', $pesan)) {
            $panduan = "Panduan mengisi nilai raport 🙏\n\n".Str::after(self::MATERI[5], '5. ')
                ."\n\nTekan link di atas untuk membukanya. Materi lain: ketik *materi*.";
            $this->balas($dari, $panduan);

            return response()->json(['success' => true, 'message' => $panduan]);
        }

        if (preg_match('/^izin\b\s*(.*)/is', $pesan, $m)) {
            $balasan = $this->prosesIzin(trim($m[1]), $dari);
        } elseif (($balasan = $acara->balas($nomor, $pesan)) !== null) {
            // Balasan acara sudah siap dikirim ke pengirim asli.
        } else {
            // Saklar bot mati = persis seperti sebelum fitur ini: tanpa daftar KODE, tanpa baris tambahan.
            $botAktif = $this->botAktif();
            $daftar = $botAktif ? KoordinatorWa::where('no_hp', $nomor)->oldest('id')->get() : collect();
            if ($botAktif && preg_match('/^daftar\b\s*[:\-]?\s*(.*)$/isD', $pesan, $m)) {
                $kode = strtoupper(trim($m[1]));
                $balasan = in_array($kode, ['', 'KODE'], true) ? self::TANPA_KODE : $this->daftarKoordinator($nomor, $kode);
            } elseif ($botAktif && ($balasan = $admin->balas($nomor, $pesan, $daftar->isNotEmpty())) !== null) {
                // Rekap admin tidak mengubah sesi koordinator.
                if ($admin->pdf !== null) {
                    $pdf = $admin->pdf;
                    defer(static function () use ($dari, $pdf, $balasan) {
                        app(RekapMunaqosahPdf::class)->kirim($dari, $pdf['rekap'], $pdf['caption'], $balasan);
                    });

                    return response()->json(['success' => true, 'message' => $balasan]);
                }
            } elseif ($daftar->isNotEmpty()) {
                $balasan = $bot->balas($daftar, $pesan);
            } elseif ($botAktif && isset(self::MATERI[$pesan]) && Cache::has($kunciMateri)) {
                $balasan = self::MATERI[$pesan];
            } elseif ($botAktif && strtolower($pesan) === 'kode') {
                $balasan = self::TANPA_KODE;
            } elseif ($botAktif && preg_match('/^(?:lapor\s+(?:hasil\s+)?)?'.BotLaporanWa::MUNAQOSAH.'$/iD', $pesan)) {
                $balasan = "Mau melapor hasil munaqosah? Daftar dulu dengan kode dari pengurus desa, contoh: *daftar AB23CD*.\n"
                    .'Kalau mencari materi atau soal, ketik *materi*.';
            } elseif ($botAktif && preg_match('/^(?=.*[A-Za-z])(?=.*[0-9])[A-Za-z0-9]{6}$/D', $pesan)) {
                $balasan = $this->daftarKoordinator($nomor, strtoupper($pesan));
            } elseif ($botAktif && preg_match('/^(lapor|laporan|menu)$/iD', $pesan)) {
                $balasan = self::BELUM_TERDAFTAR;
            } elseif (($balasan = $acara->pesanBebas($nomor, $pesan)) === null) {
                $balasan = $botAktif && ! AbsenAcaraWa::hanyaSalam($pesan) ? $this->bantuan($nomor) : null;
                if ($balasan === null) {
                    return response()->json(['success' => true, 'message' => 'Kirim panduan format']);
                }
            }
        }

        $this->balas($dari, $balasan);

        return response()->json(['success' => true, 'message' => $balasan]);
    }

    private function botAktif(): bool
    {
        return Setting::get(Setting::BOT_WA_AKTIF, Setting::BAWAAN[Setting::BOT_WA_AKTIF]) === '1';
    }

    private function bantuan(string $nomor): ?string
    {
        $lokal = now(config('app.zona_lokal'));
        if ($nomor === '' || AbsenAcaraWa::hariAcara()
            || ! Cache::add('wa:bantuan:'.hash_hmac('sha256', $nomor, config('app.key')), true, $lokal->endOfDay())) {
            return null;
        }

        return self::BANTUAN;
    }

    private function rekapAcara(string $dari): JsonResponse
    {
        $kunci = 'wa:acara:rekap:'.hash('sha256', NomorWa::idPengirim($dari) ?: $dari);
        $token = Str::uuid()->toString();
        if (Cache::add($kunci, $token, 60)) {
            defer(static function () use ($dari, $kunci, $token) {
                app(RekapAcaraPdf::class)->kirim($dari, $kunci, $token);
            });
            $balasan = 'Rekap sedang disiapkan';
        } else {
            $balasan = 'Rekap baru saja dikirim, coba lagi sebentar ya 🙏';
            $this->balas($dari, $balasan);
        }

        return response()->json(['success' => true, 'message' => $balasan]);
    }

    private function daftarKoordinator(string $nomor, string $kode): string
    {
        $kodeSalah = 'Kode daftar tidak dikenal atau sudah kedaluwarsa. Minta kode baru ke pengurus desa.';
        if (! preg_match('/^[A-Z0-9]{6}$/D', $kode)) {
            return $kodeSalah;
        }
        if (! preg_match('/^(628[0-9]{7,12}|[0-9]{10,20}@lid)$/D', $nomor)) {
            return 'Nomor HP tidak valid.';
        }

        return DB::transaction(function () use ($nomor, $kode, $kodeSalah) {
            $kelompok = Kelompok::where('kode_daftar', $kode)->lockForUpdate()->first();
            if (! $kelompok || $kelompok->kode_daftar_kedaluwarsa_at?->lte(now())) {
                return $kodeSalah;
            }

            $koordinator = KoordinatorWa::firstOrCreate(
                ['kelompok_id' => $kelompok->id, 'no_hp' => $nomor],
                ['nama' => 'Koordinator'],
            );

            if ($koordinator->wasRecentlyCreated && ($jumlah = KoordinatorWa::where('no_hp', $nomor)->count()) > 1) {
                // Sesi kelompok lama dibuang supaya angka berikutnya tidak masuk ke kelompok itu.
                BotLaporanWa::lupakanSesi($nomor);

                return "✅ Nomor ini terdaftar sebagai koordinator *{$kelompok->nama}*. Sekarang nomor ini memegang {$jumlah} kelompok. Ketik *menu*, nanti bot akan menanyakan kelompoknya.";
            }

            return $koordinator->wasRecentlyCreated
                ? "✅ Nomor ini terdaftar sebagai koordinator *{$kelompok->nama}*. Ketik *menu* untuk mulai."
                : "Nomor ini sudah terdaftar di *{$kelompok->nama}*. Ketik *menu*.";
        });
    }

    /**
     * Cocokkan nama + catat izin, kembalikan teks balasan siap kirim.
     *
     * Nama yang ditulis selalu menang; nomor pengirim cuma dipakai kalau nama gagal dicocokkan,
     * supaya nomor keluarga tidak pernah menimpa nama yang ditulis jelas.
     */
    private function prosesIzin(string $pesan, string $dari): string
    {
        [$jamaah, $keterangan, $kembar] = $this->cocokkanJamaah($pesan);

        if (! $jamaah) {
            $terdaftar = $this->jamaahDariNomor($dari);

            if ($terdaftar->isEmpty()) {
                if ($kembar) {
                    return self::NAMA_KEMBAR;
                }

                return $pesan === ''
                    ? self::FORMAT_BANTUAN
                    : 'Nama jamaah tidak ditemukan. Pastikan menulis nama lengkap sesuai data.';
            }

            [$jamaah, $keterangan] = $this->cocokkanMirip($terdaftar, $pesan);

            if (! $jamaah) {
                return "Nomor ini terdaftar untuk beberapa jamaah:\n"
                    . $terdaftar->map(fn ($j) => "- {$j->nama_lengkap}")->implode("\n")
                    . "\n\nSebutkan namanya, contoh:\nizin {$terdaftar->first()->nama_lengkap} sakit";
            }
        }

        [$kegiatans, $untukBesok] = $this->kegiatanUntukIzin($jamaah);

        if ($kegiatans->isEmpty()) {
            return "Tidak ada kegiatan hari ini atau besok untuk {$jamaah->nama_lengkap}.";
        }

        // Izin lewat WA tidak boleh menghapus bukti kehadiran: siapa pun bisa mengaku
        // lewat nomor mana pun, sedangkan absen wajah/manual berarti orangnya benar di tempat.
        $sudahHadir = $kegiatans->filter(
            fn ($k) => Absensi::where('kegiatan_id', $k->id)
                ->where('jamaah_id', $jamaah->id)
                ->where('status', 'hadir')
                ->exists()
        );

        if ($sudahHadir->count() === $kegiatans->count()) {
            return "{$jamaah->nama_lengkap} sudah tercatat hadir di {$sudahHadir->pluck('nama')->implode(', ')},"
                . ' jadi izin tidak dicatat. Hubungi petugas kalau ini keliru.';
        }

        $kegiatans = $kegiatans->diff($sudahHadir);

        foreach ($kegiatans as $kegiatan) {
            Absensi::updateOrCreate(
                ['kegiatan_id' => $kegiatan->id, 'jamaah_id' => $jamaah->id],
                ['status' => 'izin', 'keterangan' => $keterangan, 'metode' => 'wa', 'waktu_absen' => now()]
            );
        }

        // Jejak audit: izin boleh dikirim dari nomor siapa pun (jamaah tidak bawa HP, pinjam
        // punya orang), jadi yang penting bukan melarang, tapi kelihatan di Log Aktivitas.
        activity()
            ->performedOn($jamaah)
            ->withProperties([
                'nomor_pengirim' => NomorWa::normalisasi($dari),
                'asal_nomor' => NomorWa::normalisasi((string) $jamaah->no_hp) === NomorWa::normalisasi($dari)
                    ? 'nomor sendiri'
                    : 'nomor orang lain',
                'kegiatan' => $kegiatans->pluck('nama')->implode(', '),
                'alasan' => $keterangan ?: '-',
            ])
            ->log('Izin via WhatsApp');

        $this->beriTahuJamaah($jamaah, $dari, $kegiatans, $keterangan);

        $template = Setting::get(Setting::WA_REPLY_TEMPLATE, Setting::DEFAULT_WA_REPLY_TEMPLATE);

        $balasan = strtr($template, [
            '{nama}' => $jamaah->nama_panggilan ?: $jamaah->nama_lengkap,
            '{keterangan}' => $keterangan ?: '-',
            '{kegiatan}' => $kegiatans->pluck('nama')->implode(', '),
        ]);

        // Tanggalnya disebut supaya jamaah sadar izinnya masuk untuk besok, bukan hari ini
        return $untukBesok
            ? "Dicatat untuk pengajian besok ({$kegiatans->first()->tanggal->format('d/m/Y')}).\n\n{$balasan}"
            : $balasan;
    }

    /**
     * Kegiatan yang izinnya bisa dicatat: hari ini, atau besok kalau hari ini tidak ada.
     * Jamaah lazim mengirim izin sejak malam sebelumnya, dan sebelumnya itu selalu ditolak.
     *
     * @return array{0: Collection<int, Kegiatan>, 1: bool}
     */
    private function kegiatanUntukIzin(Jamaah $jamaah): array
    {
        // app.timezone masih UTC sedangkan tanggal kegiatan diisi dalam waktu lokal — izin
        // yang dikirim antara tengah malam dan pagi (WIB) jangan sampai dihitung hari kemarin.
        $hariIni = Kegiatan::sekarangLokal();

        foreach ([$hariIni, $hariIni->copy()->addDay()] as $urutan => $tanggal) {
            $kegiatans = Kegiatan::whereDate('tanggal', $tanggal->toDateString())
                ->get()
                ->filter(fn ($k) => $k->pesertaQuery()->whereKey($jamaah->id)->exists());

            if ($kegiatans->isNotEmpty()) {
                return [$kegiatans, $urutan === 1];
            }
        }

        return [collect(), false];
    }

    /**
     * Kabari jamaah kalau izinnya dikirim dari nomor orang lain, supaya nama yang dicatut
     * langsung ketahuan oleh yang bersangkutan — tanpa perlu melarang bantu-izin.
     *
     * Jamaah tanpa nomor sendiri (anak kecil, lansia) dikabari lewat kepala keluarganya.
     *
     * @param  Collection<int, Kegiatan>  $kegiatans
     */
    private function beriTahuJamaah(Jamaah $jamaah, string $dari, Collection $kegiatans, string $keterangan): void
    {
        $tujuan = NomorWa::normalisasi((string) $jamaah->no_hp);

        if ($tujuan === '' && $jamaah->kepala_keluarga_id) {
            $tujuan = NomorWa::normalisasi((string) Jamaah::find($jamaah->kepala_keluarga_id)?->no_hp);
        }

        // Tujuan sama dengan pengirim: dia sendiri yang kirim, tidak perlu dikabari
        if ($tujuan === '' || $tujuan === NomorWa::normalisasi($dari)) {
            return;
        }

        $this->balas($tujuan, "Pemberitahuan 📌\n"
            . "Izin tidak hadir atas nama {$jamaah->nama_lengkap} untuk "
            . "{$kegiatans->pluck('nama')->implode(', ')} sudah dicatat, dikirim dari nomor lain.\n"
            . 'Alasan: ' . ($keterangan ?: '-') . "\n\n"
            . 'Kalau ini di luar sepengetahuan Anda, hubungi petugas.');
    }

    /** Kirim balasan lewat WA Gateway. Gagal kirim diabaikan — izinnya sudah tercatat. */
    private function balas(string $target, string $message): void
    {
        WaGateway::kirim($target, $message);
    }

    /**
     * Cocokkan awal pesan dengan nama jamaah, sisanya jadi keterangan.
     *
     * Perbandingan pakai bentuk ringkas (tanpa titik/spasi/tanda baca) supaya "Bayu Aji Sp"
     * tetap kena ke "MOCHAMAD BAYU AJI S.P.". Dicoba dari kata terbanyak ke tersedikit agar
     * nama terpanjang menang, dan nama yang ditulis kurang lengkap masih bisa dikenali —
     * asalkan hanya satu jamaah yang cocok (kalau ambigu, jamaah diminta menulis lengkap).
     *
     * @return array{0: ?Jamaah, 1: string, 2: bool} jamaah, keterangan, dan apakah namanya kena ke beberapa orang
     */
    private function cocokkanJamaah(string $pesan): array
    {
        $kata = preg_split('/\s+/', trim($pesan), -1, PREG_SPLIT_NO_EMPTY);
        $aktif = Jamaah::where('aktif', true)
            ->get(['id', 'nama_lengkap', 'nama_panggilan', 'kelompok_id', 'no_hp', 'kepala_keluarga_id']);

        for ($n = count($kata); $n >= 1; $n--) {
            $ditulis = $this->ringkas(implode(' ', array_slice($kata, 0, $n)));
            if ($ditulis === '') {
                continue;
            }

            $cocok = $aktif->filter(fn ($j) => Str::startsWith($this->ringkas($j->nama_lengkap), $ditulis));

            if ($cocok->count() === 1) {
                return [$cocok->first(), implode(' ', array_slice($kata, $n)), false];
            }

            // Potongan yang lebih pendek adalah awalan dari yang ini, jadi pasti kena ke
            // orang-orang yang sama ditambah yang lain. Mencoba lebih pendek cuma menambah
            // ambigu — lebih baik langsung bilang namanya kembar daripada "tidak ditemukan".
            if ($cocok->count() > 1) {
                return [null, '', true];
            }
        }

        return [null, '', false];
    }

    /** Nama tanpa tanda baca, spasi, dan beda huruf besar/kecil: "MOCHAMAD BAYU AJI S.P." → "mochamadbayuajisp". */
    private function ringkas(string $nama): string
    {
        return preg_replace('/[^a-z0-9]/', '', Str::lower($nama));
    }

    /**
     * Cocokkan nama di antara kandidat nomor pengirim, toleran salah/kurang huruf.
     *
     * Typo cuma dimaafkan di sini, bukan di pencarian nama global: lingkupnya sebatas jamaah
     * yang memang terhubung ke nomor itu, jadi salah orang praktis tidak mungkin. Kalau dua
     * anggota keluarga sama-sama mirip, tidak ada yang dipilih — lebih baik tanya.
     *
     * @param  Collection<int, Jamaah>  $kandidat
     * @return array{0: ?Jamaah, 1: string}
     */
    private function cocokkanMirip(Collection $kandidat, string $pesan): array
    {
        $kata = preg_split('/\s+/', trim($pesan), -1, PREG_SPLIT_NO_EMPTY);

        $nilai = $kandidat->map(fn ($j) => $this->kemiripanNama($j, $kata))
            ->sortBy(fn ($n) => $n['jarak'] ?? PHP_INT_MAX)
            ->values();

        $terbaik = $nilai->first();

        // Nama tidak disebut sama sekali (atau typo-nya kelewat jauh)
        if ($terbaik['jarak'] === null) {
            return $kandidat->count() === 1 ? [$kandidat->first(), $pesan] : [null, ''];
        }

        $kedua = $nilai->get(1);
        if ($kedua && $kedua['jarak'] !== null && $kedua['jarak'] - $terbaik['jarak'] < 2) {
            return [null, ''];
        }

        return [$terbaik['jamaah'], implode(' ', array_slice($kata, $terbaik['n']))];
    }

    /**
     * Jarak typo terkecil antara nama jamaah dan sekian kata pertama pesan.
     * Toleransi 20% panjang nama: nama panjang boleh salah beberapa huruf, nama pendek ketat.
     *
     * @param  string[]  $kata
     * @return array{jamaah: Jamaah, jarak: ?int, n: int}
     */
    private function kemiripanNama(Jamaah $jamaah, array $kata): array
    {
        $nama = $this->ringkas($jamaah->nama_lengkap);
        $toleransi = max(1, (int) floor(strlen($nama) * 0.2));
        $hasil = ['jamaah' => $jamaah, 'jarak' => null, 'n' => 0];

        for ($n = 1; $n <= count($kata); $n++) {
            $ditulis = $this->ringkas(implode(' ', array_slice($kata, 0, $n)));

            // Sudah lebih panjang dari nama + toleransi: menambah kata cuma memperjauh jarak
            if ($ditulis === '' || strlen($ditulis) > strlen($nama) + $toleransi) {
                break;
            }

            $jarak = levenshtein($ditulis, $nama);

            if ($jarak <= $toleransi && ($hasil['jarak'] === null || $jarak < $hasil['jarak'])) {
                $hasil = ['jamaah' => $jamaah, 'jarak' => $jarak, 'n' => $n];
            }
        }

        return $hasil;
    }

    /**
     * Jamaah yang boleh izin lewat nomor pengirim: pemilik nomor itu, ditambah anggota
     * keluarganya yang tidak punya no_hp sendiri (anak kecil / lansia tanpa WA).
     *
     * @return Collection<int, Jamaah>
     */
    private function jamaahDariNomor(string $dari): Collection
    {
        $nomor = NomorWa::normalisasi($dari);

        if ($nomor === '') {
            return collect();
        }

        $aktif = Jamaah::where('aktif', true)
            ->get(['id', 'nama_lengkap', 'nama_panggilan', 'kelompok_id', 'no_hp', 'kepala_keluarga_id']);

        $pemilik = $aktif->filter(fn ($j) => NomorWa::normalisasi((string) $j->no_hp) === $nomor);
        $idPemilik = $pemilik->pluck('id');

        $diwakili = $aktif->filter(fn ($j) => $j->kepala_keluarga_id
            && $idPemilik->contains($j->kepala_keluarga_id)
            && NomorWa::normalisasi((string) $j->no_hp) === '');

        return $pemilik->concat($diwakili)->unique('id')->values();
    }

}
