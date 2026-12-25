<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Materi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MateriTest extends TestCase
{
    use RefreshDatabase;

    public function test_daftar_materi_sama_dengan_bot_dan_butuh_login(): void
    {
        $this->getJson('/api/kurikulum/materi')->assertUnauthorized();
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('absensi'));
        $data = $this->actingAs($user)->getJson('/api/kurikulum/materi')->assertOk()->json('data');
        $this->assertCount(count(Materi::DAFTAR), $data);
        $this->assertSame(Materi::DAFTAR[Materi::PANDUAN_RAPORT], $data[0]);
    }
}
