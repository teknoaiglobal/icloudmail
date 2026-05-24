<?php
/**
 * iCloud Hide My Email — single-file PHP edition
 *
 * Deploy:
 *   1. Upload file ini ke folder yang ingin diakses publik (mis. public_html/hme/).
 *   2. (Opsional) Upload .htaccess yang disertakan supaya URL /api/* bersih.
 *   3. Akses https://domain-anda.com/icloud-hme.php — atau atur InvocationKindName index.
 *
 * Fitur:
 *   - Multi-akun iCloud (DSID, cookies, IMAP per akun) tersimpan di accounts.json.
 *   - HME generate / reserve / get / list via cURL.
 *   - Inbox via IMAP (ekstensi PHP imap) — render HTML asli email seperti iCloud Mail.
 *   - Panel Admin terlindungi Access Code.
 *   - Kompatibel dengan Chrome Extension (paths /api/* via .htaccess, atau ?path= tanpa).
 *
 * Persyaratan PHP:
 *   - PHP 7.4+ (8.x direkomendasikan)
 *   - Ekstensi: curl, json, imap, mbstring (semua biasanya tersedia di cPanel)
 */

declare(strict_types=1);

// Tampilkan error sebagai JSON agar tidak blank page saat 500
ini_set('display_errors', '0');
error_reporting(E_ALL);
set_exception_handler(function (Throwable $e) {
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode([
        'success' => false,
        'error'   => $e->getMessage(),
        'where'   => basename($e->getFile()) . ':' . $e->getLine(),
    ]);
    exit;
});
set_error_handler(function ($severity, $message, $file, $line) {
    // Hanya error fatal yang dilempar sebagai exception. Notice/warning dibiarkan
    // supaya fungsi seperti imap_* yang sering "warning" tidak crash.
    $fatal = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;
    if (!($severity & $fatal)) return false;
    throw new ErrorException($message, 0, $severity, $file, $line);
});

// ============== KONFIG ==============
$ADMIN_PASSWORD   = getenv('ADMIN_PASSWORD') ?: '4rg0v14N';
$ACCOUNTS_FILE    = __DIR__ . '/accounts.json';
$DEFAULT_SUBDOMAIN = 'p188-maildomainws.icloud.com';
$APP_VERSION      = '1.0.0';

// ============== HELPER ==============
function read_json_body(): array {
    $raw = file_get_contents('php://input');
    if (!$raw) return [];
    $j = json_decode($raw, true);
    return is_array($j) ? $j : [];
}
function json_response($data, int $status = 200): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function ok($data = null, array $extra = []): void {
    $payload = ['success' => true] + $extra;
    if ($data !== null) $payload['data'] = $data;
    json_response($payload);
}
function err(int $status, string $msg, array $extra = []): void {
    json_response(['success' => false, 'error' => $msg] + $extra, $status);
}
function require_admin(): void {
    global $ADMIN_PASSWORD;
    $code = $_SERVER['HTTP_X_ACCESS_CODE'] ?? '';
    if ($code !== $ADMIN_PASSWORD) err(401, 'Access Code tidak valid');
}
function gen_id(): string {
    return bin2hex(random_bytes(8));
}
function ext_check(): array {
    $missing = [];
    foreach (['curl', 'json', 'imap', 'mbstring'] as $ext) {
        if (!extension_loaded($ext)) $missing[] = $ext;
    }
    return $missing;
}

// ============== AKUN ==============
function read_accounts(): array {
    global $ACCOUNTS_FILE;
    if (!file_exists($ACCOUNTS_FILE)) return ['accounts' => []];
    $raw = @file_get_contents($ACCOUNTS_FILE);
    $j = json_decode($raw ?: '{}', true);
    if (!is_array($j) || !isset($j['accounts']) || !is_array($j['accounts'])) {
        return ['accounts' => []];
    }
    return $j;
}
function write_accounts(array $data): void {
    global $ACCOUNTS_FILE;
    $tmp = $ACCOUNTS_FILE . '.tmp';
    file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX);
    rename($tmp, $ACCOUNTS_FILE);
    @chmod($ACCOUNTS_FILE, 0600);
}
function public_view(array $a): array {
    global $DEFAULT_SUBDOMAIN;
    return [
        'id'        => $a['id'],
        'name'      => $a['name'],
        'email'     => $a['email'] ?? '',
        'subdomain' => $a['subdomain'] ?? $DEFAULT_SUBDOMAIN,
    ];
}
function admin_view(array $a): array {
    global $DEFAULT_SUBDOMAIN;
    return [
        'id'          => $a['id'],
        'name'        => $a['name'],
        'subdomain'   => $a['subdomain'] ?? $DEFAULT_SUBDOMAIN,
        'dsid'        => $a['dsid'] ?? '',
        'clientId'    => $a['clientId'] ?? '',
        'cookies'     => $a['cookies'] ?? '',
        'email'       => $a['email'] ?? '',
        'appPassword' => !empty($a['appPassword']) ? '********' : '',
        'createdAt'   => $a['createdAt'] ?? '',
    ];
}
function find_account_by_id(string $id): ?array {
    foreach (read_accounts()['accounts'] as $a) {
        if (($a['id'] ?? '') === $id) return $a;
    }
    return null;
}
function resolve_account(string $id = ''): array {
    $list = read_accounts()['accounts'];
    if (!$list) throw new RuntimeException('Belum ada akun iCloud yang terdaftar. Tambahkan via panel Admin.');
    if ($id !== '') {
        foreach ($list as $a) if (($a['id'] ?? '') === $id) return $a;
        throw new RuntimeException('Akun iCloud tidak ditemukan');
    }
    return $list[0];
}
function create_account(array $payload): array {
    global $DEFAULT_SUBDOMAIN;
    $acc = [
        'id'          => gen_id(),
        'name'        => trim((string)($payload['name'] ?? '')) ?: 'Akun iCloud',
        'subdomain'   => trim((string)($payload['subdomain'] ?? '')) ?: $DEFAULT_SUBDOMAIN,
        'dsid'        => trim((string)($payload['dsid'] ?? '')),
        'clientId'    => trim((string)($payload['clientId'] ?? '')),
        'cookies'     => trim((string)($payload['cookies'] ?? '')),
        'email'       => trim((string)($payload['email'] ?? '')),
        'appPassword' => trim((string)($payload['appPassword'] ?? '')),
        'createdAt'   => date('c'),
    ];
    if ($acc['dsid'] === '' || $acc['clientId'] === '' || $acc['cookies'] === '') {
        throw new InvalidArgumentException('DSID, Client ID, dan Cookies wajib diisi');
    }
    $data = read_accounts();
    $data['accounts'][] = $acc;
    write_accounts($data);
    return admin_view($acc);
}
function update_account(string $id, array $payload): array {
    global $DEFAULT_SUBDOMAIN;
    $data = read_accounts();
    $idx = -1;
    foreach ($data['accounts'] as $i => $a) if (($a['id'] ?? '') === $id) { $idx = $i; break; }
    if ($idx === -1) throw new RuntimeException('Akun tidak ditemukan');
    $acc = $data['accounts'][$idx];
    $next = $acc;
    if (isset($payload['name']))      $next['name']      = trim((string)$payload['name']) ?: $acc['name'];
    if (isset($payload['subdomain'])) $next['subdomain'] = trim((string)$payload['subdomain']) ?: $DEFAULT_SUBDOMAIN;
    if (isset($payload['dsid']))      $next['dsid']      = trim((string)$payload['dsid']);
    if (isset($payload['clientId']))  $next['clientId']  = trim((string)$payload['clientId']);
    if (isset($payload['cookies']))   $next['cookies']   = trim((string)$payload['cookies']);
    if (isset($payload['email']))     $next['email']     = trim((string)$payload['email']);
    if (isset($payload['appPassword'])) {
        $v = (string)$payload['appPassword'];
        if ($v !== '' && $v !== '********') $next['appPassword'] = trim($v);
    }
    if ($next['dsid'] === '' || $next['clientId'] === '' || $next['cookies'] === '') {
        throw new InvalidArgumentException('DSID, Client ID, dan Cookies wajib diisi');
    }
    $data['accounts'][$idx] = $next;
    write_accounts($data);
    return admin_view($next);
}
function delete_account(string $id): void {
    $data = read_accounts();
    $before = count($data['accounts']);
    $data['accounts'] = array_values(array_filter($data['accounts'], function ($a) use ($id) {
        return ($a['id'] ?? '') !== $id;
    }));
    if (count($data['accounts']) === $before) throw new RuntimeException('Akun tidak ditemukan');
    write_accounts($data);
}

