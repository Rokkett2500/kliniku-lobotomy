<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\LoginRequest;
use App\Models\User;
use App\Services\JwtService;
use App\Services\RecaptchaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class LoginController extends Controller
{
    protected RecaptchaService $recaptchaService;
    protected JwtService $jwtService;

    public function __construct(
        RecaptchaService $recaptchaService,
        JwtService $jwtService
    ) {
        $this->recaptchaService = $recaptchaService;
        $this->jwtService = $jwtService;
    }

    /**
     * Step 1: Submit Credentials & reCAPTCHA, generate and send 6-digit Email OTP.
     */
    public function login(LoginRequest $request): JsonResponse
    {
        $validated = $request->validated();

        // 1. Verify Google reCAPTCHA "I'm not a robot" token
        $isCaptchaValid = $this->recaptchaService->verify($validated['recaptcha_token'], $request->ip());

        if (!$isCaptchaValid) {
            return response()->json([
                'success' => false,
                'message' => 'Verifikasi reCAPTCHA gagal. Pastikan Anda telah mencentang widget "Saya bukan robot" dengan benar.',
                'errors' => [
                    'recaptcha_token' => ['Verifikasi bot reCAPTCHA tidak valid atau telah kedaluwarsa.'],
                ],
            ], 422);
        }

        // 2. Verify User Credentials (Pasien via NIK; Admin/Dokter via Email)
        $loginEmail = !empty($validated['email']) ? trim(strtolower((string) $validated['email'])) : null;
        $loginNik = !empty($validated['nik']) ? trim((string) $validated['nik']) : null;

        if ($loginEmail !== null && $loginNik !== null) {
            return response()->json([
                'success' => false,
                'message' => 'Gunakan salah satu metode login: NIK (untuk pasien) atau email (untuk dokter/admin).',
            ], 422);
        }

        /** @var User|null $user */
        if ($loginEmail !== null) {
            $user = User::with(['pasien.poli', 'dokter.poli', 'staf'])
                ->where('user_email', $loginEmail)
                ->first();

            if (!$user || !Hash::check($validated['password'], $user->user_password)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Login gagal. Email atau kata sandi yang Anda masukkan tidak sesuai.',
                ], 401);
            }

            if ($user->user_role === 'pasien') {
                return response()->json([
                    'success' => false,
                    'message' => 'Akun pasien wajib login menggunakan NIK (16 digit), bukan alamat email.',
                    'errors' => [
                        'email' => ['Akun pasien wajib login menggunakan NIK (16 digit).'],
                    ],
                ], 422);
            }
        } else {
            $user = User::with(['pasien.poli', 'dokter.poli', 'staf'])
                ->where('user_nik', $loginNik)
                ->first();

            if (!$user || !Hash::check($validated['password'], $user->user_password)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Login gagal. NIK atau kata sandi yang Anda masukkan tidak sesuai.',
                ], 401);
            }

            if (in_array($user->user_role, ['dokter', 'staf'], true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Akun dokter dan admin wajib login menggunakan alamat email, bukan NIK.',
                    'errors' => [
                        'nik' => ['Akun dokter dan admin wajib login menggunakan alamat email.'],
                    ],
                ], 422);
            }
        }

        // 3. Check Account Status
        if ($user->user_status !== 'aktif') {
            return response()->json([
                'success' => false,
                'message' => 'Akun Anda berstatus non-aktif. Silakan hubungi bagian loket atau administrasi KLINIKU.',
            ], 403);
        }

        // 4. Ensure User Has Registered Email
        if (empty($user->user_email)) {
            return response()->json([
                'success' => false,
                'message' => 'Akun Anda belum memiliki alamat email yang terdaftar untuk verifikasi OTP. Silakan hubungi bagian administrasi.',
            ], 422);
        }

        // 5. Issue JWT Bearer Token (email verification removed)
        $token = $this->jwtService->generateToken($user);

        return response()->json([
            'success' => true,
            'message' => 'Login berhasil! Selamat datang di Portal KLINIKU.',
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
     * Get Current Authenticated User Profile (Protected).
     */
    public function me(Request $request): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();

        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'Pengguna tidak terotentikasi.',
            ], 401);
        }

        $user->loadMissing(['pasien.poli', 'dokter.poli', 'staf']);

        return response()->json([
            'success' => true,
            'data' => [
                'user_id' => $user->user_id,
                'user_role' => $user->user_role,
                'user_nama' => $user->user_nama,
                'user_nik' => $user->user_nik,
                'user_nowa' => $user->user_nowa,
                'user_email' => $user->user_email,
                'user_status' => $user->user_status,
                'profile' => $this->buildProfileData($user),
            ],
        ], 200);
    }

    /**
     * Update Current Authenticated User Profile (Protected - PUT /me).
     */
    public function updateProfile(Request $request): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();

        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'Pengguna tidak terotentikasi.',
            ], 401);
        }

        $validator = Validator::make($request->all(), [
            'nama' => ['sometimes', 'required', 'string', 'max:150'],
            'nowa' => ['sometimes', 'required', 'string', 'min:9', 'max:15'],
            'email' => [
                'nullable',
                'email',
                'max:100',
                Rule::unique('user', 'user_email')->ignore($user->user_id, 'user_id'),
            ],
            'alamat' => ['nullable', 'string', 'max:255'],
            'tgllahir' => ['nullable', 'date_format:Y-m-d'],
            'jeniskelamin' => ['nullable', 'in:Laki-laki,Perempuan'],
            'nobpjs' => ['nullable', 'string', 'max:30'],
            'goldarah' => ['nullable', 'in:A,B,AB,O'],
            'alergiobat' => ['nullable', 'string', 'max:255'],
        ], [
            'nama.required' => 'Nama lengkap tidak boleh kosong.',
            'nowa.required' => 'Nomor WhatsApp wajib diisi.',
            'nowa.min' => 'Nomor WhatsApp minimal 9 digit.',
            'email.email' => 'Format alamat email tidak valid.',
            'email.unique' => 'Alamat email sudah digunakan oleh akun lain.',
            'tgllahir.date_format' => 'Format tanggal lahir harus YYYY-MM-DD.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validasi gagal.',
                'errors' => $validator->errors(),
            ], 422);
        }

        DB::transaction(function () use ($request, $user) {
            if ($request->filled('nama')) {
                $user->user_nama = trim((string) $request->input('nama'));
            }

            if ($request->filled('nowa')) {
                $nowa = preg_replace('/[^0-9]/', '', (string) $request->input('nowa'));
                if (str_starts_with($nowa, '62')) {
                    $nowa = '0' . substr($nowa, 2);
                }
                $user->user_nowa = $nowa;
            }

            if ($request->exists('email')) {
                $email = trim((string) $request->input('email'));
                $user->user_email = $email !== '' ? $email : null;
            }

            $user->save();

            if ($user->user_role === 'pasien' && $user->pasien) {
                $pasien = $user->pasien;

                if ($request->exists('alamat') && $request->input('alamat') !== null) {
                    $pasien->pasien_alamat = trim((string) $request->input('alamat'));
                }
                if ($request->filled('tgllahir')) {
                    $pasien->pasien_tgllahir = $request->input('tgllahir');
                }
                if ($request->filled('jeniskelamin')) {
                    $pasien->pasien_jeniskelamin = $request->input('jeniskelamin');
                }
                if ($request->exists('nobpjs')) {
                    $pasien->pasien_nobpjs = $request->input('nobpjs');
                }
                if ($request->filled('goldarah')) {
                    $pasien->pasien_goldarah = $request->input('goldarah');
                }
                if ($request->exists('alergiobat')) {
                    $pasien->pasien_alergiobat = $request->input('alergiobat');
                }

                $pasien->save();
            }
        });

        $user->refresh()->load(['pasien.poli', 'dokter.poli', 'staf']);

        return response()->json([
            'success' => true,
            'message' => 'Profil akun Anda berhasil diperbarui.',
            'data' => [
                'user_id' => $user->user_id,
                'user_role' => $user->user_role,
                'user_nama' => $user->user_nama,
                'user_nik' => $user->user_nik,
                'user_nowa' => $user->user_nowa,
                'user_email' => $user->user_email,
                'user_status' => $user->user_status,
                'profile' => $this->buildProfileData($user),
            ],
        ], 200);
    }

    /**
     * Change Password for Current Authenticated User (Protected - PUT /me/password).
     */
    public function changePassword(Request $request): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();

        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'Pengguna tidak terotentikasi.',
            ], 401);
        }

        $validator = Validator::make($request->all(), [
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ], [
            'current_password.required' => 'Kata sandi lama wajib diisi.',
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

        if (!Hash::check((string) $request->input('current_password'), $user->user_password)) {
            return response()->json([
                'success' => false,
                'message' => 'Kata sandi lama yang Anda masukkan tidak sesuai.',
                'errors' => [
                    'current_password' => ['Kata sandi lama tidak sesuai.'],
                ],
            ], 422);
        }

        $user->user_password = Hash::make((string) $request->input('password'));
        $user->save();

        return response()->json([
            'success' => true,
            'message' => 'Kata sandi akun Anda berhasil diperbarui.',
        ], 200);
    }

    /**
     * Terminate / Logout Session (Protected).
     */
    public function logout(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => 'Logout berhasil. Sesi Anda telah diakhiri.',
        ], 200);
    }

    /**
     * Build polymorphic profile data according to user role.
     */
    protected function buildProfileData(User $user): ?array
    {
        if ($user->user_role === 'pasien' && $user->pasien) {
            return [
                'norm' => $user->pasien->pasien_norm,
                'jeniskelamin' => $user->pasien->pasien_jeniskelamin,
                'tgllahir' => $user->pasien->pasien_tgllahir ? (is_string($user->pasien->pasien_tgllahir) ? substr($user->pasien->pasien_tgllahir, 0, 10) : $user->pasien->pasien_tgllahir->format('Y-m-d')) : null,
                'alamat' => $user->pasien->pasien_alamat,
                'nobpjs' => $user->pasien->pasien_nobpjs,
                'goldarah' => $user->pasien->pasien_goldarah,
                'alergiobat' => $user->pasien->pasien_alergiobat,
                'poli' => $user->pasien->poli?->poli_nama,
            ];
        }

        if ($user->user_role === 'dokter' && $user->dokter) {
            return [
                'sip' => $user->dokter->dokter_sip,
                'spesialisasi' => $user->dokter->dokter_spesialisasi,
                'poli' => $user->dokter->poli?->poli_nama,
            ];
        }

        if ($user->user_role === 'staf' && $user->staf) {
            return [
                'jabatan' => $user->staf->staf_jabatan,
                'shift' => $user->staf->staf_shift,
            ];
        }

        return null;
    }
}
