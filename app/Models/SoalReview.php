<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Services\SoalReviewSchema;

class SoalReview extends Model
{
    protected $fillable = ['bank_soal_id', 'user_id', 'status', 'catatan'];

    public function bankSoal()
    {
        return $this->belongsTo(BankSoal::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    // Server produksi kerap tertinggal migrasi: tabelnya dibuat otomatis bila belum ada.
    // false hanya bila pembuatan itu gagal (mis. user DB tanpa hak CREATE) — fitur mati dengan tenang, bukan 500.
    public static function tableReady(): bool
    {
        return SoalReviewSchema::ensure();
    }
}
