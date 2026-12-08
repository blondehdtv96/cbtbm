<?php

namespace App\Http\Controllers;

use App\Models\Ujian;
use App\Models\PesertaUjian;
use App\Models\JawabanSiswa;
use App\Models\ActivityLog;
use Illuminate\Http\Request;

class StatusPesertaController extends Controller
{
    /**
     * Daftar ujian untuk monitoring status peserta.
     */
    public function index(Request $request)
    {
        $query = Ujian::with(['mapel', 'guru', 'sesiUjian'])
            ->withCount([
            'pesertaUjians',
            'pesertaUjians as belum_count' => fn($q) => $q->where('status', 'belum'),
            'pesertaUjians as sedang_count' => fn($q) => $q->where('status', 'sedang'),
            'pesertaUjians as selesai_count' => fn($q) => $q->where('status', 'selesai'),
        ]);

        // Guru hanya lihat ujian miliknya
        if (auth()->user()->isGuru() && auth()->user()->guru) {
            $query->where('guru_id', auth()->user()->guru->id);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('search')) {
            $query->where('nama_ujian', 'like', "%{$request->search}%");
        }

        $ujians = $query->latest()->paginate(15)->withQueryString();

        return view('status-peserta.index', compact('ujians'));
    }

    /**
     * Detail status peserta per ujian.
     */
    public function show(Request $request, Ujian $ujian)
    {
        $ujian->load(['mapel', 'guru', 'sesiUjian', 'kelasList']);

        $query = PesertaUjian::with(['siswa.kelas.jurusan'])
            ->withCount(['jawabanSiswas as menjawab_count' => function ($q) {
                $q->whereNotNull('jawaban_dipilih')->where('jawaban_dipilih', '!=', '');
            }])
            ->where('ujian_id', $ujian->id)
            ->whereHas('siswa');

        // Filter by status
        if ($request->filled('filter_status')) {
            $query->where('status', $request->filter_status);
        }

        // Search by nama siswa
        if ($request->filled('search')) {
            $query->whereHas('siswa', fn($q) => $q->where('nama', 'like', "%{$request->search}%"));
        }

        $pesertaList = $query->get()
            ->sortBy([
        fn($a, $b) => strcmp($a->siswa->kelas->nama_kelas ?? '', $b->siswa->kelas->nama_kelas ?? ''),
        fn($a, $b) => strcmp($a->siswa->nama, $b->siswa->nama),
        ])->values();

        // Stats
        $stats = [
            'total' => $pesertaList->count(),
            'belum' => $pesertaList->where('status', 'belum')->count(),
            'sedang' => $pesertaList->where('status', 'sedang')->count(),
            'selesai' => $pesertaList->where('status', 'selesai')->count(),
        ];

        // If filtered, recount from all peserta
        if ($request->filled('filter_status') || $request->filled('search')) {
            $allPeserta = PesertaUjian::where('ujian_id', $ujian->id)->whereHas('siswa');
            $stats = [
                'total' => $allPeserta->count(),
                'belum' => (clone $allPeserta)->where('status', 'belum')->count(),
                'sedang' => (clone $allPeserta)->where('status', 'sedang')->count(),
                'selesai' => (clone $allPeserta)->where('status', 'selesai')->count(),
            ];
        }

        return view('status-peserta.show', compact('ujian', 'pesertaList', 'stats'));
    }

