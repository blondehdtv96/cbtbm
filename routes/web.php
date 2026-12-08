<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\BankSoalController;
use App\Http\Controllers\UjianController;
use App\Http\Controllers\ExamController;
use App\Http\Controllers\ManajemenController;
use App\Http\Controllers\ManajemenSiswaController;
use App\Http\Controllers\ImportSiswaController;
use App\Http\Controllers\ImportBankSoalController;
use App\Http\Controllers\KartuPesertaController;
use App\Http\Controllers\StatusPesertaController;
use App\Http\Controllers\HasilUjianController;
use App\Http\Controllers\GuruController;
use App\Http\Controllers\AntiCheatController;
use App\Http\Controllers\SoalGambarLibraryController;
use App\Http\Controllers\ReviewSoalController;

/* |-------------------------------------------------------------------------- | Web Routes |-------------------------------------------------------------------------- */

// Auth Routes
Route::get('/', fn() => redirect()->route('login'));
Route::get('/login', [LoginController::class , 'showLoginForm'])->name('login');
Route::post('/login', [LoginController::class , 'login'])->middleware('throttle.custom:5,1')->name('login.process');

// Staff (Guru/Admin) login — deliberately not linked from the siswa page, direct URL only.
Route::get('/staff/login', [LoginController::class , 'showStaffLoginForm'])->name('staff.login');
Route::post('/staff/login', [LoginController::class , 'staffLogin'])->middleware('throttle.custom:5,1')->name('staff.login.process');

Route::post('/logout', [LoginController::class , 'logout'])->name('logout');

// Super Admin Routes
Route::middleware(['auth', 'role:superadmin'])->prefix('superadmin')->name('superadmin.')->group(function () {
    Route::get('/dashboard', [DashboardController::class , 'superadmin'])->name('dashboard');
    
    // System Settings (Superadmin only)
    Route::get('/settings', [App\Http\Controllers\SystemSettingController::class, 'index'])->name('settings.index');
    Route::put('/settings', [App\Http\Controllers\SystemSettingController::class, 'update'])->name('settings.update');
    Route::post('/settings/delete-image', [App\Http\Controllers\SystemSettingController::class, 'deleteImage'])->name('settings.delete-image');
    Route::post('/settings/reset', [App\Http\Controllers\SystemSettingController::class, 'reset'])->name('settings.reset');
    Route::get('/settings/clear-cache', [App\Http\Controllers\SystemSettingController::class, 'clearCache'])->name('settings.clear-cache');

    // Database Backup & Restore (Superadmin only — restore overwrites live data)
    Route::get('/backup', [App\Http\Controllers\DatabaseBackupController::class, 'index'])->name('backup.index');
    Route::post('/backup', [App\Http\Controllers\DatabaseBackupController::class, 'store'])->name('backup.store');
    Route::get('/backup/{filename}/download', [App\Http\Controllers\DatabaseBackupController::class, 'download'])->name('backup.download');
    Route::delete('/backup/{filename}', [App\Http\Controllers\DatabaseBackupController::class, 'destroy'])->name('backup.destroy');
    Route::post('/backup/upload', [App\Http\Controllers\DatabaseBackupController::class, 'upload'])->name('backup.upload');
    Route::post('/backup/{filename}/restore', [App\Http\Controllers\DatabaseBackupController::class, 'restore'])->name('backup.restore');
});

