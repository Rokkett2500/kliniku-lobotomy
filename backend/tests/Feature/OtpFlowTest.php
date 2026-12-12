<?php

namespace Tests\Feature;

use App\Models\Otp;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class OtpFlowTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        RateLimiter::clear('3372020912254658|127.0.0.1');
        RateLimiter::clear('3179093398983928|127.0.0.1');
        Otp::query()->delete();
    }

    protected function loginAndGetOtpSession(string $otpCode = '123456'): array
    {
        $response = $this->postJson('/api/v1/login', [
            'nik' => '3372020912254658',
            'password' => 'Pasien123!',
            'recaptcha_token' => 'test-valid-token',
            'otp_code' => $otpCode,
        ]);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'step' => 'otp_verification',
        ]);

        return [$response->json('data.otp_session_id'), $otpCode];
    }

    public function test_login_with_client_generated_otp_stores_otp_and_returns_session_without_jwt(): void
    {
        [$sessionId] = $this->loginAndGetOtpSession('123456');

        $this->assertNotEmpty($sessionId);

        $otp = Otp::where('otp_session_id', $sessionId)->first();
        $this->assertNotNull($otp);
        $this->assertSame('USR-PAS-0001', $otp->otp_user_id);
        $this->assertSame('123456', $otp->otp_code);
        $this->assertSame('login', $otp->otp_purpose);
        $this->assertFalse($otp->isUsed());
        $this->assertFalse($otp->isExpired());
    }

    public function test_verify_otp_issues_jwt_for_login_purpose(): void
    {
        [$sessionId, $code] = $this->loginAndGetOtpSession();

        $response = $this->postJson('/api/v1/verify-otp', [
            'otp_session_id' => $sessionId,
            'otp_code' => $code,
        ]);

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
            'data' => [
                'status' => 'verified',
                'user' => ['user_id' => 'USR-PAS-0001'],
                'authorization' => ['type' => 'Bearer'],
            ],
        ]);
        $this->assertNotEmpty($response->json('data.authorization.token'));

        // Sekali pakai: percobaan kedua harus 410.
        $reuse = $this->postJson('/api/v1/verify-otp', [
            'otp_session_id' => $sessionId,
            'otp_code' => $code,
        ]);
        $reuse->assertStatus(410);
    }

    public function test_verify_otp_rejects_wrong_code_and_locks_after_five_attempts(): void
    {
        [$sessionId] = $this->loginAndGetOtpSession('123456');

        for ($i = 1; $i <= 4; $i++) {
            $res = $this->postJson('/api/v1/verify-otp', [
                'otp_session_id' => $sessionId,
                'otp_code' => '000000',
            ]);
            $res->assertStatus(422);
            $res->assertJson([
                'status' => 'invalid_code',
                'attempts_left' => 5 - $i,
            ]);
        }

        $fifth = $this->postJson('/api/v1/verify-otp', [
            'otp_session_id' => $sessionId,
            'otp_code' => '000000',
        ]);
        $fifth->assertStatus(422);
        $fifth->assertJson(['status' => 'locked']);

        // Kode benar pun gagal karena sesi sudah dihapus.
        $aftermath = $this->postJson('/api/v1/verify-otp', [
            'otp_session_id' => $sessionId,
            'otp_code' => '123456',
        ]);
        $aftermath->assertStatus(410);
    }

    public function test_verify_otp_rejects_expired_session(): void
    {
        $user = User::findOrFail('USR-PAS-0001');
        $otp = Otp::create([
            'otp_session_id' => 'otp_expired_test',
            'otp_user_id' => $user->user_id,
            'otp_email' => $user->user_email,
            'otp_code' => '123456',
            'otp_purpose' => 'login',
            'otp_expires_at' => now()->subMinute(),
        ]);

        $response = $this->postJson('/api/v1/verify-otp', [
            'otp_session_id' => $otp->otp_session_id,
            'otp_code' => '123456',
        ]);

        $response->assertStatus(410);
        $response->assertJson(['status' => 'expired']);
    }

    public function test_resend_otp_updates_code(): void
    {
        [$sessionId] = $this->loginAndGetOtpSession('123456');

        $resend = $this->postJson('/api/v1/resend-otp', [
            'otp_session_id' => $sessionId,
            'otp_code' => '654321',
        ]);
        $resend->assertStatus(200);

        $otp = Otp::where('otp_session_id', $sessionId)->first();
        $this->assertSame('654321', $otp->otp_code);
        $this->assertSame(0, $otp->otp_attempts);

        // Kode lama ditolak, kode baru diterima.
        $this->postJson('/api/v1/verify-otp', [
            'otp_session_id' => $sessionId,
            'otp_code' => '123456',
        ])->assertStatus(422);

        $this->postJson('/api/v1/verify-otp', [
            'otp_session_id' => $sessionId,
            'otp_code' => '654321',
        ])->assertStatus(200);
    }

    public function test_password_reset_via_client_generated_otp(): void
    {
        $user = User::findOrFail('USR-PAS-0101');
        $originalHash = $user->user_password;

        try {
            $forgot = $this->postJson('/api/forgot-password', [
                'nik' => '3179093398983928',
                'email' => 'jakesim0067@gmail.com',
                'recaptcha_token' => 'test-valid-token',
                'otp_code' => '112233',
            ]);
            $forgot->assertStatus(200);
            $sessionId = $forgot->json('data.otp_session_id');
            $this->assertNotEmpty($sessionId);

            $this->assertSame('password_reset', Otp::where('otp_session_id', $sessionId)->first()->otp_purpose);

            $verify = $this->postJson('/api/v1/verify-otp', [
                'otp_session_id' => $sessionId,
                'otp_code' => '112233',
            ]);
            $verify->assertStatus(200);
            $verify->assertJson(['success' => true, 'data' => ['status' => 'verified']]);

            $resetSessionId = $verify->json('data.reset_session_id');
            $resetToken = $verify->json('data.reset_token');
            $this->assertNotEmpty($resetSessionId);
            $this->assertNotEmpty($resetToken);

            $reset = $this->postJson('/api/reset-password', [
                'reset_session_id' => $resetSessionId,
                'reset_token' => $resetToken,
                'password' => 'NewSecret123!',
                'password_confirmation' => 'NewSecret123!',
            ]);
            $reset->assertStatus(200);

            $this->assertTrue(Hash::check('NewSecret123!', User::findOrFail('USR-PAS-0101')->user_password));
        } finally {
            User::where('user_id', 'USR-PAS-0101')->update(['user_password' => $originalHash]);
        }
    }
}