// ============== iCloud HTTP ==============
function icloud_headers(array $account): array {
    return [
        'accept: */*',
        'accept-language: en-US,en;q=0.9',
        'content-type: text/plain',
        'cookie: ' . ($account['cookies'] ?? ''),
        'origin: https://www.icloud.com',
        'referer: https://www.icloud.com/',
        'sec-ch-ua: "Chromium";v="148", "Google Chrome";v="148", "Not/A)Brand";v="99"',
        'sec-ch-ua-mobile: ?0',
        'sec-ch-ua-platform: "Windows"',
        'sec-fetch-dest: empty',
        'sec-fetch-mode: cors',
        'sec-fetch-site: same-site',
        'user-agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/148.0.0.0 Safari/537.36',
    ];
}
function icloud_url(array $account, string $version, string $op): string {
    global $DEFAULT_SUBDOMAIN;
    $sub = $account['subdomain'] ?? $DEFAULT_SUBDOMAIN;
    return "https://{$sub}/{$version}/hme/{$op}?clientBuildNumber=2616Build17&clientMasteringNumber=2616Build17&clientId="
        . urlencode($account['clientId']) . "&dsid=" . urlencode($account['dsid']);
}
function icloud_call(array $account, string $version, string $op, ?array $body, string $method = 'POST'): array {
    $url = icloud_url($account, $version, $op);
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL            => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => icloud_headers($account),
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body !== null ? json_encode($body) : '');
    }
    $resp   = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $cerr   = curl_error($ch);
    curl_close($ch);
    if ($resp === false) throw new RuntimeException('Network error: ' . $cerr);
    $j = json_decode((string)$resp, true);
    if (!is_array($j)) throw new RuntimeException('iCloud returned non-JSON (HTTP ' . $status . ')');
    return ['status' => $status, 'data' => $j];
}

// ============== IMAP ==============
function walk_parts($structure, string $prefix = ''): array {
    $out = [];
    if (!empty($structure->parts)) {
        foreach ($structure->parts as $i => $part) {
            $partNum = $prefix === '' ? (string)($i + 1) : $prefix . '.' . ($i + 1);
            if (!empty($part->parts)) {
                $out = array_merge($out, walk_parts($part, $partNum));
            } else {
                $out[] = ['part' => $part, 'partNum' => $partNum];
            }
        }
    } else {
        $out[] = ['part' => $structure, 'partNum' => '1'];
    }
    return $out;
}
function decode_imap_body(string $data, $part): string {
    $enc = $part->encoding ?? 0;
    if ($enc === 3) $data = base64_decode($data) ?: $data;     // BASE64
    elseif ($enc === 4) $data = quoted_printable_decode($data); // QUOTED_PRINTABLE
    $charset = 'UTF-8';
    if (!empty($part->parameters)) {
        foreach ($part->parameters as $p) if (strtolower($p->attribute) === 'charset') { $charset = $p->value; break; }
    }
    if (strtoupper($charset) !== 'UTF-8') {
        $conv = @iconv($charset, 'UTF-8//TRANSLIT//IGNORE', $data);
        if ($conv !== false) $data = $conv;
    }
    return $data;
}
function decode_mime_str(string $s): string {
    if ($s === '') return $s;
    $parts = imap_mime_header_decode($s);
    $out = '';
    foreach ($parts as $p) {
        $charset = $p->charset === 'default' ? 'UTF-8' : $p->charset;
        $text = $p->text;
        if (strtoupper($charset) !== 'UTF-8') {
            $conv = @iconv($charset, 'UTF-8//TRANSLIT//IGNORE', $text);
            if ($conv !== false) $text = $conv;
        }
        $out .= $text;
    }
    return $out;
}
function imap_fetch_inbox(array $account, string $hmeEmail): array {
    if (!extension_loaded('imap')) {
        throw new RuntimeException('Ekstensi PHP "imap" tidak aktif di server. Aktifkan di cPanel atau hubungi hosting.');
    }
    if (empty($account['email']) || empty($account['appPassword'])) {
        throw new InvalidArgumentException('Akun ini belum punya kredensial IMAP (email + app-specific password). Atur di panel Admin.');
    }
    $mailbox = '{imap.mail.me.com:993/imap/ssl/novalidate-cert}INBOX';
    $imap = @imap_open($mailbox, $account['email'], $account['appPassword'], 0, 1);
    if (!$imap) {
        $errs = imap_errors() ?: [];
        throw new RuntimeException('Gagal IMAP: ' . (implode('; ', $errs) ?: 'koneksi ditolak'));
    }
    $criteria = 'TO "' . str_replace('"', '\\"', $hmeEmail) . '"';
    $ids = imap_search($imap, $criteria) ?: [];
    $msgs = [];
    foreach ($ids as $msgNo) {
        $header    = imap_headerinfo($imap, $msgNo);
        $structure = imap_fetchstructure($imap, $msgNo);
        $parts     = walk_parts($structure);
        $text = ''; $html = '';
        foreach ($parts as $p) {
            $part = $p['part'];
            $isAttachment = false;
            if (isset($part->ifdisposition) && $part->ifdisposition && isset($part->disposition)
                && strtolower($part->disposition) === 'attachment') {
                $isAttachment = true;
            }
            if ($isAttachment) continue;
            // type 0 = TEXT
            if (isset($part->type) && (int)$part->type !== 0) continue;
            $body = imap_fetchbody($imap, $msgNo, $p['partNum']);
            $body = decode_imap_body($body, $part);
            $sub = strtolower($part->subtype ?? '');
            if ($sub === 'html' && $html === '') $html = $body;
            elseif ($sub === 'plain' && $text === '') $text = $body;
        }
        $dateStr = '';
        if (!empty($header->date)) {
            $ts = strtotime($header->date);
            if ($ts) $dateStr = date('c', $ts);
        }
        $msgs[] = [
            'id'      => imap_uid($imap, $msgNo),
            'date'    => $dateStr,
            'subject' => decode_mime_str((string)($header->subject ?? '')),
            'from'    => decode_mime_str((string)($header->fromaddress ?? '')),
            'to'      => decode_mime_str((string)($header->toaddress ?? '')),
            'text'    => $text,
            'html'    => $html,
        ];
    }
    imap_errors(); // clear
    imap_close($imap);
    usort($msgs, function ($a, $b) {
        return strcmp($b['date'] ?? '', $a['date'] ?? '');
    });
    return $msgs;
}

