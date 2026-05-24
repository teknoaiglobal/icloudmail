document.addEventListener('DOMContentLoaded', () => {
    const btnGenerate = document.getElementById('btn-generate');
    const btnReserve = document.getElementById('btn-reserve');
    const btnCancel = document.getElementById('btn-cancel');
    const btnRefreshInbox = document.getElementById('btn-refresh-inbox');
    const btnBackHome = document.getElementById('btn-back-home');
    const btnShowSaved = document.getElementById('btn-show-saved');
    const btnBackFromSaved = document.getElementById('btn-back-from-saved');
    
    const stepGenerate = document.getElementById('step-generate');
    const stepReserve = document.getElementById('step-reserve');
    const stepInbox = document.getElementById('step-inbox');
    const stepSaved = document.getElementById('step-saved');
    
    const inputEmail = document.getElementById('generated-email');
    const inputLabel = document.getElementById('email-label');
    const inputNote = document.getElementById('email-note');
    
    const loading = document.getElementById('loading');
    const loadingText = document.getElementById('loading-text');
    const messageBox = document.getElementById('message');

    const inboxEmailDisplay = document.getElementById('inbox-email-display');
    const inboxMessages = document.getElementById('inbox-messages');
    const savedEmailsList = document.getElementById('saved-emails-list');
    const mainCard = document.getElementById('main-card');
    const accountPicker = document.getElementById('account-picker');
    const noAccountHint = document.getElementById('no-account-hint');

    let accountsList = [];

    // Helper: header dengan akun aktif
    const apiHeaders = (extra = {}) => {
        const id = accountPicker?.value || '';
        return { ...(id ? { 'x-account-id': id } : {}), ...extra };
    };

    function setWideMode(wide) {
        if (!mainCard) return;
        mainCard.classList.toggle('max-w-md', !wide);
        mainCard.classList.toggle('max-w-3xl', wide);
    }

    async function loadAccounts() {
        try {
            const res = await fetch(`${API_BASE_URL}/api/accounts`);
            const result = await res.json();
            accountsList = (result.success && result.data) ? result.data : [];
            accountPicker.innerHTML = '';
            if (!accountsList.length) {
                noAccountHint.classList.remove('hidden');
                btnGenerate.disabled = true;
                btnShowSaved.disabled = true;
                return;
            }
            noAccountHint.classList.add('hidden');
            btnGenerate.disabled = false;
            btnShowSaved.disabled = false;
            const lastUsed = localStorage.getItem('lastUsedAccountId');
            accountsList.forEach(a => {
                const opt = document.createElement('option');
                opt.value = a.id;
                opt.textContent = a.email ? `${a.name} — ${a.email}` : a.name;
                accountPicker.appendChild(opt);
            });
            if (lastUsed && accountsList.some(a => a.id === lastUsed)) {
                accountPicker.value = lastUsed;
            }
        } catch (err) {
            console.error('Gagal memuat daftar akun', err);
        }
    }

    accountPicker?.addEventListener('change', () => {
        if (accountPicker.value) {
            localStorage.setItem('lastUsedAccountId', accountPicker.value);
        }
    });

    loadAccounts();

    // Ganti dengan URL Backend Anda jika sudah di-deploy (contoh: https://api.domainanda.com)
    const API_BASE_URL = window.location.origin;

    let currentHmeEmail = '';

    const showMessage = (text, isError = false) => {
        messageBox.textContent = text;
        messageBox.className = `mt-4 p-3 rounded text-sm text-center font-medium block ${isError ? 'bg-red-100 text-red-700' : 'bg-green-100 text-green-700'}`;
        setTimeout(() => {
            messageBox.classList.add('hidden');
        }, 5000);
    };

    const showLoading = (show, text = 'Memproses...') => {
        loadingText.textContent = text;
        if (show) {
            loading.classList.remove('hidden');
            btnGenerate.disabled = true;
            btnReserve.disabled = true;
        } else {
            loading.classList.add('hidden');
            btnGenerate.disabled = false;
            btnReserve.disabled = false;
        }
    };

    btnGenerate.addEventListener('click', async () => {
        showLoading(true, 'Menghasilkan email acak...');
        try {
            const response = await fetch(`${API_BASE_URL}/api/generate`, {
                method: 'POST',
                headers: apiHeaders({ 'Content-Type': 'application/json' })
            });
            const result = await response.json();
            
            if (result.success && result.data && result.data.result && result.data.result.hme) {
                inputEmail.value = result.data.result.hme;
                stepGenerate.classList.add('hidden');
                stepReserve.classList.remove('hidden');
            } else {
                showMessage('Gagal menghasilkan email. Cek konfigurasi server.', true);
            }
        } catch (error) {
            showMessage('Terjadi kesalahan jaringan.', true);
        } finally {
            showLoading(false);
        }
    });

    btnReserve.addEventListener('click', async () => {
        const label = inputLabel.value.trim();
        if (!label) {
            showMessage('Label wajib diisi!', true);
            return;
        }

        showLoading(true, 'Mendaftarkan email...');
        try {
            // 1. Reserve the email
            const reserveResponse = await fetch(`${API_BASE_URL}/api/reserve`, {
                method: 'POST',
                headers: apiHeaders({ 'Content-Type': 'application/json' }),
                body: JSON.stringify({
                    hme: inputEmail.value,
                    label: label,
                    note: inputNote.value.trim()
                })
            });
            const reserveResult = await reserveResponse.json();
            
            if (reserveResult.success && reserveResult.data && reserveResult.data.result && reserveResult.data.result.hme) {
                // 2. Get the full email details using anonymousId (sama seperti flow iCloud asli)
                const anonymousId = reserveResult.data.result.hme.anonymousId;
                
                showLoading(true, 'Mengambil detail email...');
                const getResponse = await fetch(`${API_BASE_URL}/api/get`, {
                    method: 'POST',
                    headers: apiHeaders({ 'Content-Type': 'application/json' }),
                    body: JSON.stringify({ anonymousId })
                });
                const getResult = await getResponse.json();

                if (getResult.success) {
                    showMessage('Berhasil! Email Hide My Email siap digunakan.');

                    // Akun yang dipakai (server mengembalikan accountId; fallback ke picker)
                    const usedAccountId = getResult.accountId || accountPicker?.value || '';
                    const usedAccount = accountsList.find(a => a.id === usedAccountId);

                    // Simpan email ke localStorage
                    const savedEmails = JSON.parse(localStorage.getItem('savedEmails') || '[]');
                    const newEmailData = {
                        email: inputEmail.value,
                        label: label,
                        note: inputNote.value.trim(),
                        date: new Date().toISOString(),
                        accountId: usedAccountId,
                        accountName: usedAccount ? usedAccount.name : ''
                    };
                    if (!savedEmails.find(e => e.email === newEmailData.email)) {
                        savedEmails.push(newEmailData);
                        localStorage.setItem('savedEmails', JSON.stringify(savedEmails));
                    }

                    // Simpan email saat ini untuk inbox
                    currentHmeEmail = inputEmail.value;
                    inboxEmailDisplay.textContent = currentHmeEmail;

                    // Pindah ke UI Inbox
                    setTimeout(() => {
                        stepReserve.classList.add('hidden');
                        stepInbox.classList.remove('hidden');
                        setWideMode(true);
                        loadInbox(); // Otomatis load inbox saat masuk
                    }, 1500);
                } else {
                    showMessage(getResult.error || 'Gagal mengambil detail email.', true);
                }
            } else {
                showMessage(reserveResult.error || 'Gagal mendaftarkan email.', true);
            }
        } catch (error) {
            showMessage('Terjadi kesalahan jaringan.', true);
        } finally {
            showLoading(false);
        }
    });

    btnCancel.addEventListener('click', () => {
        stepReserve.classList.add('hidden');
        stepGenerate.classList.remove('hidden');
        inputEmail.value = '';
        inputLabel.value = '';
        inputNote.value = '';
    });

    btnBackHome.addEventListener('click', () => {
        stepInbox.classList.add('hidden');
        stepGenerate.classList.remove('hidden');
        setWideMode(false);
        inputEmail.value = '';
        inputLabel.value = '';
        inputNote.value = '';
        currentHmeEmail = '';
    });

    if (btnShowSaved) {
        btnShowSaved.addEventListener('click', () => {
            stepGenerate.classList.add('hidden');
            stepSaved.classList.remove('hidden');
            loadSavedEmails();
        });
    }

    if (btnBackFromSaved) {
        btnBackFromSaved.addEventListener('click', () => {
            stepSaved.classList.add('hidden');
            stepGenerate.classList.remove('hidden');
        });
    }

    function loadSavedEmails() {
        const savedEmails = JSON.parse(localStorage.getItem('savedEmails') || '[]');
        if (savedEmails.length === 0) {
            savedEmailsList.innerHTML = '<p class="text-sm text-gray-500 text-center py-4">Belum ada email yang tersimpan.</p>';
            return;
        }

        savedEmailsList.innerHTML = '';
        // Urutkan dari yang terbaru
        savedEmails.sort((a, b) => new Date(b.date) - new Date(a.date));

        savedEmails.forEach(item => {
            const dateStr = new Date(item.date).toLocaleString('id-ID', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });
            const acc = item.accountId ? accountsList.find(a => a.id === item.accountId) : null;
            const accLabel = acc ? acc.name : (item.accountName || '');
            const el = document.createElement('div');
            el.className = 'bg-white p-3 rounded shadow-sm border border-gray-100 flex flex-col cursor-pointer hover:bg-gray-50 transition duration-150';
            el.innerHTML = `
                <div class="flex justify-between items-start">
                    <span class="font-bold text-gray-800 text-sm truncate pr-2">${item.label || 'Tanpa Label'}</span>
                    <button class="text-red-500 text-xs hover:text-red-700 font-semibold btn-delete-saved px-2 py-1 rounded hover:bg-red-50" data-email="${item.email}">Hapus</button>
                </div>
                <span class="text-blue-600 font-mono text-sm mt-1 break-all">${item.email}</span>
                ${item.note ? `<span class="text-xs text-gray-600 mt-1 italic">${item.note}</span>` : ''}
                <div class="flex justify-between items-center mt-2">
                    <span class="text-xs text-gray-400">${dateStr}</span>
                    ${accLabel ? `<span class="text-xs bg-blue-50 text-blue-700 px-2 py-0.5 rounded-full border border-blue-100">${accLabel}</span>` : ''}
                </div>
            `;
            
            // Klik untuk buka inbox
            el.addEventListener('click', (e) => {
                if (e.target.classList.contains('btn-delete-saved')) {
                    if(confirm('Hapus email ini dari daftar tersimpan? (Tidak menghapus dari iCloud)')) {
                        const emailToDelete = e.target.getAttribute('data-email');
                        const updatedEmails = savedEmails.filter(em => em.email !== emailToDelete);
                        localStorage.setItem('savedEmails', JSON.stringify(updatedEmails));
                        loadSavedEmails(); // refresh list
                    }
                    e.stopPropagation();
                    return;
                }
                
                // Set picker ke akun yang dipakai untuk email ini (kalau masih ada)
                if (item.accountId && accountsList.some(a => a.id === item.accountId)) {
                    accountPicker.value = item.accountId;
                    localStorage.setItem('lastUsedAccountId', item.accountId);
                }

                // Buka inbox
                currentHmeEmail = item.email;
                inboxEmailDisplay.textContent = currentHmeEmail;
                stepSaved.classList.add('hidden');
                stepInbox.classList.remove('hidden');
                setWideMode(true);
                loadInbox();
            });

            savedEmailsList.appendChild(el);
        });
    }

    btnRefreshInbox.addEventListener('click', () => {
        if (currentHmeEmail) {
            loadInbox();
        }
    });

    // ===== Helpers untuk preview & render iframe =====

    // Buang karakter invisible/zero-width yang biasa dipakai tracking pixel
    function stripInvisible(s) {
        if (!s) return '';
        return s.replace(/[\u200B-\u200F\u202A-\u202E\u2060-\u206F\uFEFF\u00AD]/g, '');
    }

    function escapeHtml(s) {
        return String(s || '').replace(/[&<>"']/g, c => ({
            '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
        })[c]);
    }

    // Pisahkan nama & email dari format: "Nama" <user@host>
    function parseAddress(raw) {
        if (!raw) return { name: '', email: '' };
        const m = String(raw).match(/^\s*"?([^"<]*?)"?\s*<([^>]+)>\s*$/);
        if (m) return { name: m[1].trim(), email: m[2].trim() };
        return { name: '', email: String(raw).trim() };
    }

    function getInitial(name, email) {
        const src = (name && name.trim()) || (email || '?');
        return src.trim().charAt(0).toUpperCase() || '?';
    }

    function makePreview(text) {
        const cleaned = stripInvisible(text || '').replace(/\s+/g, ' ').trim();
        return cleaned.length > 110 ? cleaned.slice(0, 110) + '…' : cleaned;
    }

    // Bangun srcdoc HTML dengan basis style + base target=_blank supaya link aman
    function buildSrcDoc(html) {
        const baseStyle = `
            <style>
                html, body { margin:0; padding:12px; font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif; color:#1f2937; background:#fff; }
                img { max-width:100%; height:auto; }
                a { color:#2563eb; }
                table { max-width:100% !important; }
                pre, code { white-space:pre-wrap; word-break:break-word; }
            </style>`;
        return `<!doctype html><html><head><meta charset="utf-8"><base target="_blank">${baseStyle}</head><body>${html}</body></html>`;
    }

    // Auto-resize iframe ke tinggi konten
    function autosizeIframe(iframe) {
        try {
            const doc = iframe.contentDocument || iframe.contentWindow.document;
            const h = Math.max(
                doc.body ? doc.body.scrollHeight : 0,
                doc.documentElement ? doc.documentElement.scrollHeight : 0,
                200
            );
            iframe.style.height = Math.min(h + 20, 800) + 'px';
        } catch (e) { /* sandbox tanpa same-origin -> tidak bisa diukur, biarkan default */ }
    }

    async function loadInbox() {
        inboxMessages.innerHTML = '<p class="text-sm text-gray-500 text-center py-4">Memuat pesan...</p>';
        btnRefreshInbox.disabled = true;
        btnRefreshInbox.textContent = 'Memuat...';

        try {
            const response = await fetch(`${API_BASE_URL}/api/inbox`, {
                method: 'POST',
                headers: apiHeaders({ 'Content-Type': 'application/json' }),
                body: JSON.stringify({ hmeEmail: currentHmeEmail })
            });
            const result = await response.json();

            if (!result.success) {
                inboxMessages.innerHTML = `<p class="text-sm text-red-500 text-center py-4">${escapeHtml(result.error || 'Gagal memuat pesan.')}</p>`;
                return;
            }

            if (result.data.length === 0) {
                inboxMessages.innerHTML = '<p class="text-sm text-gray-500 text-center py-4">Belum ada pesan yang masuk ke alamat ini.</p>';
                return;
            }

            inboxMessages.innerHTML = '';

            result.data.forEach((msg, idx) => {
                const date = msg.date ? new Date(msg.date).toLocaleString('id-ID', {
                    day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit'
                }) : '';
                const fromInfo = parseAddress(msg.from);
                const initial = getInitial(fromInfo.name, fromInfo.email);
                const subject = msg.subject || '(Tanpa Subjek)';
                const preview = makePreview(msg.text) || (msg.html ? '(HTML message)' : '');

                const card = document.createElement('div');
                card.className = 'bg-white rounded shadow-sm border border-gray-100 overflow-hidden';

                // Header (klik untuk expand)
                const header = document.createElement('div');
                header.className = 'flex items-start gap-3 p-3 cursor-pointer hover:bg-gray-50 transition';
                header.innerHTML = `
                    <div class="flex-shrink-0 w-9 h-9 rounded-full bg-gray-300 text-white flex items-center justify-center font-semibold text-sm">
                        ${escapeHtml(initial)}
                    </div>
                    <div class="flex-1 min-w-0">
                        <div class="flex justify-between items-start gap-2">
                            <span class="font-semibold text-gray-800 text-sm truncate">${escapeHtml(fromInfo.name || fromInfo.email || 'Unknown')}</span>
                            <span class="text-xs text-gray-500 whitespace-nowrap flex-shrink-0">${escapeHtml(date)}</span>
                        </div>
                        <div class="text-sm text-gray-800 truncate">${escapeHtml(subject)}</div>
                        <div class="text-xs text-gray-500 truncate mt-0.5">${escapeHtml(preview)}</div>
                    </div>
                    <span class="chevron text-gray-400 text-xs ml-1 mt-1">▸</span>
                `;
                card.appendChild(header);

                // Body (hidden, render lazy)
                const body = document.createElement('div');
                body.className = 'hidden border-t border-gray-100';
                body.innerHTML = `
                    <div class="px-3 pt-2 pb-1 text-xs text-gray-500">
                        <div><span class="font-medium text-gray-700">Dari:</span> ${escapeHtml(msg.from || '')}</div>
                        <div><span class="font-medium text-gray-700">Untuk:</span> ${escapeHtml(msg.to || '')}</div>
                    </div>
                    <div class="px-3 pb-3">
                        <div class="border border-gray-200 rounded bg-white">
                            <div class="msg-iframe-mount"></div>
                        </div>
                    </div>
                `;
                card.appendChild(body);

                let mounted = false;
                header.addEventListener('click', () => {
                    const isHidden = body.classList.contains('hidden');
                    body.classList.toggle('hidden');
                    header.querySelector('.chevron').textContent = isHidden ? '▾' : '▸';

                    if (isHidden && !mounted) {
                        mounted = true;
                        const mount = body.querySelector('.msg-iframe-mount');
                        if (msg.html && msg.html.trim()) {
                            const iframe = document.createElement('iframe');
                            iframe.setAttribute('sandbox', 'allow-same-origin allow-popups');
                            iframe.style.cssText = 'width:100%;border:0;display:block;height:300px;background:#fff;';
                            iframe.srcdoc = buildSrcDoc(msg.html);
                            iframe.addEventListener('load', () => autosizeIframe(iframe));
                            mount.appendChild(iframe);
                        } else {
                            const pre = document.createElement('div');
                            pre.className = 'text-sm text-gray-700 p-3 whitespace-pre-wrap break-words';
                            pre.textContent = stripInvisible(msg.text) || 'Tidak ada konten.';
                            mount.appendChild(pre);
                        }
                    }
                });

                inboxMessages.appendChild(card);
            });
        } catch (error) {
            console.error(error);
            inboxMessages.innerHTML = '<p class="text-sm text-red-500 text-center py-4">Gagal memuat pesan. Pastikan server terhubung.</p>';
        } finally {
            btnRefreshInbox.disabled = false;
            btnRefreshInbox.textContent = 'Refresh Inbox';
        }
    }
});
