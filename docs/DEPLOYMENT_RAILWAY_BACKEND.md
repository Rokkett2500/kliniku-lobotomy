# Panduan Deployment Backend KLINIKU ke Railway

Alternatif dari Render untuk men-deploy **hanya folder `backend/`** (Laravel 13 REST API) sebagai layanan API publik. Railway menerima repo GitHub langsung dan membangun image dari `backend/Dockerfile` yang sudah ada.

---

## 1. Arsitektur

```text
[Frontend Vue di InfinityFree / klien lain]
                  │
                  ▼  HTTPS (REST JSON + Bearer JWT)
   https://kliniku-api.up.railway.app/api/...
                  │
                  ▼
   Railway Service (Docker PHP 8.4 + Nginx)
                  │
                  ▼  MySQL protocol + TLS, port 4000
       TiDB Cloud (atau MySQL plugin Railway)
```

---

## 2. Prasyarat

- Repo GitHub KLINIKU dengan `backend/Dockerfile` dan `backend/.dockerignore` (sudah ada).
- Akun Railway (login via GitHub).
- Database siap: TiDB Cloud (lihat `DEPLOYMENT_RENDER_BACKEND.md` bagian 3) **atau** MySQL plugin Railway (alternatif di bagian 6).
- `.env` produksi lama untuk `APP_KEY`, `JWT_SECRET`, SMTP, dan reCAPTCHA.

> Catatan biaya: Railway tidak punya free tier permanen. Akun baru biasanya mendapat trial credit tanpa kartu kredit, setelah itu perlu plan berbayar (Hobby). Cek halaman pricing Railway untuk angka terbaru.

---

## 3. Membuat Project & Service di Railway

1. Login ke [railway.app](https://railway.app) → **New Project**.
2. Pilih **Deploy from GitHub repo** → pilih repo KLINIKU.
3. Buka service yang terbentuk → **Settings**:
   - **Root Directory**: `backend` (penting, karena Dockerfile dan kode backend ada di subfolder ini).
   - **Builder**: biarkan auto-detect; Railway akan memakai `Dockerfile` di root directory.
   - **Healthcheck Path**: `/up`
   - **Healthcheck Timeout**: `300` (build/boot pertama bisa lama).
4. Buka tab **Networking** → **Generate Domain**. Railway membuat domain `https://<nama>.up.railway.app` dan meneruskan trafik ke port container.

> `PORT` **tidak perlu diisi manual**. Railway menyuntikkan `$PORT`, dan hook `05-listen-port` di `backend/Dockerfile` menyesuaikan listen nginx secara otomatis.

---

## 4. Environment Variables

Buka tab **Variables** pada service, lalu tambahkan (Raw Editor lebih cepat):

```dotenv
APP_NAME=KLINIKU
APP_ENV=production
APP_KEY=base64:...                # WAJIB sama dengan APP_KEY produksi lama jika data rekam medis di-import
APP_DEBUG=false
APP_URL=https://<nama>.up.railway.app
APP_LOCALE=id
APP_FALLBACK_LOCALE=en

BCRYPT_ROUNDS=12
LOG_CHANNEL=stderr
LOG_LEVEL=error
LARAVEL_AUTO_MIGRATION=0

DB_CONNECTION=mysql
DB_HOST=<host-tidb>
DB_PORT=4000
DB_DATABASE=kliniku
DB_USERNAME=<user-tidb>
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

Pastikan file CA TiDB sudah ada di `backend/database/certs/tidb-ca.pem` di repo sebelum deploy.

---

## 5. Deploy & Verifikasi

1. Klik **Deploy** (atau push ke branch yang terhubung; Railway bisa auto-deploy).
2. Pantau **Deploy Logs** sampai status sukses.
3. Verifikasi:

   ```bash
   curl https://<nama>.up.railway.app/up
   curl https://<nama>.up.railway.app/api/polis
   curl https://<nama>.up.railway.app/api/booking/dokter
   ```

4. Uji login (reCAPTCHA) dari frontend atau Postman dan pastikan JWT terbit. Email e-tiket dikirim klien dari payload `email_notification`.
5. Hubungkan frontend: build ulang Vue dengan base URL Railway lalu upload `dist/` ke InfinityFree:

   ```bash
   cd frontend
   VITE_API_BASE_URL=https://<nama>.up.railway.app/api npm run build
   ```

---

## 6. Alternatif Database: MySQL Plugin Railway

Jika tidak ingin memakai TiDB:

1. Di project Railway yang sama: **New** → **Database** → **MySQL**.
2. Import dump ke database tersebut (Railway memberi kredensial di tab **Connect**; bisa lewat Navicat atau `mysql` client).
3. Pada service backend, tambahkan reference variable, misalnya:
   - `DB_HOST=${{MySQL.MYSQLHOST}}`
   - `DB_PORT=${{MySQL.MYSQLPORT}}`
   - `DB_DATABASE=${{MySQL.MYSQLDATABASE}}`
   - `DB_USERNAME=${{MySQL.MYSQLUSER}}`
   - `DB_PASSWORD=${{MySQL.MYSQLPASSWORD}}`
4. Hapus `MYSQL_ATTR_SSL_CA` (koneksi internal Railway tidak memakai TLS publik).

Catatan: dump yang sudah dikonversi (`if0_43497622_kliniku_tidb.sql`) tetap kompatibel dengan MySQL; versi asli juga bisa dipakai karena MySQL mendukung `MODIFY ... AUTO_INCREMENT`.

---

## 7. Alternatif: Deploy via Railway CLI

```bash
# Install CLI
npm i -g @railway/cli

# Login & hubungkan folder backend
cd backend
railway login
railway link          # pilih project/service

# Deploy langsung dari mesin lokal
railway up
```

`railway up` mengunggah folder saat ini dan membangun Dockerfile yang sama. Cocok untuk deploy cepat tanpa commit.

---

## 8. Troubleshooting

| Masalah | Penyebab | Solusi |
| :--- | :--- | :--- |
| **Build gagal: Dockerfile tidak ditemukan** | Root Directory belum diatur ke `backend`. | Settings → Root Directory = `backend`. |
| **502 / Application failed to respond** | Container tidak listen di `$PORT` atau belum selesai boot. | Cek Deploy Logs; healthcheck timeout dinaikkan; pastikan tidak men-set `PORT` manual. |
| **`SSL connection is required`** | TiDB menolak koneksi tanpa TLS. | Set `MYSQL_ATTR_SSL_CA` ke path CA yang benar. |
| **Data rekam medis tidak terbaca** | `APP_KEY` berbeda dari key saat enkripsi. | Gunakan `APP_KEY` produksi lama. |
| **Aplikasi lambat saat pertama diakses** | Cold start container. | Normal pada plan kecil; healthcheck + restart policy membantu. |
| **Log tidak muncul** | `LOG_CHANNEL` bukan `stderr`. | Set `LOG_CHANNEL=stderr`. |

---

Referensi API lengkap: [API_DOCUMENTATION.md](../../backend/docs/API_DOCUMENTATION.md).
