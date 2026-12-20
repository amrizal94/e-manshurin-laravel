<?php

namespace App\Support;

use App\Models\Jamaah;
use App\Models\LaporanBulanan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Klien spreadsheet Monev tanpa paket Google: token service account (JWT RS256) lalu values:batchGet/batchUpdate.
 * Tata letak tab "Kel. <kelompok>" (dibaca 27 Nov): baris 5 kepala, 6 contoh, isian mulai baris 8.
 * A tanggal | B bulan | C tahun pelajaran | D desa* | E kelompok* | F jenjang | G guru | H santri | I pertemuan |
 * J rata hadir | K % hadir* | L % materi | M nilai rata | N tuntas | O % tuntas* | P munaqosah | Q kendala | R uraian |
 * S tindak lanjut. (*) = ARRAYFORMULA di baris 8: tidak pernah ditulis, menimpanya merusak rumus seluruh kolom.
 * Galat HTTP dilempar (RequestException/RuntimeException); pemanggil (monev:kirim) menyimpan pesannya.
 */
class SheetsMonev
{
    private const API = 'https://sheets.googleapis.com/v4/spreadsheets/';

    private const SCOPE = 'https://www.googleapis.com/auth/spreadsheets';

    /** Isi tab "Daftar" kolom A, urut. */
    public const BULAN = [1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus',
        'September', 'Oktober', 'November', 'Desember'];

    /** Baris isian pertama dan terakhir yang dipindai. */
    private const AWAL = 8;

    private const AKHIR = 300;

    /**
     * Baris tujuan laporan ini di A8:S300 (satu kali baca), null bila tidak ada tempat. Urutan:
     * 1) sheet_baris tersimpan bila masih cocok kunci; 2) baris pertama yang cocok kunci (ada yang menyisipkan/
     * menghapus/mengurutkan baris: cari ulang, jangan menimpa); 3) baris kosong pertama.
     * Kunci = kolom B (bulan), C (tahun pelajaran), F (jenjang): unik per laporan dalam satu tab kelompok.
     * Guru (G) bukan kunci, supaya guru yang membetulkan namanya memperbarui baris yang sama, bukan menambah baris.
     * Baris kosong = seluruh sel kosong, bukan kolom A saja: baris yang diketik tangan tanpa tanggal milik orang.
     */
    public function baris(string $tab, LaporanBulanan $l): ?int
    {
        $isi = $this->baca($this->rentang($tab, 'A'.self::AWAL.':S'.self::AKHIR));
        $sel = fn (int $b, int $i) => trim((string) ($isi[$b - self::AWAL][$i] ?? '')); // indeks 0 = baris 8
        $kunci = [1 => self::BULAN[$l->bulan->month], 2 => $l->tahun_pelajaran, 5 => Jamaah::JENJANG[$l->jenjang] ?? $l->jenjang];
        $cocok = function (int $b) use ($sel, $kunci) {
            foreach ($kunci as $i => $nilai) {
                if ($sel($b, $i) !== (string) $nilai) {
                    return false;
                }
            }

            return true;
        };

        $simpan = $l->sheet_baris;
        // ponytail: tanpa cek 8..300 - baris di luar rentang terbaca kosong, kunci tak pernah kosong.
        if ($simpan !== null && $cocok($simpan)) {
            return $simpan;
        }
        for ($b = self::AWAL; $b <= self::AKHIR; $b++) {
            if ($cocok($b)) {
                return $b;
            }
        }
        for ($b = self::AWAL; $b <= self::AKHIR; $b++) {
            if (trim(implode('', $isi[$b - self::AWAL] ?? [])) === '') {
                return $b;
            }
        }

        return null;
    }

    /** Tulis laporan ke baris $baris, hanya kolom isian (A–C, F–J, L–N, P–S). */
    public function tulis(string $tab, int $baris, LaporanBulanan $l): void
    {
        $teks = fn (?string $s) => $s === null || $s === '' ? '' : "'".$s; // "'" = tetap teks: "=..." bukan rumus
        $angka = fn ($n) => $n === null ? '' : $n + 0; // null = kosongkan sel; null di JSON berarti "lewati"
        $bagian = [
            'A' => [
                $l->updated_at->copy()->setTimezone(config('app.zona_lokal'))->format('d/m/Y'),
                $teks(self::BULAN[$l->bulan->month]),
                $teks($l->tahun_pelajaran),
            ],
            'F' => [
                $teks(Jamaah::JENJANG[$l->jenjang] ?? $l->jenjang),
                $teks($l->guru_nama),
                $angka($l->jumlah_santri),
                $angka($l->pertemuan_terlaksana),
                $angka($l->rata_hadir),
            ],
            'L' => [
                $l->persen_materi === null ? '' : $l->persen_materi / 100,
                $angka($l->nilai_rata),
                $angka($l->jumlah_tuntas),
            ],
            'P' => [
                $angka($l->lulus_munaqosah),
                $teks($l->kendala),
                $teks($l->uraian),
                $teks($l->tindak_lanjut),
            ],
        ];

        $data = [];
        foreach ($bagian as $kolom => $nilai) {
            $akhir = chr(ord($kolom) + count($nilai) - 1);
            $data[] = ['range' => $this->rentang($tab, "{$kolom}{$baris}:{$akhir}{$baris}"), 'values' => [$nilai]];
        }

        Http::withToken($this->token())
            ->post(self::API.$this->sheetId().'/values:batchUpdate', ['valueInputOption' => 'USER_ENTERED', 'data' => $data])
            ->throw();
    }

