# Dokumentasi Lengkap API KLINIKU (Backend REST API)

Dokumentasi resmi antarmuka pemrograman aplikasi (API) untuk sistem backend **KLINIKU v1.0** berdasarkan Dokumen Perancangan Perangkat Lunak (DPPL) Kelompok 5 D3 Teknik Informatika SV UNS serta hasil integrasi dengan tim frontend.

Seluruh endpoint dirancang menggunakan arsitektur **RESTful JSON** dan tersedia secara identik baik pada prefix versi **`/api/v1/...`** maupun alias root **`/api/...`**.

Sistem backend ini mengimplementasikan seluruh 9 User Story utama (**US-01 s/d US-09**), standar keamanan berlapis (bcrypt, Google reCAPTCHA v2, JWT Bearer, enkripsi simetris **AES-256-CBC** pada rekam medis sesuai UU PDP No. 27/2022, prepared statements PDO/Eloquent, rate limiting, dan RBAC), serta notifikasi email e-tiket yang dikirim oleh aplikasi klien (Flutter) melalui SMTP, bukan oleh backend.

---

## Daftar Isi
1. [Informasi Umum & Konvensi API](#1-informasi-umum--konvensi-api)
   - [Base URL & Prefix Kompatibilitas](#base-url--prefix-kompatibilitas)
   - [Header Standar Request](#header-standar-request)
   - [Konvensi Format Response JSON](#konvensi-format-response-json)
   - [Standar HTTP Status Code](#standar-http-status-code)
   - [Role-Based Access Control (RBAC)](#role-based-access-control-rbac)
   - [Daftar Poliklinik & Prefix Nomor Antrean](#daftar-poliklinik--prefix-nomor-antrean)
2. [Matriks Endpoint Lengkap & Pemetaan User Story](#2-matriks-endpoint-lengkap--pemetaan-user-story)
3. [Katalog Endpoint Lengkap](#3-katalog-endpoint-lengkap)
   - [3.1 Autentikasi, Profil & Keamanan Akun (US-01)](#31-autentikasi-profil--keamanan-akun-us-01)
   - [3.2 Pemesanan Antrean Online, Reschedule & Quota Engine (US-03)](#32-pemesanan-antrean-online-reschedule--quota-engine-us-03)
   - [3.3 Live Queue Tracker & Monitor Display TV (US-02)](#33-live-queue-tracker--monitor-display-tv-us-02)
   - [3.4 Admin Loket: Cari Pasien, QR Check-in & Walk-in Registration (US-08)](#34-admin-loket-cari-pasien-qr-check-in--walk-in-registration-us-08)
   - [3.5 Admin Loket & Dokter: Pemanggilan Antrean Multi-Channel & Kontrol Status (US-04)](#35-admin-loket--dokter-pemanggilan-antrean-multi-channel--kontrol-status-us-04)
   - [3.6 Dokter Poliklinik: Antrean & Rekam Medis AES-256 (US-05)](#36-dokter-poliklinik-antrean--rekam-medis-aes-256-us-05)
   - [3.7 Pasien: Portal Mandiri Riwayat Rekam Medis Pribadi (US-07)](#37-pasien-portal-mandiri-riwayat-rekam-medis-pribadi-us-07)
   - [3.8 Admin: Pengelolaan Akun Dokter, Jadwal Praktik & Kuota (US-06)](#38-admin-pengelolaan-akun-dokter-jadwal-praktik--kuota-us-06)
   - [3.9 Admin: Rekapitulasi Laporan Kunjungan & Export CSV (US-09)](#39-admin-rekapitulasi-laporan-kunjungan--export-csv-us-09)
4. [Arsitektur Keamanan & Enkripsi Data](#4-arsitektur-keamanan--enkripsi-data)
5. [Alur Integrasi Frontend (End-to-End Workflows)](#5-alur-integrasi-frontend-end-to-end-workflows)
6. [Pengujian Otomatis & Verifikasi Sistem (PHPUnit)](#6-pengujian-otomatis--verifikasi-sistem-phpunit)

---

## 1. Informasi Umum & Konvensi API

### Base URL & Prefix Kompatibilitas
- **Base URL Utama (v1)**: `http://localhost:8080/api/v1`
- **Alias Root Kompatibilitas**: `http://localhost:8080/api`
- Seluruh 52 rute pada `backend/routes/api.php` terdaftar identik di `/api/v1/...` maupun `/api/...`.

### Header Standar Request
Untuk seluruh request JSON (`POST`, `PUT`):
```http
Content-Type: application/json
Accept: application/json
```

Untuk endpoint terproteksi JWT (`jwt.auth`):
```http
Authorization: Bearer <JWT_TOKEN>
```

### Konvensi Format Response JSON
- **Modul Autentikasi & Profil (`/register`, `/check-nik`, `/polis`, `/login`, `/forgot-password`, `/reset-password`, `/me`, `/me/password`, `/logout`)**:
  Menggunakan penanda boolean `"success": true | false`.
- **Modul Operasional Klinik (`/booking`, `/antrean`, `/display`, `/loket`, `/dokter`, `/pasien`, `/admin`)**:
  Menggunakan penanda string `"status": "success" | "error"`.
- **Error Validasi (`422`)**:
  Selalu menyertakan key `"errors": { "<field>": ["<pesan error>"] }` sehingga frontend dapat membaca pesan spesifik per kolom input.

### Standar HTTP Status Code
| Kode Status | Keterangan | Skenario Penggunaan |
| :--- | :--- | :--- |
| `200 OK` | Berhasil | Baca data, update profil/jadwal, reschedule, check-in, panggil antrean. |
| `201 Created` | Berhasil Dibuat | Akun pasien/dokter baru, antrean baru, rekam medis baru, atau jadwal baru. |
| `401 Unauthorized` | Belum Terotentikasi | Token JWT tidak dikirim, kedaluwarsa, atau kredensial login salah. |
| `403 Forbidden` | Akses Ditolak (RBAC) | Peran pengguna tidak memiliki wewenang atau mencoba akses data milik pengguna lain. |
| `404 Not Found` | Data Tidak Ditemukan | ID antrean, dokter, jadwal, NIK pasien, atau rekam medis tidak ditemukan. |
| `409 Conflict` | Konflik Data | NIK sudah terdaftar pada endpoint `/check-nik`. |
| `410 Gone` | Sesi Kedaluwarsa | Sesi reset kata sandi (token) tidak ditemukan atau telah kedaluwarsa. |
| `422 Unprocessable Entity` | Validasi / Aturan Bisnis Gagal | Input tidak valid, kuota penuh, duplikat antrean, atau status tidak memungkinkan transisi. |
| `429 Too Many Requests` | Rate Limit Terlampaui | Melebihi batas pemanggilan endpoint per menit (Throttle Middleware). |
| `500 Server Error` | Kesalahan Internal Server | Gangguan layanan SMTP produksi atau pengecualian server internal. |

### Role-Based Access Control (RBAC)
Middleware `CheckRole` (`role:...`) menegakkan pembatasan akses untuk 3 peran utama:
1. **`pasien`** (`USR-PAS-XXXX`): Cek kuota, booking online, ubah jadwal booking, batal booking, jadwal saya, live tracker, edit profil & ganti password, riwayat medis pribadi.
2. **`dokter`** (`USR-DOC-XXXX`): Lihat antrean poliklinik hari ini, mulai periksa pasien (`layani`), lihat riwayat medis pasien terdekripsi, input hasil pemeriksaan rekam medis AES-256.
3. **`staf`** (`USR-ADM-XXXX`): Admin loket — cari pasien lama via NIK/keyword, scan QR check-in, pendaftaran walk-in, panggil/recall/skip/layani/selesai antrean, tambah akun dokter baru, kelola jadwal & kuota dokter + keterangan cuti, laporan kunjungan & export CSV.

### Daftar Poliklinik & Prefix Nomor Antrean
| `poli_id` | Nama Poliklinik | Prefix Nomor | Format Nomor |
| :---: | :--- | :---: | :--- |
| `1` | Poli Umum | `UM` | `UM-001`, `UM-002`, ... |
| `2` | Poli Geriatri | `GER` | `GER-001`, `GER-002`, ... |
| `3` | Poli KIA / Anak | `KIA` | `KIA-001`, `KIA-002`, ... |
| `4` | Poli Gigi & Mulut | `GIG` | `GIG-001`, `GIG-002`, ... |
| `5` | Poli Kandungan | `KND` | `KND-001`, `KND-002`, ... |

---

## 2. Matriks Endpoint Lengkap & Pemetaan User Story

| Story | Fitur / Modul | Method | Endpoint (`/api/...` & `/api/v1/...`) | Middleware / Akses |
| :--- | :--- | :---: | :--- | :--- |
| **US-01** | Registrasi Pasien Baru | `POST` | `/register`, `/auth/register` | Publik (`throttle:api`) |
| **US-01** | Cek Validitas & Ketersediaan NIK | `GET\|POST` | `/check-nik` | Publik (`throttle:api`) |
| **US-01** | Master Data Poliklinik | `GET` | `/polis` | Publik (`throttle:api`) |
| **US-01** | Login Pasien (NIK) & Admin/Dokter (Email) + reCAPTCHA v2 | `POST` | `/login`, `/auth/login` | Publik (`throttle:login`) |
| **US-01** | Halaman Widget reCAPTCHA untuk WebView | `GET` | `/recaptcha` | Publik (`throttle:api`) |
| **US-01** | Verifikasi OTP (kode dibuat klien, disimpan di tabel `otp`) | `POST` | `/verify-otp`, `/auth/verify-otp` | Publik (`throttle:api`) |
| **US-01** | Kirim Ulang OTP (kode baru dari klien) | `POST` | `/resend-otp`, `/auth/resend-otp` | Publik (`throttle:api`) |
| **US-01** | Lupa Kata Sandi (Reset Token / Simpan OTP Klien) | `POST` | `/forgot-password`, `/auth/forgot-password` | Publik (`throttle:forgot_password`) |
| **US-01** | Simpan Kata Sandi Baru (Reset Password) | `POST` | `/reset-password`, `/auth/reset-password` | Publik (`throttle:forgot_password`) |
| **US-01** | Ambil Profil Pengguna Login | `GET` | `/me`, `/auth/me` | `jwt.auth` |
| **US-01** | Edit Profil Pengguna Login | `PUT` | `/me`, `/auth/me` | `jwt.auth` |
| **US-01** | Ganti Kata Sandi Pengguna Login | `PUT` | `/me/password`, `/auth/me/password` | `jwt.auth` |
| **US-01** | Logout Sesi JWT | `POST` | `/logout`, `/auth/logout` | `jwt.auth` |
| **US-03** | Daftar Dokter & Jadwal Praktik | `GET` | `/booking/dokter` | Publik |
| **US-03** | Cek Kuota Dokter (H+1 s/d H+7) | `POST` | `/booking/cek-kuota` | Publik |
| **US-03** | Buat Pemesanan Antrean Online | `POST` | `/booking` | `jwt.auth`, `role:pasien` |
| **US-03** | Detail E-Tiket & QR Code | `GET` | `/booking/{id}/tiket` | `jwt.auth` |
| **US-03** | Ubah Jadwal Booking (Reschedule, QR Tetap) | `PUT` | `/booking/{id}/ubah-jadwal` | `jwt.auth`, `role:pasien` |
| **US-03** | Batalkan Pemesanan Antrean | `POST` | `/booking/{id}/batal` | `jwt.auth`, `role:pasien` |
| **US-02** | Jadwal Saya (Daftar Antrean Pasien) | `GET` | `/antrean/saya` | `jwt.auth`, `role:pasien` |
| **US-02** | Live Queue Tracker Real-Time | `GET` | `/antrean/live/{id}` | Publik |
| **US-02** | Daftar Antrean Poli Hari Ini | `GET` | `/antrean/poli/{poli_id}/hari-ini` | Publik |
| **US-02** | Monitor TV Ruang Tunggu & Audio TTS | `GET` | `/display/tv` | Publik |
| **US-08** | Cari Data Pasien Lama (NIK / Nama / No.RM) | `GET\|POST` | `/loket/pasien/cari`, `/loket/pasien/cari-nik` | `jwt.auth`, `role:staf` |
| **US-08** | Scan QR Check-in Pasien di Loket | `POST` | `/loket/checkin-qr` | `jwt.auth`, `role:staf` |
| **US-08** | Pendaftaran Pasien Walk-in & Tiket Termal | `POST` | `/loket/pendaftaran-walkin` | `jwt.auth`, `role:staf` |
| **US-08** | Monitoring Antrean Loket Hari Ini | `GET` | `/loket/antrean-hari-ini` | `jwt.auth`, `role:staf` |
| **US-04** | Panggil Antrean (TV TTS + Notif Email) | `POST` | `/loket/antrean/{id}/panggil` | `jwt.auth`, `role:staf` |
| **US-04** | Panggil Ulang Antrean (Recall) | `POST` | `/loket/antrean/{id}/panggil-ulang` | `jwt.auth`, `role:staf` |
| **US-04** | Lewati Antrean (Skip) | `POST` | `/loket/antrean/{id}/lewati` | `jwt.auth`, `role:staf` |
| **US-04/05** | Ubah Status Sedang Diperiksa (`layani`) | `POST` | `/loket/antrean/{id}/layani` | `jwt.auth`, `role:staf,dokter` |
| **US-04/08** | Tandai Antrean Selesai dari Loket | `POST` | `/loket/antrean/{id}/selesai` | `jwt.auth`, `role:staf` |
| **US-05** | Mulai Periksa Pasien (Rute Khusus Dokter) | `POST` | `/dokter/antrean/{id}/layani` | `jwt.auth`, `role:dokter` |
| **US-05** | Daftar Antrean Pasien Dokter Hari Ini | `GET` | `/dokter/antrean-hari-ini` | `jwt.auth`, `role:dokter` |
| **US-05** | Riwayat Medis Pasien (Decrypted AES-256) | `GET` | `/dokter/pasien/{pasien_user_id}/rekam-medis` | `jwt.auth`, `role:dokter` |
| **US-05** | Simpan Pemeriksaan & Rekam Medis (AES-256) | `POST` | `/dokter/rekam-medis` | `jwt.auth`, `role:dokter` |
| **US-07** | Daftar Riwayat Rekam Medis Pribadi Pasien | `GET` | `/pasien/riwayat-medis` | `jwt.auth`, `role:pasien` |
| **US-07** | Detail Berkas Rekam Medis Pribadi | `GET` | `/pasien/riwayat-medis/{id}` | `jwt.auth`, `role:pasien` |
| **US-06** | Daftar Dokter Terdaftar (Portal Admin) | `GET` | `/admin/dokter` | `jwt.auth`, `role:staf` |
| **US-06** | Tambah Akun Dokter Baru (NIP, Nama, Poli, SIP) | `POST` | `/admin/dokter` | `jwt.auth`, `role:staf` |
| **US-06** | Lihat Jadwal, Kuota & Kuota Terpakai Dokter | `GET` | `/admin/jadwal` | `jwt.auth`, `role:staf` |
| **US-06** | Tambah Jadwal Praktik Dokter Baru | `POST` | `/admin/jadwal` | `jwt.auth`, `role:staf` |
| **US-06** | Update Jadwal, Kuota, Status & Alasan Cuti | `PUT` | `/admin/jadwal/{id}` | `jwt.auth`, `role:staf` |
| **US-06** | Hapus Jadwal Praktik Dokter | `DELETE` | `/admin/jadwal/{id}` | `jwt.auth`, `role:staf` |
| **US-09** | Rekapitulasi Laporan & Statistik Kunjungan | `GET` | `/admin/laporan-kunjungan` | `jwt.auth`, `role:staf` |
| **US-09** | Export Rekapitulasi Laporan Format CSV | `GET` | `/admin/laporan-kunjungan/export` | `jwt.auth`, `role:staf` |

---

## 3. Katalog Endpoint Lengkap

### 3.1 Autentikasi, Profil & Keamanan Akun (US-01)

#### 3.1.1 Registrasi Pasien Baru

> **Implementasi**: `backend/routes/api.php` → `backend/app/Http/Requests/RegisterPatientRequest.php` (validasi) → `backend/app/Http/Controllers/Api/RegisterController.php::register()` (+ `parseNikDetails()`) → model `backend/app/Models/User.php` & `backend/app/Models/Pasien.php`
- **Endpoint**: `POST /api/v1/register` *(alias: `/api/register`, `/api/auth/register`)*
- **Akses**: Publik
- **Aturan**: NIK wajib 16 digit unik, password minimal 8 karakter dengan konfirmasi, email unik, dan no. WA otomatis dinormalisasi ke awalan `08...`. Sistem mengekstrak tanggal lahir dan jenis kelamin otomatis dari NIK jika opsional dikosongkan.
- **Payload Request**:
```json
{
  "nik": "3372020912950001",
  "nama": "Budi Santoso",
  "nowa": "081234567890",
  "email": "budi.santoso@gmail.com",
  "password": "Password123!",
  "password_confirmation": "Password123!",
  "jeniskelamin": "Laki-laki",
  "tgllahir": "1995-12-09",
  "alamat": "Jl. Slamet Riyadi No. 45, Surakarta",
  "nobpjs": "0001234567891",
  "goldarah": "O",
  "alergiobat": "Tidak ada",
  "poli_id": 1
}
```
- **Response Berhasil (`201 Created`)**:
```json
{
  "success": true,
  "message": "Pendaftaran akun pasien berhasil! Nomor Rekam Medis (RM) telah dibuat. Silakan melanjutkan ke halaman login.",
  "data": {
    "user_id": "USR-PAS-0002",
    "user_role": "pasien",
    "user_nama": "Budi Santoso",
    "user_nik": "3372020912950001",
    "user_nowa": "081234567890",
    "user_email": "budi.santoso@gmail.com",
    "pasien_norm": "RM-2026-0002",
    "pasien_jeniskelamin": "Laki-laki",
    "pasien_tgllahir": "1995-12-09",
    "pasien_alamat": "Jl. Slamet Riyadi No. 45, Surakarta",
    "pasien_nobpjs": "0001234567891",
    "pasien_goldarah": "O",
    "pasien_alergiobat": "Tidak ada",
    "poli_nama": "Poli Umum",
    "created_at": "2026-11-29T06:50:00.000000Z"
  },
  "next_step": {
    "step": 4,
    "action": "login",
    "endpoint": "/api/v1/login"
  }
}
```

#### 3.1.2 Cek Validitas & Ketersediaan NIK

> **Implementasi**: `backend/routes/api.php` → `backend/app/Http/Controllers/Api/RegisterController.php::checkNik()` (+ `parseNikDetails()`) → `backend/app/Models/User.php`
- **Endpoint**: `GET|POST /api/v1/check-nik` *(alias: `/api/check-nik`)*
- **Akses**: Publik
- **Payload Request**: `{ "nik": "3372020912950001" }`
- **Response Berhasil (`200 OK` - NIK Tersedia)**:
```json
{
  "success": true,
  "available": true,
  "message": "NIK valid dan belum terdaftar. Anda dapat melanjutkan pendaftaran.",
  "nik_info": {
    "valid": true,
    "gender": "Laki-laki",
    "birth_date": "1995-12-09",
    "age": 30
  }
}
```
- **Response Duplikat (`409 Conflict`)**:
```json
{
  "success": false,
  "available": false,
  "message": "NIK sudah terdaftar dalam sistem KLINIKU. Silakan langsung login dengan NIK Anda."
}
```

#### 3.1.3 Master Data Poliklinik

> **Implementasi**: `backend/routes/api.php` → `backend/app/Http/Controllers/Api/RegisterController.php::getPoliList()` → `backend/app/Models/Poli.php`
- **Endpoint**: `GET /api/v1/polis` *(alias: `/api/polis`)*
- **Response Berhasil (`200 OK`)**:
```json
{
  "success": true,
  "data": [
    { "poli_id": 1, "poli_nama": "Poli Umum", "poli_keterangan": null },
    { "poli_id": 2, "poli_nama": "Poli Geriatri", "poli_keterangan": null }
  ]
}
```

#### 3.1.4 Login Pengguna (Pasien via NIK, Admin/Dokter via Email + reCAPTCHA v2)

> **Implementasi**: `backend/routes/api.php` (grup `throttle:login`) → `backend/app/Http/Requests/LoginRequest.php` (normalisasi NIK/email & alias reCAPTCHA) → `backend/app/Http/Controllers/Api/LoginController.php::login()` → `backend/app/Services/RecaptchaService.php::verify()` → `backend/app/Services/JwtService.php::generateToken()` → `backend/app/Models/User.php`
- **Endpoint**: `POST /api/v1/login` *(alias: `/api/login`, `/api/auth/login`)*
- **Throttle**: Maks. 5 percobaan per menit per kredensial + IP.
- **Aturan Identitas Login per Peran (Role)**:
  - **Pasien (`pasien`)**: **Wajib login menggunakan `nik` (16 digit)**. Mencoba login pasien menggunakan email akan ditolak (`422`).
  - **Dokter (`dokter`) & Admin Loket (`staf`)**: **Wajib login menggunakan `email`**. Mencoba login dokter/admin menggunakan NIK akan ditolak (`422`).
  - Backend juga menerima parameter alternatif `identifier` (atau input email di field `nik`) dan memisahkan otomatis apakah input merupakan alamat email atau 16-digit NIK.
- **Payload Request (Login Pasien via NIK)**:
```json
{
  "nik": "3372020912254658",
  "password": "Pasien123!",
  "recaptcha_token": "03AFcWeA..."
}
```
- **Payload Request (Login Dokter / Admin via Email)**:
```json
{
  "email": "rinawijayanti771@gmail.com",
  "password": "Admin123!",
  "recaptcha_token": "03AFcWeA..."
}
```
- **Field `otp_code` (opsional)**: bila dikirim (6 digit), backend menyimpan OTP ke tabel `otp` dan mengembalikan `otp_session_id` alih-alih JWT. Dipakai aplikasi yang mengirim email OTP sendiri (mis. Flutter via SMTP).
- **Daftar Akun Bawaan Seeder (Kredensial Uji)**:
  | Peran | Nama | Kredensial Login | Kata Sandi Default | Email Terdaftar |
  | :--- | :--- | :--- | :--- | :--- |
  | `pasien` | Yusuf Hidayat (`USR-PAS-0001`) | NIK `3372020912254658` | `Pasien123!` | `lintarkertapati@student.uns.ac.id` |
  | `dokter` | drg. Siti Nurhaliza (`USR-DOC-002`) | Email `sitinurhaliza4523@gmail.com` | `Dokter123!` | `sitinurhaliza4523@gmail.com` |
  | `dokter` | dr. Ratna Kartika, Sp.OG (`USR-DOC-004`) | Email `ratnakartika134@gmail.com` | `Dokter123!` | `ratnakartika134@gmail.com` |
  | `staf` | Rina Wijayanti, A.Md.RMIK (`USR-ADM-001`) | Email `rinawijayanti771@gmail.com` | `Admin123!` | `rinawijayanti771@gmail.com` |
- **Response Berhasil (`200 OK`)**:
```json
{
  "success": true,
  "message": "Login berhasil! Selamat datang di Portal KLINIKU.",
  "data": {
    "status": "verified",
    "user": {
      "user_id": "USR-PAS-0001",
      "user_role": "pasien",
      "user_nama": "Yusuf Hidayat",
      "user_nik": "3372020912254658",
      "user_nowa": "081234567890",
      "user_email": "lintarkertapati@student.uns.ac.id",
      "user_status": "aktif",
      "profile": { "norm": "RM-2026-0001", "jeniskelamin": "Laki-laki", "poli": "Poli KIA / Anak" }
    },
    "authorization": {
      "token": "eyJ0eXAiOiJKV1QiLCJhbGciOiJIUzI1NiJ9...",
      "type": "Bearer",
      "expires_in": 86400
    }
  }
}
```
- **Response Berhasil dengan OTP Klien (`200 OK`)**:
```json
{
  "success": true,
  "message": "Kredensial dan reCAPTCHA valid. Kode OTP telah disimpan; kirim email OTP ke l****i@student.uns.ac.id lalu verifikasi.",
  "step": "otp_verification",
  "data": {
    "otp_session_id": "otp_86ce8153c5ef9c83f00e381af6423ec6",
    "request_id": "otp_86ce8153c5ef9c83f00e381af6423ec6",
    "channel": "email",
    "email": "lintarkertapati@student.uns.ac.id",
    "masked_email": "l****i@student.uns.ac.id",
    "expires_in": 300,
    "action_guide": "Kirim email berisi kode OTP dari aplikasi, lalu verifikasi pada endpoint /api/v1/verify-otp."
  }
}
```
- **Response Error Salah Metode Login (`422 Unprocessable Entity`)**:
```json
{
  "success": false,
  "message": "Akun dokter dan admin wajib login menggunakan alamat email, bukan NIK.",
  "errors": {
    "nik": ["Akun dokter dan admin wajib login menggunakan alamat email."]
  }
}
```

#### 3.1.5 Ambil & Edit Profil Pengguna Login (`GET / PUT /api/me`)

> **Implementasi**: `backend/routes/api.php` (grup `jwt.auth`) → `backend/app/Http/Middleware/JwtAuthenticate.php` → `backend/app/Http/Controllers/Api/LoginController.php::me()` / `updateProfile()` (+ `buildProfileData()`) → `backend/app/Models/User.php`
- **Ambil Profil**: `GET /api/v1/me` *(alias: `/api/me`, `/api/auth/me`)*
- **Edit Profil**: `PUT /api/v1/me` *(alias: `/api/me`, `/api/auth/me`)*
- **Akses**: `Bearer Token` (Semua Role)
- **Payload Request (`PUT /api/me`)**:
  Semua field bersifat opsional/partial (field yang dikirim akan diperbarui):
  | Field | Tipe | Aturan Validasi | Keterangan |
  | :--- | :--- | :--- | :--- |
  | `nama` | `string` | `sometimes\|required\|max:150` | Nama lengkap pengguna |
  | `nowa` | `string` | `sometimes\|required\|min:9\|max:15` | Nomor WhatsApp (dinormalisasi ke `08...`) |
  | `email` | `string` | `nullable\|email\|max:100\|unique` | Alamat email (mengabaikan user sendiri) |
  | `alamat` | `string` | `nullable\|max:255` | Alamat domisili pasien |
  | `tgllahir` | `string` | `nullable\|date_format:Y-m-d` | Tanggal lahir pasien |
  | `jeniskelamin` | `string` | `nullable\|in:Laki-laki,Perempuan` | Jenis kelamin pasien |
  | `nobpjs` | `string` | `nullable\|max:30` | Nomor kartu BPJS |
  | `goldarah` | `string` | `nullable\|in:A,B,AB,O` | Golongan darah |
  | `alergiobat` | `string` | `nullable\|max:255` | Riwayat alergi obat |

```json
{
  "nama": "Yusuf Hidayat",
  "nowa": "081234567899",
  "email": "yusuf.hidayat@gmail.com",
  "tgllahir": "1998-05-12",
  "alamat": "Jl. Jenderal Sudirman No. 99, Surakarta"
}
```
- **Response Berhasil (`200 OK`)**:
```json
{
  "success": true,
  "message": "Profil akun Anda berhasil diperbarui.",
  "data": {
    "user_id": "USR-PAS-0001",
    "user_role": "pasien",
    "user_nama": "Yusuf Hidayat",
    "user_nik": "3372020912254658",
    "user_nowa": "081234567899",
    "user_email": "yusuf.hidayat@gmail.com",
    "user_status": "aktif",
    "profile": {
      "norm": "RM-2026-0001",
      "jeniskelamin": "Laki-laki",
      "tgllahir": "1998-05-12",
      "alamat": "Jl. Jenderal Sudirman No. 99, Surakarta",
      "nobpjs": "0001136505587",
      "goldarah": "O",
      "alergiobat": null,
      "poli": "Poli KIA / Anak"
    }
  }
}
```

#### 3.1.6 Ganti Kata Sandi (`PUT /api/me/password`) & Logout (`POST /api/logout`)

> **Implementasi**: `backend/routes/api.php` (grup `jwt.auth`) → `backend/app/Http/Controllers/Api/LoginController.php::changePassword()` / `logout()` → `backend/app/Models/User.php` (hash password via `Hash`)
- **Ganti Password**: `PUT /api/v1/me/password` *(alias: `/api/me/password`, `/api/auth/me/password`)*
- **Akses**: `Bearer Token` (Semua Role)
- **Payload Request**:
```json
{
  "current_password": "PasswordLama123!",
  "password": "PasswordBaru123!",
  "password_confirmation": "PasswordBaru123!"
}
```
- **Response Berhasil (`200 OK`)**:
```json
{
  "success": true,
  "message": "Kata sandi akun Anda berhasil diperbarui."
}
```
- **Response Error Password Lama Salah (`422`)**:
```json
{
  "success": false,
  "message": "Kata sandi lama yang Anda masukkan tidak sesuai.",
  "errors": {
    "current_password": ["Kata sandi lama tidak sesuai."]
  }
}
```
- **Logout**: `POST /api/v1/logout` *(alias: `/api/logout`)* -> `200 OK`.

---

#### 3.1.7 Lupa Kata Sandi & Reset Password

> **Implementasi**: `backend/routes/api.php` (grup `throttle:forgot_password`) → `backend/app/Http/Controllers/Api/PasswordResetController.php::{forgotPassword,resetPassword}()` → `backend/app/Services/RecaptchaService.php::verify()` → `backend/app/Models/User.php` (token reset disimpan di cache sebagai hash SHA-256)
Fitur pemulihan akun menggunakan kombinasi **16 digit NIK + Email terdaftar + Google reCAPTCHA v2**. Setelah identitas cocok, server menerbitkan one-time `reset_token` (atau menyimpan OTP bila `otp_code` dikirim).

1. **Permintaan Reset Sandi**: `POST /api/v1/forgot-password` *(alias: `/api/forgot-password`, `/api/auth/forgot-password`)*
```json
{
  "nik": "3179093398983928",
  "email": "jakesim0067@gmail.com",
  "recaptcha_token": "03AFcWeA...",
  "otp_code": "654321"
}
```
- **Field `otp_code` (opsional)**: bila dikirim, OTP disimpan ke tabel `otp` dan response berisi `otp_session_id` (bukan `reset_token`). Setelah OTP diverifikasi lewat `/verify-otp`, `reset_token` baru diterbitkan.
- **Response Berhasil (`200 OK`)**:
```json
{
  "success": true,
  "message": "Identitas akun terverifikasi. Silakan buat kata sandi baru Anda.",
  "data": {
    "status": "verified",
    "reset_session_id": "rst_a1b2c3d4e5f6...",
    "reset_token": "9e4f...",
    "expires_in": 600
  }
}
```
- **Response Berhasil dengan OTP Klien (`200 OK`)**:
```json
{
  "success": true,
  "message": "Kode OTP reset kata sandi telah disimpan. Kirim email ke j***7@gmail.com lalu verifikasi.",
  "data": {
    "otp_session_id": "otp_86ce8153c5ef9c83f00e381af6423ec6",
    "channel": "email",
    "email": "jakesim0067@gmail.com",
    "masked_email": "j***7@gmail.com",
    "expires_in": 300
  }
}
```
- **Catatan Error**: Kombinasi NIK/email tidak cocok atau validasi gagal mengembalikan `422`; akun nonaktif mengembalikan `403`.

2. **Simpan Kata Sandi Baru**: `POST /api/v1/reset-password` *(alias: `/api/reset-password`)*
```json
{
  "reset_session_id": "rst_a1b2c3d4e5f6...",
  "reset_token": "9e4f...",
  "password": "PasswordBaru123!",
  "password_confirmation": "PasswordBaru123!"
}
```
- **Response Berhasil (`200 OK`)**:
```json
{
  "success": true,
  "message": "Kata sandi Anda berhasil direset. Silakan masuk dengan kata sandi baru."
}
```
- `reset_token` bersifat sekali pakai dan sesi terkunci setelah 5 percobaan token salah (`422`), atau `410` jika sesi kedaluwarsa.

#### 3.1.8 Verifikasi OTP yang Dibuat Klien (`POST /api/verify-otp`)

> **Implementasi**: `backend/routes/api.php` → `backend/app/Http/Controllers/Api/OtpController.php::verify()` → `backend/app/Models/Otp.php` → (`login`) `backend/app/Services/JwtService.php::generateToken()` / (`password_reset`) `backend/app/Http/Controllers/Api/PasswordResetController.php::issueResetToken()`
- **Endpoint**: `POST /api/v1/verify-otp` *(alias: `/api/verify-otp`, `/api/auth/verify-otp`)*
- **Payload Request**:
```json
{
  "otp_session_id": "otp_86ce8153c5ef9c83f00e381af6423ec6",
  "otp_code": "123456"
}
```
- **Aturan**: OTP dicek terhadap tabel `otp` (bukan cache). Berlaku 5 menit, sekali pakai, maksimal 5 percobaan salah lalu sesi dikunci.
- **Response `login` (`200 OK`)**: sama dengan response login tanpa OTP (`data.status`, `data.user`, `data.authorization.token`).
- **Response `password_reset` (`200 OK`)**:
```json
{
  "success": true,
  "message": "Verifikasi OTP berhasil. Silakan buat kata sandi baru Anda.",
  "data": {
    "status": "verified",
    "reset_session_id": "rst_...",
    "reset_token": "...",
    "expires_in": 600
  }
}
```
- **Response Gagal**: `422` `status: invalid_code` (+ `attempts_left`) atau `locked`; `410` `status: expired`.

#### 3.1.9 Kirim Ulang OTP (`POST /api/resend-otp`)

> **Implementasi**: `backend/routes/api.php` → `backend/app/Http/Controllers/Api/OtpController.php::resend()` → `backend/app/Models/Otp.php`
- **Endpoint**: `POST /api/v1/resend-otp` *(alias: `/api/resend-otp`, `/api/auth/resend-otp`)*
- **Payload Request**:
```json
{
  "otp_session_id": "otp_86ce8153c5ef9c83f00e381af6423ec6",
  "otp_code": "654321"
}
```
- **Aturan**: kode baru dari klien menggantikan kode lama, counter percobaan di-reset, dan kedaluwarsa diperpanjang 5 menit.
- **Response Berhasil (`200 OK`)**:
```json
{
  "success": true,
  "message": "Kode OTP baru tersimpan. Silakan kirim ulang email OTP.",
  "data": {
    "otp_session_id": "otp_86ce8153c5ef9c83f00e381af6423ec6",
    "masked_email": "l****i@student.uns.ac.id",
    "expires_in": 300
  }
}
```
- **Response Gagal**: `410` bila sesi tidak ada, sudah dipakai, atau kedaluwarsa.

#### 3.1.10 Halaman reCAPTCHA untuk WebView Flutter (`GET /api/recaptcha`)

> **Implementasi**: `backend/routes/api.php` → `backend/app/Http/Controllers/Api/RecaptchaPageController.php::__invoke()` → `backend/resources/views/recaptcha.blade.php` (widget reCAPTCHA v2 + bridge `KlinikuRecaptcha` dan custom scheme `kliniku://recaptcha`)
- **Endpoint**: `GET /api/v1/recaptcha` *(alias: `/api/recaptcha`)*
- **Akses**: Publik
- **Response**: `text/html` — halaman kosong (background `#FFF7FA`) yang memuat widget Google reCAPTCHA v2 secara eksplisit.
- **Tujuan**: dipakai `webview_flutter` pada aplikasi Android/Flutter, karena widget reCAPTCHA tidak bisa dirender native di aplikasi hasil kompilasi.

**Kontrak komunikasi WebView → Flutter**:

1. **JavaScript Channel** `KlinikuRecaptcha` (`webview_flutter`: `addJavaScriptChannel('KlinikuRecaptcha', ...)`). Pesan berupa JSON string:
   - `{ "type": "recaptcha", "token": "<token>" }` saat challenge berhasil diselesaikan.
   - `{ "type": "expired" }` saat token kedaluwarsa.
   - `{ "type": "error" }` saat widget gagal dimuat.
2. **Custom scheme fallback**: halaman juga redirect ke `kliniku://recaptcha?token=<url-encoded-token>`, yang bisa ditangkap `NavigationDelegate` bila JS channel tidak tersedia.

Token yang didapat dikirim ke `POST /api/login` (atau `/api/forgot-password`) sebagai `recaptcha_token`.

**Contoh integrasi Flutter (`webview_flutter`)**:

```dart
final controller = WebViewController()
  ..setJavaScriptMode(JavaScriptMode.unrestricted)
  ..addJavaScriptChannel(
    'KlinikuRecaptcha',
    onMessageReceived: (JavaScriptMessage message) {
      final data = jsonDecode(message.message) as Map<String, dynamic>;
      if (data['type'] == 'recaptcha') {
        final token = data['token'] as String;
        // kirim token ke API login sebagai recaptcha_token
      }
    },
  )
  ..setNavigationDelegate(
    NavigationDelegate(
      onNavigationRequest: (request) {
        if (request.url.startsWith('kliniku://recaptcha')) {
          final token = Uri.parse(request.url).queryParameters['token'];
          // pakai token, lalu hentikan navigasi
          return NavigationDecision.prevent;
        }
        return NavigationDecision.navigate;
      },
    ),
  )
  ..loadRequest(Uri.parse('${apiBaseUrl}/recaptcha'));
```

- **Catatan**: domain halaman (host backend) harus didaftarkan di Google reCAPTCHA Admin Console untuk site key yang dipakai, agar widget tidak menampilkan *Invalid domain for site key*.

---

### 3.2 Pemesanan Antrean Online, Reschedule & Quota Engine (US-03)

#### 3.2.1 Daftar Dokter & Jadwal Praktik

> **Implementasi**: `backend/routes/api.php` → `backend/app/Http/Controllers/Api/BookingController.php::getDokterList()` → `backend/app/Models/Dokter.php` (relasi `user`, `poli`, `jadwals`) → `backend/app/Services/QuotaEngineService.php::getDayName()
- **Endpoint**: `GET /api/v1/booking/dokter` *(alias: `/api/booking/dokter`)*
- **Query Params**: `?poli_id=1` *(opsional)*
- **Response Berhasil (`200 OK`)**:
```json
{
  "status": "success",
  "data": [
    {
      "dokter_user_id": "USR-DOC-001",
      "nip": "198205122010011001",
      "nama": "dr. Andi Pratama, Sp.PD",
      "spesialisasi": "Penyakit Dalam",
      "sip": "503/SIP.01/DKS/2023",
      "kuota_harian": 25,
      "poli": { "poli_id": 1, "poli_nama": "Poli Umum" },
      "jadwal": [
        {
          "jadwal_id": 1,
          "hari_angka": 1,
          "hari_nama": "Senin",
          "jam_mulai": "08:00:00",
          "jam_selesai": "12:00:00",
          "kuota": 25,
          "status": "aktif"
        }
      ]
    }
  ]
}
```

#### 3.2.2 Cek Kuota Dokter H+1 s/d H+7

> **Implementasi**: `backend/routes/api.php` → `backend/app/Http/Controllers/Api/BookingController.php::cekKuota()` → `backend/app/Services/QuotaEngineService.php::{isDateAllowed,getDoctorQuotaStatus}()
- **Endpoint**: `POST /api/v1/booking/cek-kuota` *(alias: `/api/booking/cek-kuota`)*
- **Payload Request**: `{ "dokter_user_id": "USR-DOC-001", "tanggal": "2026-11-30" }`
- **Response Berhasil (`200 OK`)**:
```json
{
  "status": "success",
  "data": {
    "tanggal": "2026-11-30",
    "available": true,
    "max_quota": 25,
    "booked": 8,
    "remaining": 17,
    "message": "Kuota periksa tersedia (17 slot tersisa dari kuota 25).",
    "dokter": {
      "dokter_user_id": "USR-DOC-001",
      "nama": "dr. Andi Pratama, Sp.PD",
      "spesialisasi": "Penyakit Dalam",
      "poli": "Poli Umum"
    },
    "jadwal": {
      "jadwal_id": 1,
      "jam_mulai": "08:00:00",
      "jam_selesai": "12:00:00",
      "status": "aktif"
    }
  }
}
```
> **Catatan**: `cek-kuota` hanya pengecekan awal (advisory) untuk tampilan. Keputusan final kuota diambil ulang secara atomik saat booking benar-benar dibuat.

#### 3.2.3 Buat Pemesanan Antrean Online

> **Implementasi**: `backend/routes/api.php` (grup `jwt.auth` + `role:pasien`) → `backend/app/Http/Controllers/Api/BookingController.php::store()` → `backend/app/Services/QuotaEngineService.php::{isDateAllowed,getDoctorQuotaStatus,allocateQueueNumber,generateQrCodeToken}()` → `backend/app/Models/Antrean.php` → `backend/app/Mail/BookingConfirmedMail.php` + `backend/resources/views/emails/booking_confirmed.blade.php`
- **Endpoint**: `POST /api/v1/booking` *(alias: `/api/booking`)*
- **Akses**: `Bearer Token` (`role:pasien`)
- **Payload Request**:
```json
{
  "dokter_user_id": "USR-DOC-001",
  "tanggal": "2026-11-30",
  "keluhan": "Demam dan batuk berdahak 3 hari"
}
```
- **Response Berhasil (`201 Created`)**:
```json
{
  "status": "success",
  "message": "Pemesanan antrean berhasil! E-tiket telah dibuat.",
  "data": {
    "antrean_id": 42,
    "antrean_nomor": "UM-009",
    "antrean_angka": 9,
    "antrean_tanggal": "2026-11-30",
    "antrean_status": "menunggu_checkin",
    "antrean_qr_code": "KLN-QR-A9F7B12C84E6D012",
    "poli": { "poli_id": 1, "poli_nama": "Poli Umum" },
    "dokter": {
      "dokter_user_id": "USR-DOC-001",
      "nama": "dr. Andi Pratama, Sp.PD",
      "spesialisasi": "Penyakit Dalam"
    },
    "jadwal": { "jam_mulai": "08:00:00", "jam_selesai": "12:00:00" },
    "catatan": "Demam dan batuk berdahak 3 hari",
    "email_notification": {
      "to": "pasien@example.com",
      "subject": "Konfirmasi E-Tiket Janji Temu KLINIKU — UM-009",
      "html": "<html>...template e-tiket yang dirender backend...</html>"
    }
  }
}
```
> **Kunci Kuota (Anti-Oversell)**: Pengecekan kuota dilakukan di dalam transaksi database dengan *row lock* pada jadwal dokter dan rentang antrean tanggal tersebut. Jika dua pasien memesan slot terakhir secara bersamaan, hanya satu yang mendapat `201 Created`; yang lain ditolak `422` dengan pesan `"Kuota dokter untuk tanggal ini telah penuh (...)"`.

#### 3.2.4 Detail E-Tiket & QR Code

> **Implementasi**: `backend/routes/api.php` (grup `jwt.auth`) → `backend/app/Http/Controllers/Api/BookingController.php::getTiket()` → `backend/app/Models/Antrean.php` (relasi dokter, poli, pasien, jadwal)
- **Endpoint**: `GET /api/v1/booking/{id}/tiket` *(alias: `/api/booking/{id}/tiket`)*
- **Akses**: `Bearer Token` (Pasien pemilik / Staf / Dokter)
- **Response Berhasil (`200 OK`)**:
```json
{
  "status": "success",
  "data": {
    "antrean_id": 42,
    "antrean_nomor": "UM-009",
    "antrean_angka": 9,
    "antrean_tanggal": "2026-11-30",
    "antrean_status": "menunggu_checkin",
    "antrean_qr_code": "KLN-QR-A9F7B12C84E6D012",
    "antrean_jenis": "online",
    "waktu_checkin": null,
    "waktu_panggil": null,
    "waktu_selesai": null,
    "poli": { "poli_id": 1, "poli_nama": "Poli Umum" },
    "dokter": {
      "dokter_user_id": "USR-DOC-001",
      "nama": "dr. Andi Pratama, Sp.PD",
      "spesialisasi": "Penyakit Dalam"
    },
    "pasien": {
      "user_id": "USR-PAS-0001",
      "nama": "Yusuf Hidayat",
      "nik": "3372020912254658",
      "norm": "RM-2026-0001"
    },
    "jadwal": { "jam_mulai": "08:00:00", "jam_selesai": "12:00:00" },
    "catatan": "Demam dan batuk berdahak 3 hari"
  }
}
```

#### 3.2.5 Ubah Jadwal Booking (`PUT /api/booking/{id}/ubah-jadwal`)

> **Implementasi**: `backend/routes/api.php` (grup `jwt.auth` + `role:pasien`) → `backend/app/Http/Controllers/Api/BookingController.php::ubahJadwal()` → `backend/app/Services/QuotaEngineService.php::{getDoctorQuotaStatus,allocateQueueNumber}()` → `backend/app/Models/Antrean.php` → `backend/app/Mail/BookingConfirmedMail.php`
- **Endpoint**: `PUT /api/v1/booking/{id}/ubah-jadwal` *(alias: `/api/booking/{id}/ubah-jadwal`)*
- **Akses**: `Bearer Token` (`role:pasien`)
- **Deskripsi**: Mengubah tanggal periksa dan/atau dokter tanpa mengganti `antrean_id` maupun kode QR e-tiket (`antrean_qr_code`). Hanya berlaku selama status tiket masih `menunggu_checkin`. Jika tanggal atau poli berubah, nomor antrean baru diterbitkan secara berurutan pada tanggal tujuan dan payload email e-tiket terbaru disertakan pada response. Kuota dokter tujuan juga diperiksa secara atomik (dengan *row lock*) sehingga slot terakhir tidak bisa dipakai dua pasien sekaligus.
- **Payload Request**:
```json
{
  "tanggal": "2026-12-01",
  "dokter_user_id": "USR-DOC-001",
  "keluhan": "Kontrol kesehatan rutin"
}
```
- **Response Berhasil (`200 OK`)**:
```json
{
  "status": "success",
  "message": "Jadwal kunjungan berhasil diubah tanpa mengubah kode QR e-tiket Anda.",
  "data": {
    "antrean_id": 42,
    "antrean_nomor": "UM-004",
    "antrean_angka": 4,
    "antrean_tanggal": "2026-12-01",
    "antrean_status": "menunggu_checkin",
    "antrean_qr_code": "KLN-QR-A9F7B12C84E6D012",
    "poli": { "poli_id": 1, "poli_nama": "Poli Umum" },
    "dokter": {
      "dokter_user_id": "USR-DOC-001",
      "nama": "dr. Andi Pratama, Sp.PD",
      "spesialisasi": "Penyakit Dalam"
    },
    "jadwal": { "jam_mulai": "08:00:00", "jam_selesai": "12:00:00" },
    "catatan": "Kontrol kesehatan rutin",
    "email_notification": {
      "to": "pasien@example.com",
      "subject": "Konfirmasi E-Tiket Janji Temu KLINIKU — UM-004",
      "html": "<html>...template e-tiket yang dirender backend...</html>"
    }
  }
}
```

#### 3.2.6 Batalkan Pemesanan Antrean

> **Implementasi**: `backend/routes/api.php` (grup `jwt.auth` + `role:pasien`) → `backend/app/Http/Controllers/Api/BookingController.php::cancel()` → `backend/app/Models/Antrean.php`
- **Endpoint**: `POST /api/v1/booking/{id}/batal` *(alias: `/api/booking/{id}/batal`)*
- **Akses**: `Bearer Token` (`role:pasien`)
- **Aturan**: Hanya tiket dengan status `menunggu_checkin` yang dapat dibatalkan.
- **Response Berhasil (`200 OK`)**:
```json
{
  "status": "success",
  "message": "Pemesanan antrean UM-009 berhasil dibatalkan.",
  "data": {
    "antrean_id": 42,
    "antrean_status": "batal"
  }
}
```

---

### 3.3 Live Queue Tracker & Monitor Display TV (US-02)

#### 3.3.1 Jadwal Saya (Antrean Milik Pasien)

> **Implementasi**: `backend/routes/api.php` (grup `jwt.auth` + `role:pasien`) → `backend/app/Http/Controllers/Api/QueueTrackerController.php::antreanSaya()` → `backend/app/Models/Antrean.php`
- **Endpoint**: `GET /api/v1/antrean/saya` *(alias: `/api/antrean/saya`)*
- **Akses**: `Bearer Token` (`role:pasien`)
- **Query Params**: `?tipe=aktif` (`aktif`, `riwayat`, atau `semua`)
- **Response Berhasil (`200 OK`)**: Mengembalikan array daftar tiket antrean milik pasien beserta status, dokter, poli, dan jadwal.

#### 3.3.2 Live Tracking Real-Time Antrean

> **Implementasi**: `backend/routes/api.php` → `backend/app/Http/Controllers/Api/QueueTrackerController.php::liveTracking()` → `backend/app/Models/Antrean.php` & `backend/app/Models/Poli.php`
- **Endpoint**: `GET /api/v1/antrean/live/{id}` *(alias: `/api/antrean/live/{id}`)*
- **Akses**: Publik
- **Response Berhasil (`200 OK`)**:
```json
{
  "status": "success",
  "data": {
    "tiket": {
      "antrean_id": 42,
      "antrean_nomor": "UM-009",
      "antrean_angka": 9,
      "antrean_tanggal": "2026-11-29",
      "antrean_status": "menunggu",
      "antrean_jenis": "online",
      "antrean_qr_code": "KLN-QR-A9F7B12C84E6D012",
      "poli": { "poli_id": 1, "poli_nama": "Poli Umum" },
      "dokter": { "dokter_user_id": "USR-DOC-001", "nama": "dr. Andi Pratama, Sp.PD" }
    },
    "live_status": {
      "sedang_dilayani": {
        "antrean_id": 38,
        "antrean_nomor": "UM-005",
        "antrean_angka": 5,
        "antrean_status": "sedang_diperiksa",
        "waktu_panggil": "09:15:30"
      },
      "sisa_antrean_di_depan": 3,
      "total_menunggu_poli": 7,
      "total_selesai_poli": 4,
      "estimasi_waktu_tunggu_menit": 30,
      "pesan": "Masih terdapat 3 pasien di depan Anda. Harap menunggu panggilan."
    }
  }
}
```

#### 3.3.3 Antrean Poli Hari Ini

> **Implementasi**: `backend/routes/api.php` → `backend/app/Http/Controllers/Api/QueueTrackerController.php::poliHariIni()` → `backend/app/Models/Antrean.php` & `backend/app/Models/Poli.php`
- **Endpoint**: `GET /api/v1/antrean/poli/{poli_id}/hari-ini` *(alias: `/api/antrean/poli/{poli_id}/hari-ini`)*
- **Query Params**: `?tanggal=YYYY-MM-DD` *(opsional, default: hari ini)*

#### 3.3.4 Display Monitor TV & Audio TTS

> **Implementasi**: `backend/routes/api.php` → `backend/app/Http/Controllers/Api/QueueTrackerController.php::tvDisplay()` → `backend/app/Models/Antrean.php` & `backend/app/Models/Poli.php`
- **Endpoint**: `GET /api/v1/display/tv` *(alias: `/api/display/tv`)*
- **Akses**: Publik
- **Response Berhasil (`200 OK`)**:
```json
{
  "status": "success",
  "data": {
    "tanggal": "2026-11-29",
    "timestamp": "2026-11-29T10:45:00+07:00",
    "display_poli": [
      {
        "poli_id": 1,
        "poli_nama": "Poli Umum",
        "nama_loket": "Loket 1",
        "nomor_dipanggil": "UM-006",
        "antrean_id": 39,
        "status": "dipanggil",
        "panggilan_ke": 1,
        "waktu_panggil": "09:40:15",
        "teks_tts": "Nomor antrean UM-006, silakan menuju Loket 1, Poli Umum.",
        "sisa_antrean": 5,
        "total_antrean": 12
      }
    ],
    "panggilan_terbaru": {
      "antrean_id": 39,
      "antrean_nomor": "UM-006",
      "poli_nama": "Poli Umum",
      "nama_loket": "Loket 1",
      "teks_panggilan": "Nomor antrean UM-006, silakan menuju Loket 1, Poli Umum.",
      "waktu_panggil": "2026-11-29 09:40:15"
    },
    "daftar_antrean_berikutnya": [
      {
        "antrean_id": 40,
        "antrean_nomor": "UM-007",
        "antrean_angka": 7,
        "poli_id": 1,
        "poli_nama": "Poli Umum",
        "nama_loket": "Loket 1",
        "dokter_nama": "dr. Andi Pratama, Sp.PD",
        "status": "menunggu"
      }
    ]
  }
}
```

---

### 3.4 Admin Loket: Cari Pasien, QR Check-in & Walk-in Registration (US-08)

#### 3.4.1 Cari Data Pasien Lama (`GET|POST /api/loket/pasien/cari`)

> **Implementasi**: `backend/routes/api.php` (grup `jwt.auth` + `role:staf`) → `backend/app/Http/Controllers/Api/LoketController.php::cariPasien()` → `backend/app/Models/User.php` & `backend/app/Models/Pasien.php`
- **Endpoint**: `GET|POST /api/v1/loket/pasien/cari` *(alias: `/api/loket/pasien/cari`, `/api/loket/pasien/cari-nik`)*
- **Akses**: `Bearer Token` (`role:staf`)
- **Deskripsi**: Mengambil `pasien_user_id` dan profil pasien lama agar pendaftaran walk-in tidak terkena error duplikasi NIK.
- **Parameter**:
  - `?nik=3372020912254658`: Pencarian persis menggunakan NIK (mengembalikan single object pada `data` atau HTTP `404` jika tidak ada).
  - `?q=Yusuf`: Pencarian bebas menggunakan NIK, nama, atau No. RM (mengembalikan array `data`).
- **Response Berhasil (`200 OK` - Pencarian `?nik=...`)**:
```json
{
  "status": "success",
  "message": "Data pasien ditemukan.",
  "data": {
    "pasien_user_id": "USR-PAS-0001",
    "user_id": "USR-PAS-0001",
    "nama": "Yusuf Hidayat",
    "nik": "3372020912254658",
    "nowa": "081234567890",
    "email": "lintarkertapati@student.uns.ac.id",
    "norm": "RM-2026-0001",
    "jeniskelamin": "Laki-laki",
    "tgllahir": "2025-12-09",
    "alamat": "Jl. Ir. Sutami No. 36A",
    "nobpjs": "0001136505587",
    "goldarah": "O",
    "alergiobat": null,
    "matches": [ ... ]
  }
}
```

#### 3.4.2 Scan QR Check-in Pasien di Loket

> **Implementasi**: `backend/routes/api.php` (grup `jwt.auth` + `role:staf`) → `backend/app/Http/Controllers/Api/LoketController.php::checkInQr()` → `backend/app/Models/Antrean.php`
- **Endpoint**: `POST /api/v1/loket/checkin-qr` *(alias: `/api/loket/checkin-qr`)*
- **Akses**: `Bearer Token` (`role:staf`)
- **Payload Request**: `{ "qr_code": "KLN-QR-A9F7B12C84E6D012" }`
- **Response Berhasil (`200 OK`)**: Mengubah status dari `menunggu_checkin` menjadi `menunggu`.

#### 3.4.3 Pendaftaran Pasien Walk-in & Tiket Termal

> **Implementasi**: `backend/routes/api.php` (grup `jwt.auth` + `role:staf`) → `backend/app/Http/Controllers/Api/LoketController.php::pendaftaranWalkin()` → `backend/app/Services/QuotaEngineService.php::{getDoctorQuotaStatus,allocateQueueNumber,generateQrCodeToken}()` → `backend/app/Models/User.php`, `backend/app/Models/Pasien.php`, `backend/app/Models/Antrean.php`
- **Endpoint**: `POST /api/v1/loket/pendaftaran-walkin` *(alias: `/api/loket/pendaftaran-walkin`)*
- **Akses**: `Bearer Token` (`role:staf`)
- **Payload Pasien Lama**: `{ "pasien_user_id": "USR-PAS-0001", "dokter_user_id": "USR-DOC-001", "keluhan": "Kontrol" }`
- **Payload Pasien Baru**:
```json
{
  "nik": "3372021504900003",
  "nama": "Siti Rahmawati",
  "nowa": "081299887755",
  "email": "siti.rahma@gmail.com",
  "jeniskelamin": "Perempuan",
  "tgllahir": "1990-04-15",
  "alamat": "Jl. Adi Sucipto No. 12, Surakarta",
  "dokter_user_id": "USR-DOC-001",
  "keluhan": "Sakit kepala berdenyut"
}
```
- **Response Berhasil (`201 Created`)**: Langsung menghasilkan nomor antrean berstatus `menunggu` dan data cetak printer termal.
- **Aturan Kuota**: Kuota dokter hari itu diperiksa di dalam transaksi dengan *row lock*, sehingga pendaftaran walk-in dan booking online tidak dapat melebihi kuota meskipun diproses bersamaan. Jika kuota penuh, respons `422` dengan pesan `"Kuota dokter untuk tanggal ini telah penuh (...)"`.

#### 3.4.4 Monitoring Antrean Loket Hari Ini

> **Implementasi**: `backend/routes/api.php` (grup `jwt.auth` + `role:staf`) → `backend/app/Http/Controllers/Api/LoketController.php::antreanHariIni()` → `backend/app/Models/Antrean.php`
- **Endpoint**: `GET /api/v1/loket/antrean-hari-ini` *(alias: `/api/loket/antrean-hari-ini`)*
- **Query Params**: `?poli_id=1&status=menunggu` *(opsional)*

---

### 3.5 Admin Loket & Dokter: Pemanggilan Antrean Multi-Channel & Kontrol Status (US-04)

#### 3.5.1 Panggil Antrean (`panggil`) & Panggil Ulang (`panggil-ulang`)

> **Implementasi**: `backend/routes/api.php` (grup `jwt.auth` + `role:staf`) → `backend/app/Http/Controllers/Api/LoketController.php::panggil()` / `panggilUlang()` → `backend/app/Models/Antrean.php`
- **Endpoint**:
  - `POST /api/v1/loket/antrean/{id}/panggil`
  - `POST /api/v1/loket/antrean/{id}/panggil-ulang`
- **Akses**: `Bearer Token` (`role:staf`)
- **Efek Sistem**: Memperbarui status menjadi `dipanggil`, menambah `antrean_panggilan_ke`, dan menghasilkan `teks_tts` untuk Display TV.
- **Response Berhasil (`200 OK`)**:
```json
{
  "status": "success",
  "message": "Antrean UM-009 berhasil dipanggil (panggilan ke-1).",
  "data": {
    "antrean_id": 42,
    "antrean_nomor": "UM-009",
    "antrean_status": "dipanggil",
    "antrean_panggilan_ke": 1,
    "waktu_panggil": "08:45:10",
    "teks_tts": "Nomor antrean UM-009, silakan menuju Poli Umum."
  }
}
```

#### 3.5.2 Lewati Antrean (`lewati`)

> **Implementasi**: `backend/routes/api.php` (grup `jwt.auth` + `role:staf`) → `backend/app/Http/Controllers/Api/LoketController.php::lewati()` → `backend/app/Models/Antrean.php`
- **Endpoint**: `POST /api/v1/loket/antrean/{id}/lewati`
- **Akses**: `Bearer Token` (`role:staf`)
- **Response Berhasil (`200 OK`)**: Mengubah status menjadi `dilewati`.

#### 3.5.3 Mulai Periksa / Layani Antrean (`layani`)

> **Implementasi**: `backend/routes/api.php` (grup `jwt.auth` + `role:staf,dokter`) → `backend/app/Http/Controllers/Api/LoketController.php::layani()` → `backend/app/Models/Antrean.php` & `backend/app/Models/Dokter.php`
- **Endpoint**:
  - `POST /api/v1/loket/antrean/{id}/layani` *(Akses: `role:staf` maupun `role:dokter`)*
  - `POST /api/v1/dokter/antrean/{id}/layani` *(Rute khusus `role:dokter`)*
- **Aturan**: Jika dipanggil oleh `dokter`, sistem memastikan antrean tersebut memang ditugaskan kepada dokter yang sedang login (`403 Forbidden` jika milik dokter lain). Mengubah status menjadi `sedang_diperiksa`.
- **Response Berhasil (`200 OK`)**:
```json
{
  "status": "success",
  "message": "Antrean UM-009 sedang dalam pemeriksaan dokter.",
  "data": {
    "antrean_id": 42,
    "antrean_nomor": "UM-009",
    "antrean_status": "sedang_diperiksa"
  }
}
```

#### 3.5.4 Tandai Antrean Selesai dari Loket Admin (`selesai`)

> **Implementasi**: `backend/routes/api.php` (grup `jwt.auth` + `role:staf`) → `backend/app/Http/Controllers/Api/LoketController.php::selesai()` → `backend/app/Models/Antrean.php`
- **Endpoint**: `POST /api/v1/loket/antrean/{id}/selesai`
- **Akses**: `Bearer Token` (`role:staf`)
- **Deskripsi**: Admin loket dapat menandai antrean selesai secara langsung tanpa menunggu form EMR dokter apabila diperlukan.
- **Response Berhasil (`200 OK`)**:
```json
{
  "status": "success",
  "message": "Antrean UM-009 telah ditandai selesai.",
  "data": {
    "antrean_id": 42,
    "antrean_nomor": "UM-009",
    "antrean_status": "selesai",
    "waktu_selesai": "09:20:15"
  }
}
```

---

### 3.6 Dokter Poliklinik: Antrean & Rekam Medis AES-256 (US-05)

#### 3.6.1 Daftar Pasien Dokter Hari Ini

> **Implementasi**: `backend/routes/api.php` (grup `jwt.auth` + `role:dokter`) → `backend/app/Http/Controllers/Api/DokterPoliController.php::antreanHariIni()` → `backend/app/Models/Antrean.php` & `backend/app/Models/Dokter.php`
- **Endpoint**: `GET /api/v1/dokter/antrean-hari-ini` *(alias: `/api/dokter/antrean-hari-ini`)*
- **Akses**: `Bearer Token` (`role:dokter`)
- **Query Params**: `?status=menunggu` *(opsional)*

#### 3.6.2 Riwayat Pasien (AES-256 Decrypted)

> **Implementasi**: `backend/routes/api.php` (grup `jwt.auth` + `role:dokter`) → `backend/app/Http/Controllers/Api/DokterPoliController.php::riwayatPasien()` → `backend/app/Models/Antrean.php`, `backend/app/Models/Pasien.php`, `backend/app/Models/RekamMedis.php`
- **Endpoint**: `GET /api/v1/dokter/pasien/{pasien_user_id}/rekam-medis`
- **Akses**: `Bearer Token` (`role:dokter`)
- **Response Berhasil (`200 OK`)**: Mengembalikan biodata alergi/gol. darah pasien serta daftar `riwayat` terdekripsi termasuk `keluhan`, `diagnosa`, `tanda_vital`, `tindakan`, `resep_obat`, dan `catatan_dokter`.

#### 3.6.3 Simpan Pemeriksaan & Enkripsi AES-256

> **Implementasi**: `backend/routes/api.php` (grup `jwt.auth` + `role:dokter`) → `backend/app/Http/Controllers/Api/DokterPoliController.php::simpanPemeriksaan()` → `backend/app/Models/RekamMedis.php` (cast `encrypted` = AES-256 via `APP_KEY`) & `backend/app/Models/Antrean.php` di dalam `DB::transaction`
- **Endpoint**: `POST /api/v1/dokter/rekam-medis` *(alias: `/api/dokter/rekam-medis`)*
- **Akses**: `Bearer Token` (`role:dokter`)
- **Payload Request**:
```json
{
  "antrean_id": 42,
  "keluhan": "Demam tinggi 38.5 C disertai batuk berdahak kuning kehijauan",
  "diagnosa": "J06.9 - Acute upper respiratory infection, unspecified",
  "tanda_vital": "TD: 120/80 mmHg, Nadi: 84 bpm, Suhu: 38.5 C, RR: 20 x/m",
  "tindakan": "Pemeriksaan fisis toraks, edukasi istirahat cukup",
  "resep_obat": "Amoxicillin 500mg 3x1 (5 hari), Paracetamol 500mg 3x1",
  "catatan_dokter": "Istirahat cukup 3 hari, kembali kontrol bila demam tidak turun."
}
```
- **Response Berhasil (`201 Created`)**:
```json
{
  "status": "success",
  "message": "Pemeriksaan pasien Budi Santoso selesai. Rekam medis berhasil dienkripsi dan disimpan.",
  "data": {
    "rekam_medis_id": 15,
    "antrean_nomor": "UM-009",
    "antrean_status": "selesai",
    "tanggal": "2026-11-29",
    "pasien_nama": "Budi Santoso",
    "dokter_nama": "dr. Andi Pratama, Sp.PD",
    "poli_nama": "Poli Umum",
    "keluhan": "Demam tinggi 38.5 C disertai batuk berdahak kuning kehijauan",
    "diagnosa": "J06.9 - Acute upper respiratory infection, unspecified",
    "tanda_vital": "TD: 120/80 mmHg, Nadi: 84 bpm, Suhu: 38.5 C, RR: 20 x/m",
    "tindakan": "Pemeriksaan fisis toraks, edukasi istirahat cukup",
    "resep_obat": "Amoxicillin 500mg 3x1 (5 hari), Paracetamol 500mg 3x1",
    "catatan_dokter": "Istirahat cukup 3 hari, kembali kontrol bila demam tidak turun.",
    "waktu_selesai": "09:15:00"
  }
}
```

---

### 3.7 Pasien: Portal Mandiri Riwayat Rekam Medis Pribadi (US-07)

#### 3.7.1 Daftar Riwayat Rekam Medis Pribadi

> **Implementasi**: `backend/routes/api.php` (grup `jwt.auth` + `role:pasien`) → `backend/app/Http/Controllers/Api/PatientMedicalRecordController.php::riwayatMedis()` → `backend/app/Models/RekamMedis.php`
- **Endpoint**: `GET /api/v1/pasien/riwayat-medis` *(alias: `/api/pasien/riwayat-medis`)*
- **Akses**: `Bearer Token` (`role:pasien`)
- **Response Berhasil (`200 OK`)**:
```json
{
  "status": "success",
  "data": {
    "total": 1,
    "riwayat": [
      {
        "rekam_medis_id": 15,
        "tanggal": "2026-11-29",
        "pasien": { "user_id": "USR-PAS-0001", "norm": "RM-2026-0001", "nama": "Yusuf Hidayat" },
        "poli": { "poli_id": 1, "poli_nama": "Poli Umum" },
        "dokter": { "dokter_user_id": "USR-DOC-001", "nama": "dr. Andi Pratama, Sp.PD", "spesialisasi": "Penyakit Dalam" },
        "keluhan": "Demam tinggi 38.5 C disertai batuk berdahak",
        "diagnosa": "J06.9 - Acute upper respiratory infection, unspecified",
        "tanda_vital": "TD: 120/80 mmHg, Nadi: 84 bpm, Suhu: 38.5 C",
        "tindakan": "Pemeriksaan fisis toraks, edukasi istirahat cukup",
        "resep_obat": "Amoxicillin 500mg 3x1, Paracetamol 500mg 3x1",
        "catatan_dokter": "Istirahat cukup 3 hari, kembali kontrol bila demam tidak turun.",
        "waktu_pemeriksaan": "2026-11-29 09:15:00"
      }
    ]
  }
}
```

#### 3.7.2 Detail Berkas Rekam Medis Pribadi

> **Implementasi**: `backend/routes/api.php` (grup `jwt.auth` + `role:pasien`) → `backend/app/Http/Controllers/Api/PatientMedicalRecordController.php::detailMedis()` → `backend/app/Models/RekamMedis.php`
- **Endpoint**: `GET /api/v1/pasien/riwayat-medis/{id}`
- **Akses**: `Bearer Token` (`role:pasien`)
- **Otorisasi**: Mengembalikan `403 Forbidden` jika pasien mengakses rekam medis pasien lain.

---

### 3.8 Admin: Pengelolaan Akun Dokter, Jadwal Praktik & Kuota (US-06)

#### 3.8.1 Daftar & Tambah Akun Dokter Baru (`GET|POST /api/admin/dokter`)

> **Implementasi**: `backend/routes/api.php` (grup `jwt.auth` + `role:staf`) → `backend/app/Http/Controllers/Api/AdminDokterController.php::index()` / `store()` → `backend/app/Models/Dokter.php`, `backend/app/Models/User.php`, `backend/app/Models/Poli.php`
- **Lihat Dokter**: `GET /api/v1/admin/dokter` *(alias: `/api/admin/dokter`)*
- **Tambah Dokter Baru**: `POST /api/v1/admin/dokter` *(alias: `/api/admin/dokter`)*
- **Akses**: `Bearer Token` (`role:staf`)
- **Payload Request (`POST /api/admin/dokter`)**:
  | Field | Tipe | Aturan Validasi | Keterangan |
  | :--- | :--- | :--- | :--- |
  | `nama` | `string` | `required\|max:150` | Nama lengkap & gelar dokter |
  | `poli_id` | `integer` | `required\|exists:poli,poli_id` | ID poliklinik *(juga menerima alias `dokter_poli_id` / `poli`)* |
  | `sip` | `string` | `required\|max:50\|unique` | Nomor Surat Izin Praktik dokter |
  | `nip` | `string` | `nullable\|max:30\|unique` | Nomor Induk Pegawai dokter |
  | `nik` | `string` | `nullable\|digits:16\|unique` | Opsional; jika kosong sistem generate pengenal unik 16 digit |
  | `nowa` | `string` | `nullable\|min:9\|max:15` | Nomor WhatsApp dokter (default `080000000000`) |
  | `email` | `string` | `nullable\|email\|unique` | Email dokter untuk login |
  | `spesialisasi` | `string` | `nullable\|max:100` | Spesialisasi (default nama poliklinik) |
  | `kuota_harian` | `integer` | `nullable\|min:1\|max:200` | Kuota default harian (default `25`) |
  | `password` | `string` | `nullable\|min:8` | Password awal (default `Dokter123!`) |

```json
{
  "nip": "198805122026011002",
  "nama": "dr. Clara Wijaya, Sp.A",
  "poli_id": 3,
  "sip": "503/SIP.09/DKS/2026",
  "spesialisasi": "Kesehatan Anak",
  "kuota_harian": 30,
  "email": "dr.clara@kliniku.id"
}
```
- **Response Berhasil (`201 Created`)**:
```json
{
  "status": "success",
  "message": "Akun dokter dr. Clara Wijaya, Sp.A berhasil ditambahkan.",
  "data": {
    "dokter_user_id": "USR-DOC-006",
    "nip": "198805122026011002",
    "nik": "1988051220260110",
    "nama": "dr. Clara Wijaya, Sp.A",
    "nowa": "080000000000",
    "email": "dr.clara@kliniku.id",
    "sip": "503/SIP.09/DKS/2026",
    "spesialisasi": "Kesehatan Anak",
    "kuota_harian": 30,
    "poli": { "poli_id": 3, "poli_nama": "Poli KIA" }
  }
}
```

#### 3.8.2 Lihat Jadwal, Kuota & Kuota Terpakai Dokter

> **Implementasi**: `backend/routes/api.php` (grup `jwt.auth` + `role:staf`) → `backend/app/Http/Controllers/Api/AdminJadwalController.php::index()` → `backend/app/Models/Jadwal.php` & `backend/app/Models/Antrean.php` → `backend/app/Services/QuotaEngineService.php::getDayName()
- **Endpoint**: `GET /api/v1/admin/jadwal` *(alias: `/api/admin/jadwal`)*
- **Akses**: `Bearer Token` (`role:staf`)
- **Query Params**: `?poli_id=1&hari=1&status=aktif&tanggal=2026-11-30` *(opsional)*
- **Response Berhasil (`200 OK`)**:
```json
{
  "status": "success",
  "data": {
    "total": 5,
    "jadwal": [
      {
        "jadwal_id": 1,
        "dokter": {
          "dokter_user_id": "USR-DOC-001",
          "nip": "198205122010011001",
          "sip": "503/SIP.01/DKS/2023",
          "nama": "dr. Andi Pratama, Sp.PD",
          "spesialisasi": "Penyakit Dalam",
          "poli": "Poli Umum"
        },
        "hari_angka": 1,
        "hari_nama": "Senin",
        "jam_mulai": "08:00:00",
        "jam_selesai": "12:00:00",
        "kuota": 25,
        "kuota_terpakai": 6,
        "sisa_kuota": 19,
        "tanggal_referensi": "2026-11-30",
        "status": "aktif",
        "keterangan_cuti": null
      }
    ]
  }
}
```

#### 3.8.3 Tambah & Update Jadwal, Kuota & Keterangan Cuti

> **Implementasi**: `backend/routes/api.php` (grup `jwt.auth` + `role:staf`) → `backend/app/Http/Controllers/Api/AdminJadwalController.php::store()` / `update()` → `backend/app/Models/Jadwal.php` (+ `QuotaEngineService::getDayName()`)
- **Tambah Jadwal**: `POST /api/v1/admin/jadwal`
- **Update Jadwal**: `PUT /api/v1/admin/jadwal/{id}`
- **Payload Request (`PUT /api/admin/jadwal/{id}`)**:
```json
{
  "kuota": 35,
  "status": "cuti",
  "keterangan_cuti": "Konferensi Nasional IDI 2026"
}
```
- **Response Berhasil (`200 OK`)**:
```json
{
  "status": "success",
  "message": "Jadwal praktik dan kuota dokter berhasil diperbarui.",
  "data": {
    "jadwal_id": 1,
    "dokter_nama": "dr. Andi Pratama, Sp.PD",
    "hari": "Senin",
    "jam_mulai": "08:00:00",
    "jam_selesai": "12:00:00",
    "kuota": 35,
    "status": "cuti",
    "keterangan_cuti": "Konferensi Nasional IDI 2026"
  }
}
```

#### 3.8.4 Hapus Jadwal Praktik Dokter

> **Implementasi**: `backend/routes/api.php` (grup `jwt.auth` + `role:staf`) → `backend/app/Http/Controllers/Api/AdminJadwalController.php::destroy()` → `backend/app/Models/Jadwal.php` & `backend/app/Models/Antrean.php`
- **Endpoint**: `DELETE /api/v1/admin/jadwal/{id}`
- **Aturan**: Jika masih terdapat antrean aktif pada jadwal tersebut (`>= hari ini`), penghapusan ditolak (`422`) dan admin disarankan mengubah status menjadi `cuti` atau `tutup`.

---

### 3.9 Admin: Rekapitulasi Laporan Kunjungan & Export CSV (US-09)

#### 3.9.1 Agregasi Metrik & Rekap Kunjungan

> **Implementasi**: `backend/routes/api.php` (grup `jwt.auth` + `role:staf`) → `backend/app/Http/Controllers/Api/LaporanController.php::laporanKunjungan()` → `backend/app/Models/Antrean.php`
- **Endpoint**: `GET /api/v1/admin/laporan-kunjungan` *(alias: `/api/admin/laporan-kunjungan`)*
- **Akses**: `Bearer Token` (`role:staf`)
- **Query Params**: `?tanggal_mulai=2026-11-01&tanggal_selesai=2026-11-29&poli_id=1&jenis=online&status=selesai`
- **Response Berhasil (`200 OK`)**:
```json
{
  "status": "success",
  "data": {
    "periode": { "tanggal_mulai": "2026-11-01", "tanggal_selesai": "2026-11-29" },
    "ringkasan": {
      "total_kunjungan": 142,
      "kunjungan_selesai": 128,
      "kunjungan_dilewati": 8,
      "kunjungan_batal": 6,
      "rata_rata_per_hari": 17.8
    },
    "statistik": {
      "per_status": { "selesai": 128, "dilewati": 8, "batal": 6 },
      "per_jenis": { "online": 95, "walkin": 47 },
      "per_poli": { "Poli Umum": 78, "Poli Gigi & Mulut": 34 },
      "per_tanggal": { "2026-11-29": 15 }
    },
    "daftar_kunjungan": [
      {
        "antrean_id": 42,
        "tanggal": "2026-11-29",
        "nomor_antrean": "UM-009",
        "angka_antrean": 9,
        "jenis": "online",
        "status": "selesai",
        "norm": "RM-2026-0001",
        "user_nik": "3372020912254658",
        "nik": "3372020912254658",
        "nama_pasien": "Yusuf Hidayat",
        "usia": 25,
        "jenis_kelamin": "Laki-laki",
        "poli": "Poli Umum",
        "dokter": "dr. Andi Pratama, Sp.PD",
        "waktu_checkin": "08:15:20",
        "waktu_panggil": "08:45:10",
        "waktu_selesai": "09:15:00"
      }
    ]
  }
}
```

#### 3.9.2 Export Rekapitulasi Laporan Format CSV

> **Implementasi**: `backend/routes/api.php` (grup `jwt.auth` + `role:staf`) → `backend/app/Http/Controllers/Api/LaporanController.php::exportCsv()` → `backend/app/Models/Antrean.php`
- **Endpoint**: `GET /api/v1/admin/laporan-kunjungan/export` *(alias: `/api/admin/laporan-kunjungan/export`)*
- **Akses**: `Bearer Token` (`role:staf`)
- **Headers**: `Content-Type: text/csv; charset=UTF-8`, `Content-Disposition: attachment; filename="rekap-kunjungan-kliniku-{start}-sd-{end}.csv"` (dilengkapi UTF-8 BOM untuk kompatibilitas Microsoft Excel).

---

## 4. Arsitektur Keamanan & Enkripsi Data

1. **Password Hashing (`bcrypt`)**: Password di-hash menggunakan bcrypt (12 rounds) dan disembunyikan dari serialisasi model via `$hidden = ['user_password']`.
2. **Google reCAPTCHA v2**: Memblokir bot dan *credential stuffing* pada endpoint `/login`.
3. **JWT Bearer Token (HS256)**: Diterbitkan langsung setelah kredensial valid, berlaku 24 jam, dan diverifikasi middleware `jwt.auth` pada setiap request terproteksi.
4. **Enkripsi Simetris AES-256 (Mandat UU PDP No. 27/2022)**: Seluruh field klinis sensitif pada tabel `rekam_medis` (`keluhan`, `diagnosa`, `tanda_vital`, `tindakan`, `resep_obat`, `catatan_dokter`) dienkripsi dengan cipher **AES-256-CBC** pada lapisan model Eloquent (`encrypted` cast) menggunakan `APP_KEY`.
5. **SQL Injection Prevention**: Seluruh query database menggunakan parameterized prepared statements via PDO / Eloquent ORM.
6. **Rate Limiting**: `/login` (5/menit), `/forgot-password` & `/reset-password` (5/menit), API umum (60/menit).

---

## 5. Alur Integrasi Frontend (End-to-End Workflows)

1. **Pasien — Profil & Keamanan**:
   - `GET /api/me` -> tampilkan profil & No. RM -> `PUT /api/me` untuk simpan nama/WA/alamat -> `PUT /api/me/password` untuk ubah kata sandi.
2. **Pasien — Booking & Reschedule**:
   - `GET /api/booking/dokter` -> `POST /api/booking/cek-kuota` -> `POST /api/booking` (terima QR code & email) -> opsional `PUT /api/booking/{id}/ubah-jadwal` (reschedule tanpa mengubah kode QR e-tiket) atau `POST /api/booking/{id}/batal`.
3. **Admin Loket — Walk-in Pasien Lama/Baru & Pemanggilan**:
   - `GET /api/loket/pasien/cari?nik=...` untuk memperoleh `pasien_user_id` -> `POST /api/loket/pendaftaran-walkin` -> `POST /api/loket/antrean/{id}/panggil` (memicu TV TTS) -> `POST /api/loket/antrean/{id}/layani` -> `POST /api/loket/antrean/{id}/selesai`.
4. **Admin — Tambah Dokter & Jadwal Cuti**:
   - `POST /api/admin/dokter` (NIP, nama, poli_id, SIP) -> `POST /api/admin/jadwal` -> `PUT /api/admin/jadwal/{id}` (update kuota, `status: 'cuti'`, `keterangan_cuti`).
5. **Dokter Poli — Pemeriksaan & Rekam Medis**:
   - `GET /api/dokter/antrean-hari-ini` -> `POST /api/dokter/antrean/{id}/layani` (atau `POST /api/loket/antrean/{id}/layani`) -> `GET /api/dokter/pasien/{id}/rekam-medis` -> `POST /api/dokter/rekam-medis` (termasuk `catatan_dokter`, otomatis menandai antrean `selesai`).

---

## 6. Pengujian Otomatis & Verifikasi Sistem (PHPUnit)

```bash
docker compose exec app php artisan test
```

Seluruh 11 suite pengujian otomatis (**65 test cases, 671 assertions**) terverifikasi **100% PASS**:
- `Tests\Unit\ExampleTest` (1 test)
- `Tests\Feature\AdminJadwalAndLaporanTest` (6 tests)
- `Tests\Feature\AuthLoginTest` (16 tests)
- `Tests\Feature\BookingTest` (7 tests)
- `Tests\Feature\DokterPoliAndRekamMedisTest` (2 tests — memverifikasi enkripsi AES-256 langsung pada raw DB termasuk `catatan_dokter`)
- `Tests\Feature\ExampleTest` (1 test)
- `Tests\Feature\LoketTest` (7 tests)
- `Tests\Feature\PasswordResetTest` (6 tests — single-use `reset_token`, validasi sesi kedaluwarsa)
- `Tests\Feature\PatientRegistrationTest` (6 tests)
- `Tests\Feature\QueueTrackerTest` (4 tests)
- `Tests\Feature\SecurityFeaturesTest` (9 tests)
