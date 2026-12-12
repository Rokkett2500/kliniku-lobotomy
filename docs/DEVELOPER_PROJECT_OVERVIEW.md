# KLINIKU v1.0 — Dokumentasi Arsitektur & Penjelasan Proyek (Perspektif Developer)

Dokumen ini menjelaskan arsitektur teknis, struktur direktori, fungsi setiap file, skema basis data, alur kerja (*end-to-end data flow*), mekanisme keamanan, serta pengujian sistem **KLINIKU v1.0** (*Sistem Antrean & Layanan Poliklinik Terpadu*) dari perspektif *Software Engineer / Developer*.

---

## 1. Gambaran Umum Proyek & Stack Teknologi

**KLINIKU** adalah aplikasi web layanan poliklinik rawat jalan yang dikembangkan berdasarkan Dokumen Perancangan Perangkat Lunak (DPPL) Kelompok 5 D3 Teknik Informatika SV UNS. Repositori ini menggunakan arsitektur **Decoupled Client-Server (Monorepo)** yang memisahkan aplikasi menjadi dua lapisan utama:

1. **`backend/` — RESTful JSON API Server**
   - **Framework**: Laravel 13 (`laravel/framework: ^13.42`) dengan PHP 8.4.
   - **Container Runtime**: Docker (`shinsenter/laravel:php8.4-nginx` di port `8080:80`).
   - **Basis Data Relasional**: MySQL 8.4.11 (`mysql:8.4.11` di container `kliniku-db`, port `3306:3306`).
   - **Autentikasi & Otorisasi**: Stateless JWT (`firebase/php-jwt: ^7.2`, HS256, TTL 24 jam) + RBAC Middleware (`pasien`, `dokter`, `staf`).
   - **Keamanan & Proteksi**: Password hashing `bcrypt` (`BCRYPT_ROUNDS=12`), Google reCAPTCHA v2 (`siteverify`), Enkripsi Simetris **AES-256-CBC** pada Rekam Medis (mandat UU PDP No. 27/2022), Rate Limiting (`throttle:*`), dan Prepared Statements via Eloquent ORM/PDO.
   - **Saluran Notifikasi**: Notifikasi e-Tiket booking dan pemanggilan antrean menggunakan **SMTP Email** (menggantikan WhatsApp).

2. **`frontend/` — Single Page Application (SPA)**
   - **Framework**: Vue 3 (`^3.5.42`) menggunakan Composition API (`<script setup>`).
   - **Build Tool & Styling**: Vite (`^8.2.2`) + Tailwind CSS v4 (`@tailwindcss/vite: ^4.3.5`).
   - **Routing & HTTP Client**: Vue Router (`^5.5.1`) & Axios (`^1.21.1`) dengan Request Interceptor untuk penyisipan otomatis header `Authorization: Bearer <token>`.
   - **QR Code & Kamera Scanner**: `qrcode` (`QRCode.toDataURL` / `QRCode.toCanvas`) untuk membuat QR e-tiket & PDF yang *scannable*, serta `html5-qrcode` untuk memindai QR melalui kamera perangkat atau unggah gambar di loket admin.
   - **Target Base URL API**: `VITE_API_BASE_URL || 'http://localhost:8080/api'`.

---

## 2. Arsitektur Request Flow & Siklus Hidup Data