    /** Satu batch atomik, termasuk pembuatan atau perluasan tab bila perlu. */
    public function tulisMunaqosah(iterable $baris): void
    {
        $judul = 'Rekap Munaqosah';
        $url = self::API.$this->sheetId();
        $token = $this->token();
        $sheets = Http::withToken($token)->get($url, ['fields' => 'sheets.properties'])
            ->throw()->json('sheets') ?? throw new RuntimeException('Metadata tab Monev tidak terbaca');
        $tab = collect($sheets)->pluck('properties');
        $tujuan = $tab->firstWhere('title', '===', $judul);

        $rows = [];
        foreach ($baris as $nilai) {
            $rows[] = ['values' => array_map(fn ($v) => match (true) {
                $v === null => (object) [],
                is_int($v) => ['userEnteredValue' => ['numberValue' => $v]],
                default => ['userEnteredValue' => ['stringValue' => $v]],
            }, $nilai)];
        }
        $grid = [
            'rowCount' => max(count($rows), $tujuan['gridProperties']['rowCount'] ?? 0),
            'columnCount' => max(13, $tujuan['gridProperties']['columnCount'] ?? 0),
        ];
        $requests = [];
        if ($tujuan === null) {
            // Tetapkan ID sendiri agar updateCells bisa merujuk tab baru dalam batch yang sama.
            $id = $tab->max('sheetId') + 1;
            $requests[] = ['addSheet' => ['properties' => [
                'sheetId' => $id, 'title' => $judul, 'gridProperties' => $grid,
            ]]];
        } else {
            $id = $tujuan['sheetId'];
            if ($grid['rowCount'] > $tujuan['gridProperties']['rowCount']
                || $grid['columnCount'] > $tujuan['gridProperties']['columnCount']) {
                $requests[] = ['updateSheetProperties' => [
                    'properties' => ['sheetId' => $id, 'gridProperties' => $grid],
                    'fields' => 'gridProperties.rowCount,gridProperties.columnCount',
                ]];
            }
        }

        // Dengan range penuh, updateCells mengosongkan nilai lama di bawah baris terakhir.
        $requests[] = ['updateCells' => [
            'range' => [
                'sheetId' => $id, 'startRowIndex' => 0, 'endRowIndex' => $grid['rowCount'],
                'startColumnIndex' => 0, 'endColumnIndex' => 13,
            ],
            'fields' => 'userEnteredValue', 'rows' => $rows,
        ]];
        Http::withToken($token)->post($url.':batchUpdate', compact('requests'))->throw();
    }

    /** Nama tab wajib dikutip tunggal ("Kel. Sadon" berspasi); kutip di dalam nama digandakan. */
    private function rentang(string $tab, string $sel): string
    {
        return "'".str_replace("'", "''", $tab)."'!".$sel;
    }

    /** @return list<list<string>> baris (sel kosong di ujung baris dan baris kosong di ujung rentang tidak dikirim) */
    private function baca(string $rentang): array
    {
        $r = Http::withToken($this->token())
            ->get(self::API.$this->sheetId().'/values:batchGet?ranges='.rawurlencode($rentang))
            ->throw();

        return $r->json('valueRanges.0.values') ?? [];
    }

    private function sheetId(): string
    {
        return config('services.monev.sheet_id') ?: throw new RuntimeException('MONEV_SHEET_ID kosong');
    }

    /** Token akses 1 jam, disimpan 50 menit. */
    private function token(): string
    {
        return Cache::remember('monev.google_token', 3000, function () {
            $jalur = (string) config('services.monev.sa_json');
            $sa = is_file($jalur) ? json_decode((string) file_get_contents($jalur), true) : null;
            if (! isset($sa['client_email'], $sa['private_key'])) {
                throw new RuntimeException('GOOGLE_SA_JSON tidak terbaca');
            }
            $aud = $sa['token_uri'] ?? 'https://oauth2.googleapis.com/token';
            $b64 = fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
            $kini = time();
            $isi = $b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])).'.'.$b64(json_encode([
                'iss' => $sa['client_email'], 'scope' => self::SCOPE, 'aud' => $aud, 'iat' => $kini, 'exp' => $kini + 3600,
            ]));
            if (! openssl_sign($isi, $ttd, $sa['private_key'], OPENSSL_ALGO_SHA256)) {
                throw new RuntimeException('kunci service account tidak sah');
            }

            return Http::asForm()->post($aud, [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $isi.'.'.$b64($ttd),
            ])->throw()->json('access_token') ?: throw new RuntimeException('token Google kosong');
        });
    }
}
