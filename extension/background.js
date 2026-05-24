// Service worker: pantau request HME di iCloud Web, ambil cookie + URL, simpan ke chrome.storage.

const HME_URL_PATTERN = /https:\/\/([a-z0-9-]+-maildomainws\.icloud\.com)\/v[12]\/hme\/[^?]+\?(.*)/i;

// Hanya bisa baca header dengan extraInfoSpec ['requestHeaders','extraHeaders']
// Manifest v3 + cookie header butuh declarativeNetRequest atau host permissions + extraHeaders.
chrome.webRequest.onSendHeaders.addListener(
    handleHmeRequest,
    {
        urls: [
            'https://*.icloud.com/v1/hme/*',
            'https://*.icloud.com/v2/hme/*'
        ],
        types: ['xmlhttprequest']
    },
    ['requestHeaders', 'extraHeaders']
);

async function handleHmeRequest(details) {
    try {
        const m = details.url.match(HME_URL_PATTERN);
        if (!m) return;
        const subdomain = m[1];
        const params = new URLSearchParams(m[2]);
        const dsid = params.get('dsid') || '';
        const clientId = params.get('clientId') || '';

        const cookieHeader = (details.requestHeaders || []).find(h => h.name.toLowerCase() === 'cookie');
        const cookies = cookieHeader ? cookieHeader.value : '';
        if (!dsid || !clientId || !cookies) return;

        const captured = {
            subdomain,
            dsid,
            clientId,
            cookies,
            capturedAt: new Date().toISOString(),
            sourceUrl: details.url
        };
        await chrome.storage.local.set({ lastCapture: captured });

        // Notif lewat badge
        chrome.action.setBadgeBackgroundColor({ color: '#22c55e' });
        chrome.action.setBadgeText({ text: 'OK' });
        setTimeout(() => chrome.action.setBadgeText({ text: '' }), 4000);
    } catch (e) {
        console.error('HME capture error:', e);
    }
}

// Kirim ke server admin lokal
chrome.runtime.onMessage.addListener((msg, sender, sendResponse) => {
    if (msg && msg.type === 'PUSH_TO_ADMIN') {
        pushToAdmin(msg.payload).then(sendResponse).catch(err => {
            sendResponse({ ok: false, error: String(err && err.message || err) });
        });
        return true; // async
    }
});

async function pushToAdmin({ baseUrl, accessCode, name, email, appPassword, captured }) {
    if (!captured || !captured.dsid) throw new Error('Belum ada sesi iCloud yang ditangkap.');
    if (!accessCode) throw new Error('Access Code wajib diisi.');

    // Sanitasi baseUrl: buang query string / fragment / trailing slash supaya
    // user yang paste URL admin (mis. http://host/?page=admin) tetap bekerja.
    let root = (baseUrl || 'http://localhost:3000').trim();
    try {
        const u = new URL(root);
        root = u.origin + u.pathname.replace(/\/+$/, '');
    } catch (_) {
        root = root.replace(/[?#].*$/, '').replace(/\/+$/, '');
    }

    // Helper: coba /api/... dulu (clean URL via .htaccess), fallback ke ?path=...
    async function callApi(pathPart, opts = {}) {
        const tryUrls = [
            root + '/api/' + pathPart,
            root + '/?path=' + encodeURIComponent(pathPart),
            root + '/icloud-hme.php?path=' + encodeURIComponent(pathPart),
        ];
        let lastErr;
        for (const url of tryUrls) {
            try {
                const res = await fetch(url, opts);
                const ct = res.headers.get('content-type') || '';
                // Server merespons HTML (mis. halaman home/404 page) -> rewrite tidak aktif, coba URL berikutnya
                if (!ct.toLowerCase().includes('application/json')) {
                    lastErr = new Error('Non-JSON response from ' + url + ' (status ' + res.status + ')');
                    continue;
                }
                return res;
            } catch (e) {
                lastErr = e;
            }
        }
        throw lastErr || new Error('Tidak bisa menghubungi server.');
    }

    // 1. Cek apakah akun dengan DSID ini sudah ada → kalau ya update.
    const listRes = await callApi('admin/accounts', { headers: { 'x-access-code': accessCode } });
    if (listRes.status === 401) throw new Error('Access Code salah.');
    if (!listRes.ok) throw new Error(`Gagal terhubung ke server (${listRes.status}).`);
    const listData = await listRes.json();
    if (!listData.success) throw new Error(listData.error || 'Gagal mengambil daftar akun.');

    const existing = (listData.data || []).find(a => String(a.dsid) === String(captured.dsid));

    const payload = {
        name: name || (email ? `Akun ${email}` : `Akun DSID ${captured.dsid}`),
        subdomain: captured.subdomain,
        dsid: captured.dsid,
        clientId: captured.clientId,
        cookies: captured.cookies,
        email: email || (existing ? existing.email : ''),
    };
    if (appPassword) payload.appPassword = appPassword;

    const writePath = existing ? ('admin/accounts/' + existing.id) : 'admin/accounts';
    const method = existing ? 'PUT' : 'POST';

    const res = await callApi(writePath, {
        method,
        headers: {
            'Content-Type': 'application/json',
            'x-access-code': accessCode
        },
        body: JSON.stringify(payload)
    });
    const result = await res.json();
    if (!res.ok || !result.success) {
        throw new Error(result.error || `Server error ${res.status}`);
    }
    return { ok: true, action: existing ? 'updated' : 'created', account: result.data };
}
