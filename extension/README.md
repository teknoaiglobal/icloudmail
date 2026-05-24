# iCloud HME Capture (Chrome/Edge Extension)

Extension lokal untuk menangkap sesi iCloud Hide My Email dari browser dan mengirimnya langsung ke panel Admin HME (`/api/admin/accounts`).

## Apa yang ditangkap otomatis
- `subdomain` (contoh: `p188-maildomainws.icloud.com`)
- `DSID`
- `Client ID`
- `cookies` lengkap (sesi iCloud Web)

## Yang harus diisi manual sekali
- **Access Code** panel Admin (default `4rg0v14N`).
- **Email iCloud** akun (untuk inbox IMAP).
- **App-Specific Password** dari https://account.apple.com → Sign-In and Security → App-Specific Passwords. Apple tidak mengeksposnya di cookie, jadi mustahil di-otomasi.

## Cara install (Chrome / Edge / Brave)

1. Buka `chrome://extensions` (Edge: `edge://extensions`).
2. Aktifkan **Developer mode** di pojok kanan atas.
3. Klik **Load unpacked** → pilih folder `extension/` (folder yang berisi `manifest.json` ini).
4. Pin extension ke toolbar agar mudah diakses.

## Cara pakai

1. Pastikan server lokal jalan (`node server.js` di folder utama → http://localhost:3000).
2. Login ke https://www.icloud.com dengan akun yang ingin ditambahkan.
3. Buka **Mail → Settings → Hide My Email** (atau klik "Generate new address" sekali). Extension akan otomatis menangkap sesi (badge "OK" hijau muncul di icon extension).
4. Klik icon extension. Isi:
   - Server Admin (default sudah `http://localhost:3000`)
   - Access Code
   - Nama akun (label bebas)
   - Email iCloud + App-Specific Password (cukup sekali; di-update kemudian via panel Admin web)
5. Klik **Kirim ke Admin**. Akun langsung muncul di http://localhost:3000/admin.
6. Untuk akun lain: logout iCloud, login akun lain, ulangi langkah 3-5 — atau pakai profil/incognito browser baru. Extension mendeteksi DSID berbeda dan membuat akun baru. DSID yang sama akan di-update (cookie refresh).

## Refresh cookie kedaluwarsa

Cukup buka iCloud Web lagi (login ulang bila perlu), buka HME settings, klik icon extension, lalu **Kirim ke Admin**. Akun yang sudah ada akan otomatis terbarui dengan cookie baru.

## Privasi

- Extension hanya membaca request ke `*-maildomainws.icloud.com` (URL HME).
- Cookie tidak pernah dikirim ke pihak ketiga, hanya ke `baseUrl` yang kamu setel (default `localhost`).
- App-Specific Password tidak disimpan di storage extension — hanya dikirim ke server Admin lokal.
