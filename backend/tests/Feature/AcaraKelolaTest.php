<?php

namespace Tests\Feature;

use App\Models\Acara;
use App\Models\Daerah;
use App\Models\PesertaAcara;
use App\Models\User;
use App\Support\AbsenAcaraWa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AcaraKelolaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-21 03:00:00', 'UTC'));
    }

    private function akun(string $role = 'super_admin'): User
    {
        return User::factory()->create()->assignRole(Role::findOrCreate($role, 'web'));
    }

    private function data(array $tambahan = []): array
    {
        return $tambahan + [
            'nama' => 'Pengajian Remaja', 'daerah_id' => Daerah::create(['nama' => 'Daerah Uji'])->id,
            'tanggal' => '2026-12-30', 'konfirmasi' => true, 'konfirmasi_mulai' => '2026-12-28',
            'hadir_mulai' => '19:30', 'peran' => null, 'lat' => -7.84, 'lng' => 112.06,
        ];
    }

    public function test_super_admin_membuat_dan_mengubah_acara(): void
    {
        $this->actingAs($this->akun());
        $data = $this->data();
        $kode = 'pengajian-remaja-2026-12-30';
        $this->postJson('/api/acara', $data)->assertCreated()->assertJsonPath('data.kode', $kode);
        $this->postJson('/api/acara', $data)->assertUnprocessable()->assertJsonPath('errors.tanggal.0',
            'Tanggal ini sudah dipakai acara "Pengajian Remaja". Bot hanya melayani satu acara per hari.');
        $this->patchJson('/api/acara/'.$kode, array_replace($data, ['nama' => 'Pengajian Baru']))
            ->assertOk()->assertJsonPath('data.kode', $kode)->assertJsonPath('data.nama', 'Pengajian Baru');
        $this->assertDatabaseHas('acaras', ['kode' => $kode, 'nama' => 'Pengajian Baru', 'radius_m' => 200]);

        $this->travelTo(Carbon::parse('2026-12-27 17:01:00', 'UTC'));
        $this->getJson('/api/acara')->assertOk()->assertJsonPath('data.0.kode', $kode)
            ->assertJsonPath('data.0.status', 'berjalan')->assertJsonPath('data.0.daerah', 'Daerah Uji')
            ->assertJsonPath('meta.wa_hadir', 'https://wa.me/'.config('services.wa.healthcheck_target').'?text=HADIR');
    }

    public function test_admin_hanya_bisa_membaca(): void
    {
        $this->actingAs($this->akun('admin'));
        $this->getJson('/api/acara')->assertOk();
        $this->postJson('/api/acara', [])->assertForbidden();
        $this->patchJson('/api/acara/'.Acara::first()->kode, [])->assertForbidden();
        $this->deleteJson('/api/acara/'.Acara::first()->kode.'?peserta=0')->assertForbidden();
        $this->getJson('/api/acara/titik?url=https://google.com/maps')->assertForbidden();
    }

    public function test_tanggal_konfirmasi_dan_jam_bot_mengikuti_perubahan(): void
    {
        $this->actingAs($this->akun());
        $data = $this->data(['konfirmasi_mulai' => '2026-12-31']);
        $this->postJson('/api/acara', $data)->assertUnprocessable()->assertJsonValidationErrors('konfirmasi_mulai');
        $data['konfirmasi'] = false;
        $kode = $this->postJson('/api/acara', $data)->assertCreated()->json('data.kode');
        $this->assertSame('2026-12-30', Acara::where('kode', $kode)->sole()->konfirmasi_mulai->toDateString());
        $data['hadir_mulai'] = '20:15';
        $this->patchJson('/api/acara/'.$kode, $data)->assertOk()->assertJsonPath('data.hadir_mulai', '20:15');
        $this->travelTo(Carbon::parse('2026-12-30 12:45:00', 'UTC'));
        $this->assertStringContainsString('20.15 WIB', app(AbsenAcaraWa::class)->balas('628000000001', 'HADIR'));
    }

    public function test_acara_lewat_terkunci(): void
    {
        $this->actingAs($this->akun());
        $data = $this->data(['konfirmasi' => false]);
        $this->postJson('/api/acara', ['tanggal' => '2026-12-20'] + $data)->assertUnprocessable()->assertJsonPath('errors.tanggal.0', 'Tanggal acara sudah lewat.');
        $kode = $this->postJson('/api/acara', $data)->assertCreated()->json('data.kode');

        // Hari acara s/d 23:59 WIB masih bisa dibetulkan; lewat tengah malam WIB terkunci, walau tanpa peserta.
        $this->travelTo(Carbon::parse('2026-12-30 16:59:00', 'UTC'));
        $this->patchJson("/api/acara/{$kode}", ['nama' => 'Nama Betul'] + $data)->assertOk();
        $this->travelTo(Carbon::parse('2026-12-30 17:01:00', 'UTC'));
        $this->patchJson("/api/acara/{$kode}", ['nama' => 'Diubah', 'tanggal' => '2027-01-05'] + $data)->assertUnprocessable()->assertJsonValidationErrors('acara');
        $this->deleteJson("/api/acara/{$kode}?peserta=0")->assertUnprocessable()->assertJsonValidationErrors('acara');
        $this->assertDatabaseHas('acaras', ['kode' => $kode, 'nama' => 'Nama Betul']);
    }

    public function test_hapus_acara_menjaga_daftar_hadir(): void
    {
        $this->travelTo(Carbon::parse('2026-12-28 03:00:00', 'UTC'));
        $this->actingAs($this->akun());
        $kode = $this->postJson('/api/acara', $this->data())->assertCreated()->assertJsonPath('data.peserta', 0)->json('data.kode');
        $lama = 'pengajian-mt-2026-12-19';
        foreach ([$kode, $lama] as $i => $acara) {
            PesertaAcara::create(['acara' => $acara, 'pengirim' => 'uji'.$i, 'nama' => 'Peserta', 'peran' => 'ppg', 'hadir_at' => now()]);
        }
        $this->assertSame($kode, AbsenAcaraWa::acara()['kode']);

        // Jumlah di dialog sudah basi (0, padahal 1), acara lewat, dan tanpa jumlah: ditolak.
        $this->deleteJson("/api/acara/{$kode}?peserta=0")->assertUnprocessable();
        $this->deleteJson("/api/acara/{$lama}?peserta=1")->assertUnprocessable();
        $this->deleteJson("/api/acara/{$kode}")->assertUnprocessable();
        $this->assertSame(2, PesertaAcara::count());

        // Pendaftar masuk tepat sesudah dihitung, sebelum dihapus: semuanya batal, tidak ada yang hilang.
        $sela = true;
        DB::listen(function ($q) use (&$sela, $kode) {
            if ($sela && str_contains($q->sql, 'count(*)') && str_contains($q->sql, 'peserta_acaras')) {
                $sela = false;
                PesertaAcara::create(['acara' => $kode, 'pengirim' => 'sela', 'nama' => 'Sela', 'peran' => 'ppg']);
            }
        });
        $this->deleteJson("/api/acara/{$kode}?peserta=1")->assertUnprocessable();
        $this->assertFalse($sela);
        $this->assertDatabaseHas('acaras', ['kode' => $kode]);
        $this->assertDatabaseHas('peserta_acaras', ['acara' => $kode, 'pengirim' => 'uji0']);

        $this->deleteJson("/api/acara/{$kode}?peserta=".PesertaAcara::where('acara', $kode)->count())->assertOk();
        $this->assertDatabaseMissing('acaras', ['kode' => $kode]);
        $this->assertSame($lama, PesertaAcara::sole()->acara);
        $this->assertSame($lama, AbsenAcaraWa::acara()['kode']);
        $this->assertDatabaseHas('activity_log', ['description' => 'Acara dihapus']);
    }

    public function test_kode_bentrok_diberi_akhiran(): void
    {
        $this->actingAs($this->akun());
        $data = $this->data();
        $kode = $this->postJson('/api/acara', $data)->assertCreated()->json('data.kode');
        $this->patchJson('/api/acara/'.$kode, ['tanggal' => '2026-12-31'] + $data)->assertOk()->assertJsonPath('data.kode', $kode);
        $this->postJson('/api/acara', $data)->assertCreated()->assertJsonPath('data.kode', $kode.'-2');
    }

    public function test_titik_dari_bentuk_link_asli(): void
    {
        $this->actingAs($this->akun());
        Http::fake(['https://maps.app.goo.gl/tempat' => Http::response('', 302, [
            'Location' => 'https://www.google.com/maps/place/Pondok+Contoh/data=!4m2!3m1!1s0x2e78583bf9e43ef7:0xfa95dd222ea9099b!18m1!1e1?entry=gps',
        ])]);
        // Link tempat dari HP: titik dihitung dari ID tempat, 17 m dari titik panitia 16 Des (-7.84528, 112.06493).
        $this->getJson('/api/acara/titik?url=https://maps.app.goo.gl/tempat')->assertOk()
            ->assertExactJson(['lat' => -7.84518, 'lng' => 112.064807, 'perkiraan' => true]);
        foreach (['https://www.google.com/maps/search/-7.845281,+112.064926?entry=tts', 'https://www.google.com/maps/search/?api=1&query=-7.845281,112.064926'] as $url) {
            $this->getJson('/api/acara/titik?url='.urlencode($url))->assertOk()->assertExactJson(['lat' => -7.845281, 'lng' => 112.064926]);
        }
    }

    public function test_titik_link_pendek_dan_redirect_terlarang(): void
    {
        $this->actingAs($this->akun());
        Http::fake([
            'https://maps.app.goo.gl/baik' => Http::response('', 302, ['Location' => 'https://google.com/maps/@-7,112,15z/data=!3d-7.84!4d112.06']),
            'https://maps.app.goo.gl/buruk' => Http::response('', 302, ['Location' => 'https://evil.test/maps/@-7,112']),
        ]);
        $this->getJson('/api/acara/titik?url=https://maps.app.goo.gl/baik')->assertOk()->assertJson(['lat' => -7.84, 'lng' => 112.06]);
        $this->getJson('/api/acara/titik?url=https://maps.app.goo.gl/buruk')->assertUnprocessable()
            ->assertJsonPath('errors.url.0', 'Link bukan link Google Maps.');
        Http::assertSentCount(2);
    }
}
