# Frontend API Map — KLINIKU

Dokumen ini memetakan seluruh endpoint REST API backend Laravel (`backend/routes/api.php` dan `backend/docs/API_DOCUMENTATION.md`) yang digunakan oleh aplikasi frontend Vue 3 (`frontend/src/services/api.js`).

> **Base URL**: `import.meta.env.VITE_API_BASE_URL || 'http://localhost:8080/api'` (seluruh route juga memiliki alias `/api/v1/...` di backend).  
> **Autentikasi**: Header `Authorization: Bearer <JWT_TOKEN>` untuk endpoint terproteksi.

---

## 1. Health & Autentikasi Publik

| Method | Endpoint | Alias Backend | Deskripsi | Payload / Query Utama |
| :--- | :--- | :--- | :--- | :--- |
| `GET` | `/health` | `/v1/health` | Cek status API & koneksi database | - |
| `POST` | `/check-nik` | `/v1/check-nik` | Cek apakah NIK sudah terdaftar (registrasi pasien) | `{ nik }` |
| `POST` | `/register` | `/v1/register` | Registrasi akun pasien baru & generate No. RM | `{ nik, nama, nowa, email, tgllahir, jeniskelamin, alamat, password, password_confirmation }` |
| `POST` | `/login` | `/v1/login` | Login terpisah per role + reCAPTCHA v2 | Pasien: `{ nik, password, recaptcha_token }` • Admin/Dokter: `{ email, password, recaptcha_token }` |
| `POST` | `/forgot-password` | `/v1/forgot-password` | Minta reset token kata sandi (NIK + email + reCAPTCHA) | `{ nik, email, recaptcha_token }` |
| `POST` | `/reset-password` | `/v1/reset-password` | Simpan kata sandi baru dengan one-time `reset_token` | `{ reset_session_id, reset_token, password, password_confirmation }` |

---

## 2. Profil Pengguna Terautentikasi (`jwt.auth`)

| Method | Endpoint | Alias Backend | Deskripsi | Payload / Response Utama |
| :--- | :--- | :--- | :--- | :--- |
| `GET` | `/me` | `/auth/me` | Ambil profil user aktif (`user_id`, `user_nik`, `user_nip`, `user_nama`, `user_email`, `user_nowa`, `user_role`, `profile`) | Mengembalikan objek `data` profil sesuai role |
| `PUT` | `/me` | `/auth/me` | Perbarui profil user (update parsial `sometimes`) | `{ nama?, nowa?, email?, alamat?, tgllahir? (YYYY-MM-DD), jeniskelamin?, nobpjs?, goldarah?, alergiobat? }` |
| `PUT` | `/me/password` | `/auth/me/password` | Ubah kata sandi akun aktif | `{ current_password, password, password_confirmation }` |
| `POST` | `/logout` | `/auth/logout` | Invalidate JWT token sesi aktif | - |

---

## 3. Publik & Layar Antrean TV

| Method | Endpoint | Alias Backend | Deskripsi | Query / Response Utama |
| :--- | :--- | :--- | :--- | :--- |
| `GET` | `/polis` | `/v1/polis` | Daftar poliklinik tersedia (`poli_id`, `poli_nama`, `poli_keterangan`) | - |
| `GET` | `/jadwal` | `/v1/jadwal` | Daftar jadwal praktik dokter publik | `?poli_id=&hari=&status=` *(opsional)* |
| `GET` | `/display/tv` | `/v1/display/tv` | Data real-time layar TV ruang tunggu (dipanggil & antrean berikutnya per poli) | Digunakan dengan auto-polling & TTS |

---

## 4. Portal Pasien (`role:pasien`)

| Method | Endpoint | Alias Backend | Deskripsi | Payload / Query Utama |
| :--- | :--- | :--- | :--- | :--- |
| `GET` | `/booking/dokter` | `/v1/booking/dokter` | Daftar dokter & jadwal praktik untuk booking/ubah jadwal | `?poli_id=` *(opsional)* |
| `POST` | `/booking/cek-kuota` | `/v1/booking/cek-kuota` | Cek ketersediaan & sisa kuota dokter pada tanggal tertentu | `{ dokter_user_id, tanggal }` |
| `POST` | `/booking` | `/v1/booking` | Buat janji temu poliklinik baru & terbitkan e-tiket QR | `{ dokter_user_id, tanggal, keluhan }` |
| `PUT` | `/booking/{id}/ubah-jadwal` | `/v1/booking/{id}/ubah-jadwal` | Ubah jadwal (reschedule) janji temu status `menunggu_checkin` tanpa mengubah QR e-tiket | `{ tanggal, dokter_user_id, keluhan }` |
| `POST` | `/booking/{id}/batal` | `/v1/booking/{id}/batal` | Batalkan janji temu aktif pasien | `{ alasan? }` |
| `GET` | `/booking/{id}/tiket` | `/v1/booking/{id}/tiket` | Ambil detail e-tiket booking (QR code, nomor antrean, poli, dokter, jadwal) | - |
| `GET` | `/antrean/saya` | `/v1/antrean/saya` | Cek status antrean aktif pasien hari ini/mendatang | - |
| `GET` | `/antrean/live/{poli_id}` | `/v1/antrean/live/{poli_id}` | Status nomor antrean sedang dipanggil & estimasi di poli tertentu | - |
| `GET` | `/pasien/riwayat-medis` | `/v1/pasien/riwayat-medis` | Daftar riwayat kunjungan & rekam medis AES-256 terdekripsi (`catatan_dokter`, dll.) | Mengembalikan `{ total, riwayat: [...] }` |
| `GET` | `/pasien/riwayat-medis/{id}` | `/v1/pasien/riwayat-medis/{id}` | Detail berkas rekam medis pribadi (`403` jika bukan milik pasien) | Termasuk `keluhan`, `diagnosa`, `tanda_vital`, `tindakan`, `resep_obat`, `catatan_dokter` |

