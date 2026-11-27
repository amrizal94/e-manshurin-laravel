<?php

namespace Tests\Unit;

use App\Models\LaporanBulanan;
use App\Support\SheetsMonev;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Klien Sheets Monev: semua HTTP palsu, kunci RSA dibuat tes. */
class SheetsMonevTest extends TestCase
{
    private string $publik;

    private string $berkas;

    private string $cnf;

    /** PHP Windows tanpa openssl.cnf gagal membuat kunci; cnf minimal cukup. */
    private function kunciBaru(): \OpenSSLAsymmetricKey
    {
        return openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'config' => $this->cnf]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->cnf = tempnam(sys_get_temp_dir(), 'cnf');
        file_put_contents($this->cnf, "[req]\ndistinguished_name=dn\n[dn]\n");
        $kunci = $this->kunciBaru();
        openssl_pkey_export($kunci, $privat, null, ['config' => $this->cnf]);
        $this->publik = openssl_pkey_get_details($kunci)['key'];
        $this->berkas = tempnam(sys_get_temp_dir(), 'sa');
        file_put_contents($this->berkas, json_encode([
            'client_email' => 'monev@uji.iam.gserviceaccount.com',
            'private_key' => $privat,
            'token_uri' => 'https://oauth2.googleapis.com/token',
        ]));
        config(['services.monev.sheet_id' => 'SHEET1', 'services.monev.sa_json' => $this->berkas]);
    }

    protected function tearDown(): void
    {
        @unlink($this->berkas);
        @unlink($this->cnf);
        parent::tearDown();
    }

    /** Http palsu: token + batchGet berisi $baris + batchUpdate kosong. */
    private function palsu(array $baris = []): void
    {
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'tok-1', 'expires_in' => 3599]),
            'sheets.googleapis.com/*values:batchGet*' => Http::response(['valueRanges' => [['values' => $baris]]]),
            'sheets.googleapis.com/*values:batchUpdate' => Http::response(['totalUpdatedCells' => 15]),
        ]);
    }

    private function laporan(array $ubah = []): LaporanBulanan
    {
        $l = new LaporanBulanan(array_merge([
            'jenjang' => 'caberawit_3', 'bulan' => '2026-07-01', 'tahun_pelajaran' => '2026/2027',
            'guru_nama' => 'Ust. Ahmad', 'jumlah_santri' => 20, 'pertemuan_terlaksana' => 8, 'rata_hadir' => 17.5,
            'persen_materi' => 86, 'nilai_rata' => 78, 'jumlah_tuntas' => 16, 'lulus_munaqosah' => null,
            'kendala' => 'Waktu KBM terbatas', 'uraian' => 'KBM 2x sepekan', 'tindak_lanjut' => 'Tambah hari Ahad',
        ], $ubah));
        $l->updated_at = Carbon::parse('2026-08-02 18:30:00', 'UTC'); // 3 Agustus 01.30 WIB

        return $l;
    }

    /** Badan batchUpdate yang terkirim. */
    private function kiriman(): array
    {
        $r = Http::recorded(fn (Request $r) => str_contains($r->url(), 'batchUpdate'))->first();
        $this->assertNotNull($r, 'batchUpdate tidak terkirim');

        return $r[0]->data();
    }

    public function test_jwt_ditandatangani_kunci_service_account_dan_token_disimpan(): void
    {
        $this->palsu();
        $monev = new SheetsMonev;
        $monev->baris('Kel. Sadon', $this->laporan());
        $monev->baris('Kel. Sadon', $this->laporan());

        $token = Http::recorded(fn (Request $r) => str_contains($r->url(), 'oauth2'));
        $this->assertCount(1, $token, 'token kedua harus dari cache');
        $minta = $token->first()[0];
        $this->assertSame('urn:ietf:params:oauth:grant-type:jwt-bearer', $minta['grant_type']);

        $this->assertMatchesRegularExpression('/^[\w-]+\.[\w-]+\.[\w-]+$/', $minta['assertion'], 'base64url tanpa padding');
        [$kepala, $isi, $ttd] = explode('.', $minta['assertion']);
        $dekode = fn (string $s) => base64_decode(strtr($s, '-_', '+/'));
        $this->assertSame(1, openssl_verify("$kepala.$isi", $dekode($ttd), $this->publik, OPENSSL_ALGO_SHA256));
        $this->assertSame(['alg' => 'RS256', 'typ' => 'JWT'], json_decode($dekode($kepala), true));
        $klaim = json_decode($dekode($isi), true);
        $this->assertSame('monev@uji.iam.gserviceaccount.com', $klaim['iss']);
        $this->assertSame('https://www.googleapis.com/auth/spreadsheets', $klaim['scope']);
        $this->assertSame('https://oauth2.googleapis.com/token', $klaim['aud']);
        $this->assertSame(3600, $klaim['exp'] - $klaim['iat']);

        $baca = Http::recorded(fn (Request $r) => str_contains($r->url(), 'batchGet'))->first()[0];
        $this->assertSame('Bearer tok-1', $baca->header('Authorization')[0]);
    }

    public function test_jwt_dari_kunci_lain_tidak_lolos_verifikasi(): void
    {
        $this->palsu();
        (new SheetsMonev)->baris('Kel. Sadon', $this->laporan());
        $lain = openssl_pkey_get_details($this->kunciBaru())['key'];
        [$kepala, $isi, $ttd] = explode('.', Http::recorded()->first()[0]['assertion']);
        $this->assertSame(0, openssl_verify("$kepala.$isi", base64_decode(strtr($ttd, '-_', '+/')), $lain, OPENSSL_ALGO_SHA256));
    }

    public function test_nama_tab_dikutip_tunggal(): void
    {
        $this->palsu();
        (new SheetsMonev)->baris('Kel. Sadon', $this->laporan());
        (new SheetsMonev)->baris("Kel. Jum'at", $this->laporan());

        $url = Http::recorded(fn (Request $r) => str_contains($r->url(), 'batchGet'))
            ->map(fn ($r) => urldecode($r[0]->url()))->values();
        $this->assertStringEndsWith("/SHEET1/values:batchGet?ranges='Kel. Sadon'!A8:S300", $url[0]);
        $this->assertStringEndsWith("?ranges='Kel. Jum''at'!A8:S300", $url[1]);
    }

    /** Baris tab milik laporan() bawaan: A..G (kunci di B, C, F; guru di G). */
    private function isiLaporan(array $ubah = []): array
    {
        return array_replace(['03/08/2026', 'Juli', '2026/2027', 'Wonokasian', 'Sadon', 'Caberawit Kelas 3', 'Ust. Ahmad'], $ubah);
    }

    private function baris(?LaporanBulanan $l = null): ?int
    {
        return (new SheetsMonev)->baris('Kel. Sadon', $l ?? $this->laporan());
    }

    public function test_baris_kosong_pertama_dan_rentang_baca_dikutip(): void
    {
        $this->palsu([['03/08/2026'], ['04/08/2026'], ['05/08/2026']]); // A8-A10 terisi
        $this->assertSame(11, $this->baris());

        $url = urldecode(Http::recorded(fn (Request $r) => str_contains($r->url(), 'batchGet'))->first()[0]->url());
        $this->assertStringEndsWith("ranges='Kel. Sadon'!A8:S300", $url);
        $this->assertCount(1, Http::recorded(fn (Request $r) => str_contains($r->url(), 'batchGet')), 'satu kali baca');
    }

    public function test_baris_kosong_di_tengah_dan_baris_tanpa_tanggal(): void
    {
        // baris 9 kosong (dikirim []); baris 8 tanpa tanggal tapi berisi bulan lain = milik orang
        $this->palsu([['', 'Agustus', '2026/2027'], [], ['05/08/2026']]);
        $this->assertSame(9, $this->baris());
    }

    public function test_baris_spasi_saja_dianggap_kosong(): void
    {
        $this->palsu([['03/08/2026'], ['', ' ', '']]);
        $this->assertSame(9, $this->baris());
    }

    public function test_tab_penuh_null(): void
    {
        $this->palsu(array_fill(0, 293, ['x'])); // baris 8..300
        $this->assertNull($this->baris());
    }

    public function test_baris_300_terakhir_dipakai(): void
    {
        $this->palsu(array_fill(0, 292, ['x'])); // baris 300 masih kosong
        $this->assertSame(300, $this->baris());
    }

    public function test_tersimpan_cocok_dipakai_walau_guru_beda(): void
    {
        $rows = array_fill(0, 5, ['x']);
        $rows[4] = $this->isiLaporan([6 => 'Ust. Lama']); // baris 12
        $this->palsu($rows);
        $this->assertSame(12, $this->baris($this->laporan(['sheet_baris' => 12])));
    }

    public function test_dua_baris_cocok_tersimpan_menang_tanpa_tersimpan_yang_pertama(): void
    {
        $rows = array_fill(0, 5, ['x']);
        $rows[1] = $this->isiLaporan(); // baris 9
        $rows[4] = $this->isiLaporan(); // baris 12
        $this->palsu($rows);
        $this->assertSame(12, $this->baris($this->laporan(['sheet_baris' => 12])));
        $this->assertSame(9, $this->baris($this->laporan(['sheet_baris' => null])));
    }

    public function test_tersimpan_tak_cocok_pakai_baris_cocok_lain(): void
    {
        $rows = array_fill(0, 6, ['x']);
        $rows[1] = $this->isiLaporan([1 => 'Juni']); // baris 9: laporan lain
        $rows[5] = $this->isiLaporan(); // baris 13
        $this->palsu($rows);
        $this->assertSame(13, $this->baris($this->laporan(['sheet_baris' => 9])));
    }

    public static function kunciBeda(): array
    {
        return ['hanya B (bulan)' => [1, 'Agustus'], 'hanya C (tahun pelajaran)' => [2, '2025/2026'],
            'hanya F (jenjang)' => [5, 'Caberawit Kelas 4']];
    }

    #[DataProvider('kunciBeda')]
    public function test_kunci_beda_hanya_di_satu_kolom_tidak_cocok(int $kolom, string $nilai): void
    {
        $this->palsu([$this->isiLaporan([$kolom => $nilai])]); // hanya baris 8, kunci beda
        $this->assertSame(9, $this->baris($this->laporan(['sheet_baris' => 8])));
    }

    public function test_sel_bersepasi_di_kunci_tetap_cocok(): void
    {
        $this->palsu([$this->isiLaporan([1 => ' Juli ', 2 => '2026/2027 ', 5 => ' Caberawit Kelas 3'])]);
        $this->assertSame(8, $this->baris());
    }

    public function test_tersimpan_di_luar_rentang_diabaikan(): void
    {
        $this->palsu([['x'], ['x']]); // baris 8-9 terisi, 10 kosong
        $this->assertSame(10, $this->baris($this->laporan(['sheet_baris' => 5])));
        $this->assertSame(10, $this->baris($this->laporan(['sheet_baris' => 301])));
    }

    public function test_baris_pendek_tidak_galat(): void
    {
        // API membuang sel kosong di ujung baris: indeks 5 tidak ada
        $this->palsu([['03/08/2026', 'Juli']]);
        $this->assertSame(9, $this->baris());
    }

    public function test_tulis_hanya_kolom_isian(): void
    {
        $this->palsu();
        (new SheetsMonev)->tulis('Kel. Sadon', 12, $this->laporan());

        $kirim = $this->kiriman();
        $this->assertSame('USER_ENTERED', $kirim['valueInputOption']);
        $rentang = array_column($kirim['data'], 'range');
        $this->assertSame([
            "'Kel. Sadon'!A12:C12", "'Kel. Sadon'!F12:J12", "'Kel. Sadon'!L12:N12", "'Kel. Sadon'!P12:S12",
        ], $rentang);

        $kolom = [];
        foreach ($kirim['data'] as $d) {
            $this->assertMatchesRegularExpression('/!([A-S])12:([A-S])12$/', $d['range']);
            preg_match('/!([A-S])12:([A-S])12$/', $d['range'], $m);
            $this->assertCount(1, $d['values']);
            $this->assertCount(ord($m[2]) - ord($m[1]) + 1, $d['values'][0], $d['range']);
            $kolom = array_merge($kolom, range($m[1], $m[2]));
        }
        $this->assertSame([], array_intersect($kolom, ['D', 'E', 'K', 'O']), 'kolom rumus tertulis');
        $this->assertCount(15, array_unique($kolom));
    }

    public function test_isi_sel_angka_tanggal_teks(): void
    {
        $this->palsu();
        (new SheetsMonev)->tulis('Kel. Sadon', 8, $this->laporan());

        $nilai = array_merge(...array_map(fn ($d) => $d['values'][0], $this->kiriman()['data']));
        $this->assertSame([
            '03/08/2026', "'Juli", "'2026/2027",
            "'Caberawit Kelas 3", "'Ust. Ahmad", 20, 8, 17.5,
            0.86, 78.0, 16,
            '', "'Waktu KBM terbatas", "'KBM 2x sepekan", "'Tambah hari Ahad",
        ], $nilai);
    }

    public function test_kosong_dikirim_string_kosong_dan_rumus_jadi_teks(): void
    {
        $this->palsu();
        (new SheetsMonev)->tulis('Kel. Sadon', 8, $this->laporan([
            'bulan' => '2026-12-01', 'persen_materi' => null, 'nilai_rata' => null, 'jumlah_tuntas' => null,
            'lulus_munaqosah' => 5, 'uraian' => '=IMPORTXML("x")', 'tindak_lanjut' => '',
        ]));

        $nilai = array_merge(...array_map(fn ($d) => $d['values'][0], $this->kiriman()['data']));
        $this->assertSame("'Desember", $nilai[1]);
        $this->assertSame(['', '', ''], array_slice($nilai, 8, 3));
        $this->assertSame(5, $nilai[11]);
        $this->assertSame("'=IMPORTXML(\"x\")", $nilai[13]);
        $this->assertSame('', $nilai[14]);
    }

    public function test_galat_api_dilempar(): void
    {
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'tok-1']),
            'sheets.googleapis.com/*' => Http::response(['error' => ['message' => 'internal']], 500),
        ]);
        $this->expectException(RequestException::class);
        (new SheetsMonev)->tulis('Kel. Sadon', 8, $this->laporan());
    }

    public function test_galat_baca_dilempar_bukan_baris_kosong(): void
    {
        // tanpa throw, jawaban 500 terbaca "tanpa baris" = baris 8 milik orang ditimpa
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'tok-1']),
            'sheets.googleapis.com/*' => Http::response(['error' => ['message' => 'internal']], 500),
        ]);
        $this->expectException(RequestException::class);
        $this->baris();
    }

    public function test_kunci_tak_terbaca_dilempar_tanpa_http(): void
    {
        Http::fake();
        config(['services.monev.sa_json' => $this->berkas.'.tidak-ada']);
        try {
            $this->baris();
            $this->fail('harus melempar');
        } catch (\RuntimeException $e) {
            $this->assertSame('GOOGLE_SA_JSON tidak terbaca', $e->getMessage());
        }
        Http::assertNothingSent();
    }
}