// ============== ROUTING ==============
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// Tentukan path API: prefer ?path=, fallback parse REQUEST_URI untuk pola /api/...
$path = '';
if (isset($_GET['path'])) {
    $path = (string)$_GET['path'];
} else {
    $uri = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '';
    $script = $_SERVER['SCRIPT_NAME'] ?? '';
    $base = rtrim(str_replace('\\', '/', dirname($script)), '/');
    if ($base !== '' && strpos($uri, $base) === 0) $uri = substr($uri, strlen($base));
    $uri = '/' . ltrim($uri, '/');
    if (preg_match('#^/api/(.+)$#', $uri, $m)) $path = $m[1];
}
$path = trim($path, '/');
// Terima ?page=admin (URL bersih) atau ?view=admin (kompatibilitas lama)
$view = $_GET['page'] ?? ($_GET['view'] ?? '');

// Header umum keamanan
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

// CORS untuk extension (origin: extension://...)
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
    header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, x-access-code, x-account-id');
}
if ($method === 'OPTIONS') { http_response_code(204); exit; }

// Render HTML jika tidak ada API path
if ($path === '') {
    render_html($view === 'admin' ? 'admin' : 'home');
    exit;
}

// === API DISPATCH ===
try {
    $body      = read_json_body();
    $accountId = $_SERVER['HTTP_X_ACCOUNT_ID'] ?? ($_GET['accountId'] ?? ($body['accountId'] ?? ''));

    // Public endpoint
    if ($path === 'accounts' && $method === 'GET') {
        $list = array_map('public_view', read_accounts()['accounts']);
        ok($list);
    }
    if ($path === 'generate' && $method === 'POST') {
        $acc = resolve_account((string)$accountId);
        $r = icloud_call($acc, 'v1', 'generate', ['langCode' => 'en-us']);
        if ($r['status'] >= 400) err($r['status'], 'Gagal menghasilkan email dari iCloud', ['details' => $r['data']]);
        ok(null, ['accountId' => $acc['id'], 'data' => $r['data']]);
    }
    if ($path === 'reserve' && $method === 'POST') {
        $acc = resolve_account((string)$accountId);
        $hme = (string)($body['hme'] ?? '');
        $label = (string)($body['label'] ?? '');
        $note = (string)($body['note'] ?? '');
        if ($hme === '' || $label === '') err(400, 'Parameter "hme" (email) dan "label" wajib diisi');
        $r = icloud_call($acc, 'v1', 'reserve', ['hme' => $hme, 'label' => $label, 'note' => $note]);
        $d = $r['data'];
        if (isset($d['success']) && $d['success'] === false) {
            err(400, $d['error']['errorMessage'] ?? 'Gagal dari sisi server iCloud', ['details' => $d]);
        }
        if ($r['status'] >= 400) err($r['status'], 'Gagal mereservasi email', ['details' => $d]);
        ok(null, ['accountId' => $acc['id'], 'data' => $d]);
    }
    if ($path === 'get' && $method === 'POST') {
        $acc = resolve_account((string)$accountId);
        $aid = (string)($body['anonymousId'] ?? '');
        if ($aid === '') err(400, 'Parameter "anonymousId" wajib diisi');
        $r = icloud_call($acc, 'v2', 'get', ['anonymousId' => $aid]);
        if ($r['status'] >= 400) err($r['status'], 'Gagal mengambil detail email', ['details' => $r['data']]);
        ok(null, ['accountId' => $acc['id'], 'data' => $r['data']]);
    }
    if ($path === 'list' && $method === 'GET') {
        $acc = resolve_account((string)$accountId);
        $r = icloud_call($acc, 'v2', 'list', null, 'GET');
        if ($r['status'] >= 400) err($r['status'], 'Gagal mengambil daftar email', ['details' => $r['data']]);
        ok(null, ['accountId' => $acc['id'], 'data' => $r['data']]);
    }
    if ($path === 'inbox' && $method === 'POST') {
        $acc = resolve_account((string)$accountId);
        $hmeEmail = (string)($body['hmeEmail'] ?? '');
        if ($hmeEmail === '') err(400, 'Parameter "hmeEmail" wajib diisi');
        $msgs = imap_fetch_inbox($acc, $hmeEmail);
        ok(null, ['accountId' => $acc['id'], 'data' => $msgs]);
    }

    // Admin endpoints
    if ($path === 'admin/accounts' && $method === 'GET') {
        require_admin();
        ok(array_map('admin_view', read_accounts()['accounts']));
    }
    if ($path === 'admin/accounts' && $method === 'POST') {
        require_admin();
        ok(create_account($body));
    }
    if (preg_match('#^admin/accounts/([a-z0-9]+)$#i', $path, $m)) {
        require_admin();
        if ($method === 'PUT')    ok(update_account($m[1], $body));
        if ($method === 'DELETE') { delete_account($m[1]); ok(); }
    }

    if ($path === 'health' && $method === 'GET') {
        ok([
            'phpVersion'   => PHP_VERSION,
            'extensions'   => [
                'curl'      => extension_loaded('curl'),
                'json'      => extension_loaded('json'),
                'imap'      => extension_loaded('imap'),
                'mbstring'  => extension_loaded('mbstring'),
            ],
            'accounts'     => count(read_accounts()['accounts']),
            'accountsFile' => $ACCOUNTS_FILE,
            'writable'     => is_writable(dirname($ACCOUNTS_FILE)),
            'time'         => date('c'),
            'version'      => $APP_VERSION,
        ]);
    }

    err(404, 'Endpoint tidak dikenal: ' . $path);

} catch (InvalidArgumentException $e) {
    err(400, $e->getMessage());
} catch (Throwable $e) {
    error_log('[hme] ' . $e->getMessage());
    err(500, $e->getMessage());
}