---

## 5. Portal Dokter Poliklinik (`role:dokter` / `role:staf,dokter`)

| Method | Endpoint | Alias Backend | Deskripsi | Payload / Query Utama |
| :--- | :--- | :--- | :--- | :--- |
| `GET` | `/dokter/antrean-hari-ini` | `/v1/dokter/antrean-hari-ini` | Daftar pasien & antrean dokter hari ini (`dokter`, `shift`, `antrean[]` dengan `kategori`, `total_riwayat`) | `?status=menunggu` *(opsional)* |
| `POST` | `/dokter/antrean/{id}/layani` | `/v1/dokter/antrean/{id}/layani` | Mulai pemeriksaan pasien oleh dokter (ubah status menjadi `sedang_diperiksa`) | - |
| `POST` | `/loket/antrean/{id}/layani` | `/v1/loket/antrean/{id}/layani` | Mulai melayani antrean (`role:staf,dokter`) | - |
| `GET` | `/dokter/pasien/{pasien_user_id}/rekam-medis` | `/v1/dokter/pasien/{pasien_user_id}/rekam-medis` | Riwayat rekam medis pasien terdekripsi (AES-256) beserta gol. darah, alergi, & `catatan_dokter` | - |
| `POST` | `/dokter/rekam-medis` | `/v1/dokter/rekam-medis` | Simpan pemeriksaan medis terenkripsi AES-256 & selesaikan antrean | `{ antrean_id, keluhan, diagnosa, tanda_vital, tindakan, resep_obat, catatan_dokter? }` |

---

## 6. Portal Admin Loket & Manajemen (`role:staf`)

| Method | Endpoint | Alias Backend | Deskripsi | Payload / Query Utama |
| :--- | :--- | :--- | :--- | :--- |
| `GET` / `POST` | `/loket/pasien/cari` | `/loket/pasien/cari-nik` | Cari data pasien lama berdasarkan NIK/No. RM untuk pendaftaran walk-in | `?nik=` atau `{ nik }` |
| `POST` | `/loket/pendaftaran-walkin` | `/v1/loket/pendaftaran-walkin` | Pendaftaran pasien walk-in di loket (pasien lama atau baru) | `{ nik, nama, dokter_user_id, keluhan, ... }` |
| `POST` | `/loket/checkin-qr` | `/v1/loket/checkin-qr` | Validasi QR Code / kode booking pasien online untuk masuk antrean `menunggu` | `{ qr_code }` |
| `GET` | `/loket/antrean-aktif` | `/v1/loket/antrean-aktif` | Daftar antrean aktif loket & statistik harian | `?poli_id=&status=&tanggal=` |
| `POST` | `/loket/antrean/{id}/panggil` | `/v1/loket/antrean/{id}/panggil` | Panggil pasien (update status `dipanggil`, memicu TV display & notifikasi email) | - |
| `POST` | `/loket/antrean/{id}/panggil-ulang` | `/v1/loket/antrean/{id}/panggil-ulang` | Panggil ulang pasien pada layar TV | - |
| `POST` | `/loket/antrean/{id}/lewati` | `/v1/loket/antrean/{id}/lewati` | Lewati pasien (`dilewati`) | - |
| `POST` | `/loket/antrean/{id}/layani` | `/v1/loket/antrean/{id}/layani` | Tandai pasien sedang dilayani / diperiksa (`role:staf,dokter`) | - |
| `POST` | `/loket/antrean/{id}/selesai` | `/v1/loket/antrean/{id}/selesai` | Tandai antrean selesai langsung dari loket admin | - |
| `GET` | `/admin/dokter` | `/v1/admin/dokter` | Daftar seluruh akun dokter terdaftar | - |
| `POST` | `/admin/dokter` | `/v1/admin/dokter` | Tambah akun dokter baru | `{ nama, poli_id, sip, nip?, nik?, nowa?, email?, spesialisasi?, kuota_harian?, password? }` |
| `GET` | `/admin/jadwal` | `/v1/admin/jadwal` | Daftar jadwal praktik, kuota, dan kuota terpakai | `?poli_id=&hari=&status=&tanggal=` |
| `POST` | `/admin/jadwal` | `/v1/admin/jadwal` | Tambah jadwal praktik dokter baru | `{ dokter_user_id, hari, jam_mulai, jam_selesai, kuota, status? }` |
| `PUT` | `/admin/jadwal/{id}` | `/v1/admin/jadwal/{id}` | Perbarui kuota, jam praktik, status (`aktif`/`cuti`/`tutup`), & `keterangan_cuti` | `{ kuota?, status?, keterangan_cuti?, ... }` |
| `DELETE` | `/admin/jadwal/{id}` | `/v1/admin/jadwal/{id}` | Hapus jadwal praktik (ditolak `422` jika masih ada antrean aktif) | - |
| `GET` | `/admin/laporan-kunjungan` | `/v1/admin/laporan-kunjungan` | Agregasi metrik & daftar kunjungan harian/periode | `?tanggal_mulai=&tanggal_selesai=&poli_id=&jenis=&status=` |
| `GET` | `/admin/laporan-kunjungan/export` | `/v1/admin/laporan-kunjungan/export` | Unduh rekap kunjungan dalam format CSV (UTF-8 BOM) | Sama seperti parameter filter laporan |
