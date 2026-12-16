<?php

namespace App\Support;

use App\Models\Desa;
use App\Models\Kelompok;
use App\Models\PesertaAcara;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

class AbsenAcaraWa
{
    public const ACARA = [
        'kode' => 'sosialisasi-munaqosah-2026-12',
        'daerah' => 'Kediri Selatan 1', // hanya desa/kelompok daerah ini yang diundang
        'nama' => 'Sosialisasi Munaqosah & Raport',
        'konfirmasi_mulai' => '2026-12-13',
        'tanggal' => '2026-12-16',
        'hadir_mulai' => '19:30', // WIB; pesan sebelumnya pada hari acara = konfirmasi
    ];

    public function balas(string $pengirim, string $pesan): ?string
    {
        $pesan = trim($pesan);
        $mulai = preg_match('/^hadir\b(?:\s+(.*))?/is', $pesan, $m);
        $sekarang = now();
        $lokal = $sekarang->copy()->setTimezone(config('app.zona_lokal'));
        $hari = $lokal->toDateString();

        if ($hari > self::ACARA['tanggal'] || $pengirim === '' || strlen($pengirim) > 40) {
            return null;
        }
        if ($hari < self::ACARA['konfirmasi_mulai']) {
            $dibuka = Carbon::parse(self::ACARA['konfirmasi_mulai'])->locale('id')->translatedFormat('l j M');

            return $mulai ? "Konfirmasi dibuka {$dibuka} 🙏" : null;
        }

        $kunci = 'wa:acara:'.hash_hmac('sha256', $pengirim, config('app.key'));
        $hariH = $hari === self::ACARA['tanggal'];
        $fase = $hariH && $lokal->format('H:i') >= self::ACARA['hadir_mulai'] ? 'hadir' : 'konfirmasi';

        $balasan = Cache::lock($kunci.':lock', 15)->block(5,
            fn () => $this->proses($kunci, $pengirim, $pesan, $mulai ? '' : null, $fase, $sekarang));

        // Hari acara tapi daftar hadir belum dibuka: jangan sampai peserta mengira sudah absen.
        if ($balasan !== null && $mulai && $hariH && $fase === 'konfirmasi') {
            $balasan .= "\n\nDaftar hadir dibuka pukul ".str_replace(':', '.', self::ACARA['hadir_mulai']).' WIB, kirim *HADIR* lagi saat itu.';
        }

        return $balasan;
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

        if ($namaAwal !== null) {
            $peserta = $this->peserta($pengirim);
            $kolom = $fase.'_at';
            if ($waktu = $peserta->{$kolom}) {
                $sesi = ['langkah' => 'sudah'];
                $jam = $waktu->setTimezone(config('app.zona_lokal'))->format('H:i');
                $balasan = "Sudah tercatat {$fase} pukul {$jam} WIB:\n".$this->identitas($peserta)."\n\nData salah? Balas *ubah*.";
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
            return preg_match('/hadi|absen|konfirm/i', $pesan) ? 'Untuk konfirmasi/daftar hadir acara, kirim kata *HADIR* 🙏' : null;
        } elseif ($perintah === 'batal' && $langkah !== 'sudah') {
            Cache::forget($kunci);

            return 'Pengisian dibatalkan 🙏 Kirim *HADIR* bila ingin mengulang.';
        } elseif ($langkah === 'sudah') {
            if ($perintah !== 'ubah') {
                return null;
            }
            $sesi = ['langkah' => 'nama', 'ubah' => true, 'fase' => $fase];
            $balasan = $this->tanyaNama($fase);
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

    private function peserta(string $pengirim): PesertaAcara
    {
        return PesertaAcara::firstOrNew(['acara' => self::ACARA['kode'], 'pengirim' => $pengirim]);
    }

    private function tanyaNama(string $fase): string
    {
        $aksi = $fase === 'hadir' ? 'Daftar hadir' : 'Konfirmasi kehadiran';

        return 'Assalamualaikum 🙏'."\n*".self::ACARA['nama']."* (Rabu, 16 Des)\n\n"
            ."{$aksi} — silakan tulis *nama lengkap* Bapak/Ibu saja, tanpa desa/kelompok:";
    }

    private function isiNama(array &$sesi, string $nama): string
    {
        if (preg_match('/[\r\n]/', $nama)) {
            return 'Mohon tulis *satu nama saja* dalam satu baris, tanpa desa/kelompok 🙏 Orang kedua silakan kirim *HADIR* dari HP sendiri.';
        }
        if (mb_strlen($nama) > 100 || preg_match_all('/\p{L}/u', $nama) < 3) {
            return 'Mohon tulis *nama lengkap* Bapak/Ibu (3–100 huruf):';
        }

        $sesi['nama'] = $nama;
        $sesi['langkah'] = 'peran';
        $sesi['pilihan'] = array_keys(PesertaAcara::PERAN);

        return $sesi['pertanyaan'] = "Silakan pilih peran Bapak/Ibu (balas *angka 1–4*):\n"
            ."1. Koordinator guru generus\n2. MT\n3. MS (bila kelompok belum ada MT)\n4. Pengurus PPG";
    }

    private function isiPilihan(array &$sesi, string $pesan, string $pengirim, string $fase, Carbon $sekarang): string
    {
        // "3", "3." dan "3)" sama-sama diterima.
        $pilihan = preg_match('/^(\d+)[.)]?$/', $pesan, $m) ? ($sesi['pilihan'][(int) $m[1] - 1] ?? null) : null;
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
        return $this->tanyaPilihan($sesi, 'desa', Desa::whereRelation('daerah', 'nama', self::ACARA['daerah'])->orderBy('nama')->orderBy('id')->get(),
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

        return $fase === 'hadir'
            ? "✅ *Kehadiran tercatat*\n{$identitas}\n\nالحمدلله جزا كم الله خيرا 🙏\nData salah? Balas *ubah*."
            : "✅ *Konfirmasi tercatat*\n{$identitas}\n\nالحمدلله جزا كم الله خيرا 🙏\nRabu, 16 Des silakan pindai QR di lokasi untuk daftar hadir.\nData salah? Balas *ubah*.";
    }
}
