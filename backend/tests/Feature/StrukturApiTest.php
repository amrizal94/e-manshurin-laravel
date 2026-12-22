<?php

namespace Tests\Feature;

use App\Models\Daerah;
use App\Models\Desa;
use App\Models\Kelompok;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class StrukturApiTest extends TestCase
{
    use RefreshDatabase;

    private Daerah $daerah;
    private Desa $desa;
    private Kelompok $kelompok;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['super_admin', 'admin', 'absensi'] as $role) {
            Role::findOrCreate($role);
        }

        $this->daerah = Daerah::create(['nama' => 'Kediri Selatan 1']);
        $this->desa = Desa::create(['daerah_id' => $this->daerah->id, 'nama' => 'Desa A']);
        $this->kelompok = Kelompok::create(['desa_id' => $this->desa->id, 'nama' => 'Kelompok 1']);
    }

    public function test_admin_desa_tidak_bisa_lihat_desa_lain(): void
    {
        $desaLain = Desa::create(['daerah_id' => $this->daerah->id, 'nama' => 'Desa Lain']);

        $adminDesa = User::factory()->create(['desa_id' => $this->desa->id]);
        $adminDesa->assignRole('admin');

        $response = $this->actingAs($adminDesa)->getJson('/api/desas')->assertOk();
        $ids = collect($response->json('data'))->pluck('id');
        $this->assertTrue($ids->contains($this->desa->id));
        $this->assertFalse($ids->contains($desaLain->id));
    }

    public function test_akun_absensi_desa_membaca_kelompok_desanya_saja_tanpa_bisa_mengubah(): void
    {
        $desaLain = Desa::create(['daerah_id' => $this->daerah->id, 'nama' => 'Desa Lain']);
        $kelompokLain = Kelompok::create(['desa_id' => $desaLain->id, 'nama' => 'Kelompok Lain']);
        $absensiDesa = User::factory()->create(['desa_id' => $this->desa->id]);
        $absensiDesa->assignRole('absensi');

        $ids = collect($this->actingAs($absensiDesa)->getJson('/api/kelompoks')->assertOk()->json('data'))->pluck('id');
        $this->assertEquals([$this->kelompok->id], $ids->all());
        $this->assertNotContains($kelompokLain->id, $ids);

        $this->actingAs($absensiDesa)->postJson('/api/kelompoks', ['desa_id' => $this->desa->id, 'nama' => 'Baru'])->assertForbidden();
        $this->actingAs($absensiDesa)->putJson("/api/kelompoks/{$this->kelompok->id}", ['nama' => 'Ganti'])->assertForbidden();
    }

    public function test_admin_desa_tidak_bisa_bikin_kelompok_di_desa_lain(): void
    {
        $desaLain = Desa::create(['daerah_id' => $this->daerah->id, 'nama' => 'Desa Lain']);

        $adminDesa = User::factory()->create(['desa_id' => $this->desa->id]);
        $adminDesa->assignRole('admin');

        $this->actingAs($adminDesa)->postJson('/api/kelompoks', [
            'desa_id' => $desaLain->id,
            'nama' => 'Kelompok Susupan',
        ])->assertForbidden();
    }

    public function test_admin_kelompok_tidak_bisa_edit_kelompok_lain(): void
    {
        $kelompokLain = Kelompok::create(['desa_id' => $this->desa->id, 'nama' => 'Kelompok Lain']);

        $adminKelompok = User::factory()->create(['kelompok_id' => $this->kelompok->id]);
        $adminKelompok->assignRole('admin');

        $this->actingAs($adminKelompok)->putJson("/api/kelompoks/{$kelompokLain->id}", [
            'desa_id' => $this->desa->id,
            'nama' => 'Diganti',
        ])->assertForbidden();
    }

    public function test_admin_kelompok_tidak_bisa_pindahkan_kelompok_ke_desa_lain(): void
    {
        $desaLain = Desa::create(['daerah_id' => $this->daerah->id, 'nama' => 'Desa Lain']);

        $adminKelompok = User::factory()->create(['kelompok_id' => $this->kelompok->id]);
        $adminKelompok->assignRole('admin');

        $this->actingAs($adminKelompok)->putJson("/api/kelompoks/{$this->kelompok->id}", [
            'desa_id' => $desaLain->id,
            'nama' => 'Kelompok 1',
        ])->assertForbidden();
    }

    public function test_admin_kelompok_tidak_bisa_edit_desa_ancestornya(): void
    {
        $adminKelompok = User::factory()->create(['kelompok_id' => $this->kelompok->id]);
        $adminKelompok->assignRole('admin');

        $this->actingAs($adminKelompok)->putJson("/api/desas/{$this->desa->id}", [
            'daerah_id' => $this->daerah->id,
            'nama' => 'Diganti',
        ])->assertForbidden();
    }

    public function test_admin_desa_tidak_bisa_edit_daerah(): void
    {
        $adminDesa = User::factory()->create(['desa_id' => $this->desa->id]);
        $adminDesa->assignRole('admin');

        $this->actingAs($adminDesa)->putJson("/api/daerahs/{$this->daerah->id}", [
            'nama' => 'Diganti',
        ])->assertForbidden();
    }

    public function test_admin_desa_dan_kelompok_tidak_bisa_hapus_kelompok_sendiri(): void
    {
        foreach ([['desa_id' => $this->desa->id], ['kelompok_id' => $this->kelompok->id]] as $cakupan) {
            $admin = User::factory()->create($cakupan);
            $admin->assignRole('admin');
            $this->actingAs($admin)->deleteJson("/api/kelompoks/{$this->kelompok->id}")->assertForbidden();
            $this->assertModelExists($this->kelompok);
        }
    }

    public function test_admin_daerah_hanya_bisa_hapus_kelompok_di_daerahnya(): void
    {
        $lain = Daerah::create(['nama' => 'Daerah Lain']);
        $adminLain = User::factory()->create(['daerah_id' => $lain->id]);
        $adminLain->assignRole('admin');
        $url = "/api/kelompoks/{$this->kelompok->id}";
        $this->actingAs($adminLain)->deleteJson($url)->assertForbidden();
        $this->assertModelExists($this->kelompok);

        $admin = User::factory()->create(['daerah_id' => $this->daerah->id]);
        $admin->assignRole('admin');
        $this->actingAs($admin)->deleteJson($url)->assertOk();
        $this->assertModelMissing($this->kelompok);
    }

    public function test_hapus_desa_khusus_admin_daerah_dan_hapus_daerah_khusus_super_admin(): void
    {
        $lain = Daerah::create(['nama' => 'Daerah Lain']);
        $sebagai = function (array $cakupan, string $role = 'admin') {
            $user = User::factory()->create($cakupan);
            $user->assignRole($role);

            return $this->actingAs($user);
        };
        $desa = "/api/desas/{$this->desa->id}";
        $daerah = "/api/daerahs/{$this->daerah->id}";

        foreach ([['desa_id' => $this->desa->id], ['kelompok_id' => $this->kelompok->id], ['daerah_id' => $lain->id]] as $cakupan) {
            $sebagai($cakupan)->deleteJson($desa)->assertForbidden();
            $this->deleteJson($daerah)->assertForbidden();
        }
        $sebagai(['daerah_id' => $this->daerah->id])->deleteJson($daerah)->assertForbidden();
        $this->assertModelExists($this->kelompok);

        $this->deleteJson($desa)->assertOk();
        $this->assertModelMissing($this->desa);
        $sebagai([], 'super_admin')->deleteJson($daerah)->assertOk();
        $this->assertModelMissing($this->daerah);
    }

    public function test_super_admin_bisa_kelola_semua_struktur(): void
    {
        $superAdmin = User::factory()->create();
        $superAdmin->assignRole('super_admin');

        $this->actingAs($superAdmin)->postJson('/api/kelompoks', [
            'desa_id' => $this->desa->id,
            'nama' => 'Kelompok Baru',
        ])->assertCreated();

        $this->deleteJson("/api/kelompoks/{$this->kelompok->id}")->assertOk();
        $this->assertModelMissing($this->kelompok);
    }
}
