<?php

namespace App\Services;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Sumber tunggal skema fitur "Cek Soal".
 *
 * Server produksi kerap tertinggal migrasi, dan dulu akibatnya guru melihat
 * peringatan "Fitur cek soal belum aktif ... jalankan php artisan migrate"
 * tanpa bisa berbuat apa-apa. Sekarang tabelnya dibuat otomatis saat fitur
 * pertama kali dipakai (idempoten), sama seperti yang dilakukan migrasinya.
 * Peringatan hanya muncul lagi bila user database memang tidak punya hak
 * CREATE TABLE — dan penyebabnya dicatat di log.
 *
 * Dipakai bersama oleh migrasi 2026_11_09_000000 & 2026_11_14_000000,
 * model SoalReview/SoalReviewKonfirmasi, dan `php artisan app:repair-schema`.
 */
class SoalReviewSchema
{
    public const REVIEWS = 'soal_reviews';
    public const KONFIRMASI = 'soal_review_konfirmasis';

    private static ?bool $ready = null;

    /** Pastikan kedua tabel ada. Hasilnya di-cache per request. */
    public static function ensure(): bool
    {
        if (self::$ready !== null) {
            return self::$ready;
        }

        try {
            self::createReviewsTable();
            self::createKonfirmasiTable();
            return self::$ready = true;
        } catch (Throwable $e) {
            Log::warning('Tabel fitur Cek Soal tidak bisa dibuat otomatis: ' . $e->getMessage());
            return self::$ready = Schema::hasTable(self::REVIEWS) && Schema::hasTable(self::KONFIRMASI);
        }
    }

    /** Tabel yang belum ada (untuk laporan app:repair-schema). */
    public static function missing(): array
    {
        return array_values(array_filter(
            [self::REVIEWS, self::KONFIRMASI],
            static fn (string $t): bool => !Schema::hasTable($t)
        ));
    }

    /** Lupakan hasil cache, mis. sesudah tabel dihapus di test. */
    public static function reset(): void
    {
        self::$ready = null;
    }

    public static function createReviewsTable(): void
    {
        self::createIfMissing(self::REVIEWS, static function (Blueprint $table, bool $withForeignKeys): void {
            $table->id();
            if ($withForeignKeys) {
                $table->foreignId('bank_soal_id')->constrained('bank_soals')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            } else {
                $table->unsignedBigInteger('bank_soal_id')->index();
                $table->unsignedBigInteger('user_id')->index();
            }
            $table->enum('status', ['benar', 'salah']);
            $table->text('catatan')->nullable();
            $table->timestamps();

            $table->unique(['bank_soal_id', 'user_id']);
            $table->index('status');
        });
    }

    public static function createKonfirmasiTable(): void
    {
        self::createIfMissing(self::KONFIRMASI, static function (Blueprint $table, bool $withForeignKeys): void {
            $table->id();
            if ($withForeignKeys) {
                $table->foreignId('mapel_id')->constrained('mapels')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            } else {
                $table->unsignedBigInteger('mapel_id')->index();
                $table->unsignedBigInteger('user_id')->index();
            }
            $table->unsignedInteger('total_soal');
            $table->text('catatan')->nullable();
            $table->timestamps();

            $table->unique(['mapel_id', 'user_id']);
        });
    }

    /**
     * Buat tabel bila belum ada. Kalau foreign key gagal (mis. engine/tipe
     * kolom induk berbeda di server lama), ulangi tanpa foreign key supaya
     * fiturnya tetap jalan; baris yatim cukup diabaikan oleh query-nya.
     */
    private static function createIfMissing(string $name, callable $define): void
    {
        if (Schema::hasTable($name)) {
            return;
        }

        try {
            Schema::create($name, static fn (Blueprint $t) => $define($t, true));
        } catch (Throwable $e) {
            Schema::dropIfExists($name);
            Log::info("Membuat {$name} tanpa foreign key: " . $e->getMessage());
            Schema::create($name, static fn (Blueprint $t) => $define($t, false));
        }
    }
}
