const $ = (id) => document.getElementById(id);

const fields = {
    baseUrl: $('baseUrl'),
    accessCode: $('accessCode'),
    name: $('name'),
    email: $('email'),
    appPassword: $('appPassword')
};
const panel = $('capture-panel');
const statusEl = $('status');
const btnSend = $('btn-send');
const btnClear = $('btn-clear');

const SETTINGS_KEY = 'hmeSettings';

function setStatus(text, kind = 'info') {
    statusEl.textContent = text;
    statusEl.className = 'status ' + kind;
    statusEl.style.display = 'block';
}

function renderPanel(captured) {
    if (!captured) {
        panel.className = 'panel empty';
        panel.textContent = 'Belum ada sesi tertangkap. Buka iCloud Web dan generate / list HME sekali.';
        btnSend.disabled = true;
        return;
    }
    panel.className = 'panel';
    const ts = new Date(captured.capturedAt).toLocaleString('id-ID');
    panel.innerHTML = `
        <div class="row-info"><span>Subdomain</span><span title="${captured.subdomain}">${captured.subdomain}</span></div>
        <div class="row-info"><span>DSID</span><span title="${captured.dsid}">${captured.dsid}</span></div>
        <div class="row-info"><span>Client ID</span><span title="${captured.clientId}">${captured.clientId}</span></div>
        <div class="row-info"><span>Cookie</span><span>${captured.cookies.length} char</span></div>
        <div class="row-info"><span>Tertangkap</span><span>${ts}</span></div>
    `;
    btnSend.disabled = false;
}

async function loadAll() {
    const data = await chrome.storage.local.get([SETTINGS_KEY, 'lastCapture']);
    const settings = data[SETTINGS_KEY] || {};
    fields.baseUrl.value = settings.baseUrl || 'http://localhost:3000';
    fields.accessCode.value = settings.accessCode || '';
    fields.name.value = settings.name || '';
    fields.email.value = settings.email || '';
    // App password jangan auto-fill biar tidak tersangkut di storage tanpa diminta
    renderPanel(data.lastCapture || null);
}

async function persistSettings() {
    const settings = {
        baseUrl: fields.baseUrl.value.trim(),
        accessCode: fields.accessCode.value,
        name: fields.name.value.trim(),
        email: fields.email.value.trim()
    };
    await chrome.storage.local.set({ [SETTINGS_KEY]: settings });
}

btnSend.addEventListener('click', async () => {
    btnSend.disabled = true;
    setStatus('Mengirim...', 'info');
    await persistSettings();

    const data = await chrome.storage.local.get('lastCapture');
    const captured = data.lastCapture;
    if (!captured) {
        setStatus('Belum ada sesi tertangkap. Buka iCloud HME dulu.', 'err');
        btnSend.disabled = false;
        return;
    }

    chrome.runtime.sendMessage({
        type: 'PUSH_TO_ADMIN',
        payload: {
            baseUrl: fields.baseUrl.value.trim(),
            accessCode: fields.accessCode.value,
            name: fields.name.value.trim(),
            email: fields.email.value.trim(),
            appPassword: fields.appPassword.value, // hanya dikirim, tidak disimpan
            captured
        }
    }, (resp) => {
        btnSend.disabled = false;
        if (!resp) {
            setStatus('Tidak ada respons dari extension.', 'err');
            return;
        }
        if (resp.ok) {
            const verb = resp.action === 'updated' ? 'diperbarui' : 'dibuat';
            setStatus(`Akun ${resp.account.name} berhasil ${verb}.`, 'ok');
            // Bersihkan input rahasia setelah sukses
            fields.appPassword.value = '';
        } else {
            setStatus(resp.error || 'Gagal kirim.', 'err');
        }
    });
});

btnClear.addEventListener('click', async () => {
    await chrome.storage.local.remove('lastCapture');
    renderPanel(null);
    setStatus('Capture dibersihkan.', 'info');
});

['baseUrl', 'accessCode', 'name', 'email'].forEach(k => {
    fields[k].addEventListener('change', persistSettings);
});

loadAll();