```mermaid
flowchart LR
    FE["Frontend Vue 3 SPA\n(Axios Client)"] -->|HTTP/JSON + Bearer JWT| NGINX["Nginx + PHP 8.4\n(Container: kliniku:8080)"]
    NGINX --> BOOT["bootstrap/app.php\n(Routing + Alias Middleware)"]
    BOOT --> THROTTLE["Rate Limiter\n(AppServiceProvider)"]
    THROTTLE --> AUTH["Middleware jwt.auth\n(JwtAuthenticate)"]
    AUTH --> RBAC["Middleware role:...\n(CheckRole)"]
    RBAC --> REQ["FormRequest Validation\n(LoginRequest / RegisterPatientRequest)"]
    REQ --> CTRL["API Controllers\n(11 Controllers)"]
    CTRL --> SVC["Services\n(JwtService, RecaptchaService, QuotaEngineService)"]
    CTRL --> MAIL["Mailables + Blade\n(SMTP smtp.gmail.com:587)"]
    CTRL --> MODEL["Eloquent Models\n(AES-256 Encrypted Casts)"]
    MODEL -->|PDO Prepared Statements| MYSQL[("MySQL 8.4\n(Container: kliniku-db)")]
```

### Siklus Eksekusi Request Backend
1. **Entry & Exception Rendering (`backend/bootstrap/app.php`)**:
   - Seluruh route `/api/*` otomatis merender exception sebagai JSON (`shouldRenderJsonWhen`), mendaftarkan alias middleware `jwt.auth` dan `role`.
2. **Dual Prefix Routing (`backend/routes/api.php`)**:
   - Seluruh endpoint aktif didaftarkan lewat closure `$registerApiRoutes` agar tersedia identik di `/api/v1/...` maupun `/api/...`.
3. **Throttling (`backend/app/Providers/AppServiceProvider.php`)**:
   - `api`: 60 req/menit (per `user_id` atau IP).
   - `login`: 5 percobaan/menit (per `identifier`/`email`/`nik` + IP).
   - `forgot_password`: 5 percobaan/menit (per `nik`/`email`/`reset_session_id` + IP).
4. **Stateless Auth & Role Guard**:
   - `JwtAuthenticate` mengekstrak `Bearer` token, mendekode payload HS256 lewat `JwtService`, memuat relasi profil (`pasien.poli`, `dokter.poli`, `staf`), memeriksa `user_status === 'aktif'`, dan mengikat `$user` ke request.
   - `CheckRole` mengecek apakah `$user->user_role` termasuk dalam daftar peran yang diizinkan (`pasien`, `dokter`, `staf`).
5. **Transaksi & Konsistensi Data**:
   - Operasi kritis (pembuatan `user_id` sekuensial `USR-PAS-XXXX` / `USR-DOC-XXX`, penerbitan nomor RM `RM-YYYY-XXXX`, pengecekan kuota booking, alokasi nomor antrean `UM-001` oleh `QuotaEngineService`, dan penyimpanan `RekamMedis` sekaligus penyelesaian `Antrean`) dibungkus `DB::transaction()` dan `lockForUpdate()` untuk mencegah *race condition* (termasuk pencegahan *oversell* kuota dokter saat dua pasien memesan slot terakhir bersamaan).

---

## 3. Skema Basis Data Relasional (ERD)

Selain 3 tabel sistem bawaan Laravel (`users`, `cache`, `jobs`), domain KLINIKU menggunakan **8 tabel inti relasional** dengan integritas referensial ketat (*Foreign Keys*, *Composite Unique Keys*, dan *Check Constraints* MySQL 8.4):

```mermaid
erDiagram
    poli ||--o{ dokter : "memiliki"
    poli ||--o{ pasien : "poli rujukan"
    poli ||--o{ antrean : "tujuan"
    poli ||--o{ rekam_medis : "lokasi"
    user ||--o| pasien : "1:1 (USR-PAS-XXXX)"
    user ||--o| dokter : "1:1 (USR-DOC-XXX)"
    user ||--o| staf : "1:1 (USR-ADM-XXX)"
    dokter ||--o{ jadwal : "praktik mingguan"
    dokter ||--o{ antrean : "memeriksa"
    pasien ||--o{ antrean : "mendaftar"
    jadwal ||--o{ antrean : "slot jadwal"
    antrean ||--o| rekam_medis : "menghasilkan"
    pasien ||--o{ rekam_medis : "riwayat"
    dokter ||--o{ rekam_medis : "mencatat"
```

