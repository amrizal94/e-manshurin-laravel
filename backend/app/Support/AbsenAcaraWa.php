<?php

namespace App\Support;

use App\Models\Acara;
use App\Models\Desa;
use App\Models\Kelompok;
use App\Models\PesertaAcara;
use App\Models\Setting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

class AbsenAcaraWa
{
    // Teks dirancang Gemini 16 Des. Jujur: pesan TIDAK diteruskan (penerusan = task U16).
    public const PESAN_BEBAS = "Mohon maaf, pesan ini belum dipahami bot dan tidak diteruskan ke panitia 🙏\n"
        ."Untuk mengganti data Bapak/Ibu sendiri, cukup balas *ubah*.\n"
        .'Selain itu (ralat/ganti orang lain, hapus data, pertanyaan), silakan sampaikan langsung ke *meja hadir* panitia di lokasi acara.';

    /** Setting '1' = daftar hadir wajib kirim lokasi WA dalam radius_m. Bawaan mati. */
    public const SAKLAR_LOKASI = 'acara_lokasi';

    private array $acaraAktif;

    public static function acara(?string $kode = null): ?array
    {
        $query = Acara::with('daerah');
        $hari = now(config('app.zona_lokal'))->toDateString();
        $acara = $kode !== null
            ? $query->where('kode', $kode)->first()
            : ((clone $query)->where('tanggal', '>=', $hari)->orderBy('tanggal')->orderBy('id')->first()
                ?? $query->orderByDesc('tanggal')->orderByDesc('id')->first());
        if (! $acara) {
            return null;
        }

        return [
            'kode' => $acara->kode,
            'daerah' => $acara->daerah?->nama,
            'nama' => $acara->nama,
            'konfirmasi_mulai' => $acara->konfirmasi_mulai->toDateString(),
            'tanggal' => $acara->tanggal->toDateString(),
            'hadir_mulai' => $acara->hadir_mulai,
            'lokasi' => $acara->lat !== null && $acara->lng !== null ? [$acara->lat, $acara->lng] : null,
            'radius_m' => $acara->radius_m,
            'konfirmasi' => $acara->konfirmasi,
            'peran' => $acara->peran,
            'penutup' => $acara->penutup,
        ];
    }

    public static function hariAcara(): bool
    {
        return now(config('app.zona_lokal'))->toDateString() === (self::acara()['tanggal'] ?? null);
    }

    private function tanggalAcara(): string
    {
        return Carbon::parse($this->acaraAktif['tanggal'])->locale('id')->translatedFormat('l, j M');
    }

    public function balas(string $pengirim, string $pesan): ?string
    {
        $acara = self::acara();
        if ($acara === null) {
            return null;
        }
        $this->acaraAktif = $acara;
        $pesan = trim($pesan);
        // Salam di depan boleh ("Assalamualaikum\nHADIR", "Assalamu'alaikum wr wb, hadir"); "tidak bisa hadir" tetap bukan.
        $salam = "(?:as+[\\w']*|m?u?'?alaikum[\\w']*|wa?r[ao]hmatu[\\w']*|wa?bar[ao]katu[\\w']*|wr|wb|wa|selamat|pagi|siang|sore|malam|halo|hai)";
        $mulai = preg_match("/^(?>(?:{$salam}\\W*)*)hadir\\b/iu", $pesan); // atomik: tanpa backtracking berlipat
        $sekarang = now();
        $lokal = $sekarang->copy()->setTimezone(config('app.zona_lokal'));
        $hari = $lokal->toDateString();

        if ($hari > $this->acaraAktif['tanggal'] || $pengirim === '' || strlen($pengirim) > 40) {
            return null;
        }
        $hariH = $hari === $this->acaraAktif['tanggal'];
        $fase = $hariH && $lokal->format('H:i') >= $this->acaraAktif['hadir_mulai'] ? 'hadir' : 'konfirmasi';
        // "cek lokasi" (uji jarak, tanpa tulis data) boleh sebelum daftar hadir dibuka: uji HP->gateway->bot malam sebelumnya.
        $cek = strtolower($pesan) === 'cek lokasi';
        if ($cek && $acara['lokasi'] === null) {
            return null;
        }

        if (! $cek && ($this->acaraAktif['konfirmasi'] ?? true) === false && $fase === 'konfirmasi') {
            return $mulai ? 'Daftar hadir *'.$this->acaraAktif['nama']."* dibuka {$this->tanggalAcara()} pukul {$this->jamHadir()} 🙏" : null;
        }
        if (! $cek && $hari < $this->acaraAktif['konfirmasi_mulai']) {
            $dibuka = Carbon::parse($this->acaraAktif['konfirmasi_mulai'])->locale('id')->translatedFormat('l j M');

            return $mulai ? "Konfirmasi dibuka {$dibuka} 🙏" : null;
        }

        $kunci = 'wa:acara:'.$acara['kode'].':'.hash_hmac('sha256', $pengirim, config('app.key'));

        return Cache::lock($kunci.':lock', 15)->block(5,
            fn () => $this->proses($kunci, $pengirim, $pesan, $mulai ? '' : null, $fase, $sekarang));
    }

