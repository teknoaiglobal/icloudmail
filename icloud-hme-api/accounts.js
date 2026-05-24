// Modul untuk mengelola banyak akun iCloud (CRUD + persistensi).
// Setiap akun punya kredensial HME + IMAP sendiri.

const fs = require('fs');
const path = require('path');
const crypto = require('crypto');

const STORE_PATH = path.join(__dirname, 'accounts.json');
const DEFAULT_SUBDOMAIN = 'p188-maildomainws.icloud.com';

const MASK = '********';

function genId() {
    return crypto.randomBytes(8).toString('hex');
}

function readStore() {
    try {
        if (!fs.existsSync(STORE_PATH)) return { accounts: [] };
        const raw = fs.readFileSync(STORE_PATH, 'utf8');
        const data = JSON.parse(raw);
        if (!data || !Array.isArray(data.accounts)) return { accounts: [] };
        return data;
    } catch (e) {
        console.error('Failed to read accounts.json:', e.message);
        return { accounts: [] };
    }
}

function writeStore(data) {
    fs.writeFileSync(STORE_PATH, JSON.stringify(data, null, 2));
}

function publicView(acc) {
    return {
        id: acc.id,
        name: acc.name,
        email: acc.email || '',
        subdomain: acc.subdomain || DEFAULT_SUBDOMAIN
    };
}

function adminView(acc) {
    return {
        id: acc.id,
        name: acc.name,
        subdomain: acc.subdomain || DEFAULT_SUBDOMAIN,
        dsid: acc.dsid || '',
        clientId: acc.clientId || '',
        cookies: acc.cookies || '',
        email: acc.email || '',
        appPassword: acc.appPassword ? MASK : '',
        createdAt: acc.createdAt
    };
}

function listPublic() {
    return readStore().accounts.map(publicView);
}

function listAdmin() {
    return readStore().accounts.map(adminView);
}

function getRaw(id) {
    return readStore().accounts.find(a => a.id === id) || null;
}

function create(payload) {
    const data = readStore();
    const acc = {
        id: genId(),
        name: (payload.name || '').trim() || 'Akun iCloud',
        subdomain: (payload.subdomain || '').trim() || DEFAULT_SUBDOMAIN,
        dsid: (payload.dsid || '').trim(),
        clientId: (payload.clientId || '').trim(),
        cookies: (payload.cookies || '').trim(),
        email: (payload.email || '').trim(),
        appPassword: (payload.appPassword || '').trim(),
        createdAt: new Date().toISOString()
    };
    if (!acc.dsid || !acc.clientId || !acc.cookies) {
        throw new Error('DSID, Client ID, dan Cookies wajib diisi');
    }
    data.accounts.push(acc);
    writeStore(data);
    return adminView(acc);
}

function update(id, payload) {
    const data = readStore();
    const idx = data.accounts.findIndex(a => a.id === id);
    if (idx === -1) throw new Error('Akun tidak ditemukan');
    const acc = data.accounts[idx];

    const next = { ...acc };
    if (payload.name !== undefined) next.name = String(payload.name).trim() || acc.name;
    if (payload.subdomain !== undefined) next.subdomain = String(payload.subdomain).trim() || DEFAULT_SUBDOMAIN;
    if (payload.dsid !== undefined) next.dsid = String(payload.dsid).trim();
    if (payload.clientId !== undefined) next.clientId = String(payload.clientId).trim();
    if (payload.cookies !== undefined) next.cookies = String(payload.cookies).trim();
    if (payload.email !== undefined) next.email = String(payload.email).trim();
    // Hanya update password jika klien mengirim string non-kosong dan bukan mask
    if (payload.appPassword !== undefined) {
        const v = String(payload.appPassword);
        if (v && v !== MASK) next.appPassword = v.trim();
    }

    if (!next.dsid || !next.clientId || !next.cookies) {
        throw new Error('DSID, Client ID, dan Cookies wajib diisi');
    }

    data.accounts[idx] = next;
    writeStore(data);
    return adminView(next);
}

function remove(id) {
    const data = readStore();
    const before = data.accounts.length;
    data.accounts = data.accounts.filter(a => a.id !== id);
    if (data.accounts.length === before) throw new Error('Akun tidak ditemukan');
    writeStore(data);
    return true;
}

// Migrasi dari .env lama: jika belum ada akun & env masih punya kredensial,
// buat satu akun pertama dari .env supaya pengguna lama tidak kehilangan setup.
function migrateFromEnv() {
    if (fs.existsSync(STORE_PATH)) return false;
    const dsid = (process.env.DSID || '').trim();
    const clientId = (process.env.CLIENT_ID || '').trim();
    const cookies = (process.env.ICLOUD_COOKIES || '').trim();
    if (!dsid || !clientId || !cookies) {
        writeStore({ accounts: [] });
        return false;
    }
    const acc = {
        id: genId(),
        name: process.env.ICLOUD_EMAIL ? `Akun ${process.env.ICLOUD_EMAIL}` : 'Akun Default',
        subdomain: process.env.ICLOUD_SUBDOMAIN || DEFAULT_SUBDOMAIN,
        dsid,
        clientId,
        cookies,
        email: process.env.ICLOUD_EMAIL || '',
        appPassword: process.env.ICLOUD_APP_PASSWORD && process.env.ICLOUD_APP_PASSWORD !== 'masukkan_app_specific_password_disini'
            ? process.env.ICLOUD_APP_PASSWORD
            : '',
        createdAt: new Date().toISOString()
    };
    writeStore({ accounts: [acc] });
    console.log(`📦 Migrasi: 1 akun dipindahkan dari .env ke accounts.json (id=${acc.id})`);
    return true;
}

// Helper: pilih akun dari request. accountId opsional — kalau kosong pakai yang pertama.
function resolveAccount(accountId) {
    const data = readStore();
    if (!data.accounts.length) {
        throw new Error('Belum ada akun iCloud yang terdaftar. Tambahkan via panel Admin.');
    }
    if (accountId) {
        const found = data.accounts.find(a => a.id === accountId);
        if (!found) throw new Error('Akun iCloud tidak ditemukan');
        return found;
    }
    return data.accounts[0];
}

module.exports = {
    listPublic,
    listAdmin,
    getRaw,
    create,
    update,
    remove,
    migrateFromEnv,
    resolveAccount,
    DEFAULT_SUBDOMAIN,
    MASK
};
