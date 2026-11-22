<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\BankSoal;
use App\Models\Mapel;
use App\Models\SoalReview;
use App\Models\SoalReviewKonfirmasi;
use Illuminate\Http\Request;

class ReviewSoalController extends Controller
{
    private const NOT_READY = 'Fitur cek soal tidak bisa menyiapkan tabelnya di database. Hubungi admin server (lihat storage/logs/laravel.log).';

    public function index()
    {
        $userId = auth()->id();
        $ready = SoalReview::tableReady();

        $counts = ['bankSoals as total_soal'];
        if ($ready) {
            $counts['bankSoals as dicek_soal'] = fn($q) => $q->whereHas('reviews', fn($r) => $r->where('user_id', $userId));
            $counts['bankSoals as benar_soal'] = fn($q) => $q->whereHas('reviews', fn($r) => $r->where('user_id', $userId)->where('status', 'benar'));
            $counts['bankSoals as salah_soal'] = fn($q) => $q->whereHas('reviews', fn($r) => $r->where('user_id', $userId)->where('status', 'salah'));
        }

        $mapels = $this->accessibleMapels()
            ->with('jurusan')
            ->withCount($counts)
            ->orderBy('kode_mapel')
            ->get();

        $konfirmasis = $ready
            ? SoalReviewKonfirmasi::where('user_id', $userId)->whereIn('mapel_id', $mapels->pluck('id'))->get()->keyBy('mapel_id')
            : collect();

        return view('review-soal.index', compact('mapels', 'ready', 'konfirmasis'));
    }

    public function show(Request $request, Mapel $mapel)
    {
        $this->authorizeMapel($mapel);

        $userId = auth()->id();
        $ready = SoalReview::tableReady();
        $filter = $request->input('filter', 'semua');

        $query = BankSoal::with(['opsiJawabans', 'guru'])
            ->where('mapel_id', $mapel->id)
            ->orderBy('id');

        if ($ready) {
            $query->with(['reviews' => fn($q) => $q->where('user_id', $userId)]);

            match ($filter) {
                'belum' => $query->whereDoesntHave('reviews', fn($q) => $q->where('user_id', $userId)),
                'benar', 'salah' => $query->whereHas('reviews', fn($q) => $q->where('user_id', $userId)->where('status', $filter)),
                default => null,
            };
        }

        if ($request->filled('tipe_soal')) {
            $query->where('tipe_soal', $request->tipe_soal);
        }
        if ($request->filled('search')) {
            $query->where('pertanyaan', 'like', "%{$request->search}%");
        }

        $soals = $query->paginate(10)->withQueryString();
        $stats = $this->stats($mapel, $userId, $ready);
        $konfirmasi = $ready
            ? SoalReviewKonfirmasi::where('mapel_id', $mapel->id)->where('user_id', $userId)->first()
            : null;

        return view('review-soal.show', compact('mapel', 'soals', 'stats', 'filter', 'ready', 'konfirmasi'));
    }

    public function store(Request $request, BankSoal $banksoal)
    {
        $this->authorizeMapel($banksoal->mapel);

        if (!SoalReview::tableReady()) {
            return back()->with('error', self::NOT_READY);
        }

        $validated = $request->validate([
            'status' => 'required|in:benar,salah',
            'catatan' => 'nullable|required_if:status,salah|string|max:1000',
        ], [
            'catatan.required_if' => 'Tuliskan bagian yang salah agar pembuat soal bisa memperbaikinya.',
        ]);

        SoalReview::updateOrCreate(
            ['bank_soal_id' => $banksoal->id, 'user_id' => auth()->id()],
            ['status' => $validated['status'], 'catatan' => $validated['catatan'] ?? null]
        );

        // Satu soal salah berarti pernyataan "semua soal benar" tidak berlaku lagi.
        if ($validated['status'] === 'salah') {
            $this->dropKonfirmasi($banksoal->mapel_id);
        }

        ActivityLog::log('review', 'bank_soal', "Cek soal #{$banksoal->id}: {$validated['status']}");

        return redirect()->to(url()->previous() . '#soal-' . $banksoal->id)
            ->with('success', "Soal #{$banksoal->id} ditandai " . strtoupper($validated['status']) . '.');
    }

