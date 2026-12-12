<?php

namespace Tests\Feature;

use App\Models\Daerah;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SettingApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['super_admin', 'admin', 'absensi'] as $role) {
            Role::findOrCreate($role);
        }
    }

    private function user(string $peran): User
    {
        // Admin di tes ini tingkat daerah: hanya tingkat itu (dan super admin) yang boleh mengubah.
        $user = User::factory()->create($peran === 'admin' ? ['daerah_id' => Daerah::create(['nama' => 'Daerah Uji '.uniqid()])->id] : []);
        $user->assignRole($peran);

        return $user;
    }

    public function test_hanya_super_admin_dan_admin_daerah_yang_bisa_mengubah(): void
    {
        $daerah = Daerah::create(['nama' => 'Daerah A']);
        $desa = $daerah->desas()->create(['nama' => 'Desa A']);
        $kelompok = $desa->kelompoks()->create(['nama' => 'Kelompok A']);
        $url = '/api/settings/'.Setting::BOT_WA_AKTIF;

        foreach ([['desa_id' => $desa->id], ['kelompok_id' => $kelompok->id]] as $lingkup) {
            $admin = User::factory()->create($lingkup);
            $admin->assignRole('admin');
            $this->actingAs($admin)->putJson($url, ['value' => '1'])->assertForbidden();
        }
        $this->assertDatabaseMissing('settings', ['key' => Setting::BOT_WA_AKTIF]);

        foreach ([$this->user('super_admin'), $this->user('admin')] as $boleh) {
            $this->actingAs($boleh)->putJson($url, ['value' => '1'])->assertOk();
        }
    }

    public function test_admin_bisa_baca_dan_ubah_template_wa(): void
    {
        $admin = $this->user('admin');

        $this->actingAs($admin)->putJson('/api/settings/' . Setting::WA_REPLY_TEMPLATE, [
            'value' => 'Terima kasih, izin {nama} tercatat.',
        ])->assertOk();

        $this->actingAs($admin)->getJson('/api/settings')
            ->assertOk()
            ->assertJsonPath('data.' . Setting::WA_REPLY_TEMPLATE, 'Terima kasih, izin {nama} tercatat.');
    }

    public function test_pengaturan_yang_belum_pernah_disimpan_memakai_bawaannya(): void
    {
        $this->actingAs($this->user('admin'))->getJson('/api/settings')
            ->assertOk()
            ->assertJsonPath('data.' . Setting::SUARA_ABSEN, Setting::BAWAAN[Setting::SUARA_ABSEN])
            ->assertJsonPath('data.' . Setting::SUARA_IDLE, Setting::BAWAAN[Setting::SUARA_IDLE]);
    }

    public function test_kiosk_boleh_membaca_teks_suara(): void
    {
        Setting::set(Setting::SUARA_ABSEN, '{sapaan} {nama}, matur nuwun');

        $this->actingAs($this->user('absensi'))->getJson('/api/settings')
            ->assertOk()
            ->assertJsonPath('data.' . Setting::SUARA_ABSEN, '{sapaan} {nama}, matur nuwun');
    }

    public function test_absensi_role_tidak_bisa_mengubah_pengaturan(): void
    {
        $this->actingAs($this->user('absensi'))->putJson('/api/settings/' . Setting::WA_REPLY_TEMPLATE, [
            'value' => 'Susupan',
        ])->assertForbidden();
    }

    public function test_key_di_luar_daftar_ditolak(): void
    {
        $this->actingAs($this->user('admin'))->putJson('/api/settings/app_key', [
            'value' => 'apa saja',
        ])->assertNotFound();

        $this->assertDatabaseMissing('settings', ['key' => 'app_key']);
    }

    public function test_admin_bisa_menyimpan_seluruh_setelan_bot_dan_mengosongkan_nomor_uji(): void
    {
        $this->actingAs($this->user('admin'));
        $setelan = [
            Setting::BOT_WA_AKTIF => '1',
            Setting::PENGINGAT_AKTIF => '1',
            Setting::PENGINGAT_TANGGAL => '28, 1, 12',
            Setting::PENGINGAT_JAM => '23:59',
            Setting::BATAS_LAPOR_TGL => '28',
            Setting::PENGINGAT_TEKS => '{kelompok} belum melapor {bulan}. Batas {batas}.',
            Setting::PENGINGAT_TEKS_AKHIR => '{bulan} belum dilaporkan {kelompok}.',
            Setting::PENGINGAT_NOMOR_UJI => '0800-000-0099',
        ];

        $awal = $this->getJson('/api/settings')->assertOk();
        foreach ($setelan as $key => $nilai) {
            $awal->assertJsonPath("data.{$key}", Setting::BAWAAN[$key]);
            $this->putJson("/api/settings/{$key}", ['value' => $nilai])
                ->assertOk()->assertJsonPath("data.{$key}", $nilai);
        }
        $this->getJson('/api/settings')->assertOk()->assertJson(['data' => $setelan]);

        $this->putJson('/api/settings/'.Setting::PENGINGAT_NOMOR_UJI, ['value' => ''])
            ->assertOk()->assertJsonPath('data.'.Setting::PENGINGAT_NOMOR_UJI, '');
        $this->assertSame('', Setting::get(Setting::PENGINGAT_NOMOR_UJI));
    }

    public function test_setelan_bot_yang_tidak_valid_ditolak(): void
    {
        $this->actingAs($this->user('admin'));
        $kasus = [
            Setting::BOT_WA_AKTIF => ['true', 1],
            Setting::PENGINGAT_AKTIF => ['2'],
            Setting::PENGINGAT_TANGGAL => ['0,1', '1,29', '1,,3', '1;3', '1,'],
            Setting::PENGINGAT_JAM => ['8:00', '24:00', '08:60', '08:00:00'],
            Setting::BATAS_LAPOR_TGL => ['0', '29', '3.5'],
            Setting::PENGINGAT_TEKS => ['{kelompok}', '{bulan}', '{kelompok}{bulan}'.str_repeat('é', 484)],
            Setting::PENGINGAT_TEKS_AKHIR => ['{kelompok}', '{bulan}', ''],
            Setting::PENGINGAT_NOMOR_UJI => ['tidak valid', '0800-000-0099x'],
        ];

        foreach ($kasus as $key => $nilaiSalah) {
            foreach ($nilaiSalah as $nilai) {
                $this->putJson("/api/settings/{$key}", ['value' => $nilai])
                    ->assertUnprocessable()->assertJsonValidationErrors('value');
            }
            $this->assertDatabaseMissing('settings', ['key' => $key]);
        }
    }
}
