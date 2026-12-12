<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Otp;
use App\Models\User;
use App\Services\RecaptchaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

class PasswordResetController extends Controller
{
    private const TOKEN_CACHE_PREFIX = 'password_reset_token_';
    private const RESET_TOKEN_TTL_SECONDS = 600;
    private const MAX_FAILED_ATTEMPTS = 5;

    public function __construct(protected RecaptchaService $recaptchaService)
    {
    }

    /**
     * Step 1: Validate NIK, Email & reCAPTCHA, lalu terbitkan token reset
     * (atau simpan OTP yang dibuat klien bila `otp_code` dikirim).
     */
    public function forgotPassword(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'nik' => ['required', 'string', 'regex:/^\d{16}$/'],
            'email' => ['required', 'string', 'email'],
            'recaptcha_token' => ['required', 'string'],
            'otp_code' => ['nullable', 'string', 'regex:/^\d{6}$/'],
        ], [
            'nik.required' => 'NIK wajib diisi.',
            'nik.regex' => 'NIK harus terdiri dari 16 digit angka.',
            'email.required' => 'Alamat email terdaftar wajib diisi.',
            'email.email' => 'Format alamat email tidak valid.',
            'recaptcha_token.required' => 'Verifikasi reCAPTCHA wajib diselesaikan.',
            'otp_code.regex' => 'Kode OTP harus terdiri dari 6 digit angka.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validasi data gagal.',
                'errors' => $validator->errors(),
            ], 422);
        }

        if (!$this->recaptchaService->verify($request->input('recaptcha_token'), $request->ip())) {
            return response()->json([
                'success' => false,
                'message' => 'Verifikasi reCAPTCHA gagal. Pastikan Anda telah mencentang widget "Saya bukan robot" dengan benar.',
                'errors' => [
                    'recaptcha_token' => ['Verifikasi bot reCAPTCHA tidak valid atau telah kedaluwarsa.'],
                ],
            ], 422);
        }

        $nik = trim((string) $request->input('nik'));
        $email = trim(strtolower((string) $request->input('email')));

        $user = User::where('user_nik', $nik)
            ->where('user_email', $email)
            ->first();

        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'Data akun dengan kombinasi NIK dan email tersebut tidak ditemukan. Periksa kembali NIK dan email terdaftar Anda.',
            ], 422);
        }

        if ($user->user_status !== 'aktif') {
            return response()->json([
                'success' => false,
                'message' => 'Akun Anda berstatus non-aktif. Silakan hubungi bagian administrasi KLINIKU.',
            ], 403);
        }

        // Jika klien mengirim OTP hasil generate-nya sendiri, simpan ke tabel `otp`.
        if (!empty($request->input('otp_code'))) {
            $otp = Otp::issue($user, (string) $request->input('otp_code'), 'password_reset');

            return response()->json([
                'success' => true,
                'message' => "Kode OTP reset kata sandi telah disimpan. Kirim email ke {$this->maskEmail((string) $user->user_email)} lalu verifikasi.",
                'data' => [
                    'otp_session_id' => $otp->otp_session_id,
                    'channel' => 'email',
                    'email' => $user->user_email,
                    'masked_email' => $this->maskEmail((string) $user->user_email),
                    'expires_in' => 300,
                ],
            ], 200);
        }

        $tokenData = self::issueResetToken($user->user_id);

        return response()->json([
            'success' => true,
            'message' => 'Identitas akun terverifikasi. Silakan buat kata sandi baru Anda.',
            'data' => array_merge(['status' => 'verified'], $tokenData),
        ], 200);
    }

    /**
     * Terbitkan sesi + token reset kata sandi sekali pakai (TTL 600 detik).
     */
    public static function issueResetToken(string $userId): array
    {
        $sessionId = 'rst_' . bin2hex(random_bytes(16));
        $resetToken = bin2hex(random_bytes(32));

        Cache::put(
            self::TOKEN_CACHE_PREFIX . $sessionId,
            [
                'user_id' => $userId,
                'token_hash' => hash('sha256', $resetToken),
                'expires_at' => now()->addSeconds(self::RESET_TOKEN_TTL_SECONDS)->timestamp,
                'failed_attempts' => 0,
            ],
            now()->addSeconds(self::RESET_TOKEN_TTL_SECONDS)
        );

        return [
            'reset_session_id' => $sessionId,
            'reset_token' => $resetToken,
            'expires_in' => self::RESET_TOKEN_TTL_SECONDS,
        ];
    }

    /**
     * Step 3: Validate one-time reset_token and update user's password.
     */
    public function resetPassword(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'reset_session_id' => ['required', 'string'],
            'reset_token' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ], [
            'reset_session_id.required' => 'Parameter reset_session_id wajib disertakan.',
            'reset_token.required' => 'Token reset kata sandi wajib disertakan.',
            'password.required' => 'Kata sandi baru wajib diisi.',
            'password.min' => 'Kata sandi baru minimal 8 karakter.',
            'password.confirmed' => 'Konfirmasi kata sandi baru tidak cocok.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validasi gagal.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $sessionId = trim((string) $request->input('reset_session_id'));
        $resetToken = trim((string) $request->input('reset_token'));
        $tokenCacheKey = self::TOKEN_CACHE_PREFIX . $sessionId;
        $tokenSession = Cache::get($tokenCacheKey);

        if (!$tokenSession || now()->timestamp > ($tokenSession['expires_at'] ?? 0)) {
            Cache::forget($tokenCacheKey);

            return response()->json([
                'success' => false,
                'status' => 'expired',
                'message' => 'Sesi reset kata sandi tidak ditemukan atau telah kedaluwarsa. Silakan ulangi proses lupa kata sandi.',
            ], 410);
        }

        if (!hash_equals((string) ($tokenSession['token_hash'] ?? ''), hash('sha256', $resetToken))) {
            $failedAttempts = ($tokenSession['failed_attempts'] ?? 0) + 1;
            if ($failedAttempts >= self::MAX_FAILED_ATTEMPTS) {
                Cache::forget($tokenCacheKey);

                return response()->json([
                    'success' => false,
                    'status' => 'locked',
                    'message' => 'Token reset kata sandi tidak valid dan sesi telah dibatalkan. Silakan ulangi proses lupa kata sandi.',
                ], 422);
            }

            $tokenSession['failed_attempts'] = $failedAttempts;
            $remainingSeconds = max(1, ($tokenSession['expires_at'] ?? now()->timestamp) - now()->timestamp);
            Cache::put($tokenCacheKey, $tokenSession, $remainingSeconds);

            return response()->json([
                'success' => false,
                'message' => 'Token reset kata sandi tidak valid.',
            ], 422);
        }

        $user = User::find($tokenSession['user_id'] ?? '');
        if (!$user || $user->user_status !== 'aktif') {
            Cache::forget($tokenCacheKey);

            return response()->json([
                'success' => false,
                'message' => 'Pengguna tidak valid atau akun sedang non-aktif.',
            ], 422);
        }

        $user->user_password = Hash::make((string) $request->input('password'));
        $user->save();

        // Single-use reset token cleanup
        Cache::forget($tokenCacheKey);

        return response()->json([
            'success' => true,
            'message' => 'Kata sandi Anda berhasil direset. Silakan masuk dengan kata sandi baru.',
        ], 200);
    }

}
