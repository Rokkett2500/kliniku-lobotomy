# KLINIKU Backend: Request Flow, Architecture & Environment Reference

Dokumen ini menjelaskan cara kerja backend KLINIKU dari request masuk sampai response JSON kembali: lapisan kode, alur autentikasi JWT, alur bisnis utama (booking, walk-in, rekam medis), model data, dan arti setiap variabel di `.env`.

Dokumen terkait:

- [API_DOCUMENTATION.md](./API_DOCUMENTATION.md) — kontrak request/response setiap endpoint.
- [DEPLOYMENT_INFINITYFREE.md](../DEPLOYMENT_INFINITYFREE.md) — cara deploy ke InfinityFree.
- [security/](./security/) — analisis keamanan per lapisan.

---

## 1. Stack Singkat

| Komponen | Teknologi | Keterangan |
| :--- | :--- | :--- |
| Bahasa / Runtime | PHP `^8.3 \|\| ^8.4` | Lihat `backend/composer.json` dan `backend/vendor/composer/platform_check.php`. |
| Framework | Laravel 13 (`laravel/framework ^13.42`) | REST API, Eloquent ORM, validasi, mail, cache. |
| Database | MySQL 8.4 (Docker lokal) / MySQL–MariaDB (InfinityFree) | Semua state bisnis + `cache`, `sessions`, `jobs`. |
| Frontend | Vue 3 SPA (`frontend/`) | Memanggil API dengan JWT di header `Authorization: Bearer ...`. |
| Auth | Custom JWT HS256 (`firebase/php-jwt`) | Bukan Sanctum/Passport; tidak memakai session untuk API. |
| Mail | SMTP Gmail (`smtp.gmail.com:587`, TLS) | Tidak dipakai backend; email e-tiket dirender sebagai payload untuk dikirim klien (Flutter). |
| Hosting produksi | InfinityFree shared hosting (`/htdocs`) | Satu origin untuk SPA + API, diatur `.htaccess`. |

---

## 2. Peta Lapisan Kode

```
backend/
├── bootstrap/app.php              # Bootstrap Laravel: routing, alias middleware, exception JSON
├── routes/
│   ├── api.php                    # SEMUA endpoint API (prefix /api dan /api/v1)
│   ├── web.php                    # Halaman web default (tidak dipakai SPA)
│   └── console.php                # Perintah artisan/console
├── app/
│   ├── Http/
│   │   ├── Controllers/Api/        # 11 controller per domain bisnis
│   │   ├── Middleware/            # JwtAuthenticate, CheckRole
│   │   └── Requests/              # LoginRequest, RegisterPatientRequest (normalisasi + validasi)
│   ├── Models/                    # User, Pasien, Dokter, Staf, Poli, Jadwal, Antrean, RekamMedis
│   ├── Services/                  # JwtService, RecaptchaService, QuotaEngineService
│   ├── Mail/                      # BookingConfirmedMail (render payload email)
│   └── Providers/AppServiceProvider.php  # Definisi rate limiter (api, login, forgot_password)
├── config/                        # 10 file konfigurasi; SEMUA env dibaca di sini
├── database/
│   ├── migrations/                # Skema tabel bisnis + tabel framework
│   └── seeders/                   # Data awal (poli, user demo, dokter, jadwal, pasien)
└── resources/views/emails/         # Template Blade email e-tiket
```

---

## 3. Alur Request (Lifecycle)

### 3.1 Masuk lewat Apache / `.htaccess` (produksi InfinityFree)

Di produksi, seluruh proyek berada di `/htdocs` (detail di [DEPLOYMENT_INFINITYFREE.md](../DEPLOYMENT_INFINITYFREE.md)). `.htaccess` memisahkan request:

| Request | Diarahkan ke |
| :--- | :--- |
| `/api`, `/api/*`, `/up` | `index.php` (Laravel) |
| File statis yang ada (`assets/*.js`, `*.css`, `logo-kliniku.png`, `index.html`) | Disajikan langsung |
| Path lain (`/login`, `/beranda`, `/admin`, `/dokter`, `/tv`) | `index.html` (Vue Router history mode) |
| `app/`, `bootstrap/`, `config/`, `database/`, `resources/`, `routes/`, `storage/`, `vendor/` | Diblokir `403 Forbidden` |
| `.env`, `*.sql`, `*.log`, `*.yml` | Diblokir `403 Forbidden` |