// Admin Routes
Route::middleware(['auth', 'role:superadmin,admin'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/dashboard', [DashboardController::class , 'admin'])->name('dashboard');

    // User Management (non-siswa: superadmin, admin, guru)
    Route::resource('users', UserController::class);
    Route::patch('/users/{user}/toggle-active', [UserController::class , 'toggleActive'])->name('users.toggle-active');

    // Manajemen Siswa
    Route::get('/siswa-manage', [ManajemenSiswaController::class , 'index'])->name('siswa.index');
    Route::get('/siswa-manage/export', [ManajemenSiswaController::class , 'export'])->name('siswa.export');
    Route::get('/siswa-manage/create', [ManajemenSiswaController::class , 'create'])->name('siswa.create');
    Route::post('/siswa-manage', [ManajemenSiswaController::class , 'store'])->name('siswa.store');
    Route::delete('/siswa-manage/bulk-destroy', [ManajemenSiswaController::class , 'bulkDestroy'])->name('siswa.bulk-destroy');
    Route::get('/siswa-manage/{siswa}/edit', [ManajemenSiswaController::class , 'edit'])->name('siswa.edit');
    Route::put('/siswa-manage/{siswa}', [ManajemenSiswaController::class , 'update'])->name('siswa.update');
    Route::delete('/siswa-manage/{siswa}', [ManajemenSiswaController::class , 'destroy'])->name('siswa.destroy');
    Route::patch('/siswa-manage/{siswa}/toggle', [ManajemenSiswaController::class , 'toggleActive'])->name('siswa.toggle-active');
    Route::get('/siswa-manage/{user}/credential', [ManajemenSiswaController::class , 'showCredential'])->name('siswa.credential');
    Route::post('/siswa-manage/{user}/reset-password', [ManajemenSiswaController::class , 'resetPassword'])->name('siswa.reset-password');

    // Import Siswa
    Route::get('/import-siswa', [ImportSiswaController::class , 'index'])->name('import-siswa.index');
    Route::post('/import-siswa/preview', [ImportSiswaController::class , 'preview'])->name('import-siswa.preview');
    Route::post('/import-siswa/import', [ImportSiswaController::class , 'import'])->name('import-siswa.import');
    Route::get('/import-siswa/progress', [ImportSiswaController::class , 'progress'])->name('import-siswa.progress');
    Route::post('/import-siswa/process-chunk', [ImportSiswaController::class , 'processChunk'])->name('import-siswa.process-chunk');
    Route::get('/import-siswa/result', [ImportSiswaController::class , 'result'])->name('import-siswa.result');
    Route::get('/import-siswa/template', [ImportSiswaController::class , 'downloadTemplate'])->name('import-siswa.template');
    Route::get('/import-siswa/download-credentials', [ImportSiswaController::class , 'downloadCredentials'])->name('import-siswa.download-credentials');

    // Data Guru
    Route::get('/guru', [GuruController::class , 'index'])->name('guru.index');
    Route::post('/guru', [GuruController::class , 'store'])->name('guru.store');
    Route::put('/guru/{guru}', [GuruController::class , 'update'])->name('guru.update');
    Route::delete('/guru/{guru}', [GuruController::class , 'destroy'])->name('guru.destroy');

    // Import Bank Soal
    Route::get('/import-banksoal', [ImportBankSoalController::class , 'index'])->name('import-banksoal.index');
    Route::get('/import-banksoal/template', [ImportBankSoalController::class , 'downloadTemplate'])->name('import-banksoal.template');
    Route::post('/import-banksoal/preview', [ImportBankSoalController::class , 'preview'])->name('import-banksoal.preview');
    Route::post('/import-banksoal/import', [ImportBankSoalController::class , 'import'])->name('import-banksoal.import');
    Route::get('/import-banksoal/result', [ImportBankSoalController::class , 'result'])->name('import-banksoal.result');

    // Pustaka Gambar Soal (untuk import bank soal via Excel dengan gambar)
    Route::get('/soal-gambar', [SoalGambarLibraryController::class , 'index'])->name('soal-gambar.index');
    Route::post('/soal-gambar', [SoalGambarLibraryController::class , 'store'])->name('soal-gambar.store');
    Route::delete('/soal-gambar-bulk', [SoalGambarLibraryController::class , 'bulkDestroy'])->name('soal-gambar.bulk-destroy');
    Route::delete('/soal-gambar/{soalGambar}', [SoalGambarLibraryController::class , 'destroy'])->name('soal-gambar.destroy');

    // Jurusan
    Route::get('/jurusan', [ManajemenController::class , 'jurusanIndex'])->name('jurusan.index');
    Route::post('/jurusan', [ManajemenController::class , 'jurusanStore'])->name('jurusan.store');
    Route::put('/jurusan/{jurusan}', [ManajemenController::class , 'jurusanUpdate'])->name('jurusan.update');
    Route::delete('/jurusan/{jurusan}', [ManajemenController::class , 'jurusanDestroy'])->name('jurusan.destroy');

    // Kelas
    Route::get('/kelas', [ManajemenController::class , 'kelasIndex'])->name('kelas.index');
    Route::post('/kelas', [ManajemenController::class , 'kelasStore'])->name('kelas.store');
    Route::put('/kelas/{kelas}', [ManajemenController::class , 'kelasUpdate'])->name('kelas.update');
    Route::delete('/kelas/{kelas}', [ManajemenController::class , 'kelasDestroy'])->name('kelas.destroy');

    // Mapel
    Route::get('/mapel', [ManajemenController::class , 'mapelIndex'])->name('mapel.index');
    Route::post('/mapel', [ManajemenController::class , 'mapelStore'])->name('mapel.store');
    Route::put('/mapel/{mapel}', [ManajemenController::class , 'mapelUpdate'])->name('mapel.update');
    Route::delete('/mapel/{mapel}', [ManajemenController::class , 'mapelDestroy'])->name('mapel.destroy');

    // Sesi Ujian
    Route::get('/sesi', [ManajemenController::class , 'sesiIndex'])->name('sesi.index');
    Route::post('/sesi', [ManajemenController::class , 'sesiStore'])->name('sesi.store');
    Route::put('/sesi/{sesi}', [ManajemenController::class , 'sesiUpdate'])->name('sesi.update');
    Route::delete('/sesi/{sesi}', [ManajemenController::class , 'sesiDestroy'])->name('sesi.destroy');

    // Anti-Cheat Log
    Route::get('/anti-cheat', [AntiCheatController::class , 'index'])->name('anti-cheat.index');
    Route::delete('/anti-cheat/bulk-destroy', [AntiCheatController::class , 'bulkDestroy'])->name('anti-cheat.bulk-destroy');
    Route::delete('/anti-cheat/clear', [AntiCheatController::class , 'clear'])->name('anti-cheat.clear');
    Route::delete('/anti-cheat/{log}', [AntiCheatController::class , 'destroy'])->name('anti-cheat.destroy');

    // Monitoring Penggunaan Aplikasi
    Route::get('/monitoring', [App\Http\Controllers\MonitoringController::class, 'index'])->name('monitoring.index');

    // System Settings
    Route::get('/settings', [App\Http\Controllers\SystemSettingController::class, 'index'])->name('settings.index');
    Route::put('/settings', [App\Http\Controllers\SystemSettingController::class, 'update'])->name('settings.update');
    Route::post('/settings/delete-image', [App\Http\Controllers\SystemSettingController::class, 'deleteImage'])->name('settings.delete-image');
    Route::post('/settings/reset', [App\Http\Controllers\SystemSettingController::class, 'reset'])->name('settings.reset');
    Route::get('/settings/clear-cache', [App\Http\Controllers\SystemSettingController::class, 'clearCache'])->name('settings.clear-cache');
});

