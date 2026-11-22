<?php

namespace App\Http\Controllers;

use App\Events\SoalUpdated;
use App\Models\BankSoal;
use App\Models\Mapel;
use App\Models\OpsiJawaban;
use App\Models\Guru;
use App\Models\ActivityLog;
use App\Services\CacheService;
use Illuminate\Http\Request;

class BankSoalController extends Controller
{
    protected CacheService $cacheService;

    public function __construct(CacheService $cacheService)
    {
        $this->cacheService = $cacheService;
    }

    public function index(Request $request)
    {
        // ─── MODE 1: Grouped list by Mapel (default) ─────────────────────
        if (!$request->filled('mapel_id')) {
            $guruId = (auth()->user()->isGuru() && auth()->user()->guru)
                ? auth()->user()->guru->id
                : null;

            $query = \App\Models\Mapel::with('jurusan')
                ->withCount([
                'bankSoals as total_soal' => fn($q) => $guruId ? $q->where('guru_id', $guruId) : $q,
                'bankSoals as pg_soal' => fn($q) => ($guruId ? $q->where('guru_id', $guruId) : $q)->whereIn('tipe_soal', ['pg', 'pg_kompleks']),
                'bankSoals as essay_soal' => fn($q) => ($guruId ? $q->where('guru_id', $guruId) : $q)->where('tipe_soal', 'essay'),
                'bankSoals as bergambar_soal' => fn($q) => ($guruId ? $q->where('guru_id', $guruId) : $q)->whereNotNull('gambar_soal'),
            ]);

            // Guru: hanya tampilkan mapel yang di-assign via Data Guru
            if ($guruId) {
                $guru = \App\Models\Guru::find($guruId);
                $assignedIds = $guru ? $guru->mapels()->pluck('mapels.id')->toArray() : [];
                $query->whereIn('id', $assignedIds);
            }

            $mapels = $query->orderBy('kode_mapel')->get();

            // Admin/superadmin: siapa saja guru yang sudah menyatakan semua soal mapel benar.
            $konfirmasis = (!$guruId && \App\Models\SoalReview::tableReady())
                ? \App\Models\SoalReviewKonfirmasi::with('user:id,name')
                    ->whereIn('mapel_id', $mapels->pluck('id'))
                    ->latest('updated_at')
                    ->get()
                    ->groupBy('mapel_id')
                : null;

            return view('banksoal.index', compact('mapels', 'konfirmasis'));
        }

        // ─── MODE 2: Individual soals filtered by mapel ───────────────────
        $mapel = \App\Models\Mapel::findOrFail($request->mapel_id);
        $query = BankSoal::with(['mapel', 'guru', 'opsiJawabans'])
            ->where('mapel_id', $request->mapel_id);

        if (\App\Models\SoalReview::tableReady()) {
            $query->with('reviews.user:id,name');
        }

        if (auth()->user()->isGuru() && auth()->user()->guru) {
            $query->where('guru_id', auth()->user()->guru->id);
        }
        if ($request->filled('tipe_soal')) {
            $query->where('tipe_soal', $request->tipe_soal);
        }
        if ($request->filled('search')) {
            $query->where('pertanyaan', 'like', "%{$request->search}%");
        }
        if ($request->boolean('bergambar')) {
            $query->where(function ($q) {
                $q->whereNotNull('gambar_soal')
                    ->orWhereHas('opsiJawabans', fn($qq) => $qq->whereNotNull('gambar_opsi'));
            });
        }

        // Total soal bergambar untuk mapel ini (di luar filter/paginasi, buat stat card)
        $bergambarQuery = BankSoal::where('mapel_id', $request->mapel_id);
        if (auth()->user()->isGuru() && auth()->user()->guru) {
            $bergambarQuery->where('guru_id', auth()->user()->guru->id);
        }
        $totalBergambar = $bergambarQuery->where(function ($q) {
            $q->whereNotNull('gambar_soal')
                ->orWhereHas('opsiJawabans', fn($qq) => $qq->whereNotNull('gambar_opsi'));
        })->count();

        $soals = $query->latest()->paginate(20);
        $mapelList = \App\Models\Mapel::where('is_active', true)->get();

        return view('banksoal.soal_list', compact('soals', 'mapel', 'mapelList', 'totalBergambar'));
    }