    /**
     * Hari acara: kalimat bebas yang tak dikenali alur mana pun (ralat, ganti orang, pertanyaan) jangan jatuh diam
     * (16 Des: 4 kasus ketahuan hanya karena dicari manual). Sekali per nomor per hari; salam/terima kasih dilewati.
     */
    public function pesanBebas(string $pengirim, string $pesan): ?string
    {
        $lokal = now()->setTimezone(config('app.zona_lokal'));
        if ($pengirim === '' || $lokal->toDateString() !== (self::acara()['tanggal'] ?? null)) {
            return null;
        }
        if (self::jumlahHurufSelainSalam($pesan) < 10
            || ! Cache::add('wa:acara:bebas:'.hash_hmac('sha256', $pengirim, config('app.key')), true, $lokal->copy()->endOfDay())) {
            return null;
        }

        return self::PESAN_BEBAS;
    }

    public static function hanyaSalam(string $pesan): bool
    {
        return self::jumlahHurufSelainSalam($pesan) === 0;
    }

    private static function jumlahHurufSelainSalam(string $pesan): int
    {
        $sisa = preg_replace('/\b(as+\w*|w?a?\'?alaikum\w*|wa?r[ao]hmatu\w*|wa?bar[ao]katu\w*|wr|wb|terima|kasih|makasih'
            .'|matur|nuwun|suwun|sembah|aamiin|amin|alhamdulillah\w*|jaza\w*|khoir\w*|siap|nggih|inggih|ok[ey]*|baik|sip'
            .'|sudah|udah|ya|iya|pak|bu|bapak|ibu|mas|mbak|wkwk\w*|hehe\w*|haha\w*)\b/iu', '', mb_strtolower($pesan));

        return preg_match_all('/\p{L}/u', $sisa);
    }

    /** Hari acara, sebelum daftar hadir dibuka: jangan sampai peserta mengira sudah absen. */
    private function sebelumHadir(string $fase): bool
    {
        return $fase === 'konfirmasi' && now()->setTimezone(config('app.zona_lokal'))->toDateString() === $this->acaraAktif['tanggal'];
    }

    private function jamHadir(): string
    {
        return str_replace(':', '.', $this->acaraAktif['hadir_mulai']).' WIB';
    }

