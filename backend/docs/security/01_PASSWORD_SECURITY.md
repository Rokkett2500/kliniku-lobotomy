# Panduan Teknis Keamanan Kata Sandi (Password Security) — KLINIKU

> **Ringkas**: kata sandi disimpan sebagai hash bcrypt satu arah (`Hash::make`), diverifikasi dengan `Hash::check`, dan tidak pernah dikembalikan ke klien karena `user_password` ada di `$hidden`. Nomor baris mengacu pada revisi kode saat dokumen ini ditulis.

---

## 1. Ringkasan

| Aspek | Implementasi di KLINIKU |
| :--- | :--- |
| Algoritma | Bcrypt (`$2y$`), cost dari `BCRYPT_ROUNDS` (12; 4 saat test) |
| Pembuatan hash | `Hash::make()` di `RegisterController`, `LoketController`, `AdminDokterController`, `LoginController::changePassword()`, `PasswordResetController::resetPassword()` |
| Verifikasi | `Hash::check()` di `LoginController::login()` dan `changePassword()` |
| Anti-kebocoran | `User::$hidden = ['user_password']` + `getAuthPassword()` |
| File utama | `backend/app/Models/User.php`, `backend/app/Http/Controllers/Api/LoginController.php`, `backend/app/Http/Controllers/Api/RegisterController.php` |

---

## 2. Arsitektur & Cara Kerja

Bcrypt adalah fungsi hash satu arah dengan salt acak per kata sandi dan cost factor yang dapat diatur. Karakteristik hash yang tersimpan di kolom `user_password`:

```text
$2y$12$g7sLANiTkkZw0v.qbwZbvumkIMgzx4fCyheTOARbpJ/Tzvdob0DCy
 │   │  └── salt (22 karakter) + hash (31 karakter)
 │   └───── cost factor 12 (2^12 iterasi)
 └───────── identifier bcrypt
```

Implikasi:

1. **Satu arah** — hash tidak bisa dikembalikan menjadi kata sandi; verifikasi dilakukan dengan menghitung ulang hash dari input.
2. **Salt unik** — dua pengguna dengan kata sandi sama tetap menghasilkan hash berbeda.
3. **Cost factor** — memperlambat brute force; naikkan `BCRYPT_ROUNDS` sesuai kapasitas server.
4. **`Hash::check()`** memakai `password_verify()` dengan perbandingan constant-time.

---

## 3. Alur Kerja Sistem (Sequence Diagram)

```mermaid
sequenceDiagram
    autonumber
    actor Klien
    participant Reg as RegisterController
    participant Log as LoginController
    participant DB as Tabel user (MySQL)

    Note over Klien,DB: FASE 1 - PEMBUATAN HASH
    Klien->>Reg: POST /api/register (password plaintext)
    Reg->>Reg: Hash::make(password) menghasilkan $2y$12$...
    Reg->>DB: INSERT user (user_password = hash)
    Reg-->>Klien: 201 Created (tanpa user_password)

    Note over Klien,DB: FASE 2 - VERIFIKASI
    Klien->>Log: POST /api/login (nik/email, password)
    DB-->>Log: record user (user_password = hash)
    Log->>Log: Hash::check(password, hash)
    alt cocok
        Log-->>Klien: 200 OK + JWT
    else tidak cocok
        Log-->>Klien: 401 Unauthorized
    end
```

---

## 4. Berkas dan Potongan Kode Terkait

### 4.1 Registrasi Pasien

**File**: `backend/app/Http/Controllers/Api/RegisterController.php` — baris 66-75, method `register()`

```php
$user = User::create([
    'user_id' => $userId,
    'user_role' => 'pasien',
    'user_nama' => trim($validated['nama']),
    'user_nik' => $validated['nik'],
    'user_nowa' => $nowa,
    'user_email' => strtolower(trim($validated['email'])),
    'user_password' => Hash::make($validated['password']),
    'user_status' => 'aktif',
]);
```