    /**
     * Reset seorang peserta yang terkendala saat mengerjakan ujian (device
     * crash, listrik/koneksi putus, salah ke-submit oleh anti-cheat, dll).
     *
     * Peserta dikembalikan ke status 'sedang' dan diberi sisa waktu baru
     * supaya bisa login lagi dan melanjutkan. Jawaban yang sudah tersimpan
     * (jawaban_siswas) TIDAK disentuh sama sekali — hasil pengerjaan siswa
     * tetap sesuai posisi terakhir dia mengerjakan, tidak direset ke nol.
     */
    public function resetPeserta(Request $request, Ujian $ujian, PesertaUjian $peserta)
    {
        if ($peserta->ujian_id !== $ujian->id) {
            abort(404);
        }

        if (!in_array($peserta->status, ['sedang', 'selesai'])) {
            return back()->with('error', 'Peserta ini belum memulai ujian, tidak ada yang perlu direset.');
        }

        $request->validate([
            'menit' => 'required|integer|min:1|max:'.$ujian->durasi_menit,
            'catatan' => 'nullable|string|max:500',
        ], [
            'menit.max' => 'Sisa waktu tidak boleh melebihi durasi ujian ('.$ujian->durasi_menit.' menit).',
        ]);

        $peserta->load('siswa');
        $statusSebelumnya = $peserta->status;
        $menitBaru = (int) $request->menit;
        $adaPelanggaran = $peserta->violation_flag;

        $resetData = [
            'status' => 'sedang',
            'waktu_mulai' => now()->subMinutes($ujian->durasi_menit - $menitBaru),
            'waktu_selesai' => null,
            'nilai' => null,
            // Reset ini juga jadi satu-satunya cara alert pelanggaran anti-cheat
            // di dashboard siswa hilang (lihat ExamController::antiCheatViolation).
            // Jawaban yang sudah tersimpan (jawaban_siswas) tidak ikut disentuh.
            'violation_flag' => false,
            'violation_type' => null,
            'violation_detail' => null,
            'violated_at' => null,
        ];

        // Hitungan peringatan anti-cheat ikut dikosongkan. Kalau tidak, siswa
        // langsung dihentikan lagi begitu membuka ujian karena batasnya masih tercapai.
        if (PesertaUjian::supportsTabSwitchCount()) {
            $resetData['tab_switch_count'] = 0;
        }

        $peserta->update($resetData);

        $jumlahTerjawab = JawabanSiswa::where('peserta_ujian_id', $peserta->id)
            ->whereNotNull('jawaban_dipilih')
            ->where('jawaban_dipilih', '!=', '')
            ->count();

        ActivityLog::log('reset_peserta', 'ujian', sprintf(
            'Reset peserta ujian "%s" pada %s (status sebelumnya: %s → sedang, sisa waktu baru: %d menit, %d jawaban tersimpan dipertahankan%s)%s',
            $peserta->siswa->nama ?? '-',
            $ujian->nama_ujian,
            $statusSebelumnya,
            $menitBaru,
            $jumlahTerjawab,
            $adaPelanggaran ? ', alert pelanggaran anti-cheat dibersihkan' : '',
            $request->filled('catatan') ? '. Catatan: '.$request->catatan : ''
        ), [
            'peserta_ujian_id' => $peserta->id,
            'siswa_id' => $peserta->siswa_id,
            'status_sebelumnya' => $statusSebelumnya,
            'menit_baru' => $menitBaru,
            'jawaban_dipertahankan' => $jumlahTerjawab,
            'pelanggaran_dibersihkan' => $adaPelanggaran,
            'catatan' => $request->catatan,
        ]);

        $successMessage = "Peserta {$peserta->siswa->nama} berhasil direset. Semua jawaban yang sudah tersimpan tetap dipertahankan — siswa bisa login kembali dan melanjutkan dengan sisa waktu {$menitBaru} menit.";
        if ($adaPelanggaran) {
            $successMessage .= ' Alert pelanggaran anti-cheat di dashboard siswa juga sudah dibersihkan.';
        }

        return back()->with('success', $successMessage);
    }