Header `Authorization` juga diteruskan ke PHP lewat `RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]` (wajib untuk JWT di Apache/FastCGI).

### 3.2 Bootstrap Laravel

`index.php` → `vendor/autoload.php` → `bootstrap/app.php`:

```php
return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',   // otomatis diberi prefix /api
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'jwt.auth' => \App\Http\Middleware\JwtAuthenticate::class,
            'role'     => \App\Http\Middleware\CheckRole::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
```

### 3.3 Registrasi Rute Ganda

`routes/api.php` mendefinisikan closure `$registerApiRoutes`, lalu mendaftarkannya **dua kali**:

```php
Route::prefix('v1')->middleware('throttle:api')->group($registerApiRoutes); // /api/v1/...
Route::middleware('throttle:api')->group($registerApiRoutes);              // /api/...
```

Jadi setiap endpoint tersedia di dua prefix: `/api/v1/login` dan `/api/login` (alias kompatibilitas frontend).

### 3.4 Pipeline Middleware

Urutan yang dilalui request (luar → dalam):

| Middleware | Definisi | Fungsi |
| :--- | :--- | :--- |
| `throttle:api` | `AppServiceProvider` | 60 request/menit per `user_id` (jika terautentikasi) atau IP. |
| `throttle:login` | `AppServiceProvider` | 5 percobaan/menit per `loginId|IP` untuk `/login`. |
| `throttle:forgot_password` | `AppServiceProvider` | 5 permintaan/menit per identitas + IP untuk reset password. |
| `jwt.auth` | `app/Http/Middleware/JwtAuthenticate.php` | Wajib `Bearer` token; decode JWT, muat user + relasi, cek `user_status === 'aktif'`, ikat user ke request. Gagal → `401` (atau `403` jika non-aktif). |
| `role:pasien` / `role:dokter` / `role:staf` / `role:staf,dokter` | `app/Http/Middleware/CheckRole.php` | Cek `user_role`; salah peran → `403`. |

Throttle memakai cache store (`CACHE_STORE`), sehingga limit bekerja karena `cache()` tersedia di DB/cache driver.

### 3.5 Controller → Service/Model → Response

Setelah lolos middleware, request masuk ke controller di `app/Http/Controllers/Api/`, yang:

1. Memvalidasi input (FormRequest atau `Validator::make`).
2. Memanggil service (`JwtService`, `RecaptchaService`, `QuotaEngineService`) bila perlu.
3. Membaca/menulis lewat Eloquent Model di dalam `DB::transaction()` untuk operasi kritis.
4. Mengembalikan `response()->json([...], $status)` dengan format `success`/`status`, `message`, `data`, `errors`.

```mermaid
sequenceDiagram
    participant C as Client (Vue SPA / Postman)
    participant H as Apache + .htaccess
    participant L as Laravel (index.php)
    participant M as Middleware
    participant Ctrl as Controller
    participant Svc as Service
    participant DB as MySQL
    C->>H: HTTP request /api/...
    H->>L: rewrite ke index.php
    L->>M: throttle -> jwt.auth -> role
    M->>Ctrl: request valid + user terikat
    Ctrl->>Svc: aturan bisnis (kuota, JWT, reCAPTCHA)
    Ctrl->>DB: Eloquent (transaction/lock bila kritis)
    DB-->>Ctrl: data
    Ctrl-->>C: JSON response
```

---

## 4. Alur Autentikasi & Otorisasi

### 4.1 Login Tahap 1 — Kredensial + reCAPTCHA (`POST /api/login`)

`LoginRequest` menormalisasi input lebih dulu:

- Alias reCAPTCHA: `recaptcha_token` ← `g-recaptcha-response` | `captcha_token` | `recaptcha`.
- Alias identitas: `identifier` → otomatis dipisah menjadi `nik` (16 digit) atau `email`.
- Email di-`trim` + `strtolower`.
- Validasi: `nik` nullable + `required_without:email` + regex 16 digit; `email` nullable + `required_without:nik` + format email; `password` wajib; `recaptcha_token` wajib string.

`LoginController::login()` kemudian:

