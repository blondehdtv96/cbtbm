<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Jumlah peringatan anti-cheat (pindah tab / DevTools) disimpan di server,
     * bukan hanya di sessionStorage browser. Dengan begitu siswa tidak bisa
     * me-reset toleransinya dengan menutup tab lalu membuka ujian di tab baru.
     *
     * Idempoten seperti migrasi violation_* (lihat 2026_09_18_000313), karena
     * `php artisan app:repair-schema` bisa saja sudah menambahkan kolomnya.
     */
    public function up(): void
    {
        if (!Schema::hasColumn('peserta_ujians', 'tab_switch_count')) {
            Schema::table('peserta_ujians', function (Blueprint $table) {
                $table->unsignedInteger('tab_switch_count')->default(0)->after('violated_at');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('peserta_ujians', 'tab_switch_count')) {
            Schema::table('peserta_ujians', function (Blueprint $table) {
                $table->dropColumn('tab_switch_count');
            });
        }
    }
};
