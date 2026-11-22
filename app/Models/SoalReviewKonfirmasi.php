<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Pernyataan guru bahwa seluruh soal satu mapel sudah ia cek dan benar.
 *
 * Konfirmasi hanya dianggap berlaku selama kondisi itu masih benar: begitu ada
 * soal baru, atau satu soal ditandai salah / dibatalkan penilaiannya, guru
 * diminta mengonfirmasi ulang (lihat ReviewSoalController::stats()).
 */
class SoalReviewKonfirmasi extends Model
{
    protected $table = 'soal_review_konfirmasis';

    protected $fillable = ['mapel_id', 'user_id', 'total_soal', 'catatan'];

    protected $casts = ['total_soal' => 'integer'];

    public function mapel()
    {
        return $this->belongsTo(Mapel::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
