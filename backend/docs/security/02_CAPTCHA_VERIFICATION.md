# Panduan Teknis Verifikasi Bot Google reCAPTCHA v2 (CAPTCHA) — KLINIKU

> **Ringkas**: token reCAPTCHA v2 diverifikasi server-side ke `siteverify` Google sebelum kredensial login diperiksa atau permintaan reset kata sandi diproses. Di `local`/`testing` ada token uji yang di-whitelist. Nomor baris mengacu pada revisi kode saat dokumen ini ditulis.

---

## 1. Ringkasan

| Aspek | Implementasi di KLINIKU |
| :--- | :--- |
| Service | `backend/app/Services/RecaptchaService.php::verify()` |
| Dipakai di | `LoginController::login()`, `PasswordResetController::forgotPassword()` |
| Validasi input | `backend/app/Http/Requests/LoginRequest.php` |
| Konfigurasi | `RECAPTCHA_SITE_KEY`, `RECAPTCHA_SECRET_KEY` → `backend/config/services.php` |
| Widget | `frontend/src/views/auth/LoginView.vue`, `AdminDokterLoginView.vue`, `ForgotPasswordView.vue` |
| Perilaku gagal | `422` dengan `errors.recaptcha_token`, kredensial tidak diperiksa |

---

## 2. Arsitektur & Cara Kerja

Verifikasi melibatkan tiga pihak: browser (widget Google), backend KLINIKU, dan Google Siteverify API.

**Prinsip yang diterapkan kode:**

1. **Server-side verification** — token tidak dipercaya dari frontend; backend memanggil Google langsung (`RecaptchaService`).
2. **Fail-closed** — kegagalan HTTP, timeout, atau exception menghasilkan `false`, bukan lolos.
3. **Bypass terkendali** — hanya di `local`/`testing` dan hanya untuk tiga token uji.
4. **Defense in depth** — `LoginRequest` menormalkan alias token dan mewajibkan field ada sebelum controller dieksekusi.

---

## 3. Alur Kerja Sistem (Sequence Diagram)

```mermaid
sequenceDiagram
    autonumber
    actor User as Pengguna
    participant FE as Frontend Vue
    participant API as Backend KLINIKU
    participant G as Google Siteverify

    User->>FE: Centang "Saya bukan robot"
    FE-->>User: Token reCAPTCHA (callback grecaptcha)
    User->>FE: Klik Masuk
    FE->>API: POST /api/login (recaptcha_token, kredensial)
    API->>G: POST /recaptcha/api/siteverify (secret, token, IP)
    alt Google: success = true
        G-->>API: { success: true }
        API->>API: Verifikasi NIK/email + password
        API-->>FE: 200 OK + JWT
    else Token tidak valid / kedaluwarsa
        G-->>API: { success: false }
        API-->>FE: 422 Verifikasi reCAPTCHA gagal
    end
```

---

## 4. Berkas dan Potongan Kode Terkait

### 4.1 Service Validasi

**File**: `backend/app/Services/RecaptchaService.php` — baris 21-54, method `verify()`

```php
public function verify(?string $token, ?string $ip = null): bool
{
    if (empty($token)) {
        return false;
    }

    // Allow test token in local / testing environments
    if (app()->environment('testing', 'local') && in_array($token, ['test-valid-token', 'passthrough-token', 'valid-recaptcha-token'], true)) {
        return true;
    }

    try {
        $response = Http::asForm()->timeout(6)->post($this->verifyUrl, [
            'secret' => $this->secretKey,
            'response' => $token,
            'remoteip' => $ip,
        ]);

        if ($response->successful()) {
            $body = $response->json();
            return (bool) ($body['success'] ?? false);
        }

        Log::warning('Google reCAPTCHA verification failed HTTP status', [
            'status' => $response->status(),
            'body' => $response->body(),
        ]);

        return false;
    } catch (\Throwable $e) {
        Log::error('Exception during reCAPTCHA verification: ' . $e->getMessage());
        return false;
    }
}
```

**Apa yang dilakukan**:

- Baris 23-24: token kosong langsung gagal.
- Baris 28-30: hanya di `local`/`testing`, token `test-valid-token`, `passthrough-token`, atau `valid-recaptcha-token` langsung valid.
- Baris 33-37: `POST` form ke `$verifyUrl` (`https://www.google.com/recaptcha/api/siteverify`, baris 11), timeout 6 detik.
- Baris 39-42: hanya `success: true` dari Google yang dianggap valid.
- Baris 44-52: kegagalan HTTP/exception dicatat ke log lalu `false`.

### 4.2 Penegakan di Controller Login

**File**: `backend/app/Http/Controllers/Api/LoginController.php` — baris 41-52, method `login()`

```php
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
```

**Apa yang dilakukan**: verifikasi berjalan paling awal, sebelum query user dan `Hash::check`.

### 4.3 Penegakan di Lupa Kata Sandi

**File**: `backend/app/Http/Controllers/Api/PasswordResetController.php` — baris 54-62, method `forgotPassword()`

```php
if (!$this->recaptchaService->verify($request->input('recaptcha_token'), $request->ip())) {
    return response()->json([
        'success' => false,
        'message' => 'Verifikasi reCAPTCHA gagal. Pastikan Anda telah mencentang widget "Saya bukan robot" dengan benar.',
        'errors' => [
            'recaptcha_token' => ['Verifikasi bot reCAPTCHA tidak valid atau telah kedaluwarsa.'],
        ],
    ], 422);
}
```