| Tabel | Primary Key | Deskripsi & Kolom Kunci |
| :--- | :--- | :--- |
| **`poli`** | `poli_id` | Master poliklinik (`Poli Umum`, `Poli Umum & Geriatri (Lansia)`, `Poli KIA / Anak`, `Poli Gigi & Mulut`, `Poli Kandungan & Kebidanan`). |
| **`user`** | `user_id` (`varchar(20)`) | Entitas induk autentikasi untuk semua aktor (`user_role`: `pasien`/`dokter`/`staf`, `user_nik` 16-digit unik, `user_email` unik, `user_password` hash bcrypt, `user_status`). Memiliki composite unique `(user_id, user_role)` untuk menegakkan *polymorphic integrity*. |
| **`pasien`** | `pasien_user_id` | Profil medis dasar pasien (`pasien_norm` unik `RM-YYYY-XXXX`, `pasien_jeniskelamin`, `pasien_tgllahir`, `pasien_alamat`, `pasien_nobpjs`, `pasien_goldarah`, `pasien_alergiobat`, `pasien_poli_id`). Dilindungi constraint `ck_pasien_role CHECK (pasien_role = 'pasien')`. |
| **`dokter`** | `dokter_user_id` | Profil dokter (`dokter_nip` unik nullable, `dokter_spesialisasi`, `dokter_sip` unik, `dokter_kuotaharian` default 25, `dokter_poli_id`). Dilindungi `ck_dokter_role`. |
| **`staf`** | `staf_user_id` | Profil admin loket (`staf_jabatan`, `staf_shiftnama`, `staf_shiftmulai`, `staf_shiftselesai`). Dilindungi `ck_staf_role`. |
| **`jadwal`** | `jadwal_id` | Jadwal praktik mingguan dokter (`jadwal_hari` 1=Senin..7=Minggu, `jadwal_jammulai`, `jadwal_jamselesai`, `jadwal_kuota` default 25, `jadwal_status`: `aktif`/`cuti`/`tutup`, `jadwal_keterangan_cuti`). |
| **`antrean`** | `antrean_id` | Tiket & antrean kunjungan (`antrean_nomor` e.g. `UM-001`, `antrean_angka`, `antrean_tanggal`, `antrean_jenis`: `online`/`walkin`, `antrean_status`: `menunggu_checkin`, `menunggu`, `dipanggil`, `sedang_diperiksa`, `selesai`, `dilewati`, `batal`, `antrean_qr_code` `KLN-QR-...`, timestamp check-in/panggil/selesai, `antrean_panggilan_ke`, `antrean_catatan`). |
| **`rekam_medis`** | `rekam_medis_id` | Catatan medis elektronik (EMR). Kolom `rekam_medis_keluhan`, `rekam_medis_diagnosa`, `rekam_medis_tanda_vital`, `rekam_medis_tindakan`, `rekam_medis_resep_obat`, dan `rekam_medis_catatan_dokter` disimpan dalam **ciphertext AES-256-CBC** di database. |

---

## 4. Inventaris Lengkap File Proyek & Fungsinya

### 4.1 Direktori Root & Dokumentasi Proyek
| Path File | Fungsi |
| :--- | :--- |
| `README.md` | Panduan singkat *setup* repositori dan menjalankan backend Docker (`docker compose up -d`). |
| `.gitignore` | Mengabaikan `.env`, `deploy.zip`, `*.pdf`, dsb. |
| `DOKUMEN SEMENTARA DEVELOPER FIKS.pdf` | Dokumen spesifikasi DPPL acuan 9 User Story KLINIKU (diabaikan git via `*.pdf`). |
| `unzip.php` | Skrip helper ekstraksi zip saat deployment shared hosting. |
| `backend/docs/API_DOCUMENTATION.md` | Spesifikasi resmi seluruh 52 endpoint REST API (payload, response JSON, status code, alur FE). |
| `backend/docs/DEPLOYMENT_INFINITYFREE.md` | Panduan deployment paket backend ke shared hosting. |
| `backend/docs/security/*.md` | 5 dokumen analisis keamanan (`01_PASSWORD_SECURITY.md` s/d `05_RATE_LIMITING.md`). |
| `frontend/API_MAP.md` | Peta pemakaian endpoint backend di setiap halaman Vue. |