    private function proses(string $kunci, string $pengirim, string $pesan, ?string $namaAwal, string $fase, Carbon $sekarang): ?string
    {
        $sesi = Cache::get($kunci, []);
        $perintah = strtolower($pesan);
        $langkah = $sesi['langkah'] ?? null;

        // Sesi cache habis (3 jam) tapi peserta sudah terdaftar: "ubah" tetap boleh.
        if ($langkah === null && $perintah === 'ubah' && $this->peserta($pengirim)->exists) {
            $langkah = 'sudah';
        }

        // Uji filter lokasi tanpa menulis data (untuk panitia, kapan saja selama masa acara).
        if ($perintah === 'cek lokasi') {
            Cache::put($kunci, ['langkah' => 'cek'], 3 * 60 * 60);

            return $this->tanyaLokasi();
        }

        if ($namaAwal !== null) {
            $peserta = $this->peserta($pengirim);
            $kolom = $fase.'_at';
            if ($waktu = $peserta->{$kolom}) {
                $sesi = ['langkah' => 'sudah'];
                $jam = $waktu->setTimezone(config('app.zona_lokal'))->format('H:i');
                $balasan = "Sudah tercatat {$fase} pukul {$jam} WIB:\n".$this->identitas($peserta)."\n\nData salah? Balas *ubah*.";
                if ($this->sebelumHadir($fase)) {
                    $balasan .= "\n\nDaftar hadir dibuka pukul {$this->jamHadir()}, kirim *HADIR* lagi saat itu.";
                }
            } elseif ($fase === 'hadir' && ($peserta->exists || isset($sesi['data'])) && $this->wajibLokasi()) {
                // Ditolak karena jauh lalu HADIR lagi di lokasi: cukup minta lokasi, data isian tetap.
                $sesi = ['langkah' => 'lokasi'] + array_intersect_key($sesi, ['data' => true]);
                $balasan = $this->tanyaLokasi();
            } elseif ($peserta->exists && $fase === 'hadir') {
                $peserta->update(['hadir_at' => $sekarang]);
                $sesi = ['langkah' => 'sudah'];
                $balasan = $this->selesai($peserta, $fase);
            } else {
                $sesi = ['langkah' => 'nama', 'fase' => $fase];
                $balasan = $this->tanyaNama($fase); // teks sesudah HADIR diabaikan ("Hadir pak" jangan jadi nama)
            }
        } elseif ($langkah === null) {
            // Salah ketik perintah (Absen, Hadirr, konfirmasi...): arahkan, jangan diam.
            return preg_match('/hadi|absen|konfirm/i', $pesan) ? 'Untuk konfirmasi/daftar hadir acara, kirim kata *HADIR* saja 🙏' : null;
        } elseif ($perintah === 'batal' && $langkah !== 'sudah') {
            Cache::forget($kunci);

            return 'Pengisian dibatalkan 🙏 Kirim *HADIR* bila ingin mengulang.';
        } elseif ($langkah === 'sudah') {
            if ($perintah !== 'ubah') {
                return null;
            }
            $sesi = ['langkah' => 'nama', 'ubah' => true, 'fase' => $fase];
            $balasan = $this->tanyaNama($fase);
        } elseif ($langkah === 'lokasi' || $langkah === 'cek') {
            $balasan = $this->tanyaLokasi();
        } elseif ($langkah === 'nama') {
            $balasan = $this->isiNama($sesi, $pesan);
        } else {
            // Fase saat isian dimulai: konfirmasi 19.20 yang selesai 19.35 tetap konfirmasi, bukan hadir.
            $balasan = $this->isiPilihan($sesi, $pesan, $pengirim, $sesi['fase'] ?? $fase, $sekarang);
        }

        // 3 jam: balasan yang telat (mis. "3" dua jam kemudian) tetap melanjutkan isian, tidak diam.
        Cache::put($kunci, $sesi, 3 * 60 * 60);

        return $balasan;
    }

    public function menungguLokasi(string $pengirim): bool
    {
        $acara = self::acara();
        if ($acara === null || now(config('app.zona_lokal'))->toDateString() > $acara['tanggal'] || $pengirim === '' || strlen($pengirim) > 40) {
            return false;
        }

        $sesi = Cache::get('wa:acara:'.$acara['kode'].':'.hash_hmac('sha256', $pengirim, config('app.key')), []);

        return ($sesi['langkah'] ?? null) === 'lokasi';
    }

