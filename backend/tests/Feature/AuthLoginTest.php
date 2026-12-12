<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\JwtService;
use App\Services\RecaptchaService;
use Tests\TestCase;

class AuthLoginTest extends TestCase
{
    public function test_login_fails_when_required_fields_missing(): void
    {
        $response = $this->postJson('/api/v1/login', []);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['nik', 'password', 'recaptcha_token']);
    }

    public function test_login_fails_on_invalid_nik_format(): void
    {
        $response = $this->postJson('/api/v1/login', [
            'nik' => '12345',
            'password' => 'Pasien123!',
            'recaptcha_token' => 'test-valid-token',
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['nik']);
    }

    public function test_login_fails_when_recaptcha_verification_fails(): void
    {
        // Mock RecaptchaService returning false
        $this->mock(RecaptchaService::class, function ($mock) {
            $mock->shouldReceive('verify')->once()->andReturn(false);
        });

        $response = $this->postJson('/api/v1/login', [
            'nik' => '3372020912254658',
            'password' => 'Pasien123!',
            'recaptcha_token' => 'invalid-bot-token',
        ]);

        $response->assertStatus(422);
        $response->assertJson([
            'success' => false,
            'errors' => [
                'recaptcha_token' => ['Verifikasi bot reCAPTCHA tidak valid atau telah kedaluwarsa.'],
            ],
        ]);
    }

    public function test_login_fails_with_wrong_password(): void
    {
        $response = $this->postJson('/api/v1/login', [
            'nik' => '3372020912254658',
            'password' => 'WrongPassword123!',
            'recaptcha_token' => 'test-valid-token',
        ]);

        $response->assertStatus(401);
        $response->assertJson([
            'success' => false,
            'message' => 'Login gagal. NIK atau kata sandi yang Anda masukkan tidak sesuai.',
        ]);
    }

    public function test_login_fails_with_unregistered_nik(): void
    {
        $response = $this->postJson('/api/v1/login', [
            'nik' => '9999999999999999',
            'password' => 'AnyPassword123!',
            'recaptcha_token' => 'test-valid-token',
        ]);

        $response->assertStatus(401);
        $response->assertJson([
            'success' => false,
            'message' => 'Login gagal. NIK atau kata sandi yang Anda masukkan tidak sesuai.',
        ]);
    }

    public function test_successful_patient_login_returns_jwt(): void
    {
        $response = $this->postJson('/api/v1/login', [
            'nik' => '3372020912254658', // Yusuf Hidayat (Patient 1)
            'password' => 'Pasien123!',
            'recaptcha_token' => 'test-valid-token',
        ]);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'data' => [
                'status' => 'verified',
                'authorization' => [
                    'type' => 'Bearer',
                    'expires_in' => 86400,
                ],
            ],
        ]);

        $this->assertNotEmpty($response->json('data.authorization.token'));
    }

    public function test_successful_login_returns_jwt_and_profile(): void
    {
        $response = $this->postJson('/api/v1/login', [
            'nik' => '3372020912254658',
            'password' => 'Pasien123!',
            'recaptcha_token' => 'test-valid-token',
        ]);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'data' => [
                'status' => 'verified',
                'user' => [
                    'user_id' => 'USR-PAS-0001',
                    'user_role' => 'pasien',
                    'user_nama' => 'Yusuf Hidayat',
                    'user_nik' => '3372020912254658',
                    'user_email' => 'lintarkertapati@student.uns.ac.id',
                    'user_status' => 'aktif',
                    'profile' => [
                        'norm' => 'RM-2026-0001',
                        'jeniskelamin' => 'Laki-laki',
                        'poli' => 'Poli KIA / Anak',
                    ],
                ],
                'authorization' => [
                    'type' => 'Bearer',
                    'expires_in' => 86400,
                ],
            ],
        ]);

        $token = $response->json('data.authorization.token');
        $this->assertNotEmpty($token);
    }

    public function test_authenticated_me_endpoint_returns_user_profile(): void
    {
        $user = User::where('user_nik', '3372020912254658')->firstOrFail();
        $jwtService = app(JwtService::class);
        $token = $jwtService->generateToken($user);

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson('/api/v1/me');

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'data' => [
                'user_id' => 'USR-PAS-0001',
                'user_nama' => 'Yusuf Hidayat',
                'user_email' => 'lintarkertapati@student.uns.ac.id',
                'profile' => [
                    'norm' => 'RM-2026-0001',
                ],
            ],
        ]);
    }

    public function test_protected_routes_reject_missing_or_invalid_token(): void
    {
        // Missing token
        $responseNoToken = $this->getJson('/api/v1/me');
        $responseNoToken->assertStatus(401);

        // Invalid token
        $responseInvalid = $this->withHeader('Authorization', 'Bearer invalid-token-string')
            ->getJson('/api/v1/me');
        $responseInvalid->assertStatus(401);
    }

    public function test_logout_endpoint_succeeds_with_bearer_token(): void
    {
        $user = User::where('user_nik', '3372020912254658')->firstOrFail();
        $jwtService = app(JwtService::class);
        $token = $jwtService->generateToken($user);

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/logout');

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'message' => 'Logout berhasil. Sesi Anda telah diakhiri.',
        ]);
    }

    public function test_authenticated_patient_can_update_profile(): void
    {
        $user = User::findOrFail('USR-PAS-0001');
        $originalNama = $user->user_nama;
        $originalNowa = $user->user_nowa;
        $originalAlamat = $user->pasien->pasien_alamat;

        $token = app(JwtService::class)->generateToken($user);

        try {
            $response = $this->withHeader('Authorization', 'Bearer ' . $token)
                ->putJson('/api/me', [
                    'nama' => 'Yusuf Hidayat Updated',
                    'nowa' => '6281234567899',
                    'alamat' => 'Jl. Jenderal Sudirman No. 99, Surakarta',
                ]);

            $response->assertStatus(200);
            $response->assertJson([
                'success' => true,
                'data' => [
                    'user_id' => 'USR-PAS-0001',
                    'user_nama' => 'Yusuf Hidayat Updated',
                    'user_nowa' => '081234567899',
                    'profile' => [
                        'alamat' => 'Jl. Jenderal Sudirman No. 99, Surakarta',
                    ],
                ],
            ]);
        } finally {
            User::where('user_id', 'USR-PAS-0001')->update([
                'user_nama' => $originalNama,
                'user_nowa' => $originalNowa,
            ]);
            \App\Models\Pasien::where('pasien_user_id', 'USR-PAS-0001')->update([
                'pasien_alamat' => $originalAlamat,
            ]);
        }
    }

    public function test_authenticated_user_can_change_password_with_valid_current_password(): void
    {
        $user = User::findOrFail('USR-PAS-0001');
        $originalHash = $user->user_password;
        $user->update(['user_password' => \Illuminate\Support\Facades\Hash::make('OldPassword123!')]);

        $token = app(JwtService::class)->generateToken($user);

        // Wrong current password should fail
        $failRes = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->putJson('/api/me/password', [
                'current_password' => 'WrongPassword!',
                'password' => 'NewPassword123!',
                'password_confirmation' => 'NewPassword123!',
            ]);
        $failRes->assertStatus(422);

        // Correct current password should succeed
        $okRes = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->putJson('/api/me/password', [
                'current_password' => 'OldPassword123!',
                'password' => 'NewPassword123!',
                'password_confirmation' => 'NewPassword123!',
            ]);
        $okRes->assertStatus(200);
        $okRes->assertJson(['success' => true]);

        $user->refresh();
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('NewPassword123!', $user->user_password));

        // Restore original password hash
        $user->update(['user_password' => $originalHash]);
    }

    public function test_doctor_can_login_with_email(): void
    {
        // Dokter Siti Nurhaliza via field 'email'
        $response1 = $this->postJson('/api/v1/login', [
            'email' => 'sitinurhaliza4523@gmail.com',
            'password' => 'Dokter123!',
            'recaptcha_token' => 'test-valid-token',
        ]);

        $response1->assertStatus(200);
        $response1->assertJson(['success' => true, 'data' => ['status' => 'verified']]);
        $this->assertNotEmpty($response1->json('data.authorization.token'));

        // Dokter Ratna Kartika via field 'identifier'
        $response2 = $this->postJson('/api/v1/login', [
            'identifier' => 'ratnakartika134@gmail.com',
            'password' => 'Dokter123!',
            'recaptcha_token' => 'test-valid-token',
        ]);

        $response2->assertStatus(200);
        $this->assertNotEmpty($response2->json('data.authorization.token'));
    }

    public function test_admin_can_login_with_email(): void
    {
        $response = $this->postJson('/api/v1/login', [
            'email' => 'rinawijayanti771@gmail.com',
            'password' => 'Admin123!',
            'recaptcha_token' => 'test-valid-token',
        ]);

        $response->assertStatus(200);
        $response->assertJson(['success' => true, 'data' => ['status' => 'verified']]);
        $this->assertNotEmpty($response->json('data.authorization.token'));
    }

    public function test_patient_cannot_login_with_email(): void
    {
        $response = $this->postJson('/api/v1/login', [
            'email' => 'lintarkertapati@student.uns.ac.id',
            'password' => 'Pasien123!',
            'recaptcha_token' => 'test-valid-token',
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['email']);
    }

    public function test_doctor_and_admin_cannot_login_with_nik(): void
    {
        // Admin trying with NIK
        $adminRes = $this->postJson('/api/v1/login', [
            'nik' => '3372045508950001',
            'password' => 'Admin123!',
            'recaptcha_token' => 'test-valid-token',
        ]);

        $adminRes->assertStatus(422);
        $adminRes->assertJsonValidationErrors(['nik']);

        // Doctor trying with NIK
        $docRes = $this->postJson('/api/v1/login', [
            'nik' => '3372024809880002',
            'password' => 'Dokter123!',
            'recaptcha_token' => 'test-valid-token',
        ]);

        $docRes->assertStatus(422);
        $docRes->assertJsonValidationErrors(['nik']);
    }
}
