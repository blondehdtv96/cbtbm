<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PesertaUjian extends Model
{
    use HasFactory;

    protected $fillable = [
        'ujian_id', 'siswa_id', 'waktu_mulai', 'waktu_selesai',
        'nilai', 'status', 'soal_order',
        'violation_flag', 'violation_type', 'violation_detail', 'violated_at',
        'tab_switch_count',
    ];

    protected $casts = [
        'waktu_mulai' => 'datetime',
        'waktu_selesai' => 'datetime',
        'nilai' => 'decimal:2',
        'violation_flag' => 'boolean',
        'violated_at' => 'datetime',
        'tab_switch_count' => 'integer',
    ];

    /**
     * Apakah kolom `tab_switch_count` sudah ada di database.
     *
     * Kolom ini berasal dari migrasi 2026_11_28_000000. Di server yang belum
     * menjalankan `php artisan migrate`, penghitung server-side dilewati dan
     * anti-cheat kembali memakai hitungan di browser saja, supaya halaman
     * ujian tidak balas 500 hanya karena kolom ini belum ada.
     */
    public static function supportsTabSwitchCount(): bool
    {
        static $supported = null;

        if ($supported === null) {
            try {
                $supported = \Illuminate\Support\Facades\Schema::hasColumn('peserta_ujians', 'tab_switch_count');
            } catch (\Throwable $e) {
                $supported = false;
            }
        }

        return $supported;
    }

    public function ujian()
    {
        return $this->belongsTo(Ujian::class);
    }

    public function siswa()
    {
        return $this->belongsTo(Siswa::class);
    }

    public function jawabanSiswas()
    {
        return $this->hasMany(JawabanSiswa::class);
    }

    public function getSoalOrderArray(): array
    {
        return $this->soal_order ? json_decode($this->soal_order, true) : [];
    }
}