    /** Pesan lokasi WA untuk daftar hadir atau "cek lokasi". */
    public function lokasi(string $pengirim, float $lat, float $lng): ?string
    {
        $acara = self::acara();
        $hari = now(config('app.zona_lokal'))->toDateString();
        if ($acara === null || $acara['lokasi'] === null || $hari > $acara['tanggal'] || $pengirim === '' || strlen($pengirim) > 40) {
            return null;
        }
        $this->acaraAktif = $acara;
        $kunci = 'wa:acara:'.$acara['kode'].':'.hash_hmac('sha256', $pengirim, config('app.key'));

        return Cache::lock($kunci.':lock', 15)->block(5, function () use ($kunci, $pengirim, $lat, $lng) {
            $sesi = Cache::get($kunci, []);
            $langkah = $sesi['langkah'] ?? null;
            if ($langkah !== 'lokasi' && $langkah !== 'cek') {
                // Lokasi dikirim tanpa HADIR dulu (16 Des: 6 peserta didiamkan bot): yang sudah konfirmasi langsung diproses.
                $lokal = now(config('app.zona_lokal'));
                if (! in_array($langkah, [null, 'sudah'], true)) {
                    return 'Lokasi diterima, tapi isian belum selesai. Balas pertanyaan terakhir dulu, lalu kirim lokasi lagi 🙏';
                }
                if ($lokal->toDateString() < $this->acaraAktif['tanggal']) {
                    return null;
                }
                if ($lokal->format('H:i') < $this->acaraAktif['hadir_mulai']) {
                    return "Daftar hadir dibuka pukul {$this->jamHadir()}, kirim *HADIR* lalu lokasi saat itu 🙏";
                }
                $terdaftar = $this->peserta($pengirim);
                if ($terdaftar->hadir_at !== null) {
                    return null;
                }
                if (! $this->wajibLokasi()) {
                    return 'Untuk daftar hadir, kirim kata *HADIR* 🙏';
                }
                if (! $terdaftar->exists) {
                    return 'Untuk daftar hadir, kirim kata *HADIR* dulu, lalu kirim lokasi 🙏';
                }
                $sesi = [];
            }
            $jarak = (int) round($this->jarak($lat, $lng, $this->acaraAktif));
            $batas = $this->acaraAktif['radius_m'];
            if ($langkah === 'cek') {
                Cache::forget($kunci);

                return "📍 Jarak dari lokasi acara ±{$jarak} m (batas {$batas} m): "
                    .($jarak <= $batas ? 'bisa daftar hadir ✅' : 'di luar area, belum bisa daftar hadir ❌');
            }
            if ($jarak > $batas) {
                return "📍 Lokasi Bapak/Ibu ±{$jarak} m dari tempat acara (batas {$batas} m).\n"
                    .'Daftar hadir hanya bisa di lokasi acara. Kirim lokasi lagi setelah sampai, atau lapor ke panitia di meja hadir 🙏';
            }

            $peserta = $this->peserta($pengirim);
            $peserta->fill($sesi['data'] ?? []);
            if ($peserta->hadir_at === null) { // koordinat disimpan untuk link peta di rekap PDF (permintaan panitia 16 Des)
                $peserta->fill(['hadir_at' => now(), 'hadir_lat' => $lat, 'hadir_lng' => $lng]);
            }
            $peserta->save();
            Cache::put($kunci, ['langkah' => 'sudah'], 3 * 60 * 60);

            return $this->selesai($peserta, 'hadir');
        });
    }

    private function wajibLokasi(): bool
    {
        // Acara tanpa titik lokasi: saklar diabaikan, kalau tidak peserta tertahan di langkah lokasi.
        return Setting::get(self::SAKLAR_LOKASI) === '1' && (self::acara()['lokasi'] ?? null) !== null;
    }

    public function tanyaLokasi(): string
    {
        return "📍 Satu langkah lagi: kirim *lokasi* Bapak/Ibu saat ini.\n"
            .'Tekan 📎 (atau +) > *Lokasi* > *Kirim lokasi Anda saat ini*.';
    }

    /** Jarak (meter) ke titik acara, rumus haversine. */
    public static function jarak(float $lat, float $lng, ?array $acara = null): ?float
    {
        $lokasi = ($acara ?? self::acara())['lokasi'] ?? null;
        if ($lokasi === null) {
            return null;
        }
        [$lat0, $lng0] = $lokasi;
        $a = sin(deg2rad($lat - $lat0) / 2) ** 2
            + cos(deg2rad($lat0)) * cos(deg2rad($lat)) * sin(deg2rad($lng - $lng0) / 2) ** 2;

        return 6371000 * 2 * asin(sqrt($a));
    }

