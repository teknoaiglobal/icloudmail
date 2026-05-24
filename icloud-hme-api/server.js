require('dotenv').config();
const express = require('express');
const cors = require('cors');
const axios = require('axios');
const imaps = require('imap-simple');
const simpleParser = require('mailparser').simpleParser;
const path = require('path');
const accounts = require('./accounts');

const app = express();
const PORT = process.env.PORT || 3000;

// Migrasi: jika accounts.json belum ada tapi .env punya kredensial lama,
// pindahkan jadi 1 akun default supaya tidak hilang.
accounts.migrateFromEnv();

// Konfigurasi CORS
app.use(cors({
    origin: process.env.FRONTEND_URL || '*',
    methods: ['GET', 'POST', 'PUT', 'DELETE'],
    allowedHeaders: ['Content-Type', 'x-access-code', 'x-account-id']
}));

app.use(express.json({ limit: '2mb' }));
app.use(express.static('public'));

// Headers iCloud, di-bind ke akun tertentu
const buildICloudHeaders = (account) => ({
    'accept': '*/*',
    'accept-language': 'en-US,en;q=0.9',
    'content-type': 'text/plain',
    'cookie': account.cookies || '',
    'origin': 'https://www.icloud.com',
    'referer': 'https://www.icloud.com/',
    'sec-ch-ua': '"Chromium";v="148", "Google Chrome";v="148", "Not/A)Brand";v="99"',
    'sec-ch-ua-mobile': '?0',
    'sec-ch-ua-platform': '"Windows"',
    'sec-fetch-dest': 'empty',
    'sec-fetch-mode': 'cors',
    'sec-fetch-site': 'same-site',
    'user-agent': 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/148.0.0.0 Safari/537.36'
});

const buildHmeUrl = (account, version, op) => {
    const subdomain = account.subdomain || accounts.DEFAULT_SUBDOMAIN;
    return `https://${subdomain}/${version}/hme/${op}?clientBuildNumber=2616Build17&clientMasteringNumber=2616Build17&clientId=${account.clientId}&dsid=${account.dsid}`;
};

// Ambil accountId dari header atau body. Dipakai oleh public endpoints.
const pickAccountFromReq = (req) => {
    const id = req.header('x-account-id') || req.body?.accountId || req.query?.accountId || '';
    return accounts.resolveAccount(id);
};

// Middleware admin auth
const checkAdminAuth = (req, res, next) => {
    const accessCode = req.headers['x-access-code'];
    const validCode = process.env.ADMIN_PASSWORD || '4rg0v14N';
    if (accessCode === validCode) return next();
    res.status(401).json({ success: false, error: 'Access Code tidak valid' });
};

// ====== Akun (publik): hanya nama + id + email + subdomain ======
app.get('/api/accounts', (req, res) => {
    res.json({ success: true, data: accounts.listPublic() });
});

// ====== Akun (admin): CRUD ======
app.get('/api/admin/accounts', checkAdminAuth, (req, res) => {
    res.json({ success: true, data: accounts.listAdmin() });
});

app.post('/api/admin/accounts', checkAdminAuth, (req, res) => {
    try {
        const created = accounts.create(req.body || {});
        res.json({ success: true, data: created });
    } catch (e) {
        res.status(400).json({ success: false, error: e.message });
    }
});

app.put('/api/admin/accounts/:id', checkAdminAuth, (req, res) => {
    try {
        const updated = accounts.update(req.params.id, req.body || {});
        res.json({ success: true, data: updated });
    } catch (e) {
        res.status(400).json({ success: false, error: e.message });
    }
});

app.delete('/api/admin/accounts/:id', checkAdminAuth, (req, res) => {
    try {
        accounts.remove(req.params.id);
        res.json({ success: true });
    } catch (e) {
        res.status(400).json({ success: false, error: e.message });
    }
});

// Halaman admin
app.get('/admin', (req, res) => {
    res.sendFile(path.join(__dirname, 'public', 'admin.html'));
});

// ====== Endpoint HME ======
app.post('/api/generate', async (req, res) => {
    try {
        const account = pickAccountFromReq(req);
        const url = buildHmeUrl(account, 'v1', 'generate');
        const response = await axios.post(url, { langCode: 'en-us' }, { headers: buildICloudHeaders(account) });
        res.json({ success: true, accountId: account.id, data: response.data });
    } catch (error) {
        console.error('Error generating email:', error.response?.data || error.message);
        res.status(error.response?.status || 500).json({
            success: false,
            error: error.message?.includes('Belum ada akun') ? error.message : 'Gagal menghasilkan email dari iCloud',
            details: error.response?.data
        });
    }
});

