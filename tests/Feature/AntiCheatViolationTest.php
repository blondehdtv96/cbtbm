<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\BankSoal;
use App\Models\Guru;
use App\Models\Jurusan;
use App\Models\Kelas;
use App\Models\Mapel;
use App\Models\PesertaUjian;
use App\Models\Siswa;
use App\Models\Ujian;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Penanganan pelanggaran anti-cheat di server: hitungan peringatan disimpan
 * di peserta_ujians.tab_switch_count (tidak bisa di-reset dengan buka tab
 * baru), ujian dikumpulkan otomatis saat batas tercapai, dan data dari
 * browser divalidasi sebelum disimpan.
 */
class AntiCheatViolationTest extends TestCase
{
    use RefreshDatabase;

    private User $siswaUser;
    private Siswa $siswa;
    private Ujian $ujian;
    private PesertaUjian $peserta;
    private Kelas $kelas;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setSetting('anti_cheat_enabled', '1');
        $this->setSetting('max_tab_switch', '3');

        $jurusan = Jurusan::create(['nama_jurusan' => 'IPA', 'kode_jurusan' => 'IPA', 'is_active' => true]);
        $this->kelas = Kelas::create(['nama_kelas' => 'X-1', 'jurusan_id' => $jurusan->id, 'tingkat' => '10', 'is_active' => true]);
        $mapel = Mapel::create(['nama_mapel' => 'Matematika', 'kode_mapel' => 'MTK', 'jurusan_id' => $jurusan->id, 'is_umum' => true, 'is_active' => true]);

        $guruUser = User::create(['name' => 'Guru AC', 'email' => 'guru.ac@test.local', 'username' => 'guruac', 'password' => bcrypt('secret'), 'role' => 'guru', 'is_active' => true]);
        $guru = Guru::create(['nama' => 'Guru AC', 'user_id' => $guruUser->id]);

        $this->siswaUser = User::create(['name' => 'Siswa AC', 'email' => 'siswa.ac@test.local', 'username' => 'siswaac', 'password' => bcrypt('secret'), 'role' => 'siswa', 'is_active' => true]);
        $this->siswa = Siswa::create(['nis' => '2001', 'nisn' => '9990001', 'nama' => 'Siswa AC', 'kelas_id' => $this->kelas->id, 'user_id' => $this->siswaUser->id]);

        $soal = BankSoal::create(['mapel_id' => $mapel->id, 'guru_id' => $guru->id, 'tipe_soal' => 'pg', 'bobot_nilai' => 1, 'pertanyaan' => 'Soal 1', 'status' => 'aktif']);

        $this->ujian = Ujian::create([
            'nama_ujian' => 'Ulangan Anti Cheat',
            'jenis_ujian' => 'harian',
            'mapel_id' => $mapel->id,
            'guru_id' => $guru->id,
            'durasi_menit' => 60,
            'tanggal_mulai' => now()->subHour(),
            'tanggal_selesai' => now()->addHour(),
            'metode_soal' => 'manual',
            'jumlah_soal' => 1,
            'status' => 'publish',
            'token' => 'ABCDE',
        ]);
        $this->ujian->kelasList()->attach($this->kelas->id);
        $this->ujian->bankSoals()->attach($soal->id, ['nomor_urut' => 1]);

