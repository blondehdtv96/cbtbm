<?php

namespace Tests\Feature;

use App\Models\BankSoal;
use App\Models\Guru;
use App\Models\Mapel;
use App\Models\SoalReview;
use App\Models\SoalReviewKonfirmasi;
use App\Models\User;
use App\Services\SoalReviewSchema;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * Fitur Cek Soal:
 *  - tabelnya dibuat otomatis bila server tertinggal migrasi, sehingga guru
 *    tidak lagi melihat peringatan "jalankan php artisan migrate";
 *  - guru bisa mengonfirmasi "semua soal benar" setelah semua soal dicek benar,
 *    dan konfirmasi itu gugur begitu ada soal ditandai salah.
 */
class ReviewSoalKonfirmasiTest extends TestCase
{
    // DDL (drop/create table) meng-commit transaksi MySQL, jadi skema dibangun ulang.
    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate:fresh')->run();
        SoalReviewSchema::reset();
        // APP_URL lokal bisa memuat subfolder (mis. /cbtbm/public) yang tidak dikenali klien test.
        URL::forceRootUrl('http://localhost');
    }

    protected function tearDown(): void
    {
        $this->artisan('migrate:fresh')->run();
        SoalReviewSchema::reset();
        parent::tearDown();
    }

    /** @return array{0: User, 1: Mapel, 2: \Illuminate\Support\Collection} */
    protected function guruDenganSoal(int $jumlah = 2): array
    {
        $user = User::create([
            'name' => 'Guru Cek', 'email' => 'guru.cek@test.local', 'username' => 'gurucek',
            'password' => bcrypt('secret'), 'role' => 'guru', 'is_active' => true,
        ]);
        $guru = Guru::create(['nip' => '1987', 'nama' => 'Guru Cek', 'user_id' => $user->id]);
        $mapel = Mapel::create(['nama_mapel' => 'Matematika', 'kode_mapel' => 'MTK', 'is_umum' => true, 'is_active' => true]);
        $guru->mapels()->attach($mapel->id);

        $soals = collect(range(1, $jumlah))->map(fn ($i) => BankSoal::create([
            'mapel_id' => $mapel->id, 'guru_id' => $guru->id, 'tipe_soal' => 'essay',
            'bobot_nilai' => 1, 'pertanyaan' => "Soal {$i}?",
        ]));

        return [$user, $mapel, $soals];
    }

    public function test_tabel_dibuat_otomatis_tanpa_peringatan_migrate(): void
    {
        Schema::dropIfExists('soal_review_konfirmasis');
        Schema::dropIfExists('soal_reviews');
        SoalReviewSchema::reset();

        [$user, $mapel] = $this->guruDenganSoal();

        $this->actingAs($user)->get(route('guru.review-soal.index'))
            ->assertOk()
            ->assertDontSee('php artisan migrate', false)
            ->assertDontSee('gagal disiapkan', false);

        $this->assertTrue(Schema::hasTable('soal_reviews'));
        $this->assertTrue(Schema::hasTable('soal_review_konfirmasis'));

        $this->actingAs($user)->get(route('guru.review-soal.show', $mapel))->assertOk();
    }

    public function test_konfirmasi_ditolak_selama_ada_soal_belum_dicek(): void
    {
        [$user, $mapel, $soals] = $this->guruDenganSoal();

        $this->actingAs($user)->post(route('guru.review-soal.store', $soals[0]), ['status' => 'benar']);

        $this->actingAs($user)->post(route('guru.review-soal.konfirmasi', $mapel))
            ->assertSessionHas('error');

        $this->assertSame(0, SoalReviewKonfirmasi::count());
    }

    public function test_guru_mengonfirmasi_semua_soal_benar_lalu_gugur_bila_ada_yang_salah(): void
    {
        [$user, $mapel, $soals] = $this->guruDenganSoal();

        foreach ($soals as $soal) {
            $this->actingAs($user)->post(route('guru.review-soal.store', $soal), ['status' => 'benar']);
        }

        $this->actingAs($user)->get(route('guru.review-soal.show', $mapel))
            ->assertSee('Konfirmasi Semua Soal Benar');

        $this->actingAs($user)->post(route('guru.review-soal.konfirmasi', $mapel), ['catatan' => 'Siap dipakai'])
            ->assertSessionHas('success');

        $this->assertDatabaseHas('soal_review_konfirmasis', [
            'mapel_id' => $mapel->id, 'user_id' => $user->id, 'total_soal' => 2, 'catatan' => 'Siap dipakai',
        ]);

        $this->actingAs($user)->get(route('guru.review-soal.index'))->assertSee('Dikonfirmasi');

        // Admin melihat konfirmasinya di daftar Bank Soal.
        $admin = User::create([
            'name' => 'Admin', 'email' => 'admin.cek@test.local', 'username' => 'admincek',
            'password' => bcrypt('secret'), 'role' => 'admin', 'is_active' => true,
        ]);
        $this->actingAs($admin)->get(route('banksoal.index'))
            ->assertOk()->assertSee('Konfirmasi Guru')->assertSee('Guru Cek');

        // Satu soal ditandai salah → konfirmasi gugur.
        $this->actingAs($user)->post(route('guru.review-soal.store', $soals[1]), ['status' => 'salah', 'catatan' => 'Kunci keliru']);

        $this->assertSame(0, SoalReviewKonfirmasi::count());
        $this->assertSame('salah', SoalReview::where('bank_soal_id', $soals[1]->id)->value('status'));
    }
}
