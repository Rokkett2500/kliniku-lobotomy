# Panduan Lengkap Deployment KLINIKU v1.0 ke InfinityFree (`frontend/` + `backend/`)

Panduan teknis dan operasional untuk melakukan deployment **seluruh sistem KLINIKU v1.0** — baik antarmuka **Vue 3 SPA (`frontend/`)** maupun **Laravel 13 REST API + MySQL (`backend/`)** — ke shared hosting **InfinityFree** pada state proyek final.

---

## 1. Arsitektur Deployment Full-Stack di InfinityFree

> [!CAUTION]
> **Aturan Keras Server InfinityFree**:
> 1. InfinityFree **otomatis menghapus semua berkas yang diletakkan di luar folder `/htdocs`** dan memberlakukan pembatasan PHP `open_basedir`.
> 2. Oleh karena itu, **hasil build `frontend/dist/` dan folder inti `backend/` harus digabungkan di dalam satu folder `/htdocs`** pada domain yang sama, dengan proteksi keamanan ketat melalui file **`.htaccess`**.

### Keuntungan Strategi Same-Origin (`/htdocs`)
- **Zero-CORS Issues**: Frontend (`https://kliniku.infinityfreeapp.com`) dan Backend API (`https://kliniku.infinityfreeapp.com/api/...`) berjalan di **origin yang sama**, sehingga tidak ada masalah *CORS preflight* atau pemblokiran browser.
- **Satu Paket Deployment**: Routing `.htaccess` otomatis memisahkan request `/api/*` (diteruskan ke Laravel `index.php`) dari request halaman UI Vue (`/login`, `/beranda`, `/admin`, `/dokter`, `/tv` yang diteruskan ke `index.html`).

### Peta Struktur Direktori di Server `/htdocs/`
```text
/htdocs/                                <-- Web Root Publik InfinityFree
├── .htaccess                           <-- Pelindung folder privat Laravel + Router API vs Vue SPA
├── .env                                <-- Kredensial MySQL InfinityFree, APP_KEY, JWT, SMTP (diblokir HTTP 403)
├── index.php                           <-- Front Controller Laravel yang disesuaikan path-nya untuk /htdocs
│
├── index.html                          <-- Entry point SPA Vue 3 (dari frontend/dist/index.html)
├── logo-kliniku.png                    <-- Favicon & logo statis (dari frontend/dist/logo-kliniku.png)
├── assets/                             <-- Bundle JS & CSS hasil build Vite (dari frontend/dist/assets/)
│   ├── index-xxxx.js
│   └── index-xxxx.css
│
├── app/                                <-- Kode Backend: Controllers, Models, Middleware, Mail, Services
├── bootstrap/                          <-- Inisialisasi Laravel & folder cache/ (CHMOD 775/777)
├── config/                             <-- Konfigurasi Laravel
├── database/                           <-- Migrations & Seeders (tanpa file .sql)
├── resources/                          <-- Template email Blade (resources/views/emails/*.blade.php)
├── routes/                             <-- Definisi rute API (routes/api.php & console.php)
├── storage/                            <-- Sesi, cache, log (CHMOD 775/777)
└── vendor/                             <-- Dependensi Composer produksi (--no-dev)
```

---

## 2. Checklist Prasyarat & Batasan Kritis InfinityFree

Sebelum memulai proses *build* dan *upload*, periksa 4 hal penting berikut agar tidak menemui kegagalan saat runtime:

1. **Versi PHP Wajib `>= 8.3`**
   - File `backend/vendor/composer/platform_check.php` dan `backend/composer.json` mensyaratkan `"php": "^8.3 || ^8.4"` (`PHP_VERSION_ID >= 80300`) untuk Laravel 13.
   - **Tindakan Wajib**: Masuk ke **InfinityFree Control Panel → Alter PHP Config** dan pilih **PHP 8.3** (atau versi tertinggi >= 8.3 yang tersedia pada akun Anda). Jika server masih memakai PHP 8.2 ke bawah, aplikasi akan menampilkan error HTTP 500 `Your Composer dependencies require a PHP version >= 8.3.0`.