// ============== HTML RENDER ==============
function render_html(string $view): void {
    $missing = ext_check();
    $script = htmlspecialchars($_SERVER['SCRIPT_NAME'] ?? '/icloud-hme.php', ENT_QUOTES);
    if ($view === 'admin') {
        admin_html($script, $missing);
    } else {
        home_html($script, $missing);
    }
}

function ext_warning_html(array $missing): string {
    return '<div class="bg-yellow-50 border-l-4 border-yellow-400 p-3 text-xs text-yellow-800 mb-2">'
        . '<b>Peringatan:</b> Gunakan dengan bijak. Jika tidak, akses anda akan kami batasi.'
        . '</div>';
}

function home_html(string $script, array $missing): void {
    ?><!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>iCloud Hide My Email Generator</title>
<link href="https://cdn.jsdelivr.net/npm/tailwindcss@2.2.19/dist/tailwind.min.css" rel="stylesheet">
</head>
<body class="bg-gray-100 min-h-screen flex items-center justify-center p-4">
<a href="?page=admin" class="fixed top-4 right-4 z-10 bg-white text-blue-600 hover:text-blue-800 hover:bg-blue-50 font-medium text-sm px-3 py-1.5 rounded-md shadow border border-gray-200 transition">⚙️ Admin</a>
<div class="bg-white p-8 rounded-lg shadow-md w-full max-w-md relative transition-all duration-300" id="main-card">
    <?= ext_warning_html($missing) ?>
    <div class="flex justify-center mb-6 mt-2">
        <svg class="w-12 h-12 text-blue-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/></svg>
    </div>
    <h1 class="text-2xl font-bold text-center text-gray-800 mb-4">Hide My Email</h1>

    <div id="account-picker-wrap" class="mb-4">
        <label class="block text-xs font-medium text-gray-600 mb-1">Akun iCloud Aktif</label>
        <select id="account-picker" class="block w-full border-gray-300 border rounded-md shadow-sm p-2 focus:ring-blue-500 focus:border-blue-500 text-sm bg-white"></select>
        <p id="no-account-hint" class="hidden text-xs text-red-600 mt-2">Belum ada akun. Tambahkan via <a href="?page=admin" class="underline">Admin</a>.</p>
    </div>

    <div id="step-generate" class="space-y-4">
        <p class="text-sm text-gray-600 text-center">Hasilkan alamat email unik dan acak yang terhubung ke akun iCloud Anda.</p>
        <button id="btn-generate" class="w-full bg-blue-500 hover:bg-blue-600 text-white font-semibold py-2 px-4 rounded transition duration-200">Generate Email Acak</button>
        <button id="btn-show-saved" class="w-full bg-gray-200 hover:bg-gray-300 text-gray-800 font-semibold py-2 px-4 rounded transition duration-200 mt-2">Lihat Email Tersimpan</button>
    </div>

    <div id="step-saved" class="hidden space-y-4 mt-6 border-t pt-4">
        <h2 class="text-lg font-bold text-gray-800">Email Tersimpan</h2>
        <div id="saved-emails-list" class="space-y-3 max-h-64 overflow-y-auto border border-gray-200 rounded p-2 bg-gray-50">
            <p class="text-sm text-gray-500 text-center py-4">Belum ada email yang tersimpan.</p>
        </div>
        <button id="btn-back-from-saved" class="w-full bg-gray-200 hover:bg-gray-300 text-gray-800 font-semibold py-2 px-4 rounded transition duration-200 mt-4">Kembali</button>
    </div>

    <div id="step-reserve" class="hidden space-y-4 mt-6 border-t pt-4">
        <div>
            <label class="block text-sm font-medium text-gray-700">Email yang dihasilkan:</label>
            <input type="text" id="generated-email" readonly class="mt-1 block w-full border-gray-300 rounded-md shadow-sm bg-gray-50 p-2 font-mono text-blue-700" value="">
        </div>
        <div>
            <label class="block text-sm font-medium text-gray-700">Label (Cth: Toko Online, Newsletter)</label>
            <input type="text" id="email-label" class="mt-1 block w-full border-gray-300 border rounded-md shadow-sm p-2 focus:ring-blue-500 focus:border-blue-500" placeholder="Masukkan label">
        </div>
        <div>
            <label class="block text-sm font-medium text-gray-700">Catatan (Opsional)</label>
            <textarea id="email-note" class="mt-1 block w-full border-gray-300 border rounded-md shadow-sm p-2 focus:ring-blue-500 focus:border-blue-500" rows="2" placeholder="Catatan tambahan"></textarea>
        </div>
        <div class="flex space-x-2">
            <button id="btn-cancel" class="w-1/3 bg-gray-200 hover:bg-gray-300 text-gray-800 font-semibold py-2 px-4 rounded transition duration-200">Batal</button>
            <button id="btn-reserve" class="w-2/3 bg-green-500 hover:bg-green-600 text-white font-semibold py-2 px-4 rounded transition duration-200">Gunakan Alamat Ini</button>
        </div>
    </div>

    <div id="step-inbox" class="hidden space-y-4 mt-6 border-t pt-4">
        <div>
            <h2 class="text-lg font-bold text-gray-800">Inbox</h2>
            <p class="text-sm text-gray-600 mb-2">Email: <span id="inbox-email-display" class="font-mono text-blue-600 break-all"></span></p>
            <button id="btn-refresh-inbox" class="w-full bg-blue-100 hover:bg-blue-200 text-blue-800 font-semibold py-2 px-4 rounded transition duration-200 text-sm mb-4">Refresh Inbox</button>
        </div>
        <div id="inbox-messages" class="space-y-3 max-h-[70vh] overflow-y-auto border border-gray-200 rounded p-2 bg-gray-50">
            <p class="text-sm text-gray-500 text-center py-4">Belum ada pesan.</p>
        </div>
        <button id="btn-back-home" class="w-full bg-gray-200 hover:bg-gray-300 text-gray-800 font-semibold py-2 px-4 rounded transition duration-200 mt-4">Kembali</button>
    </div>

    <div id="loading" class="hidden mt-4 text-center">
        <svg class="animate-spin h-5 w-5 text-blue-500 mx-auto" viewBox="0 0 24 24" fill="none">
            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
        </svg>
        <p class="text-sm text-gray-500 mt-2" id="loading-text">Memproses...</p>
    </div>
    <div id="message" class="hidden mt-4 p-3 rounded text-sm text-center font-medium"></div>
</div>
<script>window.HME_CFG = { script: <?= json_encode($script) ?> };</script>
<script><?php echo home_js(); ?></script>
</body>
</html>
<?php
}

