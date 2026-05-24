document.addEventListener('DOMContentLoaded', () => {
    // ==== Elements ====
    const loginSection = document.getElementById('login-section');
    const adminSection = document.getElementById('admin-section');
    const loginForm = document.getElementById('login-form');
    const inputAccessCode = document.getElementById('access-code');
    const btnLogin = document.getElementById('btn-login');
    const loginMessageBox = document.getElementById('login-message');

    const accountList = document.getElementById('account-list');
    const formTitle = document.getElementById('form-title');
    const form = document.getElementById('admin-form');
    const inputs = {
        id: document.getElementById('account-id'),
        name: document.getElementById('acc-name'),
        dsid: document.getElementById('acc-dsid'),
        clientId: document.getElementById('acc-clientid'),
        cookies: document.getElementById('acc-cookies'),
        email: document.getElementById('acc-email'),
        appPassword: document.getElementById('acc-app-password'),
        subdomain: document.getElementById('acc-subdomain')
    };
    const btnSave = document.getElementById('btn-save');
    const btnDelete = document.getElementById('btn-delete');
    const btnReset = document.getElementById('btn-reset');
    const btnNew = document.getElementById('btn-new');
    const messageBox = document.getElementById('message');

    let currentAccessCode = sessionStorage.getItem('adminAccessCode') || '';
    let accountsCache = [];
    let selectedId = '';

    // ==== Helpers ====
    const showMessage = (text, isError = false) => {
        messageBox.textContent = text;
        messageBox.className = `mt-4 p-3 rounded text-sm text-center font-medium block ${isError ? 'bg-red-100 text-red-700' : 'bg-green-100 text-green-700'}`;
        clearTimeout(showMessage._t);
        showMessage._t = setTimeout(() => messageBox.classList.add('hidden'), 4000);
    };
    const showLoginMessage = (text, isError = false) => {
        loginMessageBox.textContent = text;
        loginMessageBox.className = `mt-4 p-3 rounded text-sm text-center font-medium block ${isError ? 'bg-red-100 text-red-700' : 'bg-green-100 text-green-700'}`;
        setTimeout(() => loginMessageBox.classList.add('hidden'), 3000);
    };
    const escapeHtml = s => String(s || '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

    const apiHeaders = (extra = {}) => ({
        'x-access-code': currentAccessCode,
        ...extra
    });

    // ==== API ====
    async function fetchAccounts() {
        const res = await fetch('/api/admin/accounts', { headers: apiHeaders() });
        if (res.status === 401) {
            sessionStorage.removeItem('adminAccessCode');
            currentAccessCode = '';
            adminSection.classList.add('hidden');
            loginSection.classList.remove('hidden');
            showLoginMessage('Access Code salah atau kedaluwarsa.', true);
            return [];
        }
        const result = await res.json();
        return result.success ? result.data : [];
    }

    async function refreshList() {
        accountsCache = await fetchAccounts();
        renderList();
    }

    async function saveAccount(payload) {
        const isUpdate = !!payload.id;
        const url = isUpdate ? `/api/admin/accounts/${payload.id}` : '/api/admin/accounts';
        const res = await fetch(url, {
            method: isUpdate ? 'PUT' : 'POST',
            headers: apiHeaders({ 'Content-Type': 'application/json' }),
            body: JSON.stringify(payload)
        });
        return res.json();
    }

    async function deleteAccount(id) {
        const res = await fetch(`/api/admin/accounts/${id}`, {
            method: 'DELETE',
            headers: apiHeaders()
        });
        return res.json();
    }

    // ==== Rendering ====
    function renderList() {
        accountList.innerHTML = '';
        if (!accountsCache.length) {
            accountList.innerHTML = '<p class="text-sm text-gray-500 text-center py-4">Belum ada akun.</p>';
            return;
        }
        accountsCache.forEach(acc => {
            const el = document.createElement('div');
            const active = acc.id === selectedId;
            el.className = `p-2 rounded cursor-pointer border transition ${active ? 'bg-blue-50 border-blue-300' : 'bg-white border-gray-200 hover:bg-gray-100'}`;
            el.innerHTML = `
                <div class="font-semibold text-sm text-gray-800 truncate">${escapeHtml(acc.name)}</div>
                <div class="text-xs text-gray-500 truncate">${escapeHtml(acc.email || '(IMAP belum diatur)')}</div>
                <div class="text-xs text-gray-400 truncate">DSID: ${escapeHtml(acc.dsid || '-')}</div>
            `;
            el.addEventListener('click', () => selectAccount(acc.id));
            accountList.appendChild(el);
        });
    }

    function selectAccount(id) {
        const acc = accountsCache.find(a => a.id === id);
        if (!acc) return;
        selectedId = id;
        inputs.id.value = acc.id;
        inputs.name.value = acc.name || '';
        inputs.dsid.value = acc.dsid || '';
        inputs.clientId.value = acc.clientId || '';
        inputs.cookies.value = acc.cookies || '';
        inputs.email.value = acc.email || '';
        inputs.appPassword.value = '';
        inputs.appPassword.placeholder = acc.appPassword === '********' ? '******** (sudah diatur, kosongkan untuk tidak mengubah)' : 'App-specific password';
        inputs.subdomain.value = acc.subdomain || '';
        formTitle.textContent = 'Edit Akun: ' + acc.name;
        btnDelete.classList.remove('hidden');
        renderList();
    }

    function resetForm(forNew = true) {
        selectedId = '';
        Object.values(inputs).forEach(i => { if (i.tagName !== 'INPUT' || i.type !== 'hidden') i.value = ''; });
        inputs.id.value = '';
        inputs.appPassword.placeholder = 'App-specific password';
        formTitle.textContent = forNew ? 'Tambah Akun Baru' : 'Form Akun';
        btnDelete.classList.add('hidden');
        renderList();
    }

    // ==== Events ====
    loginForm.addEventListener('submit', async (e) => {
        e.preventDefault();
        currentAccessCode = inputAccessCode.value.trim();
        btnLogin.disabled = true; btnLogin.textContent = 'Memeriksa...';
        try {
            const res = await fetch('/api/admin/accounts', { headers: apiHeaders() });
            if (res.status === 401) {
                showLoginMessage('Access Code salah.', true);
                currentAccessCode = '';
                return;
            }
            const result = await res.json();
            if (!result.success) {
                showLoginMessage(result.error || 'Gagal masuk.', true);
                return;
            }
            sessionStorage.setItem('adminAccessCode', currentAccessCode);
            loginSection.classList.add('hidden');
            adminSection.classList.remove('hidden');
            accountsCache = result.data;
            renderList();
        } catch (err) {
            showLoginMessage('Gagal menghubungi server.', true);
        } finally {
            btnLogin.disabled = false; btnLogin.textContent = 'Masuk';
        }
    });

    btnNew.addEventListener('click', () => resetForm(true));
    btnReset.addEventListener('click', () => resetForm(true));

    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        btnSave.disabled = true; btnSave.textContent = 'Menyimpan...';
        try {
            const payload = {
                id: inputs.id.value || undefined,
                name: inputs.name.value.trim(),
                dsid: inputs.dsid.value.trim(),
                clientId: inputs.clientId.value.trim(),
                cookies: inputs.cookies.value.trim(),
                email: inputs.email.value.trim(),
                subdomain: inputs.subdomain.value.trim()
            };
            const pwd = inputs.appPassword.value.trim();
            if (pwd) payload.appPassword = pwd;

            const result = await saveAccount(payload);
            if (!result.success) {
                showMessage(result.error || 'Gagal menyimpan.', true);
                return;
            }
            showMessage('Berhasil disimpan.');
            await refreshList();
            selectAccount(result.data.id);
        } catch (err) {
            showMessage('Terjadi kesalahan jaringan.', true);
        } finally {
            btnSave.disabled = false; btnSave.textContent = 'Simpan';
        }
    });

    btnDelete.addEventListener('click', async () => {
        if (!selectedId) return;
        const acc = accountsCache.find(a => a.id === selectedId);
        if (!acc) return;
        if (!confirm(`Hapus akun "${acc.name}"? Tindakan ini tidak menghapus data di iCloud.`)) return;
        const result = await deleteAccount(selectedId);
        if (!result.success) {
            showMessage(result.error || 'Gagal menghapus.', true);
            return;
        }
        showMessage('Akun dihapus.');
        resetForm(true);
        await refreshList();
    });

    // Auto-login jika ada session
    if (currentAccessCode) {
        (async () => {
            const res = await fetch('/api/admin/accounts', { headers: apiHeaders() });
            if (res.status === 401) {
                sessionStorage.removeItem('adminAccessCode');
                currentAccessCode = '';
                return;
            }
            const result = await res.json();
            if (result.success) {
                loginSection.classList.add('hidden');
                adminSection.classList.remove('hidden');
                accountsCache = result.data;
                renderList();
            }
        })();
    }
});
