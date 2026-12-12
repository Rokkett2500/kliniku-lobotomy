<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tabel OTP yang dibuat klien (mis. aplikasi Flutter yang mengirim email via SMTP).
     */
    public function up(): void
    {
        Schema::create('otp', function (Blueprint $table) {
            $table->bigIncrements('otp_id');
            $table->string('otp_session_id', 64)->unique('uq_otp_session');
            $table->string('otp_user_id', 20);
            $table->string('otp_email', 100)->nullable();
            $table->char('otp_code', 6);
            $table->enum('otp_purpose', ['login', 'password_reset'])->default('login');
            $table->timestamp('otp_expires_at');
            $table->unsignedTinyInteger('otp_attempts')->default(0);
            $table->timestamp('otp_used_at')->nullable();
            $table->timestamps();

            $table->foreign('otp_user_id', 'fk_otp_user')
                ->references('user_id')->on('user')->onDelete('cascade');
            $table->index(['otp_user_id', 'otp_purpose', 'otp_used_at'], 'idx_otp_user_purpose');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('otp');
    }
};
