<?php

use App\Services\SoalReviewSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Idempoten: aplikasi bisa sudah membuat tabelnya sendiri (SoalReviewSchema::ensure()).
    public function up(): void
    {
        SoalReviewSchema::createKonfirmasiTable();
    }

    public function down(): void
    {
        Schema::dropIfExists('soal_review_konfirmasis');
    }
};