// Guru Routes
Route::middleware(['auth', 'role:superadmin,admin,guru'])->prefix('guru')->name('guru.')->group(function () {
    Route::get('/dashboard', [DashboardController::class , 'guru'])->name('dashboard');
    Route::get('/profil', [GuruController::class , 'profil'])->name('profil');
    Route::put('/profil', [GuruController::class , 'updateProfil'])->name('profil.update');
    Route::put('/profil/password', [GuruController::class , 'updatePassword'])->name('profil.password');

    // Cek kebenaran soal yang dibuat superadmin/admin
    Route::get('/cek-soal', [ReviewSoalController::class , 'index'])->name('review-soal.index');
    Route::get('/cek-soal/{mapel}', [ReviewSoalController::class , 'show'])->name('review-soal.show');
    Route::post('/cek-soal/soal/{banksoal}', [ReviewSoalController::class , 'store'])->name('review-soal.store');
    Route::delete('/cek-soal/soal/{banksoal}', [ReviewSoalController::class , 'destroy'])->name('review-soal.destroy');
    Route::post('/cek-soal/{mapel}/konfirmasi', [ReviewSoalController::class , 'konfirmasi'])->name('review-soal.konfirmasi');
    Route::delete('/cek-soal/{mapel}/konfirmasi', [ReviewSoalController::class , 'batalKonfirmasi'])->name('review-soal.konfirmasi.batal');
});

// Bank Soal Routes (Admin + Guru)
Route::middleware(['auth', 'role:superadmin,admin,guru'])->group(function () {
    Route::resource('banksoal', BankSoalController::class);
    Route::post('banksoal/bulk-destroy', [BankSoalController::class , 'bulkDestroy'])->name('banksoal.bulk-destroy');
});

// Ujian Routes (Admin only)
Route::middleware(['auth', 'role:superadmin,admin'])->group(function () {
    Route::get('/ujian/soal-picker', [UjianController::class, 'soalPicker'])->name('ujian.soal-picker');
    Route::resource('ujian', UjianController::class);
    Route::patch('/ujian/{ujian}/publish', [UjianController::class , 'publish'])->name('ujian.publish');
    Route::get('/ujian/{ujian}/hasil', [UjianController::class , 'hasil'])->name('ujian.hasil');
    Route::get('/ujian/{ujian}/cetak-nilai', [UjianController::class , 'cetakNilai'])->name('ujian.cetak-nilai');
    Route::get('/ujian/{ujian}/print-nilai', [UjianController::class , 'printNilai'])->name('ujian.print-nilai');
    Route::get('/ujian/{ujian}/nilai-resmi/excel', [UjianController::class , 'nilaiResmiExcel'])->name('ujian.nilai-resmi.excel');
    Route::get('/ujian/{ujian}/nilai-resmi/print', [UjianController::class , 'nilaiResmiPrint'])->name('ujian.nilai-resmi.print');
    Route::get('/ujian/{ujian}/monitoring', [UjianController::class , 'monitoring'])->name('ujian.monitoring');

    // Jawaban peserta
    Route::get('/ujian/{ujian}/peserta/{peserta}/jawaban', [UjianController::class , 'showJawaban'])->name('ujian.peserta.jawaban');
    Route::post('/ujian/{ujian}/peserta/{peserta}/nilai', [UjianController::class , 'updateNilai'])->name('ujian.peserta.nilai');
});

