# Panduan Deployment Backend API KLINIKU ke Render + Database TiDB Cloud

Panduan ini men-deploy **hanya folder `backend/`** (Laravel 13 REST API) ke **Render** sebagai layanan API publik, dengan database MySQL-compatible **TiDB Cloud**.

---

## 1. Arsitektur Layanan

```text
[Frontend Vue di InfinityFree / klien lain]
                  │
                  ▼  HTTPS (REST JSON + Bearer JWT)
   https://kliniku-api.onrender.com/api/...
                  │
                  ▼
     Render Web Service (Docker PHP 8.4 + Nginx)
                  │
                  ▼  MySQL protocol + TLS, port 4000
       TiDB Cloud (MySQL-compatible)
```

Render tidak menyediakan MySQL native (hanya PostgreSQL), dan runtime PHP tidak tersedia sebagai runtime native — karena itu backend dijalankan sebagai **Docker Web Service**, dengan database di TiDB Cloud.

---

## 2. Prasyarat

- Repositori GitHub proyek KLINIKU (branch `main`).
- Akun Render dan akun TiDB Cloud (keduanya gratis).
- `mysql` client di mesin lokal untuk import dump (atau gunakan SQL Editor TiDB untuk perintah kecil).
- File dump database terbaru, mis. `if0_43497622_kliniku.sql`.
- `.env` produksi lama Anda (untuk `APP_KEY`, `JWT_SECRET`, kredensial SMTP dan reCAPTCHA).

---

## 3. Bagian A — Menyiapkan Database TiDB Cloud

### A.1 Buat cluster