2. **Domain Google reCAPTCHA v2**
   - Login menggunakan Google reCAPTCHA v2 (`RECAPTCHA_SITE_KEY=6LfEiisuAAAAAM1dgo05Kv4IqPwYUF5NTWbDUN9V`).
   - **Tindakan Wajib**: Daftarkan domain InfinityFree Anda (contoh: `namadomain.infinityfreeapp.com`) pada **Google reCAPTCHA Admin Console** untuk key tersebut, agar widget "Saya bukan robot" tidak memunculkan error *Invalid domain for site key*.
3. **Batas Ukuran File & Jumlah Inode**
   - File Manager web InfinityFree membatasi ukuran upload tunggal ~10 MB; FTP FileZilla lebih stabil untuk banyak file.
   - **Dilarang keras meng-upload `frontend/node_modules/` (~96 MB), `.git/`, `tests/`, dan `docs/`**.
4. **Konektivitas Outbound SMTP (`smtp.gmail.com:587`)**
   - Sebagian server shared hosting gratis InfinityFree memblokir port SMTP keluar (`587`/`465`) untuk mencegah penyalahgunaan spam.
   - Email dipakai untuk e-tiket booking dan notifikasi antrean. Lakukan *smoke test* kunjungan setelah deploy; jika hosting memblokir port 587, pertimbangkan layanan SMTP HTTP API (Resend/Postmark yang didukung Laravel) atau VPS/PaaS untuk host backend.

---

## 3. Persiapan Paket Produksi (Staging di Mesin Lokal)

Agar workspace pengembangan lokal (`backend/` & `frontend/` beserta Docker-nya) tidak rusak oleh perubahan `.htaccess`, `index.php`, atau `vendor --no-dev`, buatlah folder sementara **`deploy_stage/`** di mesin lokal (dan hapus kembali setelah `deploy.zip` jadi).

### Langkah 3.1: Ekspor Dump Database Terbaru (`MySQL 8.4 -> phpMyAdmin InfinityFree`)

> [!WARNING]
> File lama `backend/database/kliniku_dump.sql` (22 Nov) **sudah kedaluwarsa** dan belum mencakup tabel `antrean`, `rekam_medis`, kolom `dokter_nip`, `jadwal_keterangan_cuti`, `rekam_medis_catatan_dokter`, serta pembaruan email Gmail dokter & admin. Anda **wajib mengekspor ulang** dari container MySQL saat ini.

Jalankan perintah berikut dari root proyek `kliniku/`:

```bash
# 1. Pastikan migrasi & seeder terbaru sudah dijalankan di Docker Compose lokal
cd backend
docker compose exec app php artisan migrate:fresh --seed

# 2. Export database lengkap dari service db
docker compose exec -T db mysqldump -ukliniku -psecret kliniku > ../kliniku_production.sql
cd ..

# 3. Konversi collation MySQL 8.4 agar kompatibel dengan phpMyAdmin / MariaDB InfinityFree
sed -i 's/utf8mb4_0900_ai_ci/utf8mb4_unicode_ci/g' kliniku_production.sql
```

Simpan `kliniku_production.sql` untuk di-import via browser ke phpMyAdmin InfinityFree (jangan dimasukkan ke `deploy.zip`).

---

### Langkah 3.2: Build Frontend Vue 3 untuk Produksi

Pada `frontend/src/services/api.js`, URL API dibaca dari `import.meta.env.VITE_API_BASE_URL || 'http://localhost:8080/api'`. Agar aplikasi terhubung ke API pada domain InfinityFree yang sama, build Vue dengan `VITE_API_BASE_URL=/api`.

Jalankan di direktori `frontend/`:

```bash
cd frontend
npm ci
VITE_API_BASE_URL=/api npm run build
cd ..
```

Verifikasi bahwa folder `frontend/dist/` telah terbuat berisi `index.html`, `logo-kliniku.png`, dan folder `assets/`.

---

### Langkah 3.3: Merakit Folder Staging `deploy_stage/`

Jalankan rangkaian perintah berikut dari root `kliniku/` untuk menyusun struktur `/htdocs` siap upload:

```bash
# 1. Masuk ke folder backend (lokasi docker-compose.yml; backend/ ter-mount ke /var/www/html)
cd backend

# 2. Buat folder staging bersih di dalam backend/deploy_stage agar terbaca oleh service app
rm -rf ../deploy_stage deploy_stage && mkdir -p deploy_stage

# 3. Salin hasil build Frontend (index.html, assets/, logo-kliniku.png) ke root staging
cp -r ../frontend/dist/* deploy_stage/

# 4. Salin kode Backend yang dibutuhkan di produksi
cp -r app bootstrap config database resources routes composer.json composer.lock deploy_stage/

# 5. Bersihkan file yang tidak perlu dari database/ dan bootstrap/cache/
rm -f deploy_stage/database/kliniku_dump.sql
rm -rf deploy_stage/database/factories
rm -f deploy_stage/bootstrap/cache/*.php

# 6. Buat struktur folder storage/ kosong yang bersih & writable
mkdir -p deploy_stage/storage/app/public \
         deploy_stage/storage/app/private \
         deploy_stage/storage/framework/cache/data \
         deploy_stage/storage/framework/sessions \
         deploy_stage/storage/framework/testing \
         deploy_stage/storage/framework/views \
         deploy_stage/storage/logs

# 7. Install vendor/ khusus produksi (--no-dev) lewat Docker Compose
#    (--no-scripts dipakai karena file artisan & .env tidak disertakan di deploy_stage)
docker compose exec app composer install \
  --no-dev --optimize-autoloader --no-scripts --no-interaction \
  --working-dir=/var/www/html/deploy_stage

# 8. Hapus composer.json & composer.lock lalu pindahkan staging ke root proyek (../deploy_stage)
rm -f deploy_stage/composer.json deploy_stage/composer.lock
mv deploy_stage ../deploy_stage
cd ..
```

> **Catatan**: Semua perintah Docker dijalankan melalui `docker compose exec` dari dalam `backend/` karena `backend/docker-compose.yml` me-mount `.:/var/www/html`. Jika `composer` dan PHP >= 8.3 terpasang di mesin host, Anda juga bisa menjalankan `composer install --no-dev --optimize-autoloader --no-scripts --working-dir=deploy_stage`.

---

### Langkah 3.4: Membuat `deploy_stage/index.php` Khusus `/htdocs`

Karena di InfinityFree tidak ada folder induk di atas `/htdocs`, ubah path `vendor/autoload.php` dan `bootstrap/app.php` pada `deploy_stage/index.php` agar mengarah ke `__DIR__`:

```bash
cat <<'EOF' > deploy_stage/index.php
<?php

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

if (file_exists($maintenance = __DIR__ . '/storage/framework/maintenance.php')) {
    require $maintenance;
}

if (file_exists(__DIR__ . '/vendor/autoload.php')) {
    require __DIR__ . '/vendor/autoload.php';
} else {
    http_response_code(500);
    die('Error: Folder vendor/ tidak ditemukan di /htdocs.');
}

/** @var Application $app */
$app = require_once __DIR__ . '/bootstrap/app.php';

$app->handleRequest(Request::capture());
EOF
```

---

### Langkah 3.5: Membuat `deploy_stage/.htaccess` Full-Stack Router & Security Guard

Buat `deploy_stage/.htaccess` dengan aturan pemisah `/api` vs Vue SPA History Mode sekaligus pemblokir akses HTTP langsung ke folder/file sensitif Laravel:

```bash
cat <<'EOF' > deploy_stage/.htaccess
# ==============================================================================
# KLINIKU Full-Stack (Vue 3 SPA + Laravel 13 API) .htaccess for InfinityFree
# ==============================================================================

DirectoryIndex index.html index.php

<IfModule mod_rewrite.c>
    <IfModule mod_negotiation.c>
        Options -MultiViews -Indexes
    </IfModule>

    RewriteEngine On
    RewriteBase /

    # 1. Forward Authorization Header (Wajib untuk JWT Bearer Auth pada Apache/FastCGI)
    RewriteCond %{HTTP:Authorization} .
    RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]

    # 2. KEAMANAN KRUSIAL: Blokir semua akses HTTP langsung ke folder privat Laravel
    RewriteRule ^(app|bootstrap|config|database|resources|routes|storage|vendor)/ - [F,L]

    # 3. RUTE BACKEND API: Teruskan /api, /api/*, dan /up ke Laravel index.php
    RewriteRule ^(api|up)(/.*)?$ index.php [L,QSA]

    # 4. ASSET STATIS & ROOT: Layani index.html, assets/*.js, assets/*.css, logo-kliniku.png langsung
    RewriteCond %{REQUEST_FILENAME} -f [OR]
    RewriteCond %{REQUEST_FILENAME} -d
    RewriteRule ^ - [L]

    # 5. VUE ROUTER HISTORY MODE: Semua path SPA (/login, /beranda, /admin, /dokter, /tv) -> index.html
    RewriteRule ^ index.html [L]
</IfModule>

# Blokir akses langsung ke file sensitif (.env, .sql, .yml, .log, dll)
<FilesMatch "^\.(env|git|ht|lock|sql|yml|editorconfig)">
    Order allow,deny
    Deny from all
</FilesMatch>

<FilesMatch "\.(sql|log|bak|env)$">
    Order allow,deny
    Deny from all
</FilesMatch>
EOF
```

---

### Langkah 3.6: Menyiapkan `deploy_stage/.env` Produksi

Salin isi berikut ke `deploy_stage/.env`, lalu sesuaikan kredensial MySQL dan domain InfinityFree Anda:

> [!IMPORTANT]
> Gunakan **`APP_KEY` yang sama dengan `backend/.env` lokal** jika data `rekam_medis` terenkripsi AES-256 pada SQL dump ingin tetap terbaca di server produksi. Jika tabel `rekam_medis` di produksi masih kosong, Anda boleh menggunakan `APP_KEY` baru.

```dotenv
APP_NAME=KLINIKU
APP_ENV=production
APP_KEY=ISI_DENGAN_APP_KEY_DARI_BACKEND_ENV_ANDA
APP_DEBUG=false
APP_URL=https://namadomain.infinityfreeapp.com

APP_LOCALE=id
APP_FALLBACK_LOCALE=en

BCRYPT_ROUNDS=12

LOG_CHANNEL=stack
LOG_STACK=single
LOG_LEVEL=error

DB_CONNECTION=mysql
DB_HOST=sqlXXX.infinityfree.com
DB_PORT=3306
DB_DATABASE=if0_xxxxxxxx_kliniku
DB_USERNAME=if0_xxxxxxxx
DB_PASSWORD=PASSWORD_MYSQL_INFINITYFREE_ANDA

SESSION_DRIVER=database
SESSION_LIFETIME=120
SESSION_ENCRYPT=false
SESSION_PATH=/
SESSION_DOMAIN=null

BROADCAST_CONNECTION=log
FILESYSTEM_DISK=local
QUEUE_CONNECTION=database

CACHE_STORE=database

MAIL_MAILER=smtp
MAIL_SCHEME=null
MAIL_HOST=smtp.gmail.com
MAIL_PORT=587
MAIL_USERNAME=lintarkertapati@student.uns.ac.id
MAIL_PASSWORD=wbsuwpicpuccabsl
MAIL_ENCRYPTION=tls
MAIL_FROM_ADDRESS="lintarkertapati@student.uns.ac.id"
MAIL_FROM_NAME="KLINIKU"

RECAPTCHA_SITE_KEY=6LfEiisuAAAAAM1dgo05Kv4IqPwYUF5NTWbDUN9V
RECAPTCHA_SECRET_KEY=6LfEiisuAAAAAEPuGqfaxFfGOtUGHNdZq0djWVkd

JWT_SECRET=qOzfscDArQqhNI8PzEzxNC9I1OwRu/T/mnQO+YY3sco=
JWT_TTL=86400
```

---

### Langkah 3.7: Membuat Arsip `deploy.zip` (Jika Memakai Metode Ekstrak Web)

```bash
cd deploy_stage
7z a -tzip ../deploy.zip ./* ./.htaccess ./.env
cd ..
ls -lh deploy.zip
```

Pastikan ukuran `deploy.zip` di bawah batas unggah web (~10 MB pada File Manager; jika melebihi 10 MB karena `vendor/`, gunakan **Opsi A: Upload via FTP FileZilla** agar tidak terkena batas file tunggal 10 MB atau timeout web unzipper!).

