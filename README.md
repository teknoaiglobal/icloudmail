# iCloud Hide My Email

Single-file PHP app + Chrome extension untuk menggunakan **iCloud Hide My Email** secara mandiri (multi-akun, web inbox, auto-capture sesi).

> ⚠️ **Gunakan dengan bijak.** Kamu bertanggung jawab atas akun iCloud sendiri. Jangan share cookies / app password kepada siapapun.

## Komponen

```
icloud-hme.php              ← server + UI lengkap (single file)
.htaccess                   ← rewrite /api/... dan /admin (Apache)
extension/                  ← Chrome extension (default: localhost dev)
extension-prod/             ← Chrome extension (default: domain produksi)
```

## Fitur

- Multi-akun iCloud (DSID, cookies, IMAP per akun) tersimpan di `accounts.json` (gitignored).
- Generate / Reserve / Get / List Hide My Email persis flow iCloud Web.
- Inbox lewat IMAP iCloud. Render HTML email asli di iframe sandbox.
- Panel Admin terlindungi Access Code.
- Chrome extension auto-capture sesi: cookie + DSID + Client ID dari request iCloud Web → push ke server tanpa copy-paste.

## Deploy ke cPanel / shared hosting

1. Upload **`icloud-hme.php`** + **`.htaccess`** ke folder publik (mis. `public_html/`).
2. Pastikan PHP 8.x dengan ekstensi: `curl`, `imap`, `mbstring`, `openssl`, `json`.
3. Buka `https://domain-anda.com/?path=health` → harus balas JSON.
4. Login admin di `/?page=admin` (Access Code default `4rg0v14N`, **wajib ganti** sebelum public). Edit konstanta `$ADMIN_PASSWORD` di file PHP.

Detail lengkap di `DEPLOY-PHP.md`.

## Install Chrome Extension

1. `chrome://extensions` → Developer mode ON.
2. **Load unpacked** → pilih `extension/` (dev) atau `extension-prod/` (produksi).
3. Login iCloud Web, buka Mail → Settings → Hide My Email → klik Generate sekali.
4. Klik icon extension → isi **Server Admin** + **Access Code** + nama akun + email + app password → **Kirim ke Admin**.

## Mendapatkan kredensial iCloud

| Field | Sumber |
|---|---|
| DSID, Client ID, Cookies, Subdomain | Auto via Chrome Extension (atau DevTools → Network → request `/v1/hme/...` di iCloud Web) |
| Email iCloud | Apple ID kamu, harus berakhiran `@icloud.com` / `@me.com` / `@mac.com` |
| App-Specific Password | https://account.apple.com → Sign-In and Security → App-Specific Passwords (butuh 2FA aktif) |

Cookie iCloud kedaluwarsa secara berkala; saat itu terjadi, login ulang di iCloud Web lalu klik **Kirim ke Admin** di extension. Akun dengan DSID sama akan otomatis di-update tanpa duplikasi.

## Local development

```powershell
# Pakai PHP portable di .local-php/ (tidak di-commit)
.\.local-php\php.exe -c .\.local-php\php.ini -S localhost:3000 -t . icloud-hme.php
```

Buka http://localhost:3000.

## Keamanan

- `accounts.json` berisi cookies + app password plaintext. **Jangan pernah commit.** Sudah di `.gitignore`.
- Pasang HTTPS sebelum public.
- Ganti `ADMIN_PASSWORD` default.
- `accounts.json` di shared hosting: pertimbangkan letakkan di luar `public_html/` dan ubah `$ACCOUNTS_FILE` di file PHP.
