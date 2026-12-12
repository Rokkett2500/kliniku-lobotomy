# Panduan Teknis Pembatasan Laju Permintaan (Rate Limiting & Throttling) — KLINIKU

> **Ringkas**: tiga limiter bernama (`api`, `login`, `forgot_password`) didefinisikan di `AppServiceProvider::boot()` dan dipasang sebagai middleware `throttle:*` pada grup rute `routes/api.php`. Counter disimpan di cache (`CACHE_STORE`). Nomor baris mengacu pada revisi kode saat dokumen ini ditulis.

---

## 1. Ringkasan

| Aspek | Implementasi di KLINIKU |
| :--- | :--- |
| Definisi limiter | `backend/app/Providers/AppServiceProvider.php::boot()` |
| Pemasangan | `backend/routes/api.php` via `throttle:*` |
| Penyimpanan counter | Cache (`database` di lokal/produksi, `array` saat test) |
| Respons saat limit | JSON `429` + header rate limit |
| Bukti pengujian | 1 test rate limiting di `SecurityFeaturesTest` |

---

## 2. Arsitektur & Cara Kerja

Middleware throttle mengevaluasi request **sebelum** controller atau database disentuh:

1. Ambil kunci limiter (mis. `loginId|IP`).
2. Baca hit counter dari cache.
3. Jika di bawah batas: increment counter, set expiry window 60 detik, teruskan request.
4. Jika sudah mencapai batas: kembalikan `429` tanpa menjalankan controller.

### 2.1 Rincian Limiter

| Limiter | Batas | Kunci Identifikasi | Rute |
| :--- | :--- | :--- | :--- |
| `api` | 60/menit | `user_id` atau IP | Semua rute `/api/*` & `/api/v1/*` |
| `login` | 5/menit | `identifier`/`email`/`nik` (lowercase) + IP | `POST /login`, `/auth/login` |
| `forgot_password` | 5/menit | `nik`/`email`/`reset_session_id` + IP | `/forgot-password`, `/reset-password` |

### 2.2 Header HTTP pada Respons

Middleware bawaan Laravel menyertakan:

- `X-RateLimit-Limit` — batas maksimum pada window berjalan.
- `X-RateLimit-Remaining` — sisa request pada window berjalan.
- `Retry-After` — detik menunggu sebelum request berikutnya (muncul saat `429`).

---

## 3. Alur Kerja Sistem (Sequence Diagram)

```mermaid
sequenceDiagram
    autonumber
    actor Klien
    participant Router as Router Laravel
    participant Throttle as Middleware throttle:*
    participant Cache as Cache Store
    participant Ctrl as Controller

    Klien->>Router: POST /api/login
    Router->>Throttle: throttle:login
    Throttle->>Cache: hit count untuk "identitas|IP"
    alt count di bawah batas
        Throttle->>Cache: increment + expiry 60s
        Throttle->>Ctrl: lanjutkan request
        Ctrl-->>Klien: 200 / 401
    else count mencapai batas
        Throttle-->>Klien: 429 Too Many Requests + Retry-After
        Note over Throttle,Ctrl: Controller & database tidak dijalankan
    end
```

---

## 4. Berkas dan Potongan Kode Terkait

**File**: `backend/app/Providers/AppServiceProvider.php` — method `boot()`

### 4.1 Global API Limiter (baris 27-35)

```php
RateLimiter::for('api', function (Request $request) {
    $key = $request->user()?->user_id ?: $request->ip();
    return Limit::perMinute(60)->by($key)->response(function (Request $request, array $headers) {
        return response()->json([
            'success' => false,
            'message' => 'Terlalu banyak permintaan (Too Many Requests). Batas kuota request API terlampaui.',
        ], 429, $headers);
    });
});
```

**Apa yang dilakukan**: 60 request/menit per `user_id` bila terautentikasi, atau per IP bila belum login.

### 4.2 Login Limiter (baris 37-47)

```php
// 2. Login Rate Limiter (5 attempts per minute per NIK/Email + IP)
RateLimiter::for('login', function (Request $request) {
    $loginId = trim((string) ($request->input('identifier') ?? $request->input('email') ?? $request->input('nik', '')));
    $key = Str::transliterate(Str::lower($loginId)) . '|' . $request->ip();
    return Limit::perMinute(5)->by($key)->response(function (Request $request, array $headers) {
        return response()->json([
            'success' => false,
            'message' => 'Terlalu banyak percobaan login gagal. Demi keamanan, silakan tunggu 1 menit sebelum mencoba kembali.',
        ], 429, $headers);
    });
});
```

**Apa yang dilakukan**: 5 percobaan/menit per identitas login (prioritas `identifier` → `email` → `nik`, di-lowercase) + IP.

### 4.3 Forgot / Reset Password Limiter (baris 49-59)

