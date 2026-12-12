<?php

use App\Http\Controllers\Api\AdminDokterController;
use App\Http\Controllers\Api\AdminJadwalController;
use App\Http\Controllers\Api\BookingController;
use App\Http\Controllers\Api\DokterPoliController;
use App\Http\Controllers\Api\LaporanController;
use App\Http\Controllers\Api\LoginController;
use App\Http\Controllers\Api\LoketController;
use App\Http\Controllers\Api\OtpController;
use App\Http\Controllers\Api\PasswordResetController;
use App\Http\Controllers\Api\PatientMedicalRecordController;
use App\Http\Controllers\Api\QueueTrackerController;
use App\Http\Controllers\Api\RecaptchaPageController;
use App\Http\Controllers\Api\RegisterController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes for KLINIKU
|--------------------------------------------------------------------------
| Seluruh endpoint tersedia baik dengan prefix /api/v1/... maupun alias /api/...
*/

$registerApiRoutes = function (): void {
    // Patient Registration & Master Data Endpoints (US-01)
    Route::post('/register', [RegisterController::class, 'register']);
    Route::post('/auth/register', [RegisterController::class, 'register']);
    Route::match(['get', 'post'], '/check-nik', [RegisterController::class, 'checkNik']);
    Route::get('/polis', [RegisterController::class, 'getPoliList']);

    // Halaman widget reCAPTCHA untuk WebView (Flutter/webview_flutter)
    Route::get('/recaptcha', RecaptchaPageController::class);

    // Login (Protected by throttle:login & Google reCAPTCHA)
    Route::middleware('throttle:login')->group(function () {
        Route::post('/login', [LoginController::class, 'login']);
        Route::post('/auth/login', [LoginController::class, 'login']);
    });

    // Verifikasi & kirim ulang OTP yang dibuat klien (disimpan di tabel `otp`)
    Route::post('/verify-otp', [OtpController::class, 'verify']);
    Route::post('/auth/verify-otp', [OtpController::class, 'verify']);
    Route::post('/resend-otp', [OtpController::class, 'resend']);
    Route::post('/auth/resend-otp', [OtpController::class, 'resend']);

    // Forgot Password & Reset via reCAPTCHA + Rate Limiter
    Route::middleware('throttle:forgot_password')->group(function () {
        Route::post('/forgot-password', [PasswordResetController::class, 'forgotPassword']);
        Route::post('/auth/forgot-password', [PasswordResetController::class, 'forgotPassword']);
        Route::post('/reset-password', [PasswordResetController::class, 'resetPassword']);
        Route::post('/auth/reset-password', [PasswordResetController::class, 'resetPassword']);
    });

    // Booking & Quota Engine Public Endpoints (US-03)
    Route::get('/booking/dokter', [BookingController::class, 'getDokterList']);
    Route::post('/booking/cek-kuota', [BookingController::class, 'cekKuota']);

    // Live Queue Tracker & TV Display Public Endpoints (US-02)
    Route::get('/display/tv', [QueueTrackerController::class, 'tvDisplay']);
    Route::get('/antrean/live/{id}', [QueueTrackerController::class, 'liveTracking']);
    Route::get('/antrean/poli/{poli_id}/hari-ini', [QueueTrackerController::class, 'poliHariIni']);

    // Protected Endpoints (Requires Bearer JWT token)
    Route::middleware('jwt.auth')->group(function () {
        // Profil & Keamanan Akun (All Roles)
        Route::get('/me', [LoginController::class, 'me']);
        Route::get('/auth/me', [LoginController::class, 'me']);
        Route::put('/me', [LoginController::class, 'updateProfile']);
        Route::put('/auth/me', [LoginController::class, 'updateProfile']);
        Route::put('/me/password', [LoginController::class, 'changePassword']);
        Route::put('/auth/me/password', [LoginController::class, 'changePassword']);
        Route::post('/logout', [LoginController::class, 'logout']);
        Route::post('/auth/logout', [LoginController::class, 'logout']);

        // Booking e-Tiket details (Any authenticated role with authorization check)
        Route::get('/booking/{id}/tiket', [BookingController::class, 'getTiket']);

        // Patient-only operations (US-02, US-03, US-07)
        Route::middleware('role:pasien')->group(function () {
            Route::post('/booking', [BookingController::class, 'store']);
            Route::put('/booking/{id}/ubah-jadwal', [BookingController::class, 'ubahJadwal']);
            Route::post('/booking/{id}/batal', [BookingController::class, 'cancel']);
            Route::get('/antrean/saya', [QueueTrackerController::class, 'antreanSaya']);
            Route::get('/pasien/riwayat-medis', [PatientMedicalRecordController::class, 'riwayatMedis']);
            Route::get('/pasien/riwayat-medis/{id}', [PatientMedicalRecordController::class, 'detailMedis']);
        });

        // Doctor Poli operations (US-05)
        Route::middleware('role:dokter')->group(function () {
            Route::get('/dokter/antrean-hari-ini', [DokterPoliController::class, 'antreanHariIni']);
            Route::get('/dokter/pasien/{pasien_user_id}/rekam-medis', [DokterPoliController::class, 'riwayatPasien']);
            Route::post('/dokter/rekam-medis', [DokterPoliController::class, 'simpanPemeriksaan']);
            Route::post('/dokter/antrean/{id}/layani', [LoketController::class, 'layani']);
        });

        // Shared Staf & Dokter queue service start
        Route::middleware('role:staf,dokter')->group(function () {
            Route::post('/loket/antrean/{id}/layani', [LoketController::class, 'layani']);
        });

        // Admin Loket / Staf operations (US-04, US-06, US-08, US-09)
        Route::middleware('role:staf')->group(function () {
            Route::post('/loket/checkin-qr', [LoketController::class, 'checkInQr']);
            Route::post('/loket/pendaftaran-walkin', [LoketController::class, 'pendaftaranWalkin']);
            Route::match(['get', 'post'], '/loket/pasien/cari', [LoketController::class, 'cariPasien']);
            Route::match(['get', 'post'], '/loket/pasien/cari-nik', [LoketController::class, 'cariPasien']);
            Route::get('/loket/antrean-hari-ini', [LoketController::class, 'antreanHariIni']);
            Route::post('/loket/antrean/{id}/panggil', [LoketController::class, 'panggil']);
            Route::post('/loket/antrean/{id}/panggil-ulang', [LoketController::class, 'panggilUlang']);
            Route::post('/loket/antrean/{id}/lewati', [LoketController::class, 'lewati']);
            Route::post('/loket/antrean/{id}/selesai', [LoketController::class, 'selesai']);

            // Doctor Account & Schedule/Quota Management (US-06)
            Route::get('/admin/dokter', [AdminDokterController::class, 'index']);
            Route::post('/admin/dokter', [AdminDokterController::class, 'store']);
            Route::get('/admin/jadwal', [AdminJadwalController::class, 'index']);
            Route::post('/admin/jadwal', [AdminJadwalController::class, 'store']);
            Route::put('/admin/jadwal/{id}', [AdminJadwalController::class, 'update']);
            Route::delete('/admin/jadwal/{id}', [AdminJadwalController::class, 'destroy']);

            // Visit Reporting & CSV Export (US-09)
            Route::get('/admin/laporan-kunjungan', [LaporanController::class, 'laporanKunjungan']);
            Route::get('/admin/laporan-kunjungan/export', [LaporanController::class, 'exportCsv']);
        });
    });
};

Route::prefix('v1')->middleware('throttle:api')->group($registerApiRoutes);

// Root API aliases (/api/...)
Route::middleware('throttle:api')->group($registerApiRoutes);