        $this->peserta = PesertaUjian::create([
            'ujian_id' => $this->ujian->id,
            'siswa_id' => $this->siswa->id,
            'status' => 'sedang',
            'waktu_mulai' => now()->subMinutes(5),
            'soal_order' => json_encode([$soal->id]),
        ]);
    }

    /** SystemSetting::get() membaca lewat cache, jadi cukup isi cache-nya. */
    private function setSetting(string $key, string $value): void
    {
        Cache::put("setting:{$key}", $value, 3600);
    }

    private function warn(string $type = 'tab_switch', string $detail = 'Siswa berpindah tab')
    {
        return $this->actingAs($this->siswaUser)
            ->postJson(route('exam.anti-cheat.warning', $this->ujian), [
                'violation_type' => $type,
                'detail' => $detail,
            ]);
    }

    public function test_peringatan_dihitung_di_server_dan_tercatat_di_log(): void
    {
        $this->warn()->assertOk()->assertJson(['finished' => false, 'count' => 1, 'max' => 3]);
        $this->warn('devtools', 'Siswa membuka DevTools')->assertOk()->assertJson(['finished' => false, 'count' => 2]);

        $this->peserta->refresh();
        $this->assertSame(2, $this->peserta->tab_switch_count);
        $this->assertSame('sedang', $this->peserta->status);
        $this->assertFalse($this->peserta->violation_flag);

        $logs = ActivityLog::where('action', 'cheat_detected')->get();
        $this->assertCount(2, $logs);
        $this->assertSame('peringatan', $logs[0]->data['tahap']);
        $this->assertSame(1, $logs[0]->data['peringatan_ke']);
    }

    public function test_batas_tercapai_ujian_langsung_dikumpulkan_server(): void
    {
        $this->warn();
        $this->warn();
        $this->warn()->assertOk()->assertJson([
            'finished' => true,
            'count' => 3,
            'redirect' => route('siswa.dashboard'),
        ]);

        $this->peserta->refresh();
        $this->assertSame('selesai', $this->peserta->status);
        $this->assertTrue($this->peserta->violation_flag);
        $this->assertSame('tab_switch', $this->peserta->violation_type);

        $final = ActivityLog::where('action', 'cheat_detected')->latest('id')->first();
        $this->assertSame('dihentikan', $final->data['tahap']);
    }

    public function test_membuka_ujian_di_tab_baru_tidak_mereset_toleransi(): void
    {
        // Batas sudah tercapai tapi ujian belum terkumpul (tab ditutup sebelum
        // pengumpulan otomatis selesai).
        $this->peserta->update(['tab_switch_count' => 3]);

        $this->actingAs($this->siswaUser)
            ->get(route('exam.mengerjakan', $this->ujian))
            ->assertRedirect(route('siswa.dashboard'));

        $this->peserta->refresh();
        $this->assertSame('selesai', $this->peserta->status);
        $this->assertTrue($this->peserta->violation_flag);
    }

    public function test_halaman_ujian_memakai_hitungan_dari_server(): void
    {
        $this->peserta->update(['tab_switch_count' => 2]);

        $this->actingAs($this->siswaUser)
            ->get(route('exam.mengerjakan', $this->ujian))
            ->assertOk()
            ->assertSee('const serverTabSwitchCount = 2;', false)
            ->assertSee('/anti-cheat/warning', false);

        $this->assertSame('sedang', $this->peserta->fresh()->status);
    }

    public function test_peringatan_untuk_ujian_yang_sudah_selesai_ditolak(): void
    {
        $this->peserta->update(['status' => 'selesai']);

        $this->warn()->assertStatus(409)->assertJson(['finished' => true]);

        $this->assertSame(0, $this->peserta->fresh()->tab_switch_count);
        $this->assertSame(0, ActivityLog::where('action', 'cheat_detected')->count());
    }

    public function test_anti_cheat_nonaktif_tidak_menghitung_peringatan(): void
    {
        $this->setSetting('anti_cheat_enabled', '0');

        $this->warn()->assertOk()->assertJson(['finished' => false, 'count' => 0]);

        $this->assertSame(0, $this->peserta->fresh()->tab_switch_count);
    }

    public function test_jenis_tidak_dikenal_dan_detail_panjang_tetap_mengumpulkan_ujian(): void
    {
        $this->actingAs($this->siswaUser)
            ->post(route('exam.anti-cheat', $this->ujian), [
                'violation_type' => str_repeat('x', 400),
                'detail' => '<b>' . str_repeat('a', 2000) . '</b>',
            ])
            ->assertRedirect(route('siswa.dashboard'));

        $this->peserta->refresh();
        $this->assertSame('selesai', $this->peserta->status);
        $this->assertTrue($this->peserta->violation_flag);
        $this->assertSame('lainnya', $this->peserta->violation_type);
        $this->assertLessThanOrEqual(501, mb_strlen($this->peserta->violation_detail));
        $this->assertStringNotContainsString('<b>', $this->peserta->violation_detail);
    }

    public function test_pelanggaran_multi_window_langsung_dikumpulkan(): void
    {
        $this->actingAs($this->siswaUser)
            ->post(route('exam.anti-cheat', $this->ujian), [
                'violation_type' => 'multi_window',
                'detail' => 'Split-screen terdeteksi',
            ])
            ->assertRedirect(route('siswa.dashboard'));

        $this->peserta->refresh();
        $this->assertSame('selesai', $this->peserta->status);
        $this->assertSame('multi_window', $this->peserta->violation_type);
    }

    public function test_reset_peserta_mengosongkan_hitungan_peringatan(): void
    {
        $this->warn();
        $this->warn();
        $this->warn();

        $admin = User::create(['name' => 'Admin AC', 'email' => 'admin.ac@test.local', 'username' => 'adminac', 'password' => bcrypt('secret'), 'role' => 'admin', 'is_active' => true]);

        $this->actingAs($admin)
            ->post(route('status-peserta.reset-peserta', [$this->ujian, $this->peserta]), ['menit' => 30])
            ->assertRedirect();

        $this->peserta->refresh();
        $this->assertSame('sedang', $this->peserta->status);
        $this->assertSame(0, $this->peserta->tab_switch_count);
        $this->assertFalse($this->peserta->violation_flag);
    }
}
