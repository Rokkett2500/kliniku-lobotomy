<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Otp;
use App\Models\User;
use App\Services\JwtService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class OtpController extends Controller
{
    protected JwtService $jwtService;

    public function __construct(JwtService $jwtService)
    {
        $this->jwtService = $jwtService;
    }

    /**
     * Verifikasi OTP yang dibuat klien (mis. aplikasi Flutter) terhadap tabel `otp`.
     * - purpose `login`: menerbitkan JWT.
     * - purpose `password_reset`: menerbitkan reset_session_id + reset_token.
     */
    public function verify(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'otp_session_id' => ['required', 'string'],
            'otp_code' => ['required', 'string', 'regex:/^\d{6}$/'],
        ], [
            'otp_session_id.required' => 'Parameter otp_session_id wajib disertakan.',
            'otp_code.required' => 'Kode OTP 6 digit wajib dimasukkan.',
            'otp_code.regex' => 'Kode OTP harus terdiri dari 6 digit angka.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Parameter tidak valid.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $otp = Otp::where('otp_session_id', $request->input('otp_session_id'))->first();

        if (!$otp) {
            return response()->json([
                'success' => false,
                'status' => 'expired',
                'message' => 'Sesi verifikasi OTP tidak ditemukan. Silakan login ulang.',
            ], 410);
        }

        if ($otp->isUsed() || $otp->isExpired()) {
            return response()->json([
                'success' => false,
                'status' => 'expired',
                'message' => 'Sesi verifikasi OTP telah kedaluwarsa. Silakan login ulang.',
            ], 410);
        }

        $inputCode = (string) $request->input('otp_code');

        if (!hash_equals((string) $otp->otp_code, $inputCode)) {
            $otp->otp_attempts = $otp->otp_attempts + 1;

            if ($otp->otp_attempts >= 5) {
                $otp->otp_used_at = now();
                $otp->save();

                return response()->json([
                    'success' => false,
                    'status' => 'locked',
                    'message' => 'Terlalu banyak percobaan kode OTP yang salah. Sesi telah dibatalkan. Silakan login ulang.',
                ], 422);
            }

            $otp->save();
            $attemptsLeft = 5 - $otp->otp_attempts;

            return response()->json([
                'success' => false,
                'status' => 'invalid_code',
                'message' => "Kode OTP yang Anda masukkan salah. Sisa kesempatan: {$attemptsLeft} kali.",
                'attempts_left' => $attemptsLeft,
            ], 422);
        }

        // OTP benar: sekali pakai.
        $otp->otp_used_at = now();
        $otp->save();

        /** @var User|null $user */
        $user = User::with(['pasien.poli', 'dokter.poli', 'staf'])->find($otp->otp_user_id);

        if (!$user || $user->user_status !== 'aktif') {
            return response()->json([
                'success' => false,
                'message' => 'Pengguna tidak valid atau akun sedang non-aktif.',
            ], 422);
        }

        // OTP untuk reset kata sandi: terbitkan token reset, bukan JWT.
        if ($otp->otp_purpose === 'password_reset') {
            $tokenData = PasswordResetController::issueResetToken($user->user_id);

            return response()->json([
                'success' => true,
                'message' => 'Verifikasi OTP berhasil. Silakan buat kata sandi baru Anda.',
                'data' => array_merge(['status' => 'verified'], $tokenData),
            ], 200);
        }

        $token = $this->jwtService->generateToken($user);

        return response()->json([
            'success' => true,
            'message' => 'Verifikasi OTP berhasil! Selamat datang di Portal KLINIKU.',
            'data' => [
                'status' => 'verified',
                'user' => [
                    'user_id' => $user->user_id,
                    'user_role' => $user->user_role,
                    'user_nama' => $user->user_nama,
                    'user_nik' => $user->user_nik,
                    'user_nowa' => $user->user_nowa,
                    'user_email' => $user->user_email,
                    'user_status' => $user->user_status,
                    'profile' => $this->buildProfileData($user),
                ],
                'authorization' => [
                    'token' => $token,
                    'type' => 'Bearer',
                    'expires_in' => $this->jwtService->getTtl(),
                ],
            ],
        ], 200);
    }

    /**
     * Simpan ulang kode OTP baru yang dibuat klien (mis. setelah menekan "kirim ulang").
     */
    public function resend(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'otp_session_id' => ['required', 'string'],
            'otp_code' => ['required', 'string', 'regex:/^\d{6}$/'],
        ], [
            'otp_session_id.required' => 'Parameter otp_session_id wajib disertakan.',
            'otp_code.required' => 'Kode OTP 6 digit wajib dimasukkan.',
            'otp_code.regex' => 'Kode OTP harus terdiri dari 6 digit angka.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Parameter tidak valid.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $otp = Otp::where('otp_session_id', $request->input('otp_session_id'))->first();

        if (!$otp || $otp->isUsed() || $otp->isExpired()) {
            return response()->json([
                'success' => false,
                'status' => 'expired',
                'message' => 'Sesi verifikasi OTP tidak ditemukan atau telah kedaluwarsa. Silakan login ulang.',
            ], 410);
        }

        $otp->otp_code = (string) $request->input('otp_code');
        $otp->otp_attempts = 0;
        $otp->otp_expires_at = now()->addMinutes(5);
        $otp->save();

        return response()->json([
            'success' => true,
            'message' => 'Kode OTP baru tersimpan. Silakan kirim ulang email OTP.',
            'data' => [
                'otp_session_id' => $otp->otp_session_id,
                'masked_email' => $this->maskEmail((string) $otp->otp_email),
                'expires_in' => 300,
            ],
        ], 200);
    }
}