**Apa yang dilakukan**: baris 73 mengubah kata sandi plaintext menjadi hash bcrypt sebelum `INSERT`. Kata sandi asli tidak pernah ditulis ke database dan tidak dikembalikan pada response `201`.

### 4.2 Pasien Walk-in di Loket

**File**: `backend/app/Http/Controllers/Api/LoketController.php` — baris 198-207, method `pendaftaranWalkin()`

```php
$user = User::create([
    'user_id' => $pasienUserId,
    'user_role' => 'pasien',
    'user_nama' => $request->nama,
    'user_nik' => $request->nik,
    'user_nowa' => $request->nowa,
    'user_email' => $request->email,
    'user_password' => Hash::make('Pasien' . date('Y') . '!'),
    'user_status' => 'aktif',
]);
```

**Apa yang dilakukan**: pasien baru dari loket mendapat kata sandi awal `Pasien<YYYY>!` (contoh `Pasien2026!`) yang di-hash pada baris 205. Kata sandi ini diasumsikan diganti pengguna setelah login pertama.

### 4.3 Akun Dokter Baru

**File**: `backend/app/Http/Controllers/Api/AdminDokterController.php` — baris 147-156, method `store()`

```php
User::create([
    'user_id' => $dokterUserId,
    'user_role' => 'dokter',
    'user_nama' => trim((string) $input['nama']),
    'user_nik' => $nik,
    'user_nowa' => $nowa,
    'user_email' => !empty($input['email']) ? trim((string) $input['email']) : null,
    'user_password' => Hash::make($input['password'] ?? 'Dokter123!'),
    'user_status' => 'aktif',
]);
```

**Apa yang dilakukan**: kata sandi dari input admin, atau default `Dokter123!` bila kosong, di-hash pada baris 154.

### 4.4 Verifikasi Login

**File**: `backend/app/Http/Controllers/Api/LoginController.php` — method `login()`

Login dokter/staf via email, baris 66-76:

```php
if ($loginEmail !== null) {
    $user = User::with(['pasien.poli', 'dokter.poli', 'staf'])
        ->where('user_email', $loginEmail)
        ->first();

    if (!$user || !Hash::check($validated['password'], $user->user_password)) {
        return response()->json([
            'success' => false,
            'message' => 'Login gagal. Email atau kata sandi yang Anda masukkan tidak sesuai.',
        ], 401);
    }
```

Login pasien via NIK, baris 88-97:

```php
$user = User::with(['pasien.poli', 'dokter.poli', 'staf'])
    ->where('user_nik', $loginNik)
    ->first();

if (!$user || !Hash::check($validated['password'], $user->user_password)) {
    return response()->json([
        'success' => false,
        'message' => 'Login gagal. NIK atau kata sandi yang Anda masukkan tidak sesuai.',
    ], 401);
}
```

**Apa yang dilakukan**: `Hash::check()` membandingkan plaintext dengan hash. Gagal → `401`. Sukses → JWT diterbitkan dan response `200` berisi token.

### 4.5 Ganti Kata Sandi

**File**: `backend/app/Http/Controllers/Api/LoginController.php` — baris 325-336, method `changePassword()`

```php
if (!Hash::check((string) $request->input('current_password'), $user->user_password)) {
    return response()->json([
        'success' => false,
        'message' => 'Kata sandi lama yang Anda masukkan tidak sesuai.',
        'errors' => [
            'current_password' => ['Kata sandi lama tidak sesuai.'],
        ],
    ], 422);
}

$user->user_password = Hash::make((string) $request->input('password'));
$user->save();
```

**Apa yang dilakukan**: kata sandi lama diverifikasi (baris 547); jika cocok, kata sandi baru di-hash (baris 557) dan disimpan.

### 4.6 Reset Kata Sandi

**File**: `backend/app/Http/Controllers/Api/PasswordResetController.php` — baris 178, method `resetPassword()`

```php
$user->user_password = Hash::make((string) $request->input('password'));
$user->save();
```

**Apa yang dilakukan**: hanya dieksekusi setelah sesi reset (token) tervalidasi.

### 4.7 Proteksi Anti-Kebocoran Model

