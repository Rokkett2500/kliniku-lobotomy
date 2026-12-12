<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

class LoginRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Prepare inputs before validation to support flexible credential keys (nik / email / identifier)
     * and multiple parameter aliases for Google reCAPTCHA.
     */
    protected function prepareForValidation(): void
    {
        $token = $this->input('recaptcha_token')
            ?? $this->input('g-recaptcha-response')
            ?? $this->input('captcha_token')
            ?? $this->input('recaptcha');

        if ($token !== null) {
            $this->merge(['recaptcha_token' => $token]);
        }

        // Mendukung parameter 'identifier' sebagai alternatif dari 'nik' atau 'email'
        if ($this->filled('identifier')) {
            $id = trim((string) $this->input('identifier'));
            if (filter_var($id, FILTER_VALIDATE_EMAIL)) {
                $this->merge(['email' => strtolower($id), 'nik' => null]);
            } else {
                $this->merge(['nik' => $id, 'email' => null]);
            }
        } elseif ($this->filled('nik') && !$this->filled('email')) {
            // Jika input email dikirim melalui field 'nik', arahkan ke 'email'
            $rawNik = trim((string) $this->input('nik'));
            if (filter_var($rawNik, FILTER_VALIDATE_EMAIL)) {
                $this->merge(['email' => strtolower($rawNik), 'nik' => null]);
            }
        }

        if ($this->filled('email')) {
            $this->merge(['email' => trim(strtolower((string) $this->input('email')))]);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     * Pasien login menggunakan NIK (16 digit); Admin/Dokter login menggunakan Email.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'nik' => [
                'nullable',
                'required_without:email',
                'string',
                'regex:/^[0-9]{16}$/',
            ],
            'email' => [
                'nullable',
                'required_without:nik',
                'string',
                'email',
            ],
            'password' => [
                'required',
                'string',
            ],
            'recaptcha_token' => [
                'required',
                'string',
            ],
            'otp_code' => [
                'nullable',
                'string',
                'regex:/^\d{6}$/',
            ],
        ];
    }

    /**
     * Custom validation messages in Indonesian.
     */
    public function messages(): array
    {
        return [
            'nik.required_without' => 'NIK (untuk pasien) atau Email (untuk dokter/admin) wajib diisi.',
            'nik.regex' => 'NIK harus berupa 16 digit angka sesuai KTP.',
            'email.required_without' => 'Email (untuk dokter/admin) atau NIK (untuk pasien) wajib diisi.',
            'email.email' => 'Format alamat email tidak valid.',
            'password.required' => 'Kata sandi (password) wajib diisi.',
            'recaptcha_token.required' => 'Verifikasi reCAPTCHA ("Saya bukan robot") wajib dicentang.',
            'otp_code.regex' => 'Kode OTP harus terdiri dari 6 digit angka.',
        ];
    }

    /**
     * Handle failed validation response.
     */
    protected function failedValidation(Validator $validator)
    {
        throw new HttpResponseException(response()->json([
            'success' => false,
            'message' => 'Format input data login tidak valid. Silakan periksa kembali NIK/email, password, dan centang reCAPTCHA.',
            'errors' => $validator->errors(),
        ], 422));
    }
}
