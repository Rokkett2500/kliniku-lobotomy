<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\RecaptchaService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        RateLimiter::clear('forgot_password|3179093398983928|127.0.0.1');
        RateLimiter::clear('forgot_password|3372020912254658|127.0.0.1');
        RateLimiter::clear('forgot_password||127.0.0.1');
        Cache::flush();
    }

    public function test_forgot_password_requires_nik_email_and_recaptcha(): void
    {
        $response = $this->postJson('/api/v1/forgot-password', []);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['nik', 'email', 'recaptcha_token']);
    }

    public function test_forgot_password_fails_when_recaptcha_fails(): void
    {
        $this->mock(RecaptchaService::class, function ($mock) {
            $mock->shouldReceive('verify')->once()->andReturn(false);
        });

        $response = $this->postJson('/api/v1/forgot-password', [
            'nik' => '3179093398983928',
            'email' => 'jakesim0067@gmail.com',
            'recaptcha_token' => 'invalid-bot-token',
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['recaptcha_token']);
    }

    public function test_forgot_password_rejects_mismatched_nik_and_email_without_404(): void
    {
        $response = $this->postJson('/api/v1/forgot-password', [
            'nik' => '3179093398983928',
            'email' => 'salah@gmail.com',
            'recaptcha_token' => 'test-valid-token',
        ]);

        // Must return 422 (not 404) so frontend displays validation error instead of UI preview fallback
        $response->assertStatus(422);
        $response->assertJson(['success' => false]);
    }

    public function test_forgot_password_rejects_inactive_user(): void
    {
        $user = User::findOrFail('USR-PAS-0001');
        $originalStatus = $user->user_status;
        $user->update(['user_status' => 'nonaktif']);

        try {
            $response = $this->postJson('/api/v1/forgot-password', [
                'nik' => '3372020912254658',
                'email' => 'lintarkertapati@student.uns.ac.id',
                'recaptcha_token' => 'test-valid-token',
            ]);

            $response->assertStatus(403);
            $response->assertJson(['success' => false]);
        } finally {
            User::where('user_id', 'USR-PAS-0001')->update(['user_status' => $originalStatus]);
        }
    }

    public function test_full_password_reset_flow_updates_password_and_is_single_use(): void
    {
        $user = User::findOrFail('USR-PAS-0101');
        $originalPasswordHash = $user->user_password;

        try {
            // 1. Request reset token via /api/... alias used by frontend
            $forgotResponse = $this->postJson('/api/forgot-password', [
                'nik' => '3179093398983928',
                'email' => 'jakesim0067@gmail.com',
                'recaptcha_token' => 'test-valid-token',
            ]);
            $forgotResponse->assertStatus(200);
            $forgotResponse->assertJson([
                'success' => true,
                'data' => [
                    'status' => 'verified',
                ],
            ]);

            $sessionId = $forgotResponse->json('data.reset_session_id');
            $resetToken = $forgotResponse->json('data.reset_token');
            $this->assertStringStartsWith('rst_', $sessionId);
            $this->assertNotEmpty($resetToken);

            // 2. Wrong reset_token fails with 422
            $badTokenResponse = $this->postJson('/api/reset-password', [
                'reset_session_id' => $sessionId,
                'reset_token' => 'wrong-token-value',
                'password' => 'NewSecret123!',
                'password_confirmation' => 'NewSecret123!',
            ]);
            $badTokenResponse->assertStatus(422);

            // 3. Valid reset_token updates password
            $resetResponse = $this->postJson('/api/reset-password', [
                'reset_session_id' => $sessionId,
                'reset_token' => $resetToken,
                'password' => 'NewSecret123!',
                'password_confirmation' => 'NewSecret123!',
            ]);
            $resetResponse->assertStatus(200);
            $resetResponse->assertJson(['success' => true]);

            $updatedUser = User::findOrFail('USR-PAS-0101');
            $this->assertTrue(Hash::check('NewSecret123!', $updatedUser->user_password));
            $this->assertFalse(Hash::check('Pasien123!', $updatedUser->user_password));

            // 4. Reusing consumed reset_token returns 410
            $reuseResetResponse = $this->postJson('/api/reset-password', [
                'reset_session_id' => $sessionId,
                'reset_token' => $resetToken,
                'password' => 'AnotherSecret123!',
                'password_confirmation' => 'AnotherSecret123!',
            ]);
            $reuseResetResponse->assertStatus(410);
        } finally {
            User::where('user_id', 'USR-PAS-0101')->update(['user_password' => $originalPasswordHash]);
        }
    }

    public function test_reset_password_validates_password_length_and_confirmation(): void
    {
        $response = $this->postJson('/api/reset-password', [
            'reset_session_id' => 'rst_dummy',
            'reset_token' => 'dummy_token',
            'password' => 'short',
            'password_confirmation' => 'mismatch',
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['password']);
    }
}