---

## 4. Proses Upload & Setup Database di InfinityFree

### Langkah 4.1: Buat Database & Import `kliniku_production.sql`
1. Buka **Client Area / Control Panel InfinityFree** $\rightarrow$ klik **MySQL Databases**.
2. Buat database baru (misalnya `if0_xxxxxxxx_kliniku`).
3. Catat parameter koneksi:
   - **MySQL Host Name** (`sqlXXX.infinityfree.com`)
   - **MySQL Database Name**
   - **MySQL User Name**
   - **MySQL Password**
4. Klik tombol **phpMyAdmin** di sebelah database tersebut.
5. Pilih database di panel kiri $\rightarrow$ tab **Import** $\rightarrow$ pilih file `kliniku_production.sql` $\rightarrow$ klik **Import / Go**.
6. Pastikan seluruh tabel (`poli`, `user`, `pasien`, `dokter`, `staf`, `jadwal`, `antrean`, `rekam_medis`, `cache`, `sessions`, `jobs`) berhasil ter-import tanpa error.

### Langkah 4.2: Upload Berkas ke `/htdocs`

#### Opsi A: Upload via FTP FileZilla (Direkomendasikan — Paling Stabil)
1. Buka **FileZilla** dan login menggunakan kredensial FTP dari detail akun InfinityFree (`ftpupload.net`, username `if0_xxxxxxxx`, port `21`).
2. Masuk ke direktori remote **`/htdocs`** (hapus file bawaan `index2.html` jika ada).
3. Di menu **Transfer → Transfer Type**, pilih **Binary** (wajib agar aset `.js`/`.png` dan line-ending PHP tidak rusak).
4. Upload seluruh isi folder `deploy_stage/` ke dalam `/htdocs/` (pastikan file tersembunyi `.htaccess` dan `.env` ikut ter-upload — aktifkan *Server -> Force showing hidden files* di FileZilla).
5. **Atur Permissions Folder Writable**:
   - Klik kanan `/htdocs/storage` $\rightarrow$ **File permissions...** $\rightarrow$ isi **`775`** (atau **`777`** bila PHP tidak bisa menulis log/view cache) $\rightarrow$ centang **Recurse into subdirectories** $\rightarrow$ OK.
   - Ulangi langkah yang sama untuk `/htdocs/bootstrap/cache`.

#### Opsi B: Upload via `deploy.zip` + `unzip.php` (Hanya jika ukuran zip < 10 MB)
1. Upload `deploy.zip` beserta `unzip.php` (dari root repositori) ke `/htdocs/`.
2. Akses di browser: `https://namadomain.infinityfreeapp.com/unzip.php`.
3. **WAJIB SEGERA HAPUS** `unzip.php` dan `deploy.zip` dari `/htdocs/` melalui File Manager setelah muncul pesan ekstraksi berhasil.
4. Periksa permission `/htdocs/storage` dan `/htdocs/bootstrap/cache` (`775`/`777`), serta pastikan `.env` memiliki kredensial MySQL InfinityFree yang benar.

### Langkah 4.3: Hapus Folder Staging Lokal (Opsional)
```bash
rm -rf deploy_stage
```

---

## 5. Verifikasi Pasca-Deployment (End-to-End Smoke Test)

Setelah seluruh berkas dan database siap, uji komponen berikut melalui browser:

1. **Uji Keamanan `.htaccess` (Wajib 403 Forbidden)**:
   - Buka `https://namadomain.infinityfreeapp.com/.env` $\rightarrow$ Harus muncul **403 Forbidden** (tidak boleh tampil teks).
   - Buka `https://namadomain.infinityfreeapp.com/app/Models/User.php` $\rightarrow$ Harus muncul **403 Forbidden**.
2. **Uji API Publik**:
   - Buka `https://namadomain.infinityfreeapp.com/api/polis` $\rightarrow$ Harus mengembalikan JSON daftar 5 poliklinik (`"success": true`).
   - Buka `https://namadomain.infinityfreeapp.com/api/display/tv` $\rightarrow$ Harus mengembalikan JSON status TV monitor (`"status": "success"`).