    public function create()
    {
        $mapels = Mapel::where('is_active', true);

        // Guru: hanya mapel yang di-assign
        $user = auth()->user();
        if ($user->isGuru() && $user->guru) {
            $assignedIds = $user->guru->mapels()->pluck('mapels.id') ?? collect();
            $mapels->whereIn('id', $assignedIds);
        }

        $mapels = $mapels->orderBy('nama_mapel')->get();
        return view('banksoal.create', compact('mapels'));
    }

    public function store(Request $request)
    {
        $request->validate([
            'mapel_id' => 'required|exists:mapels,id',
            'tipe_soal' => 'required|in:pg,essay,pg_kompleks,menjodohkan',
            'bobot_nilai' => 'required|integer|min:1',
            'pertanyaan' => 'required|string',
            'gambar_soal' => 'nullable|image|max:2048',
            'opsi_gambar.*' => 'nullable|image|mimes:jpg,jpeg,png|max:1024',
        ], [
            'opsi_gambar.*.image' => 'File gambar opsi harus berupa gambar.',
            'opsi_gambar.*.mimes' => 'Format gambar opsi harus jpg, jpeg, atau png.',
            'opsi_gambar.*.max' => 'Ukuran gambar opsi maksimal 1MB.',
        ]);

        $guru = auth()->user()->guru;
        if (!$guru) {
            return back()->with('error', 'Profil guru tidak ditemukan.');
        }

        $data = $request->only(['mapel_id', 'tipe_soal', 'bobot_nilai', 'pertanyaan']);
        $data['guru_id'] = $guru->id;
        $data['status'] = 'aktif';

        if ($request->hasFile('gambar_soal')) {
            $data['gambar_soal'] = $request->file('gambar_soal')->store('soal-images', 'public');
        }

        $bankSoal = BankSoal::create($data);

        // Save options for PG type
        if (in_array($request->tipe_soal, ['pg', 'pg_kompleks'])) {
            $labels = $request->input('opsi_label', []);
            $contents = $request->input('opsi_isi', []);
            $corrects = $request->input('opsi_correct', []);
            $opsiGambars = $request->file('opsi_gambar', []);

            foreach ($labels as $i => $label) {
                if (!empty($contents[$i])) {
                    $gambarOpsi = null;
                    if (!empty($opsiGambars[$i])) {
                        $gambarOpsi = $opsiGambars[$i]->store('soal-gambar/opsi', 'public');
                    }

                    OpsiJawaban::create([
                        'bank_soal_id' => $bankSoal->id,
                        'opsi_label' => $label,
                        'isi_opsi' => $contents[$i],
                        'gambar_opsi' => $gambarOpsi,
                        'is_correct' => in_array($i, $corrects),
                    ]);
                }
            }
        }

        ActivityLog::log('create', 'bank_soal', "Membuat soal: {$bankSoal->id}");

        // Redirect back to soal list for this mapel
        return redirect()->route('banksoal.index', ['mapel_id' => $bankSoal->mapel_id])
            ->with('success', 'Soal berhasil ditambahkan!');
    }

    public function show(BankSoal $banksoal)
    {
        $banksoal->load(['mapel', 'guru', 'opsiJawabans']);
        return view('banksoal.show', compact('banksoal'));
    }

    public function edit(BankSoal $banksoal)
    {
        $banksoal->load('opsiJawabans');
        $mapels = Mapel::where('is_active', true)->get();
        return view('banksoal.edit', compact('banksoal', 'mapels'));
    }