### 4.2 Backend (`backend/`)

#### A. Infrastruktur, Konfigurasi & Bootstrap
| Path File | Fungsi |
| :--- | :--- |
| `backend/docker-compose.yml` | Orkestrasi 2 container: `app` (`shinsenter/laravel:php8.4-nginx` -> `kliniku`) dan `db` (`mysql:8.4.11` -> `kliniku-db` dengan volume persisten `db-data`). |
| `backend/.env.example` / `backend/.env` | Konfigurasi environment: `BCRYPT_ROUNDS=12`, koneksi MySQL `db:3306`, SMTP Gmail (`lintarkertapati@student.uns.ac.id`), kunci `RECAPTCHA_SITE_KEY`/`SECRET_KEY`, `JWT_SECRET`, `JWT_TTL=86400`. |
| `backend/composer.json` | Dependensi PHP/Laravel 13 (`firebase/php-jwt`, PHPUnit 12, Pint, Pail). |
| `backend/bootstrap/app.php` | Pendaftaran routing (`web.php`, `api.php`), alias middleware (`jwt.auth`, `role`), dan penangan exception JSON untuk prefix `api/*`. |
| `backend/config/services.php` | Menyediakan `config('services.recaptcha.*')` dan `config('services.jwt.*')`. |
| `backend/phpunit.xml` | Konfigurasi isolasi lingkungan uji (`sqlite :memory:`, `BCRYPT_ROUNDS=4`, `MAIL_MAILER=array`, `CACHE_STORE=array`). Catatan: beberapa test feature tetap terhubung ke container MySQL jika DB test dikonfigurasi atau override di runtime Docker. |
| `backend/app/Providers/AppServiceProvider.php` | Mendefinisikan 3 `RateLimiter` (`api`, `login`, `forgot_password`) berbasis IP/kredensial. |
| `backend/routes/api.php` | Mendefinisikan seluruh 52 route API dalam closure `$registerApiRoutes` dan me-mount ke prefix `v1` dan root `/api`. |

#### B. Database Migrations (`backend/database/migrations/`)
| Path File | Fungsi |
| :--- | :--- |
| `2026_11_21_000001_create_poli_table.php` | Membuat tabel master `poli`. |
| `2026_11_21_000002_create_user_table.php` | Membuat tabel induk `user` dengan `uq_user_nik`, `uq_user_email`, dan `uq_user_idrole`. |
| `2026_11_21_000003_create_dokter_table.php` | Membuat tabel `dokter` dengan foreign key komposit ke `user` & `poli`, serta check constraint `ck_dokter_role`. |
| `2026_11_21_000004_create_staf_table.php` | Membuat tabel `staf` untuk admin loket beserta jam shift. |
| `2026_11_21_000005_create_pasien_table.php` | Membuat tabel `pasien` dengan `pasien_norm` & `pasien_nobpjs` unik. |
| `2026_11_21_000006_create_jadwal_table.php` | Membuat tabel `jadwal` praktik mingguan beserta check constraint hari (1-7) & jam selesai > mulai. |
| `2026_11_24_000001_update_jadwal_add_kuota_and_status.php` | Menambahkan kolom `jadwal_kuota` (default 25) dan `jadwal_status` (`aktif`, `cuti`, `tutup`). |
| `2026_11_24_000002_create_antrean_table.php` | Membuat tabel `antrean` beserta index komposit `(poli_id, tanggal, status)` dan unique queue number `(poli_id, tanggal, angka)`. |
| `2026_11_24_000003_create_rekam_medis_table.php` | Membuat tabel `rekam_medis` dengan kolom teks terenkripsi AES-256. |
| `2026_11_29_000001_add_nip_cuti_and_catatan_dokter.php` | Menambahkan `dokter_nip` di `dokter`, `jadwal_keterangan_cuti` di `jadwal`, dan `rekam_medis_catatan_dokter` di `rekam_medis`. |