    /**
     * Reset massal semua peserta pada satu ujian (mis. server/listrik/jaringan
     * sekolah bermasalah sehingga satu ruangan/angkatan terputus bersamaan).
     *
     * Perilakunya sama persis dengan resetPeserta() tapi untuk banyak peserta
     * sekaligus: status dikembalikan ke 'sedang' dengan sisa waktu baru, alert
     * anti-cheat dibersihkan, dan jawaban yang sudah tersimpan TIDAK disentuh.
     * Peserta yang belum mulai tidak ikut diproses.
     */
    public function resetSemua(Request $request, Ujian $ujian)
    {
        $request->validate([
            'cakupan' => 'required|in:semua,sedang,selesai,pelanggaran,terpilih',
            'peserta_ids' => 'required_if:cakupan,terpilih|array',
            'peserta_ids.*' => 'integer',
            'menit' => 'required|integer|min:1|max:'.$ujian->durasi_menit,
            'catatan' => 'nullable|string|max:500',
            // Reset beberapa peserta yang dicentang manual cukup konfirmasi biasa;
            // ketik RESET hanya diwajibkan untuk reset massal berdasarkan status.
            'konfirmasi' => 'exclude_if:cakupan,terpilih|required|in:RESET',
        ], [
            'peserta_ids.required_if' => 'Pilih minimal satu peserta yang akan direset.',
            'menit.max' => 'Sisa waktu tidak boleh melebihi durasi ujian ('.$ujian->durasi_menit.' menit).',
            'konfirmasi.in' => 'Ketik RESET (huruf besar) untuk konfirmasi reset semua peserta.',
            'konfirmasi.required' => 'Ketik RESET (huruf besar) untuk konfirmasi reset semua peserta.',
        ]);

        $query = PesertaUjian::where('ujian_id', $ujian->id)
            ->whereHas('siswa')
            ->whereIn('status', ['sedang', 'selesai']);

        switch ($request->cakupan) {
            case 'sedang':
                $query->where('status', 'sedang');
                break;
            case 'selesai':
                $query->where('status', 'selesai');
                break;
            case 'pelanggaran':
                $query->where('violation_flag', true);
                break;
            case 'terpilih':
                $query->whereIn('id', $request->input('peserta_ids', []));
                break;
        }

        $ids = $query->pluck('id');

        if ($ids->isEmpty()) {
            return back()->with('error', 'Tidak ada peserta yang cocok untuk direset (peserta yang belum mulai tidak ikut direset).');
        }

        $menitBaru = (int) $request->menit;
        $jumlahPelanggaran = PesertaUjian::whereIn('id', $ids)->where('violation_flag', true)->count();

        $resetData = [
            'status' => 'sedang',
            'waktu_mulai' => now()->subMinutes($ujian->durasi_menit - $menitBaru),
            'waktu_selesai' => null,
            'nilai' => null,
            'violation_flag' => false,
            'violation_type' => null,
            'violation_detail' => null,
            'violated_at' => null,
            'updated_at' => now(),
        ];

        if (PesertaUjian::supportsTabSwitchCount()) {
            $resetData['tab_switch_count'] = 0;
        }

        \Illuminate\Support\Facades\DB::transaction(function () use ($ids, $resetData) {
            PesertaUjian::whereIn('id', $ids)->update($resetData);
        });

        $labelCakupan = [
            'semua' => 'semua peserta yang sudah mulai',
            'sedang' => 'peserta berstatus sedang',
            'selesai' => 'peserta berstatus selesai',
            'pelanggaran' => 'peserta dengan alert pelanggaran',
            'terpilih' => 'peserta yang dipilih',
        ][$request->cakupan];

        ActivityLog::log('reset_peserta_massal', 'ujian', sprintf(
            'Reset massal %d peserta ujian %s (cakupan: %s, sisa waktu baru: %d menit, jawaban tersimpan dipertahankan%s)%s',
            $ids->count(),
            $ujian->nama_ujian,
            $labelCakupan,
            $menitBaru,
            $jumlahPelanggaran > 0 ? ", {$jumlahPelanggaran} alert pelanggaran dibersihkan" : '',
            $request->filled('catatan') ? '. Catatan: '.$request->catatan : ''
        ), [
            'peserta_ujian_ids' => $ids->all(),
            'cakupan' => $request->cakupan,
            'menit_baru' => $menitBaru,
            'pelanggaran_dibersihkan' => $jumlahPelanggaran,
            'catatan' => $request->catatan,
        ]);

        return back()->with('success', "{$ids->count()} peserta ({$labelCakupan}) berhasil direset. Semua jawaban yang sudah tersimpan tetap dipertahankan — siswa bisa login kembali dan melanjutkan dengan sisa waktu {$menitBaru} menit.");
    }
}
