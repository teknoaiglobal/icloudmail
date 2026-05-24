# Deploy ke cPanel — Single PHP File

Versi PHP single-file dari iCloud HME. Hanya butuh dua file (atau tiga jika pakai .htaccess) di cPanel.

## File yang di-upload

| File | Wajib? | Lokasi |
|---|---|---|
| `icloud-hme.php` | Ya | folder publik (mis. `public_html/hme/`) |
| `.htaccess` | Opsional (untuk URL bersih) | folder yang sama |
| `accounts.json` | **Jangan upload** — dibuat otomatis saat akun pertama disimpan | folder yang sama |

## Persyaratan hosting

- PHP **7.4+** (8.x direkomendasikan)
- Ekstensi PHP yang harus aktif:
  - `curl` — komunikasi ke iCloud
  - `json` — bawaan PHP
  - `imap` — membaca inbox (di cPanel: **Select PHP Version → Extensions → centang `imap`**)
  - `mbstring` — biasanya sudah aktif
- HTTPS (SSL) — wajib karena cookie iCloud berisi sesi sensitif

## Langkah deploy

1. Login cPanel → File Manager → masuk ke folder tujuan (mis. `public_html` atau subfolder seperti `public_html/hme`).
2. Upload `icloud-hme.php`. Optional upload `.htaccess`.
3. Pastikan ekstensi `imap` aktif di **Select PHP Version**.
4. Buka URL:
   - Tanpa .htaccess: `https://domain-anda.com/icloud-hme.php`
   - Dengan .htaccess di subfolder `hme/`: `https://domain-anda.com/hme/`
5. Klik **⚙️ Admin** kanan atas → masukkan Access Code (default `4rg0v14N`).
6. Tambahkan akun via tombol **+ Baru**, atau pakai Chrome Extension `extension/` untuk auto-capture.

## Mengubah Access Code

Default `4rg0v14N`. Untuk ganti:

1. Edit `icloud-hme.php`, cari baris:
   ```php
   $ADMIN_PASSWORD = getenv('ADMIN_PASSWORD') ?: '4rg0v14N';
   ```
   ganti string default-nya.

2. Atau lebih aman: set environment variable di cPanel (Software → MultiPHP Manager / .htaccess `SetEnv ADMIN_PASSWORD nilai_baru`).

## Endpoint API

Semua endpoint sama dengan versi Node.

| Path | Method | Auth | Keterangan |
|---|---|---|---|
| `/api/accounts` | GET | – | Daftar akun (publik, tanpa secret) |
| `/api/generate` | POST | – | Generate HME baru |
| `/api/reserve` | POST | – | Reserve HME `{hme,label,note}` |
| `/api/get` | POST | – | Detail `{anonymousId}` |
| `/api/list` | GET | – | List semua HME akun |
| `/api/inbox` | POST | – | Inbox IMAP `{hmeEmail}` |
| `/api/admin/accounts` | GET | x-access-code | List akun + secret |
| `/api/admin/accounts` | POST | x-access-code | Tambah akun |
| `/api/admin/accounts/:id` | PUT | x-access-code | Update akun |
| `/api/admin/accounts/:id` | DELETE | x-access-code | Hapus akun |

Semua menerima header `x-account-id: <id>` untuk memilih akun (atau ambil yang pertama).

Tanpa `.htaccess`, akses lewat query string:
```
https://domain.com/icloud-hme.php?path=accounts
https://domain.com/icloud-hme.php?path=admin/accounts
```

## Migrasi data dari versi Node

Jika sudah punya `accounts.json` dari versi Node, file ini langsung kompatibel — upload bersama `icloud-hme.php` ke folder yang sama.

## Mengarahkan Chrome Extension ke domain produksi

Buka popup extension → field **Server Admin** → ganti dari `http://localhost:3000` menjadi `https://domain-anda.com` (atau subfolder, mis. `https://domain-anda.com/hme`). Setelah Save sekali, extension akan kirim ke domain itu seterusnya.

## Keamanan

- File `accounts.json` berisi cookies + app password dalam plaintext. `.htaccess` yang disertakan sudah memblokir akses langsung ke `accounts.json`. Jika tidak pakai `.htaccess`, **letakkan `accounts.json` di luar `public_html`** dan ubah konstanta `$ACCOUNTS_FILE` di `icloud-hme.php` ke path absolut tersebut.
- Pasang HTTPS dan ganti Access Code default sebelum publish.
- File ini bukan untuk multi-tenant — semua orang yang punya Access Code bisa akses semua akun.

## Troubleshooting

- **"Ekstensi PHP imap tidak aktif"** → cPanel → Select PHP Version → Extensions → centang `imap` → Save. Refresh.
- **"Gagal IMAP: AUTHENTICATIONFAILED"** → app-specific password salah atau email iCloud salah. Generate ulang di account.apple.com.
- **HTTP 401 dari endpoint HME (generate/reserve)** → cookie iCloud kedaluwarsa. Buka iCloud Web → klik HME sekali → klik icon Chrome Extension → Kirim ke Admin (auto-update cookie). Atau edit manual via panel Admin.
- **"Network error" / SSL** → shared hosting kadang punya CA store usang. Jika ini terjadi, tambahkan `CURLOPT_CAINFO` ke path bundle CA hosting kamu, atau hubungi support cPanel.