    private function peserta(string $pengirim): PesertaAcara
    {
        return PesertaAcara::firstOrNew(['acara' => $this->acaraAktif['kode'], 'pengirim' => $pengirim]);
    }

    private function tanyaNama(string $fase): string
    {
        $aksi = $fase === 'hadir' ? 'Daftar hadir' : 'Konfirmasi kehadiran';
        // Pertanyaan harus di baris terakhir: catatan jam di atasnya (16 Des, peserta berhenti mengira disuruh menunggu).
        $catatan = $this->sebelumHadir($fase) ? "Daftar hadir baru dibuka pukul {$this->jamHadir()}.\n\n" : '';
        $aksi .= $catatan === '' ? '' : ' dulu';
        $khusus = ($peran = $this->acaraAktif['peran'] ?? null) ? 'Khusus *'.PesertaAcara::PERAN[$peran]."*.\n\n" : '';

        return 'Assalamualaikum 🙏'."\n*".$this->acaraAktif['nama']."* ({$this->tanggalAcara()})\n\n"
            ."{$khusus}{$catatan}{$aksi} — silakan tulis *nama lengkap* Bapak/Ibu saja, tanpa desa/kelompok:";
    }

    private function isiNama(array &$sesi, string $nama): string
    {
        if (preg_match('/[\r\n]/', $nama)) {
            return 'Mohon tulis *satu nama saja* dalam satu baris, tanpa desa/kelompok 🙏 Orang kedua silakan kirim *HADIR* dari HP sendiri.';
        }
        // "nama : RIZKA ..." dan "Bapak KRISNA ..." sempat tercatat apa adanya (16 Des): buang awalan itu.
        $nama = trim(preg_replace('/^(nama\b(\s+saya)?\s*:?\s*)?((bapak|ibu|bpk|pak|bu)\.?\s+)?/iu', '', $nama));
        // "UDAH" sempat tercatat sebagai nama (15 Des): jawaban pendek seperti ini bukan nama.
        $bukanNama = preg_match('/^(u?dah|sudah|sdh|ok[ey]*|siap|sip|ya|iya|nggih|selesai|done|(terima ?|ma)kasih)\W*$/iu', $nama);
        if ($bukanNama || mb_strlen($nama) > 100 || preg_match_all('/\p{L}/u', $nama) < 3) {
            return 'Mohon tulis *nama lengkap* Bapak/Ibu (3–100 huruf):';
        }

        $sesi['nama'] = $nama;
        // Acara satu peran (Pengajian MT 19 Des, permintaan panitia): langkah pilih peran dilewati.
        if ($peran = $this->acaraAktif['peran'] ?? null) {
            $sesi['peran'] = $peran;

            return $this->tanyaDesa($sesi);
        }
        $sesi['langkah'] = 'peran';
        $sesi['pilihan'] = array_keys(PesertaAcara::PERAN);

        return $sesi['pertanyaan'] = "Silakan pilih peran Bapak/Ibu (balas *angka 1–4*):\n"
            ."1. Koordinator guru generus\n2. MT\n3. MS (bila kelompok belum ada MT)\n4. Pengurus PPG";
    }

    private function isiPilihan(array &$sesi, string $pesan, string $pengirim, string $fase, Carbon $sekarang): string
    {
        // "3", "3.", "3)" dan "2 MT" (angka lalu teks, 16 Des) sama-sama diterima; "3 3" tidak.
        $pilihan = preg_match('/^(\d+)[.)]?(?:\s*\p{L}.*)?$/su', $pesan, $m) ? ($sesi['pilihan'][(int) $m[1] - 1] ?? null) : null;
        if ($pilihan === null) {
            return "Pilihan belum sesuai 🙏 Mohon balas *angka saja* sesuai daftar.\n\n".$sesi['pertanyaan'];
        }

        if ($sesi['langkah'] === 'peran') {
            $sesi['peran'] = $pilihan;

            return $pilihan === 'ppg'
                ? $this->simpan($sesi, $pengirim, $fase, $sekarang, null)
                : $this->tanyaDesa($sesi);
        }
        if ($sesi['langkah'] === 'desa') {
            $desa = Desa::find($pilihan);
            if (! $desa) {
                return $this->tanyaDesa($sesi);
            }
            $kelompok = $desa->kelompoks()->orderBy('nama')->orderBy('id')->get();
            if ($kelompok->isEmpty()) {
                return "Belum ada kelompok di Desa *{$desa->nama}*.\n\n".$sesi['pertanyaan'];
            }
            $sesi['desa_id'] = $desa->id;

            return $this->tanyaPilihan($sesi, 'kelompok', $kelompok,
                "Silakan pilih *Kelompok* di Desa *{$desa->nama}* (balas *angka saja*):");
        }

        $kelompok = Kelompok::where('desa_id', $sesi['desa_id'])->find($pilihan);

        return $kelompok ? $this->simpan($sesi, $pengirim, $fase, $sekarang, $kelompok) : $this->tanyaDesa($sesi);
    }