3. **Uji Frontend SPA & Refresh History Mode**:
   - Buka `https://namadomain.infinityfreeapp.com/` $\rightarrow$ Harus tampil halaman **Login KLINIKU** (`LoginView.vue`), lalu tekan **F5 / Refresh** di browser pada halaman `/login`, `/register`, dan `/tv` $\rightarrow$ Tidak boleh 404 Not Found.
4. **Uji Alur Login 3 Role + JWT**:
   - **Pasien**: Login di `/login` dengan NIK `3372020912254658` & password `Pasien123!`, centang reCAPTCHA v2 $\rightarrow$ Pastikan langsung masuk ke `/beranda` dan `GET /api/me` sukses (`200 OK`).
   - **Dokter**: Login di `/login` dengan email `sitinurhaliza4523@gmail.com` & password `Dokter123!` $\rightarrow$ Pastikan masuk ke `/dokter`.
   - **Admin Loket**: Login di `/login` dengan email `rinawijayanti771@gmail.com` & password `Admin123!` $\rightarrow$ Pastikan masuk ke `/admin`.
5. **Uji Lupa Kata Sandi, QR Code & Scanner Kamera**:
   - **Lupa Kata Sandi (`/lupa-kata-sandi`)**: Masukkan NIK `3179093398983928` & email `jakesim0067@gmail.com` + reCAPTCHA $\rightarrow$ pastikan diarahkan ke halaman kata sandi baru, lalu login dengan kata sandi baru.
   - **QR Code & Kamera Scanner**: Pastikan situs diakses melalui **`https://`** (wajib agar izin kamera `html5-qrcode` aktif di browser), buat booking (H+1 s/d H+7) atau unduh e-tiket PDF, lalu uji pemindaian QR lewat **Aktifkan Kamera Scanner** atau **Scan dari Gambar** di `/admin`.

---

## 6. Panduan Troubleshooting Error Umum InfinityFree

| Gejala / Error | Penyebab Utama | Solusi |
| :--- | :--- | :--- |
| **`Composer detected issues: require PHP >= 8.3.0`** | Versi PHP default domain masih <= 8.2. | Buka **Control Panel → Alter PHP Config**, ubah ke **PHP 8.3**. |
| **`#1273 - Unknown collation: 'utf8mb4_0900_ai_ci'`** | File SQL diekspor mentah dari MySQL 8.4 lokal. | Jalankan `sed -i 's/utf8mb4_0900_ai_ci/utf8mb4_unicode_ci/g' kliniku_production.sql` sebelum import. |
| **Frontend memanggil `localhost:8080/api`** | Build Vue dijalankan tanpa menimpa env. | Jalankan ulang `VITE_API_BASE_URL=/api npm run build` lalu upload ulang `dist/`. |
| **404 Not Found saat refresh `/beranda` atau `/admin`** | File `.htaccess` tidak ikut ter-upload atau rewrite SPA salah. | Pastikan `.htaccess` ada di `/htdocs/.htaccess` dan aturan `RewriteRule ^ index.html [L]` terpasang. |
| **401 Unauthorized terus menerus meski Bearer token dikirim** | Apache FastCGI/CGI membuang header `Authorization`. | Pastikan baris `RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]` ada di `.htaccess`. |
| **500 Server Error tanpa detail / gagal tulis session/view** | Permission `storage/` atau `bootstrap/cache/` bukan writable, atau `APP_KEY` kosong. | Set CHMOD `775` / `777` rekursif pada `storage/` & `bootstrap/cache/`, pastikan `APP_KEY` terisi di `.env`. |
| **Widget reCAPTCHA menampilkan *Invalid domain for site key*** | Domain `.infinityfreeapp.com` belum di-whitelist. | Tambahkan domain InfinityFree Anda di Google reCAPTCHA Admin Console. |
| **Email e-tiket / panggilan antrean tidak terkirim** | Firewall outbound port 587/465 pada free hosting InfinityFree memblokir SMTP Gmail. | Pastikan App Password Gmail benar; jika port 587 memang diblokir, gunakan layanan SMTP berbasis HTTPS API atau hosting VPS/PaaS untuk backend. |