1. **Verifikasi reCAPTCHA** ke Google (`RecaptchaService::verify`).
2. **Cek kredensial**: pasien login dengan NIK, dokter/staf dengan email (kombinasi salah → `422`); `Hash::check(password, user_password)` → `401` bila gagal.
3. **Cek status akun** `user_status === 'aktif'` → `403` bila non-aktif.
4. **Bila `otp_code` dikirim** (6 digit, dipakai aplikasi yang mengirim email sendiri seperti Flutter): OTP disimpan ke tabel `otp` lewat `Otp::issue()` dan response berisi `otp_session_id` + `email` tanpa JWT. Verifikasi lewat `POST /verify-otp` (`OtpController::verify`).
5. **Bila tidak ada `otp_code`**: terbitkan JWT (`JwtService::generateToken`) dan kembalikan `data.authorization.token` beserta profil user pada response `200`.

**Payload JWT** (HS256):

```json
{
  "iss": "KLINIKU",
  "sub": "USR-PAS-0001",
  "user_id": "USR-PAS-0001",
  "nik": "3372020912254658",
  "role": "pasien",
  "nama": "Yusuf Hidayat",
  "iat": 1790000000,
  "exp": 1790086400
}
```

TTL default **86400 detik (24 jam)**.

### 4.2 Request Terproteksi

```http
Authorization: Bearer <jwt>
```

`JwtAuthenticate` mendekode token (signature + `exp`), memuat `User` beserta relasi profil (`pasien.poli`, `dokter.poli`, `staf`), mengecek status akun, lalu `auth()->setUser($user)` dan `$request->setUserResolver(...)`. Setelah itu `role:*` mengecek peran.

> Catatan RBAC: Vue Router punya guard berbasis `localStorage` (`token`/`role`) di `frontend/src/router/router.js`, tetapi itu hanya UX. Otorisasi sebenarnya ada di server: semua request data ke API tetap `401/403` tanpa JWT yang valid.

### 4.3 Matriks Akses (ringkasan `routes/api.php`)

| Grup rute | Proteksi | Contoh endpoint |
| :--- | :--- | :--- |
| Publik | `throttle:api` (+ throttle khusus) | `/register`, `/check-nik`, `/polis`, `/recaptcha`, `/login`, `/forgot-password`, `/reset-password`, `/booking/dokter`, `/booking/cek-kuota`, `/display/tv`, `/antrean/live/{id}` |
| Semua role login | `jwt.auth` | `/me`, `/me/password`, `/logout`, `/booking/{id}/tiket` |
| Pasien | `jwt.auth` + `role:pasien` | `/booking`, `/booking/{id}/ubah-jadwal`, `/booking/{id}/batal`, `/antrean/saya`, `/pasien/riwayat-medis` |
| Dokter | `jwt.auth` + `role:dokter` | `/dokter/antrean-hari-ini`, `/dokter/rekam-medis`, `/dokter/antrean/{id}/layani` |
| Staf + Dokter | `jwt.auth` + `role:staf,dokter` | `/loket/antrean/{id}/layani` |
| Staf | `jwt.auth` + `role:staf` | `/loket/checkin-qr`, `/loket/pendaftaran-walkin`, `/loket/antrean/*`, `/admin/dokter`, `/admin/jadwal`, `/admin/laporan-kunjungan` |

### 4.4 Logout

JWT bersifat stateless: `POST /api/logout` hanya mengembalikan sukses, dan client menghapus token dari `localStorage`. Tidak ada blacklist/revocation server, jadi token tetap valid sampai `exp` bila disalin sebelumnya.

### 4.5 Lupa & Reset Password

`PasswordResetController`: `/forgot-password` (NIK + email + reCAPTCHA) langsung menerbitkan `reset_session_id` + `reset_token` (disimpan sebagai hash SHA-256 di cache, berlaku 10 menit), lalu `/reset-password` memvalidasi token tersebut. Bila `otp_code` dikirim, OTP disimpan di tabel `otp` dan diverifikasi lewat `/verify-otp` (purpose `password_reset`) sebelum `reset_token` diterbitkan. Rate limit: `throttle:forgot_password`.

### 4.6 Sisi Frontend (ringkasan)

`frontend/src/services/api.js` membuat axios dengan `baseURL = VITE_API_BASE_URL || http://localhost:8080/api` dan menambahkan `Authorization: Bearer <localStorage.token>` bila ada. Kunci `localStorage` yang dipakai: `token`, `role`, `kliniku_active_user`, `kliniku_patient_profile`.

---

## 5. Alur Bisnis Utama

### 5.1 Registrasi Pasien (`POST /api/register`)

`RegisterController::register()`:

1. Validasi `RegisterPatientRequest` (NIK 16 digit unik, email, password, data diri).
2. `parseNikDetails($nik)` menurunkan **jenis kelamin** (digit ke-7/8: hari > 40 → Perempuan) dan **tanggal lahir** dari NIK bila tidak diisi.
3. Normalisasi nomor WA (`62...` → `0...`).
4. Dalam `DB::transaction()`:
   - Lock baris user terakhir → generate `user_id` sekuensial `USR-PAS-XXXX`.
   - Lock baris pasien terakhir → generate `pasien_norm` `RM-YYYY-XXXX`.
   - Insert `user` (role `pasien`) + `pasien` (profil, poli, BPJS, golongan darah, alergi).
5. Password disimpan sebagai bcrypt hash.

### 5.2 Booking Online (`POST /api/booking`)

1. Wajib JWT role `pasien`.
2. Validasi `dokter_user_id` ada di tabel `dokter`, `tanggal` format `Y-m-d`.
3. `QuotaEngineService::isDateAllowed()` → hanya H+1 s/d H+7.
4. Cegah duplikasi: satu pasien hanya boleh punya satu antrean aktif per tanggal.
5. `DB::transaction()` (retry 3× saat deadlock):
   - `getDoctorQuotaStatus($dokter, $tanggal, true)` → **lock baris `jadwal` + lock rentang `antrean`** (anti-oversell), hitung `booked`, tolak `422` bila kuota penuh.
   - `allocateQueueNumber()` → nomor `UM-001`, `GER-001`, dst. per poli per tanggal dengan `lockForUpdate`.
   - Insert `antrean` status `menunggu_checkin`, generate QR token `KLN-QR-<32 hex>`.
6. Response menyertakan `email_notification` (`to`, `subject`, `html`) hasil `BookingConfirmedMail::payload()`; pengiriman email dilakukan klien (Flutter).

`POST /api/booking/cek-kuota` (publik) hanyalah pengecekan awal — keputusan final ada di transaksi booking.

### 5.3 Walk-in di Loket (`POST /api/loket/pendaftaran-walkin`)

Wajib JWT role `staf`. Dalam satu transaksi: cek kuota (lock yang sama) → buat `user` + `pasien` baru bila NIK belum ada (atau pakai `pasien_user_id` lama) → alokasi nomor antrean → insert `antrean` status `menunggu` (langsung check-in) → kembalikan data tiket printer termal.

### 5.4 Pemeriksaan Dokter & Rekam Medis

1. `GET /api/dokter/antrean-hari-ini` → daftar antrean dokter yang login.
2. `POST /api/dokter/antrean/{id}/layani` → status `sedang_diperiksa` (dokter hanya boleh melayani antreannya sendiri).
3. `POST /api/dokter/rekam-medis` (`DokterPoliController::simpanPemeriksaan`) → dalam transaksi menyimpan `RekamMedis` dan menyelesaikan antrean.
4. Field teks rekam medis (`keluhan`, `diagnosa`, `tanda_vital`, `tindakan`, `resep_obat`, `catatan_dokter`) dienkripsi otomatis oleh cast Eloquent `encrypted` → **AES-256-CBC memakai `APP_KEY`**. Ganti `APP_KEY` = data lama tidak bisa didekripsi.

### 5.5 Antrean Live & TV Display (publik)

`QueueTrackerController`: `/display/tv`, `/antrean/live/{id}`, `/antrean/poli/{poli_id}/hari-ini`, serta `/antrean/saya` (pasien). Dipakai layar TV ruang tunggu dan halaman tracker pasien.

### 5.6 Admin Loket (role `staf`)

- `AdminDokterController`: buat akun dokter baru (NIP, poli, SIP; user id `USR-DOC-XXX`).
- `AdminJadwalController`: CRUD jadwal per dokter/hari, kuota, status `aktif|cuti|tutup`, keterangan cuti; `GET` juga menghitung `kuota_terpakai`/`sisa_kuota`.
- `LaporanController`: rekap kunjungan + export CSV.

### 5.7 Panggilan Antrean Multi-Channel

`LoketController::panggil()` / `panggilUlang()`: ubah status `dipanggil`, increment `antrean_panggilan_ke`, hasilkan teks TTS untuk TV. Alur status:

