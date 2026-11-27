<?php

namespace Tests\Feature;

use App\Models\Daerah;
use App\Models\Desa;
use App\Models\Jamaah;
use App\Models\Kelompok;
use App\Models\Penilaian;
use App\Models\PenilaianNilai;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class HapusFotoPenilaianTest extends TestCase
{
    use RefreshDatabase;

    private Kelompok $kelompok;

    private Jamaah $santri;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->travelTo(now()->setDate(2026, 11, 27)->setTime(12, 0));

        $daerah = Daerah::create(['nama' => 'Kediri Selatan 1']);
        $desa = Desa::create(['daerah_id' => $daerah->id, 'nama' => 'Kresek Selatan']);
        $this->kelompok = Kelompok::create(['desa_id' => $desa->id, 'nama' => 'Mangurejo Barat']);
        $this->santri = Jamaah::create([
            'kelompok_id' => $this->kelompok->id,
            'nama_lengkap' => 'Muhammad Fadhil',
            'jenis_kelamin' => 'L',
            'kategori_usia' => 'caberawit',
            'jenjang' => 'caberawit_1',
            'aktif' => true,
        ]);
    }

    /** Penilaian dengan umur tertentu; $berkas = false berarti foto_path terisi tapi berkasnya tidak ada. */
    private function buat($umur, bool $berkas = true, bool $foto = true): Penilaian
    {
        $p = Penilaian::create([
            'kelompok_id' => $this->kelompok->id,
            'jenjang' => 'caberawit_1',
            'tanggal' => '2026-01-01',
            'guru_nama' => 'Ustadzah Uji',
            'jamaah_id' => $this->santri->id,
        ]);
        if ($foto) {
            $p->foto_path = "penilaian/{$p->id}.jpg";
            if ($berkas) {
                Storage::disk('local')->put($p->foto_path, 'jpeg');
            }
        }
        $p->created_at = $umur;
        $p->save();

        return $p->fresh();
    }

    private function nilai(Penilaian $p, string $aspek, int $nilai): void
    {
        PenilaianNilai::create(['penilaian_id' => $p->id, 'jamaah_id' => $this->santri->id, 'aspek' => $aspek, 'nilai' => $nilai]);
    }

    private function jalan(): void
    {
        $this->artisan('kurikulum:hapus-foto')->assertExitCode(0);
    }

    public function test_foto_tujuh_bulan_terhapus_nilainya_tetap(): void
    {
        $lama = $this->buat(now()->subMonths(7));
        $this->nilai($lama, 'A', 80);
        $this->nilai($lama, 'B', 90);

        $this->artisan('kurikulum:hapus-foto')->expectsOutputToContain('1')->assertExitCode(0);

        Storage::disk('local')->assertMissing("penilaian/{$lama->id}.jpg");
        $this->assertNull($lama->fresh()->foto_path);
        $this->assertSame([80, 90], PenilaianNilai::where('penilaian_id', $lama->id)->orderBy('aspek')->pluck('nilai')->all());
    }

    public function test_foto_lima_bulan_tetap(): void
    {
        $baru = $this->buat(now()->subMonths(5));
        $this->jalan();

        Storage::disk('local')->assertExists("penilaian/{$baru->id}.jpg");
        $this->assertSame("penilaian/{$baru->id}.jpg", $baru->fresh()->foto_path);
    }

    public function test_tepat_di_batas_tetap_dan_lewat_satu_detik_terhapus(): void
    {
        $pas = $this->buat(now()->subMonths(6));
        $lewat = $this->buat(now()->subMonths(6)->subSecond());
        $this->jalan();

        Storage::disk('local')->assertExists("penilaian/{$pas->id}.jpg");
        $this->assertNotNull($pas->fresh()->foto_path);
        Storage::disk('local')->assertMissing("penilaian/{$lewat->id}.jpg");
        $this->assertNull($lewat->fresh()->foto_path);
    }

    public function test_penilaian_lama_tanpa_foto_dilewati(): void
    {
        $p = $this->buat(now()->subMonths(8), foto: false);
        $this->jalan();

        $this->assertNull($p->fresh()->foto_path);
        $this->assertSame('membaca', $p->fresh()->status);
    }

    public function test_berkas_hilang_tetap_mengosongkan_foto_path(): void
    {
        $p = $this->buat(now()->subMonths(8), berkas: false);
        $this->jalan();

        $this->assertNull($p->fresh()->foto_path);
    }

    public function test_berkas_lain_tidak_ikut_terhapus(): void
    {
        Storage::disk('local')->put('latih/1_0_87.png', 'png');
        $this->buat(now()->subMonths(9));
        $this->jalan();

        Storage::disk('local')->assertExists('latih/1_0_87.png');
    }

    public function test_data_campur_urutan_selang_seling(): void
    {
        $umur = [8, 1, 12, 2, 7, 3, 10];
        $baris = collect($umur)->map(fn ($bulan) => [$bulan, $this->buat(now()->subMonths($bulan))]);
        $this->jalan();

        foreach ($baris as [$bulan, $p]) {
            if ($bulan > 6) {
                Storage::disk('local')->assertMissing("penilaian/{$p->id}.jpg");
                $this->assertNull($p->fresh()->foto_path);
            } else {
                Storage::disk('local')->assertExists("penilaian/{$p->id}.jpg");
                $this->assertNotNull($p->fresh()->foto_path);
            }
        }
    }

    public function test_terjadwal_harian_0230(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($e) => preg_match('/\skurikulum:hapus-foto$/', (string) $e->command));

        $this->assertNotNull($event);
        $this->assertSame('30 2 * * *', $event->expression);
    }
}