    public function destroy(BankSoal $banksoal)
    {
        $this->authorizeMapel($banksoal->mapel);

        if (SoalReview::tableReady()) {
            SoalReview::where('bank_soal_id', $banksoal->id)->where('user_id', auth()->id())->delete();
            $this->dropKonfirmasi($banksoal->mapel_id);
        }

        return redirect()->to(url()->previous() . '#soal-' . $banksoal->id)
            ->with('success', "Penilaian soal #{$banksoal->id} dibatalkan.");
    }

    /** Guru menyatakan seluruh soal mapel ini sudah dicek dan benar. */
    public function konfirmasi(Request $request, Mapel $mapel)
    {
        $this->authorizeMapel($mapel);

        if (!SoalReview::tableReady()) {
            return back()->with('error', self::NOT_READY);
        }

        $validated = $request->validate(['catatan' => 'nullable|string|max:1000']);
        $stats = $this->stats($mapel, auth()->id(), true);

        if (!$stats['bisa_konfirmasi']) {
            $pesan = $stats['total'] === 0
                ? 'Mapel ini belum memiliki soal.'
                : 'Konfirmasi hanya bisa setelah semua soal dicek dan tidak ada yang salah '
                    . '(belum dicek: ' . $stats['belum'] . ', salah: ' . $stats['salah'] . ').';
            return back()->with('error', $pesan);
        }

        SoalReviewKonfirmasi::updateOrCreate(
            ['mapel_id' => $mapel->id, 'user_id' => auth()->id()],
            ['total_soal' => $stats['total'], 'catatan' => $validated['catatan'] ?? null]
        );

        ActivityLog::log('review', 'mapel', "Konfirmasi semua soal benar: {$mapel->nama_mapel} ({$stats['total']} soal)");

        return back()->with('success', "Terima kasih! Seluruh {$stats['total']} soal {$mapel->nama_mapel} dikonfirmasi BENAR.");
    }

    public function batalKonfirmasi(Mapel $mapel)
    {
        $this->authorizeMapel($mapel);

        if (SoalReview::tableReady()) {
            $this->dropKonfirmasi($mapel->id);
            ActivityLog::log('review', 'mapel', "Membatalkan konfirmasi soal: {$mapel->nama_mapel}");
        }

        return back()->with('success', 'Konfirmasi dibatalkan.');
    }

    /**
     * Ringkasan cek soal milik satu guru untuk satu mapel.
     * bisa_konfirmasi: semua soal sudah dicek dan tidak ada yang salah.
     */
    private function stats(Mapel $mapel, int $userId, bool $ready): array
    {
        $stats = ['total' => BankSoal::where('mapel_id', $mapel->id)->count(), 'benar' => 0, 'salah' => 0];

        if ($ready) {
            $reviewCounts = SoalReview::where('user_id', $userId)
                ->whereHas('bankSoal', fn($q) => $q->where('mapel_id', $mapel->id))
                ->selectRaw('status, COUNT(*) as jumlah')
                ->groupBy('status')
                ->pluck('jumlah', 'status');
            $stats['benar'] = (int) ($reviewCounts['benar'] ?? 0);
            $stats['salah'] = (int) ($reviewCounts['salah'] ?? 0);
        }

        $stats['belum'] = max(0, $stats['total'] - $stats['benar'] - $stats['salah']);
        $stats['bisa_konfirmasi'] = $ready && $stats['total'] > 0 && $stats['belum'] === 0 && $stats['salah'] === 0;

        return $stats;
    }

    private function dropKonfirmasi(?int $mapelId): void
    {
        SoalReviewKonfirmasi::where('mapel_id', $mapelId)->where('user_id', auth()->id())->delete();
    }

    private function accessibleMapels()
    {
        $user = auth()->user();
        $query = Mapel::query();

        if ($user->isGuru()) {
            $assignedIds = $user->guru ? $user->guru->mapels()->pluck('mapels.id') : collect();
            $query->whereIn('id', $assignedIds);
        }

        return $query;
    }

    private function authorizeMapel(?Mapel $mapel): void
    {
        abort_unless($mapel && $this->accessibleMapels()->whereKey($mapel->id)->exists(), 403,
            'Mata pelajaran ini tidak di-assign ke Anda.');
    }
}