```
menunggu_checkin ──checkin──> menunggu ──panggil──> dipanggil ──layani──> sedang_diperiksa ──simpan RM──> selesai
                                   └──lewati──> dilewati (bisa recall)
        (semua status dapat dibatalkan dari booking jika masih menunggu_checkin)
```

---

## 6. Model Data

### 6.1 Tabel Bisnis

| Tabel | PK | Relasi / isi penting |
| :--- | :--- | :--- |
| `user` | `user_id` (string, `USR-PAS-0001` / `USR-DOC-001` / `USR-ADM-001`) | Satu tabel untuk semua peran: `user_role` (`pasien|dokter|staf`), `user_nik` char(16) **unik**, `user_email` **unik** (nullable), `user_password` bcrypt, `user_status` (`aktif|...`). |
| `pasien` | `pasien_user_id` → `user.user_id` | Profil pasien 1:1: `pasien_norm` (`RM-YYYY-XXXX`), jenis kelamin, tanggal lahir, alamat, BPJS, gol darah, alergi, `pasien_poli_id` → `poli`. |
| `dokter` | `dokter_user_id` → `user.user_id` | Profil dokter 1:1: `dokter_poli_id`, SIP, spesialisasi, NIP, `dokter_kuotaharian`. |
| `staf` | `staf_user_id` → `user.user_id` | Profil admin loket 1:1. |
| `poli` | `poli_id` | Poliklinik (1–5) + prefix antrean (`UM`, `GER`, `KIA`, `GIG`, `KND`). |
| `jadwal` | `jadwal_id` | Jadwal per dokter + `jadwal_hari` (1=Senin … 7=Minggu), jam mulai/selesai, `jadwal_kuota`, `jadwal_status` (`aktif|cuti|tutup`), keterangan cuti. |
| `antrean` | `antrean_id` (bigint) | Tiket antrean: FK ke `pasien`, `dokter`, `poli`, `jadwal`; `antrean_tanggal` (DATE), `antrean_nomor` (`UM-001`), `antrean_angka`, `antrean_jenis` (`online|walkin`), `antrean_status`, `antrean_qr_code` unik, timestamp checkin/panggil/selesai. Unik: (`antrean_poli_id`, `antrean_tanggal`, `antrean_angka`). |
| `rekam_medis` | `rekam_medis_id` | FK ke antrean, pasien, dokter, poli; kolom teks terenkripsi AES-256. |
| `otp` | `otp_id` | OTP yang dibuat klien (Flutter) untuk login/reset: `otp_session_id`, `otp_user_id` → `user`, `otp_email`, `otp_code`, `otp_purpose` (`login|password_reset`), `otp_expires_at`, `otp_attempts`, `otp_used_at`. |

### 6.2 Tabel Framework

| Tabel | Fungsi di KLINIKU |
| :--- | :--- |
| `cache`, `cache_locks` | Sesi reset password, counter rate limiter (`CACHE_STORE=database`). |
| `sessions` | Session cookie web (`SESSION_DRIVER=database`); API tidak memakainya karena JWT. |
| `jobs`, `job_batches`, `failed_jobs` | Konfigurasi queue `database`; saat ini tidak ada job yang dijalankan (email dikirim klien). |
| `migrations` | Riwayat migrasi. |

### 6.3 Relasi Ringkas

```text
poli 1 ─── N dokter / pasien / jadwal / antrean
user 1 ──1 pasien   (pasien_user_id)
user 1 ──1 dokter   (dokter_user_id)
user 1 ──1 staf     (staf_user_id)
dokter 1 ─N jadwal, antrean
pasien 1 ─N antrean, rekam_medis
antrean 1 ─1 rekam_medis (per kunjungan)
```

---

## 7. Referensi Environment Variables (`.env`)

Cara kerja: `.env` → dibaca oleh `config/*.php` lewat `env()` → tersedia sebagai `config('...')` di kode. **Jangan memanggil `env()` langsung di luar config** (nilainya `null` saat `php artisan config:cache`). `.env` tidak di-commit (hanya `.env.example`).

### 7.1 Aplikasi & Runtime

