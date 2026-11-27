<?php

namespace Tests\Feature;

use App\Models\Daerah;
use App\Models\Desa;
use App\Models\Jamaah;
use App\Models\Kelompok;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class JenjangSantriTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $adminKelompok;

    private Kelompok $kelompok;

    private Kelompok $kelompokLain;

    private Kelompok $kelompokDesaLain;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['super_admin', 'admin', 'absensi'] as $role) {
            Role::findOrCreate($role);
        }

        $daerah = Daerah::create(['nama' => 'Kediri Selatan 1']);
        $desa = Desa::create(['daerah_id' => $daerah->id, 'nama' => 'Desa A']);
        $desaLain = Desa::create(['daerah_id' => $daerah->id, 'nama' => 'Desa B']);
        $this->kelompok = Kelompok::create(['desa_id' => $desa->id, 'nama' => 'Kelompok 1']);
        $this->kelompokLain = Kelompok::create(['desa_id' => $desa->id, 'nama' => 'Kelompok 2']);
        $this->kelompokDesaLain = Kelompok::create(['desa_id' => $desaLain->id, 'nama' => 'Kelompok 3']);

        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');

        $this->adminKelompok = User::factory()->create(['kelompok_id' => $this->kelompok->id]);
        $this->adminKelompok->assignRole('admin');
    }

    private function santri(string $nama, string $kategori = 'caberawit', ?string $jenjang = null, ?Kelompok $kelompok = null): Jamaah
    {
        return Jamaah::create([
            'kelompok_id' => ($kelompok ?? $this->kelompok)->id,
            'nama_lengkap' => $nama,
            'jenis_kelamin' => 'L',
            'kategori_usia' => $kategori,
            'jenjang' => $jenjang,
        ]);
    }

    private function payload(array $ganti = []): array
    {
        return $ganti + [
            'kelompok_id' => $this->kelompok->id,
            'nama_lengkap' => 'Santri Uji',
            'jenis_kelamin' => 'L',
            'kategori_usia' => 'caberawit',
        ];
    }

    public function test_caberawit_dengan_jenjang_praremaja_ditolak_dengan_pesan_berlabel(): void
    {
        $r = $this->actingAs($this->admin)->postJson('/api/jamaahs', $this->payload(['jenjang' => 'praremaja_1']))
            ->assertStatus(422);
        $this->assertStringContainsString('Pra Remaja SMP 1', $r->json('message'));
        $this->assertStringContainsString('Caberawit', $r->json('message'));

        $santri = $this->santri('Anak');
        $r = $this->actingAs($this->admin)->putJson("/api/jamaahs/{$santri->id}", $this->payload(['jenjang' => 'praremaja_1']))
            ->assertStatus(422);
        $this->assertStringContainsString('Pra Remaja SMP 1', $r->json('message'));
        $this->assertNull($santri->fresh()->jenjang);
    }

    public function test_kunci_jenjang_asal_ditolak_validasi(): void
    {
        $this->actingAs($this->admin)->postJson('/api/jamaahs', $this->payload(['jenjang' => 'kelas_9']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('jenjang');
    }

    public function test_jenjang_cocok_tersimpan_dan_kategori_tanpa_jenjang(): void
    {
        $this->actingAs($this->admin)->postJson('/api/jamaahs', $this->payload(['jenjang' => 'caberawit_3']))
            ->assertCreated();
        $this->assertDatabaseHas('jamaahs', ['nama_lengkap' => 'Santri Uji', 'jenjang' => 'caberawit_3']);

        $this->actingAs($this->admin)->postJson('/api/jamaahs', $this->payload(['kategori_usia' => 'menikah', 'jenjang' => 'caberawit_3']))
            ->assertStatus(422);
        $this->actingAs($this->admin)->postJson('/api/jamaahs', $this->payload(['nama_lengkap' => 'Sudah Menikah', 'kategori_usia' => 'menikah', 'jenjang' => null]))
            ->assertCreated();
    }

    public function test_update_kategori_berubah_mengosongkan_jenjang_yang_tidak_cocok(): void
    {
        $santri = $this->santri('Naik', 'caberawit', 'caberawit_6');

        // Kategori tetap, jenjang tidak dikirim: jenjang lama tetap.
        $this->actingAs($this->admin)->putJson("/api/jamaahs/{$santri->id}", $this->payload(['nama_lengkap' => 'Naik']))->assertOk();
        $this->assertSame('caberawit_6', $santri->fresh()->jenjang);

        // Kirim jenjang lama yang tidak cocok kategori baru: 422.
        $this->actingAs($this->admin)->putJson("/api/jamaahs/{$santri->id}", $this->payload(['nama_lengkap' => 'Naik', 'kategori_usia' => 'praremaja', 'jenjang' => 'caberawit_6']))
            ->assertStatus(422);
        $this->assertSame('caberawit_6', $santri->fresh()->jenjang);

        // Kategori pindah, jenjang tidak dikirim: dikosongkan.
        $this->actingAs($this->admin)->putJson("/api/jamaahs/{$santri->id}", $this->payload(['nama_lengkap' => 'Naik', 'kategori_usia' => 'praremaja']))->assertOk();
        $this->assertNull($santri->fresh()->jenjang);
    }

    public function test_update_kategori_pindah_dengan_jenjang_baru_dikirim_tidak_dikosongkan(): void
    {
        $santri = $this->santri('Lulus', 'caberawit', 'caberawit_6');

        $this->actingAs($this->admin)->putJson("/api/jamaahs/{$santri->id}", $this->payload(['nama_lengkap' => 'Lulus', 'kategori_usia' => 'praremaja', 'jenjang' => 'praremaja_1']))
            ->assertOk();
        $this->assertSame('praremaja_1', $santri->fresh()->jenjang);
    }

    public function test_massal_kunci_jenjang_asal_ditolak_validasi(): void
    {
        $a = $this->santri('A', 'caberawit', 'caberawit_1');

        $this->actingAs($this->admin)->patchJson('/api/jamaahs/jenjang', ['ids' => [$a->id], 'jenjang' => 'kelas_9'])
            ->assertStatus(422)->assertJsonValidationErrors('jenjang');
        $this->assertSame('caberawit_1', $a->fresh()->jenjang);
    }

    public function test_massal_tiga_santri_sukses_dan_tercatat_di_log(): void
    {
        $dipilih = [];
        $lain = [];
        foreach (range(1, 3) as $i) {
            $dipilih[] = $this->santri("Dipilih {$i}", 'caberawit', 'caberawit_1');
            $lain[] = $this->santri("Lain {$i}", 'caberawit', 'caberawit_1');
        }
        $sebelum = Activity::count();

        $this->actingAs($this->adminKelompok)->patchJson('/api/jamaahs/jenjang', [
            'ids' => collect($dipilih)->pluck('id')->all(),
            'jenjang' => 'caberawit_2',
        ])->assertOk()
            ->assertJsonPath('data.diatur', 3)
            ->assertJsonPath('message', '3 jamaah diatur ke Caberawit Kelas 2');

        foreach ($dipilih as $j) {
            $this->assertSame('caberawit_2', $j->fresh()->jenjang);
        }
        foreach ($lain as $j) {
            $this->assertSame('caberawit_1', $j->fresh()->jenjang);
        }

        $this->assertSame($sebelum + 3, Activity::count());
        $log = Activity::latest('id')->first();
        $this->assertSame('caberawit_1', $log->properties['old']['jenjang']);
        $this->assertSame('caberawit_2', $log->properties['attributes']['jenjang']);
    }

    public function test_massal_dengan_jamaah_kelompok_lain_403_dan_tidak_ada_yang_berubah(): void
    {
        $a = $this->santri('A', 'caberawit', 'caberawit_1');
        $b = $this->santri('B', 'caberawit', 'caberawit_1');
        $lainKelompok = $this->santri('C', 'caberawit', 'caberawit_1', $this->kelompokLain);
        $lainDesa = $this->santri('D', 'caberawit', 'caberawit_1', $this->kelompokDesaLain);

        foreach ([$lainKelompok, $lainDesa] as $asing) {
            $this->actingAs($this->adminKelompok)->patchJson('/api/jamaahs/jenjang', [
                'ids' => [$a->id, $b->id, $asing->id],
                'jenjang' => 'caberawit_4',
            ])->assertForbidden();
        }

        $this->assertSame(4, Jamaah::where('jenjang', 'caberawit_1')->count());
    }

    public function test_massal_id_tidak_ada_403(): void
    {
        $a = $this->santri('A', 'caberawit', 'caberawit_1');

        $this->actingAs($this->admin)->patchJson('/api/jamaahs/jenjang', ['ids' => [$a->id, 999999], 'jenjang' => 'caberawit_4'])
            ->assertForbidden();
        $this->assertSame('caberawit_1', $a->fresh()->jenjang);
    }

    public function test_massal_kategori_tidak_cocok_422_menyebut_nama_dan_tidak_menulis(): void
    {
        $a = $this->santri('Adik Caberawit', 'caberawit', 'caberawit_1');
        $b = $this->santri('Kakak Praremaja', 'praremaja', 'praremaja_1');
        $c = $this->santri('Adik Lagi', 'caberawit', 'caberawit_1');

        $r = $this->actingAs($this->admin)->patchJson('/api/jamaahs/jenjang', [
            'ids' => [$a->id, $b->id, $c->id],
            'jenjang' => 'caberawit_2',
        ])->assertStatus(422);

        $this->assertStringContainsString('Kakak Praremaja', $r->json('message'));
        $this->assertStringNotContainsString('Adik Lagi', $r->json('message'));
        $this->assertStringContainsString('Caberawit Kelas 2', $r->json('message'));
        $this->assertSame('caberawit_1', $a->fresh()->jenjang);
        $this->assertSame('praremaja_1', $b->fresh()->jenjang);
        $this->assertSame('caberawit_1', $c->fresh()->jenjang);
    }

    public function test_massal_role_absensi_403(): void
    {
        $a = $this->santri('A', 'caberawit', 'caberawit_1');
        $absensi = User::factory()->create();
        $absensi->assignRole('absensi');

        $this->actingAs($absensi)->patchJson('/api/jamaahs/jenjang', ['ids' => [$a->id], 'jenjang' => 'caberawit_2'])
            ->assertForbidden();
        $this->assertSame('caberawit_1', $a->fresh()->jenjang);
    }

    public function test_massal_jenjang_null_mengosongkan_dan_rute_tidak_tertelan_apiresource(): void
    {
        $a = $this->santri('A', 'caberawit', 'caberawit_1');
        $b = $this->santri('B', 'praremaja', 'praremaja_2');

        $r = $this->actingAs($this->admin)->patchJson('/api/jamaahs/jenjang', ['ids' => [$a->id, $b->id], 'jenjang' => null]);

        $this->assertNotContains($r->status(), [404, 405]);
        $r->assertOk()->assertJsonPath('data.diatur', 2);
        $this->assertNull($a->fresh()->jenjang);
        $this->assertNull($b->fresh()->jenjang);
    }

    public function test_filter_jenjang_di_daftar_dan_ekspor(): void
    {
        $this->santri('Zeta', 'caberawit', 'caberawit_2');
        $this->santri('Yani', 'caberawit', 'caberawit_4');
        $this->santri('Xena', 'caberawit', 'caberawit_2');
        $this->santri('Wira', 'caberawit', null);
        $this->santri('Vino', 'praremaja', 'praremaja_1');

        $nama = collect($this->actingAs($this->admin)->getJson('/api/jamaahs?jenjang=caberawit_2')
            ->assertOk()->json('data.data'))->pluck('nama_lengkap')->sort()->values()->all();
        $this->assertSame(['Xena', 'Zeta'], $nama);

        $berkas = $this->actingAs($this->admin)->get('/api/jamaahs/ekspor?jenjang=caberawit_2')
            ->assertOk()
            ->assertDownload('jamaah-caberawit_2.xlsx')
            ->streamedContent();

        $baris = $this->bacaBaris($berkas);
        $header = $baris[0];
        $this->assertSame(1, count(array_keys($header, 'jenjang', true)));
        $iJenjang = array_search('jenjang', $header, true);
        $iNama = array_search('nama_lengkap', $header, true);

        $data = array_slice($baris, 1);
        $this->assertCount(2, $data);
        foreach ($data as $b) {
            $this->assertSame('Caberawit Kelas 2', ($b[$iJenjang] ?? null));
        }
        $this->assertSame(['Xena', 'Zeta'], collect($data)->pluck($iNama)->sort()->values()->all());
    }

    /** Saringan tak dikenal tidak masuk nama berkas ("/" dan "%" dulu 500); L = laki-laki. */
    public function test_nama_berkas_ekspor_hanya_dari_kunci_dikenal(): void
    {
        $this->actingAs($this->admin)->get('/api/jamaahs/ekspor?jenjang=a/b&kategori_usia=x%25y')
            ->assertOk()->assertDownload('jamaah.xlsx');
        $this->actingAs($this->admin)->get('/api/jamaahs/ekspor?kategori_usia=caberawit&jenjang=caberawit_1&jenis_kelamin=L')
            ->assertOk()->assertDownload('jamaah-caberawit-caberawit_1-laki-laki.xlsx');
        $this->actingAs($this->admin)->get('/api/jamaahs/ekspor?jenis_kelamin=P')
            ->assertOk()->assertDownload('jamaah-perempuan.xlsx');
    }

    /** Baris-baris sheet pertama xlsx sebagai array nilai teks, urut kolom. */
    private function bacaBaris(string $isi): array
    {
        $berkas = tempnam(sys_get_temp_dir(), 'xlsx');
        file_put_contents($berkas, $isi);
        $zip = new \ZipArchive;
        $zip->open($berkas);
        $lembar = simplexml_load_string($zip->getFromName('xl/worksheets/sheet1.xml'));
        $bersama = [];
        if ($xml = $zip->getFromName('xl/sharedStrings.xml')) {
            foreach (simplexml_load_string($xml)->si as $si) {
                $bersama[] = (string) $si->t.collect($si->r ?? [])->map(fn ($r) => (string) $r->t)->implode('');
            }
        }
        $zip->close();
        unlink($berkas);

        $hasil = [];
        foreach ($lembar->sheetData->row as $row) {
            $nilai = [];
            foreach ($row->c as $c) {
                $tipe = (string) $c['t'];
                // Sel kosong dilewati penulisnya: posisi kolom diambil dari referensi selnya.
                $kolom = 0;
                foreach (str_split(preg_replace('/\d+/', '', (string) $c['r'])) as $huruf) {
                    $kolom = $kolom * 26 + ord($huruf) - 64;
                }
                $nilai[$kolom - 1] = match ($tipe) {
                    's' => $bersama[(int) $c->v] ?? null,
                    'inlineStr' => (string) $c->is->t,
                    default => isset($c->v) ? (string) $c->v : null,
                };
            }
            $hasil[] = $nilai;
        }

        return $hasil;
    }
}