**Apa yang dilakukan**: permintaan reset kata sandi tidak diproses sebelum token valid. Endpoint `reset-password` tidak memakai reCAPTCHA.

### 4.4 Form Request Validation

**File**: `backend/app/Http/Requests/LoginRequest.php`

Normalisasi alias token, baris 25-32:

```php
$token = $this->input('recaptcha_token')
    ?? $this->input('g-recaptcha-response')
    ?? $this->input('captcha_token')
    ?? $this->input('recaptcha');

if ($token !== null) {
    $this->merge(['recaptcha_token' => $token]);
}
```

Aturan validasi, baris 80-83:

```php
'recaptcha_token' => [
    'required',
    'string',
],
```

**Apa yang dilakukan**: hanya memastikan token ada dan berupa string. Verifikasi ke Google tetap dilakukan service di controller.

### 4.5 Konfigurasi Kredensial

**File**: `backend/config/services.php` — baris 38-41

```php
'recaptcha' => [
    'site_key' => env('RECAPTCHA_SITE_KEY', '6LfEiisuAAAAAM1dgo05Kv4IqPwYUF5NTWbDUN9V'),
    'secret_key' => env('RECAPTCHA_SECRET_KEY', '6LfEiisuAAAAAEPuGqfaxFfGOtUGHNdZq0djWVkd'),
],
```

| Variabel | Dipakai untuk |
| :--- | :--- |
| `RECAPTCHA_SITE_KEY` | Site key publik widget frontend. |
| `RECAPTCHA_SECRET_KEY` | Secret server-side saat memanggil `siteverify`. |

Domain deployment harus terdaftar di Google reCAPTCHA Admin Console agar widget tidak menampilkan *Invalid domain for site key*.

---

## 5. Rute API dan Parameter Request/Response

### 5.1 Login

- **URL**: `POST /api/v1/login` (alias `/api/login`)
- **Payload**:

```json
{
  "nik": "3372020912254658",
  "password": "Pasien123!",
  "recaptcha_token": "03AFcWeA6d8..."
}
```

Token valid → `200 OK` dengan JWT pada `data.authorization.token`.

Token ditolak → `422`:

```json
{
  "success": false,
  "message": "Verifikasi reCAPTCHA gagal. Pastikan Anda telah mencentang widget \"Saya bukan robot\" dengan benar.",
  "errors": {
    "recaptcha_token": ["Verifikasi bot reCAPTCHA tidak valid atau telah kedaluwarsa."]
  }
}
```

Token tidak dikirim → `422` dari validasi (`recaptcha_token.required`).

### 5.2 Lupa Kata Sandi

- **URL**: `POST /api/v1/forgot-password`
- **Payload**: `nik`, `email`, dan `recaptcha_token` (wajib semua).

---

## 6. Pengujian Otomatis

```bash
docker compose exec app php artisan test --filter=SecurityFeaturesTest
```

| Test | Yang diverifikasi |
| :--- | :--- |
| `test_login_succeeds_with_valid_captcha_token` | Token uji `test-valid-token` → `200`, JWT terbit. |
| `test_login_fails_with_invalid_captcha_token` | Service di-mock `false` → `422` dengan pesan `recaptcha_token`. |
| `test_login_fails_when_captcha_token_is_missing` | Tanpa token → `422` validation error. |

Potongan test pertama (`backend/tests/Feature/SecurityFeaturesTest.php` baris 90-105):

```php
public function test_login_succeeds_with_valid_captcha_token(): void
{
    Mail::fake();

    $response = $this->postJson('/api/v1/login', [
        'nik' => '3372020912254658',
        'password' => 'Pasien123!',
        'recaptcha_token' => 'test-valid-token',
    ]);

    $response->assertStatus(200);
    $response->assertJson([
        'success' => true,
        'data' => ['status' => 'verified'],
    ]);
}
```

---

## 7. Panduan untuk Pengembang Frontend

Widget dirender manual dengan `grecaptcha.render()` di Vue. **File**: `frontend/src/views/auth/LoginView.vue` — baris 29-48 (pola sama di `AdminDokterLoginView.vue` dan `ForgotPasswordView.vue`):

```js
// State Google reCAPTCHA v2
const recaptchaSiteKey = import.meta.env.VITE_RECAPTCHA_SITE_KEY || '6LfEiisuAAAAAM1dgo05Kv4IqPwYUF5NTWbDUN9V'
const recaptchaContainerRef = ref(null)
const recaptchaToken = ref('')
const recaptchaLoadError = ref(false)
let recaptchaWidgetId = null

const renderRecaptchaWidget = () => {
  if (!recaptchaContainerRef.value || !window.grecaptcha?.render || recaptchaWidgetId !== null) {
    return
  }
  try {
    recaptchaWidgetId = window.grecaptcha.render(recaptchaContainerRef.value, {
      sitekey: recaptchaSiteKey,
      callback: (token) => {
        recaptchaToken.value = token
        if (errorMessage.value) {
          errorMessage.value = ''
        }
      },
```

**Praktik yang diterapkan**:

1. Token disimpan di state (`recaptchaToken`) dan dikirim sebagai `recaptcha_token`.
2. Callback `expired-callback` dan `error-callback` mengosongkan token.
3. Setelah request gagal, widget di-reset agar pengguna bisa mencoba lagi.