| Variabel | Contoh | Dibaca oleh | Kegunaan |
| :--- | :--- | :--- | :--- |
| `APP_NAME` | `KLINIKU` | `config/app.php` → `app.name` | Nama aplikasi; fallback nama pengirim email, prefix cookie session & cache. |
| `APP_ENV` | `local` / `production` | `app.env` | Mengubah perilaku: `local`/`testing` mengaktifkan bypass reCAPTCHA token uji dan fallback saat SMTP gagal; `production` menegakkan semuanya secara ketat. |
| `APP_KEY` | `base64:...` | `app.key` → Encrypter | Kunci AES untuk cast `encrypted` (rekam medis), enkripsi session bila `SESSION_ENCRYPT=true`, signed cookie. **Jangan diubah setelah ada data terenkripsi.** |
| `APP_DEBUG` | `true`/`false` | `app.debug` | Detail exception. Beberapa controller menyertakan `error` di JSON 500 hanya saat debug true. Produksi wajib `false`. |
| `APP_URL` | `http://localhost:8080` / `https://domain` | `app.url` | Basis URL untuk `url()`, redirect, dan konteks mail. |
| `APP_LOCALE` / `APP_FALLBACK_LOCALE` / `APP_FAKER_LOCALE` | `id` / `en` / `en_US` | `app.*` | Bahasa pesan framework, locale Carbon, data faker saat seeding. Pesan validasi kustom KLINIKU ditulis manual dalam Bahasa Indonesia. |
| `APP_MAINTENANCE_DRIVER` / `APP_MAINTENANCE_STORE` | `file` / `database` | `app.maintenance` | Mode maintenance (`php artisan down`). |
| `BCRYPT_ROUNDS` | `12` | Hashing bcrypt | Biaya hash password. Test memakai `4` agar cepat. |

### 7.2 Database

| Variabel | Contoh lokal | Dibaca oleh | Kegunaan |
| :--- | :--- | :--- | :--- |
| `DB_CONNECTION` | `mysql` | `config/database.php` → `database.default` | Driver: `mysql`, `sqlite` (test), `pgsql`, `sqlsrv`. |
| `DB_HOST` | `db` (Docker) / `sqlXXX.infinityfree.com` | `database.connections.mysql.host` | Host server database. |
| `DB_PORT` | `3306` | ...`port` | Port MySQL. |
| `DB_DATABASE` | `kliniku` / `if0_xxx_kliniku` | ...`database` | Nama database. |
| `DB_USERNAME` | `kliniku` / `if0_xxx` | ...`username` | User database. |
| `DB_PASSWORD` | `secret` / password panel | ...`password` | Password database. |
| `DB_CHARSET` / `DB_COLLATION` | `utf8mb4` / `utf8mb4_unicode_ci` | ... | Encoding koneksi. |
| `MYSQL_ATTR_SSL_CA` | (kosong) / `/var/www/html/database/certs/tidb-ca.pem` | `database.connections.mysql.options` | Path CA certificate untuk koneksi TLS ke MySQL/TiDB (wajib di TiDB Cloud). |

### 7.3 Session, Cache, Queue, Filesystem

| Variabel | Contoh | Dibaca oleh | Kegunaan |
| :--- | :--- | :--- | :--- |
| `SESSION_DRIVER` | `database` | `config/session.php` | Penyimpanan session web (`sessions` table). API memakai JWT, bukan session. |
| `SESSION_LIFETIME` | `120` | `session.lifetime` | Umur session (menit). |
| `SESSION_ENCRYPT` | `false` | `session.encrypt` | Enkripsi payload session (butuh `APP_KEY`). |
| `SESSION_PATH` / `SESSION_DOMAIN` | `/` / `null` | `session.path`, `session.domain` | Atribut cookie session. |
| `CACHE_STORE` | `database` | `config/cache.php` → `cache.default` | **Penting**: dipakai untuk sesi reset password, counter rate limiting, dan lock kuota (`cache` table). `array` dipakai saat test. |
| `CACHE_PREFIX` | (kosong) | `cache.prefix` | Prefix key cache (default slug `APP_NAME`). |
| `QUEUE_CONNECTION` | `database` | `config/queue.php` | Driver queue (`jobs` table). Tidak ada job yang dijalankan saat ini, jadi worker belum diperlukan. |
| `BROADCAST_CONNECTION` | `log` | `config/broadcasting` (default) | Tidak dipakai (tidak ada event broadcast). |
| `FILESYSTEM_DISK` | `local` | `config/filesystems.php` | Disk default `storage/app` (mis. file privat). |

### 7.4 Email / SMTP