function admin_html(string $script, array $missing): void {
?><!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Admin - Pengaturan iCloud</title>
<link href="https://cdn.jsdelivr.net/npm/tailwindcss@2.2.19/dist/tailwind.min.css" rel="stylesheet">
</head>
<body class="bg-gray-100 min-h-screen p-4">
<div class="max-w-5xl mx-auto bg-white rounded-lg shadow-md p-6 md:p-8">
    <div class="flex items-center justify-between mb-6 flex-wrap gap-2">
        <h1 class="text-2xl font-bold text-gray-800">Pengaturan Akun iCloud</h1>
        <a href="./" class="text-blue-500 hover:underline text-sm font-medium">⬅ Kembali ke Home</a>
    </div>
    <?= ext_warning_html($missing) ?>

    <div id="login-section" class="max-w-md mx-auto">
        <p class="text-sm text-gray-600 mb-6 text-center">Masukkan Access Code untuk membuka pengaturan.</p>
        <form id="login-form" class="space-y-4">
            <input type="password" id="access-code" class="block w-full border-gray-300 border rounded-md shadow-sm p-2 focus:ring-blue-500 focus:border-blue-500 text-center font-mono" placeholder="Access Code" required>
            <button type="submit" id="btn-login" class="w-full bg-blue-500 hover:bg-blue-600 text-white font-semibold py-2 px-4 rounded transition duration-200">Masuk</button>
        </form>
        <div id="login-message" class="hidden mt-4 p-3 rounded text-sm text-center font-medium"></div>
    </div>

    <div id="admin-section" class="hidden">
        <div class="mb-4 p-3 rounded-md bg-blue-50 border border-blue-200 text-sm text-blue-900 flex items-start gap-2">
            <span class="text-lg leading-none">⚡</span>
            <div class="flex-1">
                <div class="font-semibold">Tip: Pakai Extension untuk auto-capture</div>
                <div class="text-xs text-blue-800 mt-1">Install extension dari folder <span class="font-mono bg-white px-1 rounded">extension/</span> di proyek (Chrome/Edge: chrome://extensions → Developer mode → Load unpacked). Login iCloud Web, buka HME, klik icon extension → Kirim ke Admin.</div>
            </div>
        </div>
        <p class="text-sm text-gray-600 mb-4">Tambahkan satu atau lebih akun iCloud. Setiap akun punya DSID, cookies, dan IMAP sendiri, dan bisa dipilih dari halaman utama saat membuat / membuka Hide My Email.</p>

        <div class="grid grid-cols-1 md:grid-cols-3 gap-6">
            <div class="md:col-span-1">
                <div class="flex items-center justify-between mb-2">
                    <h2 class="text-lg font-semibold text-gray-800">Daftar Akun</h2>
                    <button id="btn-new" class="text-xs bg-blue-500 hover:bg-blue-600 text-white font-semibold py-1 px-3 rounded">+ Baru</button>
                </div>
                <div id="account-list" class="space-y-2 max-h-[60vh] overflow-y-auto border border-gray-200 rounded p-2 bg-gray-50">
                    <p class="text-sm text-gray-500 text-center py-4">Belum ada akun.</p>
                </div>
            </div>
            <div class="md:col-span-2">
                <h2 id="form-title" class="text-lg font-semibold text-gray-800 mb-3">Tambah Akun Baru</h2>
                <form id="admin-form" class="space-y-4">
                    <input type="hidden" id="account-id" value="">
                    <div>
                        <label class="block text-sm font-medium text-gray-700">Nama Akun (label)</label>
                        <input type="text" id="acc-name" class="mt-1 block w-full border-gray-300 border rounded-md shadow-sm p-2 focus:ring-blue-500 focus:border-blue-500" placeholder="Contoh: Akun Utama" required>
                    </div>
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <div>
                            <label class="block text-sm font-medium text-gray-700">DSID</label>
                            <input type="text" id="acc-dsid" class="mt-1 block w-full border-gray-300 border rounded-md shadow-sm p-2 focus:ring-blue-500 focus:border-blue-500" required>
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700">Client ID</label>
                            <input type="text" id="acc-clientid" class="mt-1 block w-full border-gray-300 border rounded-md shadow-sm p-2 focus:ring-blue-500 focus:border-blue-500" required>
                        </div>
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700">iCloud Cookies</label>
                        <textarea id="acc-cookies" rows="4" class="mt-1 block w-full border-gray-300 border rounded-md shadow-sm p-2 focus:ring-blue-500 focus:border-blue-500 font-mono text-xs" required></textarea>
                    </div>
                    <div class="border-t pt-4">
                        <h3 class="text-base font-semibold text-gray-800 mb-2">Konfigurasi IMAP (untuk Inbox)</h3>
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                            <div>
                                <label class="block text-sm font-medium text-gray-700">Email iCloud</label>
                                <input type="email" id="acc-email" class="mt-1 block w-full border-gray-300 border rounded-md shadow-sm p-2 focus:ring-blue-500 focus:border-blue-500">
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700">App-Specific Password</label>
                                <input type="password" id="acc-app-password" class="mt-1 block w-full border-gray-300 border rounded-md shadow-sm p-2 focus:ring-blue-500 focus:border-blue-500" placeholder="Kosongkan untuk tidak mengubah">
                            </div>
                        </div>
                    </div>
                    <div class="border-t pt-4">
                        <label class="block text-sm font-medium text-gray-700">iCloud Subdomain (Opsional)</label>
                        <input type="text" id="acc-subdomain" class="mt-1 block w-full border-gray-300 border rounded-md shadow-sm p-2 focus:ring-blue-500 focus:border-blue-500" placeholder="default: p188-maildomainws.icloud.com">
                    </div>
                    <div class="flex gap-2 pt-2">
                        <button type="submit" id="btn-save" class="flex-1 bg-blue-500 hover:bg-blue-600 text-white font-semibold py-2 px-4 rounded transition duration-200">Simpan</button>
                        <button type="button" id="btn-delete" class="hidden bg-red-500 hover:bg-red-600 text-white font-semibold py-2 px-4 rounded transition duration-200">Hapus</button>
                        <button type="button" id="btn-reset" class="bg-gray-200 hover:bg-gray-300 text-gray-800 font-semibold py-2 px-4 rounded transition duration-200">Bersihkan</button>
                    </div>
                </form>
                <div id="message" class="hidden mt-4 p-3 rounded text-sm text-center font-medium"></div>
            </div>
        </div>
    </div>
</div>
<script>window.HME_CFG = { script: <?= json_encode($script) ?> };</script>
<script><?php echo admin_js(); ?></script>
</body>
</html>
<?php
}

function home_js(): string {
    return <<<'JS'
(function () {
    const SCRIPT = window.HME_CFG.script;
    const apiUrl = (path, qs = '') => SCRIPT + '?path=' + encodeURIComponent(path) + (qs ? '&' + qs : '');

    document.addEventListener('DOMContentLoaded', () => {
        const $ = id => document.getElementById(id);
        const btnGenerate = $('btn-generate'), btnReserve = $('btn-reserve'), btnCancel = $('btn-cancel');
        const btnRefreshInbox = $('btn-refresh-inbox'), btnBackHome = $('btn-back-home');
        const btnShowSaved = $('btn-show-saved'), btnBackFromSaved = $('btn-back-from-saved');
        const stepGenerate = $('step-generate'), stepReserve = $('step-reserve'), stepInbox = $('step-inbox'), stepSaved = $('step-saved');
        const inputEmail = $('generated-email'), inputLabel = $('email-label'), inputNote = $('email-note');
        const loading = $('loading'), loadingText = $('loading-text'), messageBox = $('message');
        const inboxEmailDisplay = $('inbox-email-display'), inboxMessages = $('inbox-messages'), savedEmailsList = $('saved-emails-list');
        const mainCard = $('main-card'), accountPicker = $('account-picker'), noAccountHint = $('no-account-hint');

        let accountsList = [];
        let currentHmeEmail = '';

        const apiHeaders = (extra = {}) => {
            const id = accountPicker?.value || '';
            return { ...(id ? { 'x-account-id': id } : {}), ...extra };
        };
        const setWideMode = wide => {
            if (!mainCard) return;
            mainCard.classList.toggle('max-w-md', !wide);
            mainCard.classList.toggle('max-w-3xl', wide);
        };
        const escapeHtml = s => String(s || '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
        const showMessage = (text, isError = false) => {
            messageBox.textContent = text;
            messageBox.className = `mt-4 p-3 rounded text-sm text-center font-medium block ${isError ? 'bg-red-100 text-red-700' : 'bg-green-100 text-green-700'}`;
            setTimeout(() => messageBox.classList.add('hidden'), 5000);
        };
        const showLoading = (show, text = 'Memproses...') => {
            loadingText.textContent = text;
            loading.classList.toggle('hidden', !show);
            btnGenerate.disabled = show; btnReserve.disabled = show;
        };

        async function loadAccounts() {
            try {
                const res = await fetch(apiUrl('accounts'));
                const result = await res.json();
                accountsList = (result.success && result.data) ? result.data : [];
                accountPicker.innerHTML = '';
                if (!accountsList.length) {
                    noAccountHint.classList.remove('hidden');
                    btnGenerate.disabled = true; btnShowSaved.disabled = true;
                    return;
                }
                noAccountHint.classList.add('hidden');
                btnGenerate.disabled = false; btnShowSaved.disabled = false;
                const lastUsed = localStorage.getItem('lastUsedAccountId');
                accountsList.forEach((a, idx) => {
                    const opt = document.createElement('option');
                    opt.value = a.id;
                    opt.textContent = 'Server ' + (idx + 1);
                    accountPicker.appendChild(opt);
                });
                if (lastUsed && accountsList.some(a => a.id === lastUsed)) accountPicker.value = lastUsed;
            } catch (err) { console.error(err); }
        }
        accountPicker?.addEventListener('change', () => {
            if (accountPicker.value) localStorage.setItem('lastUsedAccountId', accountPicker.value);
        });
        loadAccounts();

        btnGenerate.addEventListener('click', async () => {
            showLoading(true, 'Menghasilkan email acak...');
            try {
                const r = await fetch(apiUrl('generate'), { method: 'POST', headers: apiHeaders({ 'Content-Type': 'application/json' }) });
                const result = await r.json();
                if (result.success && result.data?.result?.hme) {
                    inputEmail.value = result.data.result.hme;
                    stepGenerate.classList.add('hidden'); stepReserve.classList.remove('hidden');
                } else showMessage(result.error || 'Gagal menghasilkan email.', true);
            } catch (e) { showMessage('Terjadi kesalahan jaringan.', true); }
            finally { showLoading(false); }
        });

        btnReserve.addEventListener('click', async () => {
            const label = inputLabel.value.trim();
            if (!label) return showMessage('Label wajib diisi!', true);
            showLoading(true, 'Mendaftarkan email...');
            try {
                const reserveRes = await fetch(apiUrl('reserve'), {
                    method: 'POST',
                    headers: apiHeaders({ 'Content-Type': 'application/json' }),
                    body: JSON.stringify({ hme: inputEmail.value, label, note: inputNote.value.trim() })
                });
                const reserveResult = await reserveRes.json();
                if (!reserveResult.success || !reserveResult.data?.result?.hme) {
                    return showMessage(reserveResult.error || 'Gagal mendaftarkan email.', true);
                }
                const anonymousId = reserveResult.data.result.hme.anonymousId;
                showLoading(true, 'Mengambil detail email...');
                const getRes = await fetch(apiUrl('get'), {
                    method: 'POST',
                    headers: apiHeaders({ 'Content-Type': 'application/json' }),
                    body: JSON.stringify({ anonymousId })
                });
                const getResult = await getRes.json();
                if (!getResult.success) return showMessage(getResult.error || 'Gagal mengambil detail email.', true);

                showMessage('Berhasil! Email Hide My Email siap digunakan.');
                const usedAccountId = getResult.accountId || accountPicker?.value || '';
                const usedAccount = accountsList.find(a => a.id === usedAccountId);
                const saved = JSON.parse(localStorage.getItem('savedEmails') || '[]');
                const item = {
                    email: inputEmail.value, label, note: inputNote.value.trim(),
                    date: new Date().toISOString(),
                    accountId: usedAccountId, accountName: usedAccount ? usedAccount.name : ''
                };
                if (!saved.find(e => e.email === item.email)) {
                    saved.push(item); localStorage.setItem('savedEmails', JSON.stringify(saved));
                }
                currentHmeEmail = inputEmail.value;
                inboxEmailDisplay.textContent = currentHmeEmail;
                setTimeout(() => {
                    stepReserve.classList.add('hidden'); stepInbox.classList.remove('hidden');
                    setWideMode(true); loadInbox();
                }, 1200);
            } catch (e) { showMessage('Terjadi kesalahan jaringan.', true); }
            finally { showLoading(false); }
        });

        btnCancel.addEventListener('click', () => {
            stepReserve.classList.add('hidden'); stepGenerate.classList.remove('hidden');
            inputEmail.value = ''; inputLabel.value = ''; inputNote.value = '';
        });
        btnBackHome.addEventListener('click', () => {
            stepInbox.classList.add('hidden'); stepGenerate.classList.remove('hidden');
            setWideMode(false);
            inputEmail.value = ''; inputLabel.value = ''; inputNote.value = '';
            currentHmeEmail = '';
        });
        btnShowSaved?.addEventListener('click', () => {
            stepGenerate.classList.add('hidden'); stepSaved.classList.remove('hidden');
            loadSavedEmails();
        });
        btnBackFromSaved?.addEventListener('click', () => {
            stepSaved.classList.add('hidden'); stepGenerate.classList.remove('hidden');
        });

        function loadSavedEmails() {
            const saved = JSON.parse(localStorage.getItem('savedEmails') || '[]');
            if (!saved.length) {
                savedEmailsList.innerHTML = '<p class="text-sm text-gray-500 text-center py-4">Belum ada email yang tersimpan.</p>';
                return;
            }
            savedEmailsList.innerHTML = '';
            saved.sort((a, b) => new Date(b.date) - new Date(a.date));
            saved.forEach(item => {
                const dateStr = new Date(item.date).toLocaleString('id-ID', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });
                const accIdx = item.accountId ? accountsList.findIndex(a => a.id === item.accountId) : -1;
                const accLabel = accIdx >= 0 ? ('Server ' + (accIdx + 1)) : '';
                const el = document.createElement('div');
                el.className = 'bg-white p-3 rounded shadow-sm border border-gray-100 flex flex-col cursor-pointer hover:bg-gray-50 transition duration-150';
                el.innerHTML = `
                    <div class="flex justify-between items-start">
                        <span class="font-bold text-gray-800 text-sm truncate pr-2">${escapeHtml(item.label || 'Tanpa Label')}</span>
                        <button class="text-red-500 text-xs hover:text-red-700 font-semibold btn-delete-saved px-2 py-1 rounded hover:bg-red-50" data-email="${escapeHtml(item.email)}">Hapus</button>
                    </div>
                    <span class="text-blue-600 font-mono text-sm mt-1 break-all">${escapeHtml(item.email)}</span>
                    ${item.note ? `<span class="text-xs text-gray-600 mt-1 italic">${escapeHtml(item.note)}</span>` : ''}
                    <div class="flex justify-between items-center mt-2">
                        <span class="text-xs text-gray-400">${dateStr}</span>
                        ${accLabel ? `<span class="text-xs bg-blue-50 text-blue-700 px-2 py-0.5 rounded-full border border-blue-100">${escapeHtml(accLabel)}</span>` : ''}
                    </div>
                `;
                el.addEventListener('click', e => {
                    if (e.target.classList.contains('btn-delete-saved')) {
                        if (confirm('Hapus email ini dari daftar tersimpan?')) {
                            const upd = saved.filter(em => em.email !== e.target.getAttribute('data-email'));
                            localStorage.setItem('savedEmails', JSON.stringify(upd));
                            loadSavedEmails();
                        }
                        e.stopPropagation(); return;
                    }
                    if (item.accountId && accountsList.some(a => a.id === item.accountId)) {
                        accountPicker.value = item.accountId;
                        localStorage.setItem('lastUsedAccountId', item.accountId);
                    }
                    currentHmeEmail = item.email;
                    inboxEmailDisplay.textContent = currentHmeEmail;
                    stepSaved.classList.add('hidden'); stepInbox.classList.remove('hidden');
                    setWideMode(true); loadInbox();
                });
                savedEmailsList.appendChild(el);
            });
        }

        btnRefreshInbox.addEventListener('click', () => { if (currentHmeEmail) loadInbox(); });

        const stripInvisible = s => (s || '').replace(/[\u200B-\u200F\u202A-\u202E\u2060-\u206F\uFEFF\u00AD]/g, '');
        const parseAddress = raw => {
            if (!raw) return { name: '', email: '' };
            const m = String(raw).match(/^\s*"?([^"<]*?)"?\s*<([^>]+)>\s*$/);
            return m ? { name: m[1].trim(), email: m[2].trim() } : { name: '', email: String(raw).trim() };
        };
        const getInitial = (n, e) => ((n && n.trim()) || (e || '?')).trim().charAt(0).toUpperCase() || '?';
        const makePreview = t => {
            const c = stripInvisible(t || '').replace(/\s+/g, ' ').trim();
            return c.length > 110 ? c.slice(0, 110) + '…' : c;
        };
        const buildSrcDoc = html => `<!doctype html><html><head><meta charset="utf-8"><base target="_blank">
            <style>html,body{margin:0;padding:12px;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;color:#1f2937;background:#fff}img{max-width:100%;height:auto}a{color:#2563eb}table{max-width:100%!important}pre,code{white-space:pre-wrap;word-break:break-word}</style>
            </head><body>${html}</body></html>`;
        const autosizeIframe = iframe => {
            try {
                const doc = iframe.contentDocument || iframe.contentWindow.document;
                const h = Math.max(doc.body?.scrollHeight || 0, doc.documentElement?.scrollHeight || 0, 200);
                iframe.style.height = Math.min(h + 20, 800) + 'px';
            } catch (e) { /* ignore */ }
        };

        async function loadInbox() {
            inboxMessages.innerHTML = '<p class="text-sm text-gray-500 text-center py-4">Memuat pesan...</p>';
            btnRefreshInbox.disabled = true; btnRefreshInbox.textContent = 'Memuat...';
            try {
                const r = await fetch(apiUrl('inbox'), {
                    method: 'POST',
                    headers: apiHeaders({ 'Content-Type': 'application/json' }),
                    body: JSON.stringify({ hmeEmail: currentHmeEmail })
                });
                const result = await r.json();
                if (!result.success) {
                    inboxMessages.innerHTML = `<p class="text-sm text-red-500 text-center py-4">${escapeHtml(result.error || 'Gagal memuat pesan.')}</p>`;
                    return;
                }
                if (!result.data.length) {
                    inboxMessages.innerHTML = '<p class="text-sm text-gray-500 text-center py-4">Belum ada pesan yang masuk ke alamat ini.</p>';
                    return;
                }
                inboxMessages.innerHTML = '';
                result.data.forEach(msg => {
                    const date = msg.date ? new Date(msg.date).toLocaleString('id-ID', { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '';
                    const fromInfo = parseAddress(msg.from);
                    const initial = getInitial(fromInfo.name, fromInfo.email);
                    const subject = msg.subject || '(Tanpa Subjek)';
                    const preview = makePreview(msg.text) || (msg.html ? '(HTML message)' : '');
                    const card = document.createElement('div');
                    card.className = 'bg-white rounded shadow-sm border border-gray-100 overflow-hidden';
                    const header = document.createElement('div');
                    header.className = 'flex items-start gap-3 p-3 cursor-pointer hover:bg-gray-50 transition';
                    header.innerHTML = `
                        <div class="flex-shrink-0 w-9 h-9 rounded-full bg-gray-300 text-white flex items-center justify-center font-semibold text-sm">${escapeHtml(initial)}</div>
                        <div class="flex-1 min-w-0">
                            <div class="flex justify-between items-start gap-2">
                                <span class="font-semibold text-gray-800 text-sm truncate">${escapeHtml(fromInfo.name || fromInfo.email || 'Unknown')}</span>
                                <span class="text-xs text-gray-500 whitespace-nowrap flex-shrink-0">${escapeHtml(date)}</span>
                            </div>
                            <div class="text-sm text-gray-800 truncate">${escapeHtml(subject)}</div>
                            <div class="text-xs text-gray-500 truncate mt-0.5">${escapeHtml(preview)}</div>
                        </div>
                        <span class="chevron text-gray-400 text-xs ml-1 mt-1">▸</span>`;
                    card.appendChild(header);
                    const body = document.createElement('div');
                    body.className = 'hidden border-t border-gray-100';
                    body.innerHTML = `
                        <div class="px-3 pt-2 pb-1 text-xs text-gray-500">
                            <div><span class="font-medium text-gray-700">Dari:</span> ${escapeHtml(msg.from || '')}</div>
                            <div><span class="font-medium text-gray-700">Untuk:</span> ${escapeHtml(msg.to || '')}</div>
                        </div>
                        <div class="px-3 pb-3"><div class="border border-gray-200 rounded bg-white"><div class="msg-iframe-mount"></div></div></div>`;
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
            } catch (e) {
                inboxMessages.innerHTML = '<p class="text-sm text-red-500 text-center py-4">Gagal memuat pesan.</p>';
            } finally {
                btnRefreshInbox.disabled = false; btnRefreshInbox.textContent = 'Refresh Inbox';
            }
        }
    });
})();
JS;
}

function admin_js(): string {
    return <<<'JS'
(function () {
    const SCRIPT = window.HME_CFG.script;
    const apiUrl = path => SCRIPT + '?path=' + encodeURIComponent(path);

    document.addEventListener('DOMContentLoaded', () => {
        const $ = id => document.getElementById(id);
        const loginSection = $('login-section'), adminSection = $('admin-section'), loginForm = $('login-form');
        const inputAccessCode = $('access-code'), btnLogin = $('btn-login'), loginMessageBox = $('login-message');
        const accountList = $('account-list'), formTitle = $('form-title'), form = $('admin-form');
        const inputs = {
            id: $('account-id'), name: $('acc-name'), dsid: $('acc-dsid'), clientId: $('acc-clientid'),
            cookies: $('acc-cookies'), email: $('acc-email'), appPassword: $('acc-app-password'), subdomain: $('acc-subdomain')
        };
        const btnSave = $('btn-save'), btnDelete = $('btn-delete'), btnReset = $('btn-reset'), btnNew = $('btn-new');
        const messageBox = $('message');

        let currentAccessCode = sessionStorage.getItem('adminAccessCode') || '';
        let accountsCache = [], selectedId = '';

        const escapeHtml = s => String(s || '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
        const showMessage = (t, e = false) => {
            messageBox.textContent = t;
            messageBox.className = `mt-4 p-3 rounded text-sm text-center font-medium block ${e ? 'bg-red-100 text-red-700' : 'bg-green-100 text-green-700'}`;
            clearTimeout(showMessage._t);
            showMessage._t = setTimeout(() => messageBox.classList.add('hidden'), 4000);
        };
        const showLoginMessage = (t, e = false) => {
            loginMessageBox.textContent = t;
            loginMessageBox.className = `mt-4 p-3 rounded text-sm text-center font-medium block ${e ? 'bg-red-100 text-red-700' : 'bg-green-100 text-green-700'}`;
            setTimeout(() => loginMessageBox.classList.add('hidden'), 3000);
        };
        const apiHeaders = (extra = {}) => ({ 'x-access-code': currentAccessCode, ...extra });

        async function fetchAccounts() {
            const res = await fetch(apiUrl('admin/accounts'), { headers: apiHeaders() });
            if (res.status === 401) {
                sessionStorage.removeItem('adminAccessCode');
                currentAccessCode = '';
                adminSection.classList.add('hidden'); loginSection.classList.remove('hidden');
                showLoginMessage('Access Code salah atau kedaluwarsa.', true);
                return [];
            }
            const result = await res.json();
            return result.success ? result.data : [];
        }
        async function refreshList() { accountsCache = await fetchAccounts(); renderList(); }
        async function saveAccount(payload) {
            const isUpdate = !!payload.id;
            const url = isUpdate ? apiUrl('admin/accounts/' + payload.id) : apiUrl('admin/accounts');
            const res = await fetch(url, {
                method: isUpdate ? 'PUT' : 'POST',
                headers: apiHeaders({ 'Content-Type': 'application/json' }),
                body: JSON.stringify(payload)
            });
            return res.json();
        }
        async function deleteAccount(id) {
            const res = await fetch(apiUrl('admin/accounts/' + id), { method: 'DELETE', headers: apiHeaders() });
            return res.json();
        }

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
                    <div class="text-xs text-gray-400 truncate">DSID: ${escapeHtml(acc.dsid || '-')}</div>`;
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

        loginForm.addEventListener('submit', async e => {
            e.preventDefault();
            currentAccessCode = inputAccessCode.value.trim();
            btnLogin.disabled = true; btnLogin.textContent = 'Memeriksa...';
            try {
                const res = await fetch(apiUrl('admin/accounts'), { headers: apiHeaders() });
                if (res.status === 401) { showLoginMessage('Access Code salah.', true); currentAccessCode = ''; return; }
                const result = await res.json();
                if (!result.success) { showLoginMessage(result.error || 'Gagal masuk.', true); return; }
                sessionStorage.setItem('adminAccessCode', currentAccessCode);
                loginSection.classList.add('hidden'); adminSection.classList.remove('hidden');
                accountsCache = result.data; renderList();
            } catch (e) { showLoginMessage('Gagal menghubungi server.', true); }
            finally { btnLogin.disabled = false; btnLogin.textContent = 'Masuk'; }
        });

        btnNew.addEventListener('click', () => resetForm(true));
        btnReset.addEventListener('click', () => resetForm(true));

        form.addEventListener('submit', async e => {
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
                if (!result.success) return showMessage(result.error || 'Gagal menyimpan.', true);
                showMessage('Berhasil disimpan.');
                await refreshList(); selectAccount(result.data.id);
            } catch (e) { showMessage('Terjadi kesalahan jaringan.', true); }
            finally { btnSave.disabled = false; btnSave.textContent = 'Simpan'; }
        });

        btnDelete.addEventListener('click', async () => {
            if (!selectedId) return;
            const acc = accountsCache.find(a => a.id === selectedId);
            if (!acc) return;
            if (!confirm(`Hapus akun "${acc.name}"?`)) return;
            const result = await deleteAccount(selectedId);
            if (!result.success) return showMessage(result.error || 'Gagal menghapus.', true);
            showMessage('Akun dihapus.');
            resetForm(true); await refreshList();
        });

        if (currentAccessCode) {
            (async () => {
                const res = await fetch(apiUrl('admin/accounts'), { headers: apiHeaders() });
                if (res.status === 401) { sessionStorage.removeItem('adminAccessCode'); currentAccessCode = ''; return; }
                const result = await res.json();
                if (result.success) {
                    loginSection.classList.add('hidden'); adminSection.classList.remove('hidden');
                    accountsCache = result.data; renderList();
                }
            })();
        }
    });
})();
JS;
}