// Kartu Peserta Routes (Admin only)
Route::middleware(['auth', 'role:superadmin,admin'])->group(function () {
    Route::get('/kartu-peserta', [KartuPesertaController::class , 'index'])->name('kartu-peserta.index');
    Route::post('/kartu-peserta/settings', [KartuPesertaController::class , 'saveSettings'])->name('kartu-peserta.save-settings');
    Route::get('/kartu-peserta/kelas-by-jurusan', [KartuPesertaController::class , 'kelasByJurusan'])->name('kartu-peserta.kelas-by-jurusan');
    Route::get('/kartu-peserta/print-by-kelas', [KartuPesertaController::class , 'printByKelas'])->name('kartu-peserta.print-by-kelas');
    Route::get('/kartu-peserta/{ujian}/preview', [KartuPesertaController::class , 'preview'])->name('kartu-peserta.preview');
    Route::get('/kartu-peserta/{ujian}/print', [KartuPesertaController::class , 'print'])->name('kartu-peserta.print');
});

// Hasil Ujian Routes (Admin only) — menu terpisah untuk download hasil ujian terpusat
Route::middleware(['auth', 'role:superadmin,admin'])->group(function () {
    Route::get('/hasil-ujian', [HasilUjianController::class , 'index'])->name('hasil-ujian.index');
});

// Status Peserta Routes (Admin only)
Route::middleware(['auth', 'role:superadmin,admin'])->group(function () {
    Route::get('/status-peserta', [StatusPesertaController::class , 'index'])->name('status-peserta.index');
    Route::get('/status-peserta/{ujian}', [StatusPesertaController::class , 'show'])->name('status-peserta.show');
    Route::post('/status-peserta/{ujian}/peserta/{peserta}/reset', [StatusPesertaController::class , 'resetPeserta'])->name('status-peserta.reset-peserta');
    Route::post('/status-peserta/{ujian}/reset-semua', [StatusPesertaController::class , 'resetSemua'])->name('status-peserta.reset-semua');
});

// Siswa Routes
Route::middleware(['auth', 'role:siswa'])->prefix('siswa')->name('siswa.')->group(function () {
    Route::get('/dashboard', [DashboardController::class , 'siswa'])->name('dashboard');
    Route::post('/peraturan/acknowledge', [DashboardController::class, 'acknowledgeStudentRules'])
        ->name('rules.acknowledge');
});

// Exam Routes (Siswa)
Route::middleware(['auth', 'role:siswa'])->prefix('exam')->name('exam.')->group(function () {
    Route::get('/{ujian}/start', [ExamController::class , 'start'])->middleware('student.rules')->name('start');
    Route::post('/{ujian}/verify-token', [ExamController::class , 'verifyToken'])->middleware(['student.rules', 'throttle.custom:10,1'])->name('verify-token');
    Route::get('/{ujian}/mengerjakan', [ExamController::class , 'mengerjakan'])->name('mengerjakan');
    Route::get('/{ujian}/soal/{banksoal}', [ExamController::class , 'soalContent'])->middleware('throttle.custom:60,1')->name('soal-content');
    Route::post('/{ujian}/save-jawaban', [ExamController::class , 'saveJawaban'])->middleware('throttle.custom:120,1')->name('save-jawaban');
    Route::post('/{ujian}/save-jawaban-file', [ExamController::class , 'saveJawabanFile'])->middleware('throttle.custom:30,1')->name('save-jawaban-file');
    Route::delete('/{ujian}/save-jawaban-file', [ExamController::class , 'deleteJawabanFile'])->middleware('throttle.custom:30,1')->name('delete-jawaban-file');
    Route::post('/{ujian}/submit', [ExamController::class , 'submit'])->name('submit');
    Route::get('/{ujian}/result', [ExamController::class , 'result'])->name('result');
    Route::post('/{ujian}/anti-cheat', [ExamController::class , 'antiCheatViolation'])->middleware('throttle.custom:30,1')->name('anti-cheat');
    Route::post('/{ujian}/anti-cheat/warning', [ExamController::class , 'antiCheatWarning'])->middleware('throttle.custom:30,1')->name('anti-cheat.warning');
});