| Variabel | Contoh | Dibaca oleh | Kegunaan |
| :--- | :--- | :--- | :--- |
| `MAIL_MAILER` | `smtp` | `config/mail.php` → `mail.default` | Driver pengiriman: `smtp`, `log`, `array` (test). |
| `MAIL_SCHEME` | `null` | `mail.mailers.smtp.scheme` | Skema opsional (`smtps` bila perlu). |
| `MAIL_HOST` | `smtp.gmail.com` | ...`host` | Server SMTP Gmail. |
| `MAIL_PORT` | `587` | ...`port` | Port submission SMTP. |
| `MAIL_USERNAME` | `...@student.uns.ac.id` | ...`username` | Akun Gmail pengirim. |
| `MAIL_PASSWORD` | App Password | ...`password` | App Password Gmail (bukan password akun). |
| `MAIL_ENCRYPTION` | `tls` | ...`encryption` | Enkripsi transport (STARTTLS di 587). |
| `MAIL_FROM_ADDRESS` / `MAIL_FROM_NAME` | `...@student.uns.ac.id` / `KLINIKU` | `mail.from` | Identitas pengirim email. |

Tidak ada pengiriman email dari backend saat ini; `BookingConfirmedMail` hanya merender HTML untuk dikirim klien. Variabel ini tersisa sebagai konfigurasi framework.

### 7.5 reCAPTCHA & JWT

| Variabel | Contoh | Dibaca oleh | Kegunaan |
| :--- | :--- | :--- | :--- |
| `RECAPTCHA_SITE_KEY` | `6Lf...` | `services.recaptcha.site_key` | Site key publik untuk widget "Saya bukan robot" di frontend. |
| `RECAPTCHA_SECRET_KEY` | `6Lf...` | `services.recaptcha.secret_key` → `RecaptchaService` | Secret server-side untuk `POST https://www.google.com/recaptcha/api/siteverify`. |
| `JWT_SECRET` | string acak | `services.jwt.secret` | Kunci tanda tangan HS256. Jika kosong → fallback ke `APP_KEY`; jika keduanya kosong → fallback hardcoded di `JwtService`. |
| `JWT_TTL` | `86400` | `services.jwt.ttl` | Umur token JWT (detik) = 24 jam. |

### 7.6 Logging & Lain-lain

| Variabel | Contoh | Dibaca oleh | Kegunaan |
| :--- | :--- | :--- | :--- |
| `LOG_CHANNEL` / `LOG_STACK` / `LOG_LEVEL` | `stack` / `single` / `debug` | `config/logging.php` | Tujuan & level log (`storage/logs/laravel.log`). Produksi disarankan `error`. |
| `LOG_DEPRECATIONS_CHANNEL` | `null` | `logging.deprecations` | Kanal khusus deprecation. |
| `MEMCACHED_HOST` | `127.0.0.1` | `cache.memcached` | Hanya jika `CACHE_STORE=memcached` (tidak dipakai). |
| `REDIS_CLIENT` / `REDIS_HOST` / `REDIS_PASSWORD` / `REDIS_PORT` | `phpredis` / `127.0.0.1` / `null` / `6379` | `database.redis`, `cache` | Hanya jika memakai Redis (tidak dipakai). |
| `AWS_ACCESS_KEY_ID` / `AWS_SECRET_ACCESS_KEY` / `AWS_DEFAULT_REGION` / `AWS_BUCKET` / `AWS_USE_PATH_STYLE_ENDPOINT` | kosong | `config/filesystems.php`, `queue`, `cache` | Hanya untuk S3/DynamoDB/SQS (tidak dipakai). |
| `VITE_APP_NAME` | `${APP_NAME}` | Build Vite frontend | Judul aplikasi pada build frontend; tidak dibaca PHP. |

---

## 8. Perbedaan Konfigurasi per Environment

### 8.1 Lokal (Docker Compose, `backend/docker-compose.yml`)

| Sumber | Nilai yang menimpa `.env` | Efek |
| :--- | :--- | :--- |
| `environment` service `app` | `TZ=Asia/Jakarta`, `APP_URL=http://localhost:8080`, `ASSET_URL=http://localhost:8080`, `APP_TIMEZONE=Asia/Jakarta` | Zona waktu & URL lokal; API diakses di `http://localhost:8080/api`. |
| | `LARAVEL_AUTO_MIGRATION=0` | Migrasi tidak dijalankan otomatis saat container start. |
| | `DB_CONNECTION=mysql`, `DB_HOST=db`, `DB_PORT=3306`, `DB_DATABASE=kliniku`, `DB_USERNAME=kliniku`, `DB_PASSWORD=secret` | Koneksi ke service MySQL `db`. |
| Service `db` | `MYSQL_ROOT_PASSWORD=rootsecret`, `MYSQL_DATABASE=kliniku`, `MYSQL_USER=kliniku`, `MYSQL_PASSWORD=secret` | Kredensial container MySQL 8.4.11. |
| Port | `8080:80` (app), `3306:3306` (db) | Akses dari host. |