#### C. Database Seeders (`backend/database/seeders/`)
| Path File | Fungsi |
| :--- | :--- |
| `DatabaseSeeder.php` | Menjalankan urutan seeder: `PoliSeeder` -> `DokterSeeder` -> `StafSeeder` -> `PasienSeeder`. |
| `PoliSeeder.php` | Mengisi 5 poliklinik default menggunakan `insertOrIgnore`. |
| `DokterSeeder.php` | Mengisi 5 akun dokter (`USR-DOC-001` s/d `USR-DOC-005`, password `Dokter123!`) beserta jadwal Senin-Jumat. Termasuk akun uji `sitinurhaliza4523@gmail.com` (`USR-DOC-002`) dan `ratnakartika134@gmail.com` (`USR-DOC-004`). |
| `StafSeeder.php` | Mengisi 2 akun admin loket (`USR-ADM-001`, `USR-ADM-002`, password `Admin123!`), termasuk `rinawijayanti771@gmail.com` (`USR-ADM-001`). |
| `PasienSeeder.php` | Mengisi 100 data pasien awal (`USR-PAS-0001` `Yusuf Hidayat` dengan NIK `3372020912254658` dan email `lintarkertapati@student.uns.ac.id`, password `Pasien123!`, serta 99 pasien dummy lain). |

#### D. Eloquent Models (`backend/app/Models/`)
| Path File | Fungsi |
| :--- | :--- |
| `User.php` | Model `Authenticatable` tabel `user`, menyembunyikan `user_password` (`$hidden`), relasi `hasOne` ke `Pasien`, `Dokter`, dan `Staf`, custom timestamp `user_createdat` & `user_updatedat`. |
| `Pasien.php` | Model tabel `pasien` (PK string `pasien_user_id`), relasi `belongsTo` `User` & `Poli`. |
| `Dokter.php` | Model tabel `dokter` (PK string `dokter_user_id`), menyimpan `dokter_nip`, `dokter_sip`, `dokter_kuotaharian`, relasi `hasMany` ke `Jadwal`. |
| `Staf.php` | Model tabel `staf` (PK string `staf_user_id`). |
| `Poli.php` | Model tabel `poli`, relasi `hasMany` ke `Dokter` dan `Pasien`. |
| `Jadwal.php` | Model tabel `jadwal`, cast integer pada `jadwal_kuota` & `jadwal_hari`, menyimpan `jadwal_status` & `jadwal_keterangan_cuti`. |
| `Antrean.php` | Model tabel `antrean`, cast tanggal/datetime/integer, relasi ke `Pasien`, `Dokter`, `Poli`, `Jadwal`, `RekamMedis`. |
| `RekamMedis.php` | Model tabel `rekam_medis`, mengimplementasikan cast `'encrypted'` (AES-256-CBC) otomatis pada seluruh 6 kolom klinis (`keluhan`, `diagnosa`, `tanda_vital`, `tindakan`, `resep_obat`, `catatan_dokter`). |

