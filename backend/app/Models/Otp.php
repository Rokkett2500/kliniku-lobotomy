<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Otp extends Model
{
    protected $table = 'otp';
    protected $primaryKey = 'otp_id';

    protected $fillable = [
        'otp_session_id',
        'otp_user_id',
        'otp_email',
        'otp_code',
        'otp_purpose',
        'otp_expires_at',
        'otp_attempts',
        'otp_used_at',
    ];

    protected $casts = [
        'otp_expires_at' => 'datetime',
        'otp_used_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class, 'otp_user_id', 'user_id');
    }

    /**
     * Simpan OTP yang dibuat klien ke database.
     */
    public static function issue(User $user, string $code, string $purpose = 'login'): self
    {
        return self::create([
            'otp_session_id' => 'otp_' . bin2hex(random_bytes(16)),
            'otp_user_id' => $user->user_id,
            'otp_email' => $user->user_email,
            'otp_code' => $code,
            'otp_purpose' => $purpose,
            'otp_expires_at' => now()->addMinutes(5),
        ]);
    }

    public function isExpired(): bool
    {
        return $this->otp_expires_at !== null && $this->otp_expires_at->isPast();
    }

    public function isUsed(): bool
    {
        return $this->otp_used_at !== null;
    }
}
