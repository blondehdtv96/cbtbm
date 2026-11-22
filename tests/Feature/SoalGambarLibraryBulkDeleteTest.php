<?php

namespace Tests\Feature;

use App\Models\Jurusan;
use App\Models\Mapel;
use App\Models\SoalGambarLibrary;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Gambar di Pustaka Gambar Soal bisa dipilih banyak (checkbox) lalu dihapus
 * sekaligus — termasuk langsung setelah upload, karena store mengembalikan
 * id gambar yang baru masuk.
 */
class SoalGambarLibraryBulkDeleteTest extends TestCase
{
    use RefreshDatabase;

    private function setUpAdminDanMapel(): array
    {
        $jurusan = Jurusan::create(['nama_jurusan' => 'IPA', 'kode_jurusan' => 'IPA', 'is_active' => true]);
        $mapel = Mapel::create(['nama_mapel' => 'Matematika', 'kode_mapel' => 'MTK', 'jurusan_id' => $jurusan->id, 'is_umum' => true, 'is_active' => true]);
        $admin = User::create(['name' => 'Admin Test', 'email' => 'admin@test.local', 'username' => 'admin1', 'password' => bcrypt('secret'), 'role' => 'admin', 'is_active' => true]);

        return [$admin, $mapel];
    }

    public function test_store_mengembalikan_id_gambar_yang_baru_diupload(): void
    {
        Storage::fake('public');
        [$admin, $mapel] = $this->setUpAdminDanMapel();

        $response = $this->actingAs($admin)->postJson(route('admin.soal-gambar.store'), [
            'mapel_id' => $mapel->id,
            'gambar' => [
                UploadedFile::fake()->image('a.jpg')->size(50),
                UploadedFile::fake()->image('b.jpg')->size(50),
            ],
        ]);

        $response->assertOk();
        $this->assertEqualsCanonicalizing(
            SoalGambarLibrary::pluck('id')->all(),
            $response->json('uploaded_ids')
        );
    }

    public function test_hapus_banyak_gambar_sekaligus(): void
    {
        Storage::fake('public');
        [$admin, $mapel] = $this->setUpAdminDanMapel();

        $ids = $this->actingAs($admin)->postJson(route('admin.soal-gambar.store'), [
            'mapel_id' => $mapel->id,
            'gambar' => [
                UploadedFile::fake()->image('a.jpg')->size(50),
                UploadedFile::fake()->image('b.jpg')->size(50),
                UploadedFile::fake()->image('c.jpg')->size(50),
            ],
        ])->json('uploaded_ids');

        $hapus = array_slice($ids, 0, 2);
        $paths = SoalGambarLibrary::whereIn('id', $hapus)->pluck('stored_path')->all();

        $this->actingAs($admin)
            ->delete(route('admin.soal-gambar.bulk-destroy'), ['ids' => $hapus])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertDatabaseCount('soal_gambar_library', 1);
        foreach ($paths as $path) {
            Storage::disk('public')->assertMissing($path);
        }
    }

    public function test_tanpa_pilihan_ditolak_validasi(): void
    {
        [$admin] = $this->setUpAdminDanMapel();

        $this->actingAs($admin)
            ->delete(route('admin.soal-gambar.bulk-destroy'), [])
            ->assertSessionHasErrors('ids');
    }
}