#### E. Middleware, Form Requests & Services
| Path File | Fungsi |
| :--- | :--- |
| `app/Http/Middleware/JwtAuthenticate.php` | Verifikasi Bearer JWT, memuat `$user`, menolak akun non-aktif (403) atau token tidak valid (401). |
| `app/Http/Middleware/CheckRole.php` | Middleware variadic `role:role1,role2` untuk pembatasan akses RBAC (403 Forbidden bila peran tidak cocok). |
| `app/Http/Requests/RegisterPatientRequest.php` | Validasi input registrasi pasien (16-digit NIK unik, email unik, nomor WA regex, BPJS 13 digit unik, golongan darah) dengan pesan error berbahasa Indonesia. |
| `app/Http/Requests/LoginRequest.php` | Normalisasi multi-alias reCAPTCHA & kredensial (`identifier` / `email` / `nik`), memvalidasi format 16-digit NIK atau email valid. |
| `app/Services/JwtService.php` | Encode & decode JWT HS256 menggunakan `firebase/php-jwt`. |
| `app/Services/RecaptchaService.php` | Mengirim verifikasi token ke `https://www.google.com/recaptcha/api/siteverify` (dengan bypass token khusus saat `local`/`testing`). |
| `app/Services/QuotaEngineService.php` | Mesin aturan bisnis booking: validasi rentang H-7 s/d Hari H, pengecekan status jadwal & sisa kuota dokter (dengan opsi *row lock* `lockForUpdate()` pada jadwal dan rentang antrean agar kuota tidak *oversell* saat request bersamaan), pembangkitan nomor antrean atomik per poli per tanggal (`UM-001`, `GER-001`, `KIA-001`, `GIG-001`, `KND-001`) dengan `lockForUpdate()`, dan pembangkitan token QR `KLN-QR-<32hex>`. |

#### F. API Controllers (`backend/app/Http/Controllers/Api/`)
| Controller | Scope User Story | Tanggung Jawab Utama |
| :--- | :--- | :--- |
| `RegisterController.php` | **US-01** | `register` (auto-ID `USR-PAS-XXXX`, auto-RM `RM-YYYY-XXXX`, auto-decode gender/tanggal lahir dari NIK `parseNikDetails`), `checkNik`, `getPoliList`. |
| `LoginController.php` | **US-01** | `login` (reCAPTCHA + wajib NIK untuk pasien / wajib Email untuk dokter & staf + langsung menerbitkan JWT), `me`, `updateProfile` (`PUT /me`), `changePassword` (`PUT /me/password`), `logout`. |
| `PasswordResetController.php` | **US-01** | `forgotPassword` (validasi 16 digit NIK + Email + reCAPTCHA + terbit `reset_token` SHA-256), `resetPassword` (validasi `reset_token` + update password bcrypt). |
| `BookingController.php` | **US-03** | `getDokterList`, `cekKuota`, `store` (booking online + cegah duplikasi hari sama + kirim `BookingConfirmedMail`), `getTiket`, `cancel`, `ubahJadwal` (`PUT /booking/{id}/ubah-jadwal` tanpa mengganti kode QR e-tiket). |
| `QueueTrackerController.php` | **US-02** | `antreanSaya` (`?tipe=aktif|riwayat|semua`), `liveTracking` (nomor sedang dilayani, sisa pasien di depan, estimasi tunggu 10 menit/pasien), `poliHariIni`, `tvDisplay` (status per poli, `nama_loket`, `teks_tts`, `panggilan_terbaru`, `daftar_antrean_berikutnya`). |
| `LoketController.php` | **US-04 & US-08** | `checkInQr` (validasi tanggal hari ini), `pendaftaranWalkin` (pasien lama via `pasien_user_id` atau pasien baru + langsung `menunggu`), `cariPasien` (cari by NIK tepat 16 digit atau keyword `q`), `panggil` & `panggilUlang` (increment `antrean_panggilan_ke` + `QueueCalledMail` via SMTP), `lewati`, `layani` (`staf` dan `dokter` pemilik antrean), `selesai`, `antreanHariIni`. |
| `DokterPoliController.php` | **US-05** | `antreanHariIni` (antrean milik dokter hari ini), `riwayatPasien` (rekam medis pasien terdekripsi AES-256), `simpanPemeriksaan` (simpan EMR terenkripsi termasuk `catatan_dokter` dan otomatis tandai antrean `selesai`). |
| `PatientMedicalRecordController.php` | **US-07** | `riwayatMedis` & `detailMedis` (hanya untuk pasien pemilik rekaman, dekripsi transparan AES-256). |
| `AdminDokterController.php` | **US-06** | `index` & `store` (`POST /admin/dokter` untuk membuat akun dokter baru `USR-DOC-XXX` beserta `dokter_nip`, `dokter_sip`, `poli_id` dan resolusi NIK otomatis bila dikosongkan). |
| `AdminJadwalController.php` | **US-06** | `index` (lengkap dengan `kuota_terpakai`, `sisa_kuota`, `tanggal_referensi`, `keterangan_cuti`), `store`, `update` (ubah kuota, status `aktif`/`cuti`/`tutup`, dan `keterangan_cuti`), `destroy` (ditolak bila masih ada antrean aktif). |
| `LaporanController.php` | **US-09** | `laporanKunjungan` (agregasi ringkasan, statistik per status/jenis/poli/tanggal, serta baris detail dengan `user_nik`, `usia`, `jenis_kelamin`) dan `exportCsv` (streamed CSV dengan UTF-8 BOM). |