### 8.2 Testing (`backend/phpunit.xml`)

Override khusus test: `APP_ENV=testing`, `DB_CONNECTION=sqlite` + `DB_DATABASE=:memory:`, `MAIL_MAILER=array`, `CACHE_STORE=array`, `QUEUE_CONNECTION=sync`, `SESSION_DRIVER=array`, `BCRYPT_ROUNDS=4`. Karena SQLite, `lockForUpdate()` menjadi no-op saat test (pengujian concurrency tidak bisa dilakukan di suite ini).

### 8.3 Produksi (InfinityFree)

Contoh lengkap ada di [DEPLOYMENT_INFINITYFREE.md](../DEPLOYMENT_INFINITYFREE.md) §3.6. Poin penting:

- `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://<domain>`.
- `DB_*` mengarah ke database InfinityFree (`sqlXXX.infinityfree.com`).
- `MAIL_*` tidak lagi dipakai backend; email e-tiket dikirim klien (Flutter) memakai SMTP-nya sendiri.
- `RECAPTCHA_*` dan `JWT_SECRET` wajib disesuaikan/rotasi.
- `APP_KEY` harus sama dengan data terenkripsi yang di-import, atau data rekam medis lama tidak terbaca.

### 8.4 Higiene Rahasia

`.env` tidak di-commit, tetapi `.env.example` saat ini memuat nilai nyata untuk `MAIL_PASSWORD`, `RECAPTCHA_SECRET_KEY`, `RECAPTCHA_SITE_KEY`, dan `JWT_SECRET`. Untuk produksi, rotasi nilai-nilai tersebut (App Password Gmail baru, key reCAPTCHA baru, `JWT_SECRET` acak baru) dan jangan taruh rahasia asli di `.env.example`.

---

## 9. Ringkasan Lapisan Keamanan

1. **Password**: bcrypt (`Hash::make` / `Hash::check`, `BCRYPT_ROUNDS`), kolom `user_password` di-`$hidden`.
2. **reCAPTCHA**: verifikasi server-side ke Google sebelum login/reset; bypass hanya di `local`/`testing` untuk token uji tertentu.
3. **JWT**: HS256, TTL 24 jam, diterbitkan setelah kredensial valid dan diverifikasi signature + `exp` di setiap request terproteksi.
4. **RBAC**: middleware `role:*` per grup rute (`pasien`, `dokter`, `staf`).
5. **Rate limiting**: 3 limiter (global API 60/menit; login 5/menit; forgot password 5/menit).
6. **SQL injection**: Eloquent/query builder dengan prepared statements (tidak ada raw input SQL).
7. **Enkripsi data medis**: cast `encrypted` AES-256 (APP_KEY) untuk kolom rekam medis.
8. **Proteksi berkas**: `.htaccess` memblokir akses HTTP ke `.env`, `storage/`, `vendor/`, `app/`, dsb.
9. **Transaksi & locking**: user/RM/antrean/kuota memakai `DB::transaction()` + `lockForUpdate()` untuk mencegah race condition dan oversell kuota.

Catatan: token JWT disimpan di `localStorage` frontend, sehingga rentan bila ada XSS; pertimbangkan cookie `HttpOnly` bila ingin memperketat.

---

## 10. Perintah Operasional Berguna

```bash
# Dari backend/ (host) - semua dijalankan di container app
docker compose exec app php artisan migrate            # migrasi baru
docker compose exec app php artisan migrate:fresh --seed
docker compose exec app php artisan test               # 72 test, 726 assertion
docker compose exec app php artisan route:list         # daftar rute + middleware
docker compose exec app php artisan tinker             # REPL
docker compose exec db mysql -ukliniku -psecret kliniku # shell MySQL
```

Di InfinityFree tidak ada CLI/SSH: migrasi dijalankan lewat import SQL di phpMyAdmin, dan konfigurasi diubah melalui `.env` + FTP.