app.post('/api/reserve', async (req, res) => {
    try {
        const account = pickAccountFromReq(req);
        const { hme, label, note } = req.body;
        if (!hme || !label) {
            return res.status(400).json({ success: false, error: 'Parameter "hme" (email) dan "label" wajib diisi' });
        }
        const url = buildHmeUrl(account, 'v1', 'reserve');
        const response = await axios.post(url, { hme, label, note: note || '' }, { headers: buildICloudHeaders(account) });

        if (response.data && response.data.success === false) {
            return res.status(400).json({
                success: false,
                error: response.data.error?.errorMessage || 'Gagal dari sisi server iCloud',
                details: response.data
            });
        }
        res.json({ success: true, accountId: account.id, data: response.data });
    } catch (error) {
        console.error('Error reserving email:', error.response?.data || error.message);
        res.status(error.response?.status || 500).json({
            success: false,
            error: error.response?.data?.error?.errorMessage || error.message || 'Gagal mereservasi email',
            details: error.response?.data
        });
    }
});

app.post('/api/get', async (req, res) => {
    try {
        const account = pickAccountFromReq(req);
        const { anonymousId } = req.body;
        if (!anonymousId) {
            return res.status(400).json({ success: false, error: 'Parameter "anonymousId" wajib diisi' });
        }
        const url = buildHmeUrl(account, 'v2', 'get');
        const response = await axios.post(url, { anonymousId }, { headers: buildICloudHeaders(account) });
        res.json({ success: true, accountId: account.id, data: response.data });
    } catch (error) {
        console.error('Error getting email details:', error.response?.data || error.message);
        res.status(error.response?.status || 500).json({
            success: false,
            error: error.message?.includes('Belum ada akun') ? error.message : 'Gagal mengambil detail email',
            details: error.response?.data
        });
    }
});

app.get('/api/list', async (req, res) => {
    try {
        const account = pickAccountFromReq(req);
        const url = buildHmeUrl(account, 'v2', 'list');
        const response = await axios.get(url, { headers: buildICloudHeaders(account) });
        res.json({ success: true, accountId: account.id, data: response.data });
    } catch (error) {
        console.error('Error listing emails:', error.response?.data || error.message);
        res.status(error.response?.status || 500).json({
            success: false,
            error: error.message?.includes('Belum ada akun') ? error.message : 'Gagal mengambil daftar email',
            details: error.response?.data
        });
    }
});

// Inbox via IMAP
app.post('/api/inbox', async (req, res) => {
    let account;
    try {
        account = pickAccountFromReq(req);
    } catch (e) {
        return res.status(400).json({ success: false, error: e.message });
    }

    const { hmeEmail } = req.body;
    if (!hmeEmail) {
        return res.status(400).json({ success: false, error: 'Parameter "hmeEmail" wajib diisi' });
    }
    if (!account.email || !account.appPassword) {
        return res.status(400).json({
            success: false,
            error: 'Akun ini belum punya kredensial IMAP (email + app-specific password). Atur di panel Admin.'
        });
    }

    const config = {
        imap: {
            user: account.email,
            password: account.appPassword,
            host: 'imap.mail.me.com',
            port: 993,
            tls: true,
            authTimeout: 5000,
            tlsOptions: { rejectUnauthorized: false }
        }
    };

    try {
        const connection = await imaps.connect(config);
        await connection.openBox('INBOX');

        const searchCriteria = [['TO', hmeEmail]];
        const fetchOptions = { bodies: ['HEADER', 'TEXT', ''], struct: true, markSeen: false };
        const messages = await connection.search(searchCriteria, fetchOptions);

        const parsedMessages = [];
        for (const item of messages) {
            const allParts = imaps.getParts(item.attributes.struct);
            const bodyPart = allParts.find(part => part.which === 'TEXT' || part.which === '');
            const part = item.parts.find(p => p.which === bodyPart?.which || p.which === '');
            if (part && part.body) {
                const parsed = await simpleParser(part.body);
                parsedMessages.push({
                    id: item.attributes.uid,
                    date: parsed.date,
                    subject: parsed.subject,
                    from: parsed.from?.text,
                    to: parsed.to?.text,
                    text: parsed.text,
                    html: parsed.html
                });
            }
        }
        connection.end();

        parsedMessages.sort((a, b) => new Date(b.date) - new Date(a.date));
        res.json({ success: true, accountId: account.id, data: parsedMessages });
    } catch (error) {
        console.error('Error fetching IMAP:', error.message);
        res.status(500).json({ success: false, error: 'Gagal terhubung ke IMAP iCloud atau membaca email' });
    }
});

app.listen(PORT, () => {
    console.log(`✅ Server Backend iCloud HME berjalan di http://localhost:${PORT}`);
    const list = accounts.listPublic();
    console.log(`📒 Akun terdaftar: ${list.length}${list.length ? ' (' + list.map(a => a.name).join(', ') + ')' : ''}`);
});
