<?php

namespace Tests\Feature;

use App\Models\Daerah;
use App\Models\Desa;
use App\Models\Kelompok;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class KoordinatorWaApiTest extends TestCase
{
    use RefreshDatabase;

    private Kelompok $kelompok;

    private Kelompok $lain;

    protected function setUp(): void
    {
        parent::setUp();

        $daerah = Daerah::create(['nama' => 'Daerah Rekaan']);
        $desa = Desa::create(['nama' => 'Desa Rekaan', 'daerah_id' => $daerah->id]);
        $this->kelompok = Kelompok::create(['nama' => 'Kelompok Rekaan A', 'desa_id' => $desa->id]);
        $this->lain = Kelompok::create(['nama' => 'Kelompok Rekaan B', 'desa_id' => $desa->id]);
        $this->masuk(['desa_id' => $desa->id]);
    }

    private function masuk(array $cakupan, string $role = 'admin'): void
    {
        $user = User::factory()->create($cakupan);
        $user->assignRole(Role::findOrCreate($role, 'web'));
        $this->actingAs($user, 'sanctum');
    }

    private function url(Kelompok $kelompok): string
    {
        return "/api/kelompoks/{$kelompok->id}/koordinator-wa";
    }

    private function tambah(Kelompok $kelompok, string $nomor)
    {
        return $this->postJson($this->url($kelompok), ['nama' => 'Koordinator Rekaan', 'no_hp' => $nomor]);
    }

    public function test_nomor_dinormalisasi_duplikat_ditolak_dalam_kelompok_dan_boleh_lintas_kelompok(): void
    {
        $id = $this->tambah($this->kelompok, '081200000001')->assertCreated()
            ->assertJsonPath('data.no_hp', '6281200000001')->json('data.id');
        foreach (['+62 812-0000-0001', '6281200000001', '62 812 0000 0001'] as $nomor) {
            $this->tambah($this->kelompok, $nomor)->assertUnprocessable()->assertJsonValidationErrors('no_hp');
        }
        $this->tambah($this->lain, '+62 812-0000-0001')->assertCreated()->assertJsonPath('data.no_hp', '6281200000001');
        $this->getJson($this->url($this->kelompok))->assertOk()->assertJsonCount(1, 'data.koordinator');
        $this->deleteJson($this->url($this->lain)."/{$id}")->assertNotFound();
        $this->deleteJson($this->url($this->kelompok)."/{$id}")->assertOk();
        $this->assertDatabaseCount('koordinator_was', 1);
    }

    public function test_ubah_nama_hanya_mengubah_nama_dalam_cakupan(): void
    {
        $id = $this->tambah($this->kelompok, '081200000001')->assertCreated()->json('data.id');
        $url = $this->url($this->kelompok)."/{$id}";
        $data = ['nama' => 'Nama Baru', 'no_hp' => '081200000002'];
        $this->patchJson($url, $data)->assertOk()->assertJsonPath('data.nama', 'Nama Baru');
        $this->patchJson($url, ['nama' => ''])->assertUnprocessable()->assertJsonValidationErrors('nama');
        $this->patchJson($this->url($this->lain)."/{$id}", $data)->assertNotFound();

        $this->masuk(['kelompok_id' => $this->lain->id]);
        $this->patchJson($url, $data)->assertForbidden();
        $this->masuk(['kelompok_id' => $this->kelompok->id], 'absensi');
        $this->patchJson($url, $data)->assertForbidden();
        $this->assertDatabaseHas('koordinator_was', ['id' => $id, 'nama' => 'Nama Baru', 'no_hp' => '6281200000001']);
    }

    public function test_akses_mengikuti_peran_dan_cakupan_kelompok(): void
    {
        $this->masuk(['kelompok_id' => $this->kelompok->id]);
        $this->getJson($this->url($this->kelompok))->assertOk();
        $this->getJson($this->url($this->lain))->assertForbidden();
        $this->tambah($this->lain, '081200000001')->assertForbidden();
        $this->deleteJson($this->url($this->lain).'/1')->assertForbidden();
        $this->postJson("/api/kelompoks/{$this->lain->id}/kode-daftar")->assertForbidden();

        $this->masuk(['kelompok_id' => $this->kelompok->id], 'absensi');
        $this->getJson($this->url($this->kelompok))->assertForbidden();
        $this->postJson('/api/koordinator-wa/tempel', ['teks' => 'rekaan'])->assertForbidden();
    }

    public function test_tempel_massal_melaporkan_galat_per_baris_dan_menyimpan_baris_valid(): void
    {
        $this->masuk(['kelompok_id' => $this->kelompok->id]);
        $teks = implode("\r\n", [
            '',
            'Kelompok Rekaan A, 081200000001, Koordinator Rekaan A',
            'Kelompok Rekaan B, 081200000002, Koordinator Rekaan B',
            'format salah',
            '',
            'Kelompok Rekaan A, salah, Koordinator Rekaan C',
            'Kelompok Rekaan A, 62 812-0000-0003, Koordinator Rekaan D',
            'Kelompok Rekaan A, +62 81200000001, Koordinator Rekaan E',
            'kelompok rekaan a, 081200000004, Koordinator Rekaan F',
        ]);
        $hasil = $this->postJson('/api/koordinator-wa/tempel', compact('teks'))->assertOk()
            ->assertJsonPath('data.masuk', 2);
        $this->assertSame([3, 4, 6, 8, 9], array_column($hasil->json('data.gagal'), 'baris'));
        $this->assertDatabaseCount('koordinator_was', 2);
    }

    public function test_kode_unik_dan_kode_lama_hilang_saat_diganti(): void
    {
        $url = "/api/kelompoks/{$this->kelompok->id}/kode-daftar";
        $lama = $this->postJson($url, ['kedaluwarsa_at' => now()->addDay()->toIso8601String()])
            ->assertOk()->json('data.kode_daftar');
        $this->assertMatchesRegularExpression('/^[A-HJ-NP-Z2-9]{6}$/', $lama);
        $lain = $this->postJson("/api/kelompoks/{$this->lain->id}/kode-daftar")->assertOk()->json('data.kode_daftar');
        $this->assertNotSame($lama, $lain);

        $baru = $this->postJson($url)->assertOk()->assertJsonPath('data.kedaluwarsa_at', null)->json('data.kode_daftar');
        $this->assertNotSame($lama, $baru);
        $this->assertNotSame($lain, $baru);
        $this->assertDatabaseMissing('kelompoks', ['kode_daftar' => $lama]);
        $this->getJson($this->url($this->kelompok))->assertOk()->assertJsonPath('data.kode_daftar', $baru);
    }
}
