# Dokumentasi Fitur Keamanan KLINIKU

Dokumentasi teknis untuk 4 pilar keamanan backend KLINIKU. Setiap dokumen mengikuti alur yang sama: ringkasan, cara kerja, alur sistem, berkas & potongan kode, rute API, pengujian otomatis, dan panduan pengembang.

---

## Daftar Dokumen Teknis Fitur Keamanan

| No | Modul Keamanan | Cakupan Singkat | Dokumen Lengkap |
| :---: | :--- | :--- | :--- |
| 1 | **Password Security** | Hash bcrypt, verifikasi login, `$hidden` | [01_PASSWORD_SECURITY.md](./01_PASSWORD_SECURITY.md) |
| 2 | **CAPTCHA Verification** | reCAPTCHA v2 di login & lupa kata sandi | [02_CAPTCHA_VERIFICATION.md](./02_CAPTCHA_VERIFICATION.md) |
| 3 | **SQL Injection Prevention** | Prepared statements Eloquent | [04_SQL_INJECTION_PREVENTION.md](./04_SQL_INJECTION_PREVENTION.md) |
| 4 | **Rate Limiting & Throttling** | 3 limiter pada rute API | [05_RATE_LIMITING.md](./05_RATE_LIMITING.md) |

> Nomor file `04_` dan `05_` dipertahankan agar tautan lama tidak rusak; modul OTP email sudah dihapus karena verifikasi email tidak lagi dipakai.

---

## Verifikasi Pengujian Otomatis

Skenario otomatis keempat modul berada di `backend/tests/Feature/SecurityFeaturesTest.php` (9 test):

```bash
# Menjalankan pengujian modul keamanan
docker compose exec app php artisan test --filter=SecurityFeaturesTest

# Menjalankan seluruh pengujian aplikasi
docker compose exec app php artisan test
```

Hasil verifikasi:

```text
SecurityFeaturesTest : 9 test
Seluruh test suite   : 65 test
Status               : Lulus
```