**File**: `backend/app/Models/User.php` — baris 32-39

```php
protected $hidden = [
    'user_password',
];

public function getAuthPassword()
{
    return $this->user_password;
}
```

**Apa yang dilakukan**: `$hidden` membuang `user_password` dari `toArray()`/JSON sehingga hash tidak ikut terkirim di response mana pun. `getAuthPassword()` memberi tahu guard kolom mana yang berperan sebagai password.

---

## 5. Rute API yang Menggunakan Fitur Ini

| Endpoint | Method | Fungsi |
| :--- | :---: | :--- |
| `/api/register` | `POST` | Menyimpan hash saat akun pasien dibuat. |
| `/api/login` | `POST` | Memverifikasi hash sebelum JWT diterbitkan. |
| `/api/me/password` | `PUT` | Verifikasi kata sandi lama lalu simpan hash baru. |
| `/api/reset-password` | `POST` | Menyimpan hash baru setelah reset tervalidasi. |
| `/api/loket/pendaftaran-walkin` | `POST` | Membuat user pasien dengan kata sandi awal. |
| `/api/admin/dokter` | `POST` | Membuat user dokter dengan kata sandi awal. |

Contoh respons registrasi (tidak ada `user_password`):

```json
{
  "success": true,
  "message": "Pendaftaran akun pasien berhasil! Nomor Rekam Medis (RM) telah dibuat. Silakan melanjutkan ke halaman login.",
  "data": {
    "user_id": "USR-PAS-0105",
    "user_nama": "Budi Santoso",
    "user_nik": "3372091508980099",
    "user_email": "budi@kliniku.id",
    "pasien_norm": "RM-2026-0105"
  }
}
```

---

## 6. Pengujian Otomatis

Dijalankan dari `backend/`:

```bash
docker compose exec app php artisan test --filter=SecurityFeaturesTest
```

| Test | Yang diverifikasi |
| :--- | :--- |
| `test_registered_user_password_is_hashed_with_bcrypt_and_never_plaintext` | Hash berawalan `$2y$`, bukan plaintext, lolos `Hash::check`, gagal untuk kata sandi salah. |
| `test_user_password_is_hidden_from_array_and_json_serialization` | `user_password` tidak ada di `toArray()` maupun `json_encode()`. |

Potongan test pertama (`backend/tests/Feature/SecurityFeaturesTest.php` baris 34-68):

```php
public function test_registered_user_password_is_hashed_with_bcrypt_and_never_plaintext(): void
{
    $plainPassword = 'MySecretPassword123!';
    $nik = '3372091508980099';

    // Clean up test NIK
    User::where('user_nik', $nik)->delete();

    $response = $this->postJson('/api/v1/register', [
        'nik' => $nik,
        'nama' => 'Bcrypt Security Verification',
        'email' => 'bcrypt.test@kliniku.id',
        'nowa' => '081299887766',
        'password' => $plainPassword,
        'alamat' => 'Jl. Keamanan Siber No. 1, Surakarta',
    ]);

    $response->assertStatus(201);

    // Fetch user directly from database
    $user = User::where('user_nik', $nik)->first();
    $this->assertNotNull($user);

    // 1. Password must NEVER equal plaintext
    $this->assertNotEquals($plainPassword, $user->user_password);

    // 2. Password must start with $2y$ (Bcrypt hash prefix)
    $this->assertStringStartsWith('$2y$', $user->user_password);

    // 3. Password hash must verify with Bcrypt Hash::check
    $this->assertTrue(Hash::check($plainPassword, $user->user_password));

    // 4. Verification fails on wrong password
    $this->assertFalse(Hash::check('WrongPassword123!', $user->user_password));
}
```

---

## 7. Rekomendasi untuk Pengembang Frontend

1. Gunakan `<input type="password">` dan jangan pernah menyimpan kata sandi di `localStorage`/`sessionStorage`/cookie.
2. Wajib HTTPS di produksi agar kata sandi tidak terbaca saat transit.
3. Yang disimpan klien hanya JWT hasil login, bukan kata sandi.