    private function tanyaDesa(array &$sesi): string
    {
        return $this->tanyaPilihan($sesi, 'desa', Desa::whereRelation('daerah', 'nama', $this->acaraAktif['daerah'])->orderBy('nama')->orderBy('id')->get(),
            'Silakan pilih *Desa* (balas *angka saja*):');
    }

    private function tanyaPilihan(array &$sesi, string $langkah, Collection $pilihan, string $pertanyaan): string
    {
        $sesi['langkah'] = $langkah;
        $sesi['pilihan'] = $pilihan->pluck('id')->all();

        foreach ($pilihan as $i => $item) {
            $pertanyaan .= "\n".($i + 1).". {$item->nama}";
        }

        return $sesi['pertanyaan'] = $pertanyaan;
    }

    private function simpan(array &$sesi, string $pengirim, string $fase, Carbon $sekarang, ?Kelompok $kelompok): string
    {
        $peserta = $this->peserta($pengirim);
        $peserta->fill(['nama' => $sesi['nama'], 'peran' => $sesi['peran'], 'kelompok_id' => $kelompok?->id]);
        if (empty($sesi['ubah']) || $fase === 'hadir' || ! $peserta->exists) {
            $kolom = $fase.'_at';
            if ($kolom === 'hadir_at' && ! $peserta->hadir_at && $this->wajibLokasi()) {
                // Data ditahan di sesi sampai lokasi terbukti di area acara.
                $sesi = ['langkah' => 'lokasi', 'data' => $peserta->only(['nama', 'peran', 'kelompok_id'])];

                return $this->tanyaLokasi();
            }
            $peserta->{$kolom} ??= $sekarang;
        }
        $peserta->save();
        $peserta->setRelation('kelompok', $kelompok);
        $sesi = ['langkah' => 'sudah'];

        return $this->selesai($peserta, $peserta->hadir_at ? 'hadir' : 'konfirmasi');
    }

    private function identitas(PesertaAcara $peserta): string
    {
        $peran = PesertaAcara::PERAN[$peserta->peran];
        $kelompok = $peserta->peran === 'ppg' ? null : $peserta->kelompok?->nama;

        return "*{$peserta->nama}* · {$peran}".($kelompok === null ? '' : " · {$kelompok}");
    }

    private function selesai(PesertaAcara $peserta, string $fase): string
    {
        $identitas = $this->identitas($peserta);

        // Penutup acara (permintaan panitia 18 Des): kalimat terakhir sesudah absen selesai, menggantikan baris Arab di tengah.
        if ($fase === 'hadir' && ($penutup = $this->acaraAktif['penutup'] ?? null)) {
            return "✅ *Kehadiran tercatat*\n{$identitas}\n\nData salah? Balas *ubah*.\n\n{$penutup}";
        }

        return $fase === 'hadir'
            ? "✅ *Kehadiran tercatat*\n{$identitas}\n\nالحمدلله جزا كم الله خيرا 🙏\nData salah? Balas *ubah*."
            : "✅ *Konfirmasi tercatat*\n{$identitas}\n\nالحمدلله جزا كم الله خيرا 🙏\n{$this->tanggalAcara()} pukul {$this->jamHadir()} di lokasi, pindai QR atau kirim *HADIR* lagi untuk daftar hadir.\nData salah? Balas *ubah*.";
    }
}