1. Login ke [tidbcloud.com](https://tidbcloud.com) → **Create Cluster** → pilih tipe gratis (**Starter/Serverless**).
2. Pilih region **Singapore** (sama dengan region Render agar latensi rendah).
3. Tunggu cluster aktif, lalu buka panel **Connect**.

### A.2 Catat kredensial

Dari panel **Connect** ambil:

| Parameter | Nilai TiDB |
| :--- | :--- |
| Host | `gateway01.<region>.prod.aws.tidbcloud.com` (sesuai cluster Anda) |
| Port | **`4000`** (bukan 3306) |
| User | mis. `2xxxxxxxx.root` |
| Password | password yang dibuat saat cluster dibuat |
| CA cert | unduh dari panel Connect, mis. `isrgrootx1.pem` (Serverless) atau `ca.pem` (Dedicated) |

Simpan file CA ke `backend/database/certs/tidb-ca.pem` (sudah disediakan folder + README-nya di repo).

### A.3 Izinkan koneksi

Halaman **Network Access** cluster → tambahkan CIDR `0.0.0.0/0`.
Render free tier tidak memberi IP keluar statis, sehingga allowlist terbuka lebar; TiDB wajib TLS dan Anda harus memakai password kuat.

### A.4 Buat database

Buka **SQL Editor** TiDB, jalankan:

```sql
CREATE DATABASE IF NOT EXISTS kliniku
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

### A.5 Import dump database

Dari mesin lokal (file CA menyesuaikan unduhan Anda):

```bash
mysql --host <DB_HOST> --port 4000 --user <DB_USERNAME> -p \
  --ssl-mode=VERIFY_IDENTITY --ssl-ca=isrgrootx1.pem \
  kliniku < if0_43497622_kliniku.sql
```

Alternatif tanpa data lama: setelah service Render hidup, jalankan migrasi + seeder dari lokal dengan `DB_*` mengarah ke TiDB:

```bash
php artisan migrate:fresh --seed --force
```

> [!IMPORTANT]
> Jika meng-import data lama, gunakan **`APP_KEY` yang sama** dengan `.env` produksi lama. Kolom rekam medis dienkripsi AES-256 dengan `APP_KEY`; kunci berbeda membuat data lama tidak bisa didekripsi.

---

## 4. Bagian B — Berkas Docker yang Sudah Disiapkan

File berikut sudah ada di repo:

| File | Fungsi |
| :--- | :--- |
| `backend/Dockerfile` | Image produksi: PHP 8.4 + Nginx, `composer install --no-dev`, permission `storage`/`bootstrap/cache`, dan hook agar nginx listen di `$PORT` dari Render. |
| `backend/.dockerignore` | Mengecualikan `vendor`, `tests`, `.env`, log/cache agar image kecil dan tidak membocorkan rahasia. |
| `backend/database/certs/README.md` | Petunjuk meletakkan CA certificate TiDB. |

Tidak perlu menambah `render.yaml`; konfigurasi service dilakukan lewat dashboard Render pada langkah berikut.

---

## 5. Bagian C — Membuat Web Service di Render

1. Render Dashboard → **New +** → **Web Service** → hubungkan repositori GitHub KLINIKU.
2. Isi konfigurasi:
   - **Name**: `kliniku-api`
   - **Region**: `Singapore`
   - **Branch**: `main`
   - **Root Directory**: `backend`
   - **Runtime**: `Docker`
   - **Instance Type**: `Free` (catatan: tidur setelah idle) atau `Starter`
   - **Health Check Path**: `/up`
3. Tambahkan **Environment Variables**:

```dotenv
APP_NAME=KLINIKU
APP_ENV=production
APP_KEY=base64:...                # WAJIB sama dengan APP_KEY produksi lama jika import data terenkripsi
APP_DEBUG=false
APP_URL=https://kliniku-api.onrender.com
APP_LOCALE=id
APP_FALLBACK_LOCALE=en

BCRYPT_ROUNDS=12
LOG_CHANNEL=stderr
LOG_LEVEL=error
LARAVEL_AUTO_MIGRATION=0

DB_CONNECTION=mysql
DB_HOST=gateway01.<region>.prod.aws.tidbcloud.com
DB_PORT=4000
DB_DATABASE=kliniku
DB_USERNAME=2xxxxxxxx.root
DB_PASSWORD=<password-tidb>
MYSQL_ATTR_SSL_CA=/var/www/html/database/certs/tidb-ca.pem

SESSION_DRIVER=database
SESSION_LIFETIME=120
CACHE_STORE=database
QUEUE_CONNECTION=database

MAIL_MAILER=smtp
MAIL_HOST=smtp.gmail.com
MAIL_PORT=587
MAIL_USERNAME=lintarkertapati@student.uns.ac.id
MAIL_PASSWORD=<app-password-gmail>
MAIL_ENCRYPTION=tls
MAIL_FROM_ADDRESS=lintarkertapati@student.uns.ac.id
MAIL_FROM_NAME=KLINIKU

RECAPTCHA_SITE_KEY=6LfEiisuAAAAAM1dgo05Kv4IqPwYUF5NTWbDUN9V
RECAPTCHA_SECRET_KEY=6LfEiisuAAAAAEPuGqfaxFfGOtUGHNdZq0djWVkd

JWT_SECRET=<secret-jwt-anda>
JWT_TTL=86400
```

> [!TIP]
> - **Jangan set `PORT`.** Render menyuntikkan `$PORT` sendiri dan hook di `Dockerfile` menyesuaikan listen nginx.
> - `LOG_CHANNEL=stderr` membuat log Laravel tampil di tab **Logs** Render.
> - `LARAVEL_AUTO_MIGRATION=0` mematikan migrasi otomatis saat container start (skema/data sudah di-import manual ke TiDB).
> - `MYSQL_ATTR_SSL_CA` dibaca `config/database.php` (`Mysql::ATTR_SSL_CA`) untuk koneksi TLS ke TiDB.
4. **Create Web Service**, lalu tunggu build Docker dan status **Live**.
5. Aktifkan **Auto-Deploy** agar setiap push ke `main` otomatis di-deploy ulang.

---

## 6. Bagian D — Verifikasi

```bash
# Health check Laravel
curl https://<service>.onrender.com/up

# Endpoint publik + bukti koneksi database
curl https://<service>.onrender.com/api/polis
curl https://<service>.onrender.com/api/booking/dokter
```

Uji juga alur login (reCAPTCHA) dari frontend atau Postman dan pastikan JWT terbit. Untuk notifikasi email (e-tiket/panggilan antrean), cek tab Logs Render bila pengiriman gagal (kemungkinan SMTP diblokir atau App Password salah).

---

## 7. Bagian E — Menghubungkan Frontend ke API Render

API berpindah domain, jadi frontend harus di-build ulang dengan base URL baru:

```bash
cd frontend
VITE_API_BASE_URL=https://<service>.onrender.com/api npm run build
```

Upload ulang isi `frontend/dist/` ke `/htdocs` InfinityFree (lihat `DEPLOYMENT_INFINITYFREE.md`).

CORS tidak perlu dikonfigurasi: default Laravel mengizinkan origin `*` untuk rute `/api/*`, dan autentikasi memakai header `Authorization: Bearer` (bukan cookie), sehingga tidak ada masalah kredensial lintas origin.

---

## 8. Troubleshooting Umum

| Masalah | Penyebab | Solusi |
| :--- | :--- | :--- |
| **502 Bad Gateway** | Container tidak listen di port yang diteruskan Render. | Pastikan tidak men-set `PORT` manual dan hook `05-listen-port` ada di image (cek log build). |
| **`SSL connection is required` saat query** | TiDB menolak koneksi tanpa TLS. | Set `MYSQL_ATTR_SSL_CA` ke path file CA yang benar di dalam container. |
| **`Unknown database` / akses ditolak** | Database belum dibuat atau user tidak punya hak. | Jalankan `CREATE DATABASE` di SQL Editor; cek kredensial dari panel Connect. |
| **Request pertama lambat 30–60 detik** | Free tier Render tidur setelah ~15 menit idle. | Normal; gunakan cron ping ke `/up` atau upgrade ke Starter. |
| **Data rekam medis tidak terbaca** | `APP_KEY` berbeda dari key saat data dienkripsi. | Gunakan kembali `APP_KEY` produksi lama. |
| **Widget reCAPTCHA error pada domain** | Domain frontend belum didaftarkan. | Tambahkan domain frontend di Google reCAPTCHA Admin Console. |
| **Log kosong di dashboard** | `LOG_CHANNEL` bukan `stderr`. | Set `LOG_CHANNEL=stderr`. |

---

## 9. Catatan Kompatibilitas TiDB dengan Skema KLINIKU

- TiDB berjalan normal untuk `enum`, index, `AUTO_INCREMENT`, dan query Eloquent yang dipakai KLINIKU.
- **Foreign key**: TiDB menerima sintaks foreign key tetapi tidak menegakkannya seperti InnoDB. Validasi relasi tetap dilakukan aplikasi.
- **Row locking**: perilaku `SELECT ... FOR UPDATE` TiDB tidak identik dengan InnoDB (tanpa gap lock penuh). Setelah deploy, uji ulang skenario kuota booking (dua pasien memesan slot terakhir bersamaan). Bila oversell muncul lagi, pertimbangkan transaksi `READ COMMITTED` atau counter kuota eksplisit.
- **Cache/session di database**: tabel `cache`, `cache_locks`, dan `sessions` ikut di-import sehingga `CACHE_STORE=database` dan `SESSION_DRIVER=database` langsung berfungsi.

Referensi lengkap endpoint: [API_DOCUMENTATION.md](../../backend/docs/API_DOCUMENTATION.md).