    public function update(Request $request, BankSoal $banksoal)
    {
        $request->validate([
            'mapel_id' => 'required|exists:mapels,id',
            'tipe_soal' => 'required|in:pg,essay,pg_kompleks,menjodohkan',
            'bobot_nilai' => 'required|integer|min:1',
            'pertanyaan' => 'required|string',
            'opsi_gambar.*' => 'nullable|image|mimes:jpg,jpeg,png|max:1024',
        ], [
            'opsi_gambar.*.image' => 'File gambar opsi harus berupa gambar.',
            'opsi_gambar.*.mimes' => 'Format gambar opsi harus jpg, jpeg, atau png.',
            'opsi_gambar.*.max' => 'Ukuran gambar opsi maksimal 1MB.',
        ]);

        $data = $request->only(['mapel_id', 'tipe_soal', 'bobot_nilai', 'pertanyaan', 'status']);

        if ($request->hasFile('gambar_soal')) {
            $data['gambar_soal'] = $request->file('gambar_soal')->store('soal-images', 'public');
        }

        $banksoal->update($data);

        // Update options
        if (in_array($request->tipe_soal, ['pg', 'pg_kompleks'])) {
            $banksoal->opsiJawabans()->delete();

            $labels = $request->input('opsi_label', []);
            $contents = $request->input('opsi_isi', []);
            $corrects = $request->input('opsi_correct', []);
            $opsiGambars = $request->file('opsi_gambar', []);
            $existingGambars = $request->input('opsi_gambar_existing', []);

            foreach ($labels as $i => $label) {
                if (!empty($contents[$i])) {
                    $gambarOpsi = $existingGambars[$i] ?? null;
                    if (!empty($opsiGambars[$i])) {
                        $gambarOpsi = $opsiGambars[$i]->store('soal-gambar/opsi', 'public');
                    }

                    OpsiJawaban::create([
                        'bank_soal_id' => $banksoal->id,
                        'opsi_label' => $label,
                        'isi_opsi' => $contents[$i],
                        'gambar_opsi' => $gambarOpsi,
                        'is_correct' => in_array($i, $corrects),
                    ]);
                }
            }
        }

        ActivityLog::log('update', 'bank_soal', "Mengupdate soal: {$banksoal->id}");

        $this->notifyUjiansOfSoalUpdate($banksoal);

        return redirect()->route('banksoal.index')->with('success', 'Soal berhasil diupdate!');
    }

    /**
     * Invalidate the cached soal set for every ujian that uses this soal (so a
     * fresh page load never serves stale content) and push a real-time update
     * to any ujian that's currently in progress, so siswa already mid-exam see
     * the change without reloading.
     */
    private function notifyUjiansOfSoalUpdate(BankSoal $banksoal): void
    {
        $ujians = $banksoal->ujians()->get(['ujians.id', 'ujians.status', 'ujians.tanggal_mulai', 'ujians.tanggal_selesai']);

        foreach ($ujians as $ujian) {
            $this->cacheService->invalidateUjian($ujian->id);

            if ($ujian->isActive()) {
                try {
                    broadcast(new SoalUpdated($ujian->id, $banksoal->id));
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning('Gagal broadcast SoalUpdated: ' . $e->getMessage());
                }
            }
        }
    }

    public function destroy(BankSoal $banksoal)
    {
        $mapelId = $banksoal->mapel_id;
        ActivityLog::log('delete', 'bank_soal', "Menghapus soal: {$banksoal->id}");
        $banksoal->delete();
        return redirect()->route('banksoal.index', ['mapel_id' => $mapelId])
            ->with('success', 'Soal berhasil dihapus!');
    }

    public function bulkDestroy(Request $request)
    {
        $mapelId = $request->input('mapel_id');

        // Mode 1: Hapus semua soal untuk satu mapel (dari halaman index)
        if ($request->input('delete_all_mapel')) {
            $soals = BankSoal::where('mapel_id', $mapelId);

            if (auth()->user()->isGuru() && auth()->user()->guru) {
                $soals->where('guru_id', auth()->user()->guru->id);
            }

            $count = $soals->count();
            $soals->delete();

            ActivityLog::log('delete', 'bank_soal', "Hapus semua {$count} soal mapel ID: {$mapelId}");

            return redirect()->route('banksoal.index')->with('success', "{$count} soal berhasil dihapus!");
        }

        // Mode 2: Hapus soal terpilih (dari halaman soal list)
        $ids = $request->input('ids', []);

        if (empty($ids)) {
            return back()->with('error', 'Tidak ada soal yang dipilih.');
        }

        $soals = BankSoal::whereIn('id', $ids);

        if (auth()->user()->isGuru() && auth()->user()->guru) {
            $soals->where('guru_id', auth()->user()->guru->id);
        }

        $count = $soals->count();
        $soals->delete();

        ActivityLog::log('delete', 'bank_soal', "Hapus massal {$count} soal");

        $redirect = $mapelId
            ? route('banksoal.index', ['mapel_id' => $mapelId])
            : route('banksoal.index');

        return redirect($redirect)->with('success', "{$count} soal berhasil dihapus!");
    }
}
