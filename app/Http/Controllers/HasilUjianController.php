<?php

namespace App\Http\Controllers;

use App\Models\Ujian;
use Illuminate\Http\Request;

class HasilUjianController extends Controller
{
    /**
     * Daftar semua ujian untuk manajemen & download hasil secara terpusat,
     * terpisah dari menu Ujian supaya admin tidak perlu masuk ke tiap ujian
     * satu-satu hanya untuk mengunduh nilai.
     */
    public function index(Request $request)
    {
        $query = Ujian::with(['mapel', 'guru', 'sesiUjian', 'kelasList'])
            ->withCount([
                'pesertaUjians',
                'pesertaUjians as selesai_count' => fn($q) => $q->where('status', 'selesai'),
            ])
            ->withAvg(['pesertaUjians as rata_rata_nilai' => fn($q) => $q->where('status', 'selesai')], 'nilai');

        if ($request->filled('search')) {
            $query->where('nama_ujian', 'like', "%{$request->search}%");
        }

        if ($request->filled('mapel_id')) {
            $query->where('mapel_id', $request->mapel_id);
        }

        // Pembatas hari: preset cepat (hari ini / 7 hari / 30 hari / bulan ini)
        // atau rentang tanggal manual. Ujian ikut jika jadwalnya beririsan
        // dengan rentang, jadi ujian beberapa hari tetap tertangkap.
        [$dari, $sampai] = $this->resolveRentangTanggal($request);

        if ($dari) {
            $query->where(fn($q) => $q->whereDate('tanggal_selesai', '>=', $dari)
                ->orWhere(fn($q2) => $q2->whereNull('tanggal_selesai')->whereDate('tanggal_mulai', '>=', $dari)));
        }
        if ($sampai) {
            $query->whereDate('tanggal_mulai', '<=', $sampai);
        }

        // Default: hanya tampilkan ujian yang sudah punya peserta selesai
        // (paling relevan untuk didownload), kecuali admin cari yang lain.
        if ($request->boolean('semua', false) === false && !$request->filled('search') && !$request->filled('mapel_id')) {
            $query->whereHas('pesertaUjians', fn($q) => $q->where('status', 'selesai'));
        }

        $ujians = $query->orderByDesc('tanggal_mulai')->latest()->paginate(15)->withQueryString();

        $mapelList = \App\Models\Mapel::orderBy('nama_mapel')->get();

        return view('hasil-ujian.index', compact('ujians', 'mapelList', 'dari', 'sampai'));
    }

    /**
     * @return array{0: ?string, 1: ?string} tanggal Y-m-d (atau null)
     */
    private function resolveRentangTanggal(Request $request): array
    {
        $today = now()->startOfDay();

        switch ($request->input('periode')) {
            case 'hari_ini':
                return [$today->toDateString(), $today->toDateString()];
            case '7_hari':
                return [$today->copy()->subDays(6)->toDateString(), $today->toDateString()];
            case '30_hari':
                return [$today->copy()->subDays(29)->toDateString(), $today->toDateString()];
            case 'bulan_ini':
                return [$today->copy()->startOfMonth()->toDateString(), $today->copy()->endOfMonth()->toDateString()];
        }

        $parse = function ($value) {
            if (!$value) {
                return null;
            }
            try {
                return \Carbon\Carbon::createFromFormat('Y-m-d', $value)->toDateString();
            } catch (\Throwable) {
                return null;
            }
        };

        $dari = $parse($request->input('dari'));
        $sampai = $parse($request->input('sampai'));

        if ($dari && $sampai && $dari > $sampai) {
            [$dari, $sampai] = [$sampai, $dari];
        }

        return [$dari, $sampai];
    }
}