```php
// 3. Forgot Password / Reset Rate Limiter (5 attempts per minute per NIK/Email + IP)
RateLimiter::for('forgot_password', function (Request $request) {
    $identity = trim((string) ($request->input('nik') ?? $request->input('email') ?? $request->input('reset_session_id', '')));
    $key = 'forgot_password|' . Str::transliterate(Str::lower($identity)) . '|' . $request->ip();
    return Limit::perMinute(5)->by($key)->response(function (Request $request, array $headers) {
        return response()->json([
            'success' => false,
            'message' => 'Terlalu banyak permintaan reset kata sandi. Silakan tunggu 1 menit sebelum mencoba kembali.',
        ], 429, $headers);
    });
});
```

**Apa yang dilakukan**: 5 permintaan/menit per identitas (`nik`/`email`/`reset_session_id`) + IP.

### 4.4 Penerapan pada Rute

**File**: `backend/routes/api.php` — baris 30-42

```php
// Login (Protected by throttle:login & Google reCAPTCHA)
Route::middleware('throttle:login')->group(function () {
    Route::post('/login', [LoginController::class, 'login']);
    Route::post('/auth/login', [LoginController::class, 'login']);
});

// Forgot Password & Reset via reCAPTCHA + Rate Limiter
Route::middleware('throttle:forgot_password')->group(function () {
    Route::post('/forgot-password', [PasswordResetController::class, 'forgotPassword']);
    Route::post('/auth/forgot-password', [PasswordResetController::class, 'forgotPassword']);
    Route::post('/reset-password', [PasswordResetController::class, 'resetPassword']);
    Route::post('/auth/reset-password', [PasswordResetController::class, 'resetPassword']);
});
```

**File**: `backend/routes/api.php` — baris 118 dan 121

```php
Route::prefix('v1')->middleware('throttle:api')->group($registerApiRoutes);

// Root API aliases (/api/...)
Route::middleware('throttle:api')->group($registerApiRoutes);
```

**Apa yang dilakukan**: `throttle:api` membungkus seluruh rute (kedua prefix), lalu grup di atas menambahkan batas yang lebih ketat pada endpoint autentikasi. Karena closure rute didaftarkan dua kali, semua batas berlaku di `/api/v1/...` dan `/api/...`.

---

## 5. Format Respons Error Saat Batas Kuota Terlampaui

```http
HTTP/1.1 429 Too Many Requests
Content-Type: application/json
Retry-After: 60
X-RateLimit-Limit: 5
X-RateLimit-Remaining: 0
```

```json
{
  "success": false,
  "message": "Terlalu banyak percobaan login gagal. Demi keamanan, silakan tunggu 1 menit sebelum mencoba kembali."
}
```

---

## 6. Pengujian Otomatis

```bash
docker compose exec app php artisan test --filter=SecurityFeaturesTest
```

| Test | Yang diverifikasi |
| :--- | :--- |
| `test_login_is_rate_limited_after_5_attempts` | 5 percobaan gagal (`401`), percobaan ke-6 → `429` + header `Retry-After`. |

Potongan test (`backend/tests/Feature/SecurityFeaturesTest.php`):

```php
public function test_login_is_rate_limited_after_5_attempts(): void
{
    $nik = '3372020912254658';
    $ip = '127.0.0.1';
    $key = $nik . '|' . $ip;
    RateLimiter::clear($key);

    // Send 5 login attempts (all return 401 wrong password)
    for ($i = 1; $i <= 5; $i++) {
        $response = $this->postJson('/api/v1/login', [
            'nik' => $nik,
            'password' => 'WrongPassword!',
            'recaptcha_token' => 'test-valid-token',
        ]);
        $response->assertStatus(401);
    }

    // 6th attempt must be throttled with HTTP 429 Too Many Requests
    $throttledResponse = $this->postJson('/api/v1/login', [
        'nik' => $nik,
        'password' => 'WrongPassword!',
        'recaptcha_token' => 'test-valid-token',
    ]);

    $throttledResponse->assertStatus(429);
    $throttledResponse->assertJson([
        'success' => false,
        'message' => 'Terlalu banyak percobaan login gagal. Demi keamanan, silakan tunggu 1 menit sebelum mencoba kembali.',
    ]);
    $this->assertTrue($throttledResponse->headers->has('Retry-After'));
}
```

---

## 7. Panduan untuk Pengembang Klien & Frontend

Saat menerima `429`:

1. Baca header `Retry-After` (fallback 60 detik).
2. Tampilkan pesan dari `message` + hitung mundur.
3. Nonaktifkan tombol submit sampai waktu tunggu selesai.

```js
async function requestWithRateLimitHandling(url, options) {
  const response = await fetch(url, options)

  if (response.status === 429) {
    const retryAfterSeconds = parseInt(response.headers.get('Retry-After') || '60', 10)
    const data = await response.json()
    showWarningModal({
      title: 'Terlalu Banyak Permintaan',
      message: `${data.message} Silakan coba lagi dalam ${retryAfterSeconds} detik.`,
      lockDuration: retryAfterSeconds,
    })
    return null
  }

  return response
}
```