#### G. Mailables, Email Views & Tests
| Path File | Fungsi |
| :--- | :--- |
| `app/Mail/BookingConfirmedMail.php` + `resources/views/emails/booking_confirmed.blade.php` | Template e-Tiket janji temu dengan nomor antrean & kode QR check-in. |
| `app/Mail/QueueCalledMail.php` + `resources/views/emails/queue_called.blade.php` | Template email panggilan giliran pasien (pengganti notifikasi WhatsApp). |
| `tests/Feature/*.php` | 9 suite uji fitur + 1 unit test (73 test cases, 751 assertions): `AuthLoginTest`, `PasswordResetTest`, `PatientRegistrationTest`, `SecurityFeaturesTest`, `BookingTest`, `QueueTrackerTest`, `LoketTest`, `DokterPoliAndRekamMedisTest`, `AdminJadwalAndLaporanTest`. |

### 4.3 Frontend (`frontend/`)
| Path File | Fungsi |
| :--- | :--- |
| `package.json`, `vite.config.js`, `index.html`, `src/assets/main.css` | Konfigurasi Vue 3 + Vite 8 + Tailwind CSS v4 dengan font `Plus Jakarta Sans`, library `qrcode` & `html5-qrcode`, serta tema `#FFF7FA` / `#6D314F`. |
| `src/services/api.js` | Instance Axios (`baseURL: VITE_API_BASE_URL \|\| 'http://localhost:8080/api'`) dengan interceptor Bearer token dan modul `authApi`, `publicApi`, `pasienApi`, `dokterApi`, `loketApi`, `adminApi`. |
| `src/router/router.js` & `src/router/index.js` | Definisi rute SPA untuk Auth (`/login`, `/register`, `/lupa-kata-sandi`, `/reset-kata-sandi`), Pasien (`/beranda`, `/booking`, `/riwayat`, `/profil`), Dokter (`/dokter`), Admin (`/admin`, `/admin/pendaftaran`, `/admin/jadwal`, `/admin/laporan`), dan TV (`/tv`). |
| `src/layouts/PatientLayout.vue`, `src/components/*`, `src/utils/*` | Layout responsif mobile-first pasien (`PatientHeader.vue`, `PatientBottomNav.vue`), `AdminLogoutModal.vue`, `QrCodeDisplay.vue` (generator QR nyata via `qrcode`), `ticketPdf.js` (e-Tiket PDF dengan QR scannable), dan `reportExport.js`. |
| `src/views/auth/*.vue` | `LoginView.vue` & `AdminDokterLoginView.vue` (widget reCAPTCHA v2), `RegisterView.vue` (auto-check NIK), serta alur lupa sandi (`ForgotPasswordView.vue`, `ResetPasswordView.vue`). |
| `src/views/pasien/*.vue` | `BerandaView.vue` (live tracker + modal QR tiket + reschedule), `BookingView.vue` (stepper booking H+1..H+7 + cek kuota + e-tiket QR & PDF), `RiwayatView.vue` (RME terdekripsi), `ProfilView.vue` (edit profil `PUT /me` & sandi `PUT /me/password`). |
| `src/views/dokter/DokterDashboardView.vue` | Antrean dokter poliklinik hari ini, lihat riwayat pasien, form pemeriksaan ICD-10 + tanda vital + tindakan + resep + catatan dokter. |
| `src/views/admin/*.vue` | `DashboardView.vue` (scanner kamera `html5-qrcode` + scan dari gambar + input manual check-in QR, panggil/recall/skip/layani), `PendaftaranView.vue` (walk-in + cek NIK), `JadwalKuotaView.vue` (jadwal, kuota, status cuti), `LaporanView.vue` (tabel kunjungan + cetak PDF + ekspor CSV). |
| `src/views/tv/TvDisplayView.vue` | Tampilan monitor TV ruang tunggu dengan polling `/display/tv`, Web Audio API ding-dong chime, dan Web Speech Synthesis (`id-ID`) untuk pengumuman suara otomatis. |

---

## 5. Cara Kerja Fitur Utama & Aturan Bisnis

1. **Autentikasi Role-Aware & Reset Sandi**:
   - Registrasi (`POST /register`) menerbitkan `USR-PAS-XXXX`, `RM-YYYY-XXXX`, dan mengekstrak tanggal lahir + jenis kelamin dari struktur NIK Indonesia (tanggal lahir wanita pada NIK ditambah +40).
   - Login (`POST /login`) memverifikasi reCAPTCHA v2 lalu memisahkan aturan autentikasi berdasarkan peran: **Pasien wajib memakai NIK (16 digit)**, sedangkan **Dokter dan Admin wajib memakai Email**. Password diverifikasi dengan bcrypt, lalu JWT (HS256, 24 jam) langsung diterbitkan.
   - Pemulihan Kata Sandi (`POST /forgot-password` $\rightarrow$ `/reset-password`): memvalidasi kecocokan 16 digit NIK + email + reCAPTCHA, menerbitkan `reset_token` (SHA-256, TTL 600 detik), lalu memperbarui hash password pengguna.
2. **Quota Engine & Reschedule Tanpa Ganti QR**:
   - Booking online (`POST /booking`) hanya mengizinkan tanggal antara **esok hari (H+1) hingga H+7** (`isDateAllowed`) pada hari dokter memiliki jadwal berstatus `aktif`, serta membatasi 1 pasien maksimal 1 antrean aktif pada tanggal yang sama.
   - Alokasi nomor antrean menggunakan baris terkunci (`lockForUpdate()`) per poliklinik & tanggal agar tidak pernah terjadi nomor ganda.
   - Reschedule (`PUT /booking/{id}/ubah-jadwal`) memperbarui tanggal/dokter/nomor antrean sambil tetap mempertahankan `antrean_id` dan `antrean_qr_code`.
3. **Alur Loket -> Dokter -> Rekam Medis AES-256**:
   - Tiket online berstatus `menunggu_checkin` di-scan di loket (`POST /loket/checkin-qr`) pada hari H -> status menjadi `menunggu` (pasien walk-in langsung berstatus `menunggu`).
   - Petugas memanggil pasien (`POST /loket/antrean/{id}/panggil`) -> status menjadi `dipanggil`, TV menampilkan nomor + memicu suara TTS, dan pasien menerima `QueueCalledMail` via SMTP.
   - Petugas atau Dokter memulai layanan (`layani`) -> status `sedang_diperiksa`.
   - Dokter menyimpan pemeriksaan (`POST /dokter/rekam-medis`) -> 6 field medis dienkripsi AES-256-CBC ke tabel `rekam_medis` dan status antrean otomatis berubah menjadi `selesai`.
