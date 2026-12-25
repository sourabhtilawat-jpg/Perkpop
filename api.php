<?php
// Yatii API. All data lives outside the web root; no passwords or keys are stored in this file.
declare(strict_types=1);
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type, X-Token');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('X-Content-Type-Options: nosniff');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }

const SETUP_HASH = '3daf2d6244dc8edb410ecc9ade1d231d651763dff5d2c8749b689fb9f432eac7';
const PERMS = ['create', 'publish', 'edit', 'del', 'claims', 'ads'];
const PLATFORMS = ['Amazon', 'Flipkart', 'Myntra', 'Meesho', 'Ajio', 'Nykaa', 'Tata CLiQ', 'JioMart', 'Brand Store'];

function out($d, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($d, JSON_UNESCAPED_UNICODE);
    exit;
}
function fail(string $m, int $code = 400): void { out(['error' => $m], $code); }

function data_dir(): string {
    $root = rtrim($_SERVER['DOCUMENT_ROOT'] ?: __DIR__, '/');
    $d = getenv('PERKPOP_DATA') ?: dirname($root) . '/perkpop_data';
    if (!is_dir($d . '/uploads') && !@mkdir($d . '/uploads', 0700, true)) fail('Server storage is not writable', 500);
    return $d;
}

function db(): PDO {
    static $p = null;
    if ($p) return $p;
    $p = new PDO('sqlite:' . data_dir() . '/perkpop.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $p->exec('PRAGMA busy_timeout=5000');
    $p->exec("
    CREATE TABLE IF NOT EXISTS users(id INTEGER PRIMARY KEY, name TEXT, login TEXT UNIQUE, pass TEXT, role TEXT DEFAULT 'user', perms TEXT DEFAULT '[]', refcode TEXT UNIQUE, referred_by INTEGER, referral_paid INTEGER DEFAULT 0, created INTEGER);
    CREATE TABLE IF NOT EXISTS sessions(thash TEXT PRIMARY KEY, user_id INTEGER, exp INTEGER);
    CREATE TABLE IF NOT EXISTS attempts(k TEXT, t INTEGER);
    CREATE TABLE IF NOT EXISTS deals(id INTEGER PRIMARY KEY, title TEXT, platform TEXT, category TEXT, mrp INTEGER, price INTEGER, url TEXT, image TEXT, refund INTEGER, flash INTEGER, return_days INTEGER, status TEXT, created_by INTEGER, created INTEGER);
    CREATE TABLE IF NOT EXISTS ads(id INTEGER PRIMARY KEY, brand TEXT, text TEXT, url TEXT, category TEXT, contact TEXT, status TEXT, created INTEGER);
    CREATE TABLE IF NOT EXISTS campaigns(id INTEGER PRIMARY KEY, brand TEXT, title TEXT, pay TEXT, active INTEGER DEFAULT 1, created INTEGER);
    CREATE TABLE IF NOT EXISTS applications(id INTEGER PRIMARY KEY, campaign_id INTEGER, user_id INTEGER, handle TEXT, status TEXT DEFAULT 'applied', created INTEGER, UNIQUE(campaign_id,user_id));
    CREATE TABLE IF NOT EXISTS orders(id INTEGER PRIMARY KEY, user_id INTEGER, deal_id INTEGER, title TEXT, platform TEXT, paid INTEGER, amount INTEGER, refund INTEGER, order_ref TEXT, order_shot TEXT, delivery_shot TEXT, delivered_on TEXT, return_days INTEGER, upi TEXT, status TEXT, note TEXT, coins INTEGER DEFAULT 0, utr TEXT, created INTEGER);
    CREATE UNIQUE INDEX IF NOT EXISTS uniq_order ON orders(platform, order_ref) WHERE status <> 'rejected';
    CREATE TABLE IF NOT EXISTS redemptions(id INTEGER PRIMARY KEY, user_id INTEGER, coins INTEGER, upi TEXT, status TEXT, utr TEXT, created INTEGER);
    CREATE TABLE IF NOT EXISTS ledger(id INTEGER PRIMARY KEY, user_id INTEGER, n INTEGER, why TEXT, created INTEGER);
    CREATE TABLE IF NOT EXISTS log(id INTEGER PRIMARY KEY, user_id INTEGER, what TEXT, created INTEGER);
    CREATE TABLE IF NOT EXISTS otps(phone TEXT PRIMARY KEY, hash TEXT, exp INTEGER, tries INTEGER);
    CREATE TABLE IF NOT EXISTS settings(k TEXT PRIMARY KEY, v TEXT);
    ");
    if (!in_array('verified', array_column($p->query('PRAGMA table_info(users)')->fetchAll(), 'name'), true)) $p->exec('ALTER TABLE users ADD COLUMN verified INTEGER DEFAULT 0');
    $pay = ["payout_id TEXT DEFAULT ''", "payout_key TEXT DEFAULT ''", "payout_status TEXT DEFAULT ''", "payout_note TEXT DEFAULT ''"];
    $p->exec('CREATE TABLE IF NOT EXISTS rzp_events(id TEXT PRIMARY KEY, created INTEGER)');
    $p->exec('CREATE TABLE IF NOT EXISTS push_subs(id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, endpoint TEXT UNIQUE, created INTEGER)');
    foreach (['users' => ['blocked INTEGER DEFAULT 0', "pay_method TEXT DEFAULT 'upi'", "bank_name TEXT DEFAULT ''", "bank_acc TEXT DEFAULT ''", "bank_ifsc TEXT DEFAULT ''"], 'redemptions' => $pay, 'deals' => ['notified INTEGER DEFAULT 1', 'ends INTEGER DEFAULT 0', "about TEXT DEFAULT ''", "emoji TEXT DEFAULT ''", 'sample INTEGER DEFAULT 0'],
        'ads' => ["image TEXT DEFAULT ''", 'sample INTEGER DEFAULT 0'], 'campaigns' => ['sample INTEGER DEFAULT 0'], 'orders' => array_merge(["ordered_on TEXT DEFAULT ''", "review_shot TEXT DEFAULT ''"], $pay)] as $table => $cols) {
        $have = array_column($p->query("PRAGMA table_info($table)")->fetchAll(), 'name');
        foreach ($cols as $c) if (!in_array(strtok($c, ' '), $have, true)) $p->exec("ALTER TABLE $table ADD COLUMN $c");
    }
    return $p;
}
function q(string $sql, array $a = []): PDOStatement { $s = db()->prepare($sql); $s->execute($a); return $s; }
function row(string $sql, array $a = []) { return q($sql, $a)->fetch() ?: null; }
function rows(string $sql, array $a = []): array { return q($sql, $a)->fetchAll(); }
function val(string $sql, array $a = []) { return q($sql, $a)->fetchColumn(); }

$in = [];
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $raw = file_get_contents('php://input', false, null, 0, 6000000);
    $in = json_decode($raw ?: '[]', true);
    if (!is_array($in)) fail('Bad request');
}
function str(string $k, int $max = 120, bool $required = true): string {
    global $in;
    $v = isset($in[$k]) && is_scalar($in[$k]) ? trim((string)$in[$k]) : '';
    if ($required && $v === '') fail('Please fill in: ' . str_replace('_', ' ', $k));
    if (strlen($v) > $max) fail('Too long: ' . str_replace('_', ' ', $k));
    return $v;
}
function num(string $k): int { global $in; return isset($in[$k]) && is_numeric($in[$k]) ? (int)round((float)$in[$k]) : 0; }
function link_url(string $k, bool $required): string {
    $u = str($k, 1000, $required);
    if ($u !== '' && !preg_match('~^https?://[^\s"<>]+$~i', $u)) fail('Link must start with http:// or https://');
    return $u;
}
function upi(): string {
    $u = str('upi', 80);
    if (!preg_match('/^[A-Za-z0-9.\-_]{2,}@[A-Za-z][A-Za-z0-9]+$/', $u)) fail('Enter a valid UPI ID');
    return $u;
}
function save_image(string $k, string $prefix, bool $required): string {
    global $in;
    $v = $in[$k] ?? '';
    if (!is_string($v) || $v === '') { if ($required) fail('Please add the image: ' . str_replace('_', ' ', $k)); return ''; }
    if (!preg_match('~^data:image/jpeg;base64,~', $v)) fail('Image must be a photo or screenshot');
    $bin = base64_decode(substr($v, strpos($v, ',') + 1), true);
    if ($bin === false || strlen($bin) > 2000000) fail('Image is too large');
    $info = @getimagesizefromstring($bin);
    if (!$info || $info[2] !== IMAGETYPE_JPEG) fail('Invalid image');
    $name = $prefix . bin2hex(random_bytes(16)) . '.jpg';
    if (file_put_contents(data_dir() . '/uploads/' . $name, $bin) === false) fail('Could not save image', 500);
    return $name;
}

// Reads a product page and returns its title, description, price and photo. Only public web addresses are allowed.
function safe_get(string $url, int $max, bool $img = false): ?string {
    for ($hop = 0; $hop < 4; $hop++) {
        $p = parse_url($url);
        if (!$p || !in_array(strtolower($p['scheme'] ?? ''), ['http', 'https'], true) || empty($p['host'])) return null;
        $host = $p['host']; $port = $p['port'] ?? (strtolower($p['scheme']) === 'https' ? 443 : 80);
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
        if (!$ips) return null;
        if (!getenv('PERKPOP_ALLOW_LOCAL')) foreach ($ips as $ip) if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return null;
        $c = curl_init($url); $body = ''; $loc = ''; $ctype = '';
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => false, CURLOPT_TIMEOUT => 12, CURLOPT_CONNECTTIMEOUT => 6, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_RESOLVE => [$host . ':' . $port . ':' . $ips[0]], CURLOPT_ENCODING => '',
            CURLOPT_USERAGENT => 'Mozilla/5.0 (Linux; Android 13) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120 Mobile Safari/537.36',
            CURLOPT_HTTPHEADER => ['Accept-Language: en-IN,en;q=0.9', 'Accept: ' . ($img ? 'image/*' : 'text/html,application/xhtml+xml')],
            CURLOPT_HEADERFUNCTION => function ($c, $h) use (&$loc, &$ctype) {
                if (stripos($h, 'location:') === 0) $loc = trim(substr($h, 9));
                if (stripos($h, 'content-type:') === 0) $ctype = strtolower(trim(substr($h, 13)));
                return strlen($h);
            },
            CURLOPT_WRITEFUNCTION => function ($c, $d) use (&$body, $max) { $body .= $d; return strlen($body) > $max ? 0 : strlen($d); }]);
        curl_exec($c); $http = curl_getinfo($c, CURLINFO_HTTP_CODE); curl_close($c);
        if ($http >= 300 && $http < 400 && $loc !== '') {
            if (!preg_match('~^https?://~i', $loc)) $loc = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '') . ($loc[0] === '/' ? '' : '/') . $loc;
            $url = $loc; continue;
        }
        if ($http !== 200 || $body === '') return null;
        if ($img && !str_starts_with($ctype, 'image/')) return null;
        return $body;
    }
    return null;
}
function meta_of(string $html): array {
    $r = [];
    if (preg_match_all('~<meta\s[^>]*>~i', $html, $m)) foreach ($m[0] as $tag) {
        if (!preg_match('~(?:property|name|itemprop)\s*=\s*["\']([^"\']+)["\']~i', $tag, $k) || !preg_match('~content\s*=\s*(["\'])(.*?)\1~is', $tag, $v)) continue;
        $r[strtolower($k[1])] ??= trim(html_entity_decode($v[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
    $t = ['title' => $r['og:title'] ?? $r['twitter:title'] ?? '', 'about' => $r['og:description'] ?? $r['description'] ?? $r['twitter:description'] ?? '',
        'image' => $r['og:image'] ?? $r['twitter:image'] ?? '', 'price' => $r['product:price:amount'] ?? $r['og:price:amount'] ?? ''];
    if (preg_match_all('~<script[^>]+application/ld\+json[^>]*>(.*?)</script>~is', $html, $js)) foreach ($js[1] as $raw) {
        $j = json_decode(trim($raw), true); if (!is_array($j)) continue;
        $stack = isset($j['@graph']) ? $j['@graph'] : (array_is_list($j) ? $j : [$j]);
        foreach ($stack as $n) {
            if (!is_array($n)) continue;
            $ty = $n['@type'] ?? ''; if (is_array($ty)) $ty = implode(',', $ty);
            if (stripos((string)$ty, 'Product') === false) continue;
            if ($t['title'] === '') $t['title'] = (string)($n['name'] ?? '');
            if ($t['about'] === '') $t['about'] = (string)($n['description'] ?? '');
            $im = $n['image'] ?? ''; if (is_array($im)) $im = is_string(reset($im)) ? reset($im) : ($im['url'] ?? '');
            if ($t['image'] === '' && is_string($im)) $t['image'] = $im;
            $of = $n['offers'] ?? []; if (isset($of[0])) $of = $of[0];
            if ($t['price'] === '' && is_array($of)) $t['price'] = (string)($of['price'] ?? $of['lowPrice'] ?? '');
        }
    }
    if ($t['title'] === '' && preg_match('~<title[^>]*>(.*?)</title>~is', $html, $m)) $t['title'] = trim(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    return $t;
}

function me(bool $required = true): ?array {
    $t = $_SERVER['HTTP_X_TOKEN'] ?? '';
    $u = $t ? row('SELECT u.* FROM sessions s JOIN users u ON u.id=s.user_id WHERE s.thash=? AND s.exp>? AND u.blocked=0', [hash('sha256', $t), time()]) : null;
    if (!$u && $required) fail('Please log in again', 401);
    return $u;
}
function can(array $u, string $p): bool { return $u['role'] === 'owner' || ($u['role'] === 'staff' && in_array($p, json_decode($u['perms'], true) ?: [], true)); }
function need(string $p): array { $u = me(); if (!can($u, $p)) fail('You do not have this right', 403); return $u; }
function owner(): array { $u = me(); if ($u['role'] !== 'owner') fail('Only the owner can do this', 403); return $u; }
function audit(array $u, string $what): void { q('INSERT INTO log(user_id,what,created) VALUES(?,?,?)', [$u['id'], $what, time()]); }
function coins(int $uid): int { return (int)val('SELECT COALESCE(SUM(n),0) FROM ledger WHERE user_id=?', [$uid]); }
function credit(int $uid, int $n, string $why): void { if ($n) q('INSERT INTO ledger(user_id,n,why,created) VALUES(?,?,?,?)', [$uid, $n, $why, time()]); }
// ---- Razorpay payouts -------------------------------------------------------------------
function enc_key(): string {
    $f = data_dir() . '/enc.key';
    if (!is_file($f)) { file_put_contents($f, random_bytes(32)); @chmod($f, 0600); }
    return substr(file_get_contents($f), 0, 32);
}
function enc(string $t): string { $iv = random_bytes(12); $c = openssl_encrypt($t, 'aes-256-gcm', enc_key(), OPENSSL_RAW_DATA, $iv, $tag); return base64_encode($iv . $tag . $c); }
function dec(string $t): string {
    $b = base64_decode($t, true); if ($b === false || strlen($b) < 29) return '';
    return (string)openssl_decrypt(substr($b, 28), 'aes-256-gcm', enc_key(), OPENSSL_RAW_DATA, substr($b, 0, 12), substr($b, 12, 16));
}
function bank_ready(array $u): bool { return ($u['pay_method'] ?? 'upi') === 'bank' && !empty($u['bank_acc']) && !empty($u['bank_ifsc']) && !empty($u['bank_name']); }
function pay_to(array $u, bool $needed): string {
    if (!$needed) return '';
    if (bank_ready($u)) return 'Bank ••' . substr(dec($u['bank_acc']), -4) . ' ' . $u['bank_ifsc'];
    return upi();
}
function rzp_ready(): bool { return setting('rzp_key') !== '' && setting('rzp_secret') !== '' && setting('rzp_account') !== ''; }
function rzp_call(string $method, string $path, ?array $body = null, string $idem = ''): array {
    $c = curl_init((getenv('PERKPOP_RZP_BASE') ?: 'https://api.razorpay.com') . $path);
    $h = ['Content-Type: application/json'];
    if ($idem !== '') $h[] = 'X-Payout-Idempotency: ' . $idem;
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_USERPWD => setting('rzp_key') . ':' . setting('rzp_secret'), CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $h]);
    if ($body !== null) curl_setopt($c, CURLOPT_POSTFIELDS, json_encode($body));
    $r = curl_exec($c); $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE); curl_close($c);
    return [$code, is_string($r) ? (json_decode($r, true) ?: []) : []];
}
function uuid4(): string { $d = random_bytes(16); $d[6] = chr(ord($d[6]) & 0x0f | 0x40); $d[8] = chr(ord($d[8]) & 0x3f | 0x80); return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($d), 4)); }
// Applies a payout status from Razorpay (a reply, a webhook or a manual check) to the order or cash-out it belongs to.
function rzp_apply(string $payout_id, string $status, string $utr, string $note, string $only = ''): void {
    foreach (['orders' => ["status='approved'", 'refund'], 'redemptions' => ["status='requested'", 'cash-out']] as $t => [$open, $label]) {
        if ($only !== '' && $only !== $t) continue;
        $r = row("SELECT id,user_id FROM $t WHERE payout_id=?", [$payout_id]); if (!$r) continue;
        if ($status === 'processed') {
            q("UPDATE $t SET payout_status='processed', utr=?, status='paid' WHERE id=? AND $open", [$utr, $r['id']]);
            if (db()->query('SELECT changes()')->fetchColumn()) q('INSERT INTO log(user_id,what,created) VALUES(?,?,?)', [0, "Razorpay paid $label #{$r['id']}", time()]);
        } elseif (in_array($status, ['failed', 'reversed', 'cancelled', 'rejected'], true)) {
            q("UPDATE $t SET payout_status=?, payout_note=?, payout_key='' WHERE id=? AND payout_status<>'processed'", [$status, $note, $r['id']]);
        } else {
            q("UPDATE $t SET payout_status=? WHERE id=? AND payout_status<>'processed'", [$status, $r['id']]);
        }
        return;
    }
}
// ---- Deal alerts (web push) -------------------------------------------------------------
function b64u(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function vapid_key() {
    $f = data_dir() . '/vapid.pem';
    if (!is_file($f)) {
        $k = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        openssl_pkey_export($k, $pem); file_put_contents($f, $pem); @chmod($f, 0600);
    }
    return openssl_pkey_get_private(file_get_contents($f));
}
function vapid_pub(): string {
    $d = openssl_pkey_get_details(vapid_key());
    return b64u("\x04" . str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT));
}
function vapid_jwt(string $aud): string {
    $h = b64u(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
    $host = $_SERVER['HTTP_HOST'] ?? 'yatii.mightyfit.in';
    $p = b64u(json_encode(['aud' => $aud, 'exp' => time() + 12 * 3600, 'sub' => 'https://' . $host]));
    openssl_sign("$h.$p", $der, vapid_key(), OPENSSL_ALGO_SHA256);
    // DER (30 len 02 rl r 02 sl s) to the raw 64 bytes JWT wants
    $o = 2; if (ord($der[1]) & 0x80) $o += ord($der[1]) & 0x7f;
    $rl = ord($der[$o + 1]); $r = substr($der, $o + 2, $rl); $sl = ord($der[$o + 3 + $rl]); $sv = substr($der, $o + 4 + $rl, $sl);
    $fix = fn($x) => str_pad(substr(ltrim($x, "\0"), -32), 32, "\0", STR_PAD_LEFT);
    return "$h.$p." . b64u($fix($r) . $fix($sv));
}
function push_endpoint_ok(string $e): bool {
    $p = parse_url($e); if (!$p || empty($p['host'])) return false;
    if (getenv('PERKPOP_PUSH_ALLOW') && strpos($e, getenv('PERKPOP_PUSH_ALLOW')) === 0) return true;
    return ($p['scheme'] ?? '') === 'https' && !isset($p['port']) && preg_match('/(^|\.)(googleapis\.com|mozilla\.com|push\.apple\.com|notify\.windows\.com|mozaws\.net)$/i', $p['host']);
}
// Tells every signed-in browser that has alerts on that a new deal exists. The browser then fetches the deal and shows it.
function notify_deal(int $id): void {
    if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
    $d = row("SELECT id FROM deals WHERE id=? AND status='live' AND sample=0 AND notified=0", [$id]); if (!$d) return;
    if (!q('UPDATE deals SET notified=1 WHERE id=? AND notified=0', [$id])->rowCount()) return;
    $subs = rows('SELECT s.id,s.endpoint FROM push_subs s JOIN users u ON u.id=s.user_id WHERE u.blocked=0 LIMIT 5000');
    if (!$subs) return;
    $pub = vapid_pub(); $mh = curl_multi_init(); $hs = []; $jwt = [];
    foreach ($subs as $s) {
        $p = parse_url($s['endpoint']); $aud = $p['scheme'] . '://' . $p['host'];
        $jwt[$aud] ??= vapid_jwt($aud);
        $c = curl_init($s['endpoint']);
        curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => '', CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => ['Authorization: vapid t=' . $jwt[$aud] . ', k=' . $pub, 'TTL: 86400', 'Urgency: high', 'Content-Length: 0']]);
        curl_multi_add_handle($mh, $c); $hs[(int)$s['id']] = $c;
    }
    do { curl_multi_exec($mh, $run); if ($run) curl_multi_select($mh, 1); } while ($run);
    foreach ($hs as $sid => $c) {
        $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
        if ($code === 404 || $code === 410) q('DELETE FROM push_subs WHERE id=?', [$sid]);
        curl_multi_remove_handle($mh, $c); curl_close($c);
    }
    curl_multi_close($mh);
}
// Warning signs for the person verifying a claim. They never block anything by themselves.
function claim_flags(array $o): array {
    $f = []; $uid = (int)$o['user_id']; $upi = (string)$o['upi'];
    if ($upi !== '') {
        $n = (int)val("SELECT COUNT(DISTINCT user_id) FROM (SELECT user_id FROM orders WHERE LOWER(upi)=LOWER(?) UNION SELECT user_id FROM redemptions WHERE LOWER(upi)=LOWER(?)) WHERE user_id<>?", [$upi, $upi, $uid]);
        if ($n > 0) $f[] = "Same payout ID is used by $n other account" . ($n > 1 ? 's' : '');
    }
    if (time() - (int)$o['ucreated'] < 86400) $f[] = 'Account is less than a day old';
    $w = (int)val('SELECT COUNT(*) FROM orders WHERE user_id=? AND created>?', [$uid, time() - 7 * 86400]);
    if ($w >= 6) $f[] = "$w orders in the last 7 days";
    $ref = row('SELECT r.id,r.login FROM users u JOIN users r ON r.id=u.referred_by WHERE u.id=?', [$uid]);
    if ($ref && $upi !== '' && (int)val('SELECT COUNT(*) FROM orders WHERE user_id=? AND LOWER(upi)=LOWER(?)', [$ref['id'], $upi])) $f[] = 'Same payout ID as the person who referred them';
    return $f;
}
// Keeps one copy of the database per day (last 14 days) outside the public folder.
function maybe_backup(): void {
    $dir = data_dir() . '/backups'; $f = $dir . '/perkpop-' . (new DateTime('now', new DateTimeZone('Asia/Kolkata')))->format('Ymd') . '.sqlite';
    if (is_file($f)) return;
    @mkdir($dir, 0700, true);
    try { db()->exec("VACUUM INTO '" . str_replace("'", "''", $f) . "'"); @chmod($f, 0600); } catch (Throwable $e) { @unlink($f); return; }
    $all = glob($dir . '/perkpop-*.sqlite') ?: []; sort($all);
    foreach (array_slice($all, 0, max(0, count($all) - 14)) as $old) @unlink($old);
}
function public_user(array $u): array {
    return ['id' => (int)$u['id'], 'name' => $u['name'], 'login' => $u['login'], 'role' => $u['role'],
        'perms' => $u['role'] === 'owner' ? PERMS : (json_decode($u['perms'], true) ?: []), 'refcode' => $u['refcode'], 'coins' => coins((int)$u['id']),
        'pay_method' => bank_ready($u) ? 'bank' : 'upi', 'bank_name' => (string)($u['bank_name'] ?? ''), 'bank_ifsc' => (string)($u['bank_ifsc'] ?? ''), 'bank_last4' => bank_ready($u) ? substr(dec($u['bank_acc']), -4) : ''];
}
function login_id(): string {
    $l = strtolower(str('login', 120));
    if (!filter_var($l, FILTER_VALIDATE_EMAIL)) fail('Enter a valid email address');
    return $l;
}
function throttle(string $k, int $max): void {
    q('DELETE FROM attempts WHERE t<?', [time() - 900]);
    if ((int)val('SELECT COUNT(*) FROM attempts WHERE k=?', [$k]) >= $max) fail('Too many tries. Wait 15 minutes.', 429);
    q('INSERT INTO attempts(k,t) VALUES(?,?)', [$k, time()]);
}
function new_session(int $uid): string {
    if (val('SELECT blocked FROM users WHERE id=?', [$uid])) fail('This account is blocked. Contact support.', 403);
    $t = bin2hex(random_bytes(32));
    q('INSERT INTO sessions(thash,user_id,exp) VALUES(?,?,?)', [hash('sha256', $t), $uid, time() + 60 * 86400]);
    return $t;
}
function tx(callable $f) {
    db()->exec('BEGIN IMMEDIATE');
    try { $r = $f(); db()->exec('COMMIT'); return $r; }
    catch (Throwable $e) { db()->exec('ROLLBACK'); throw $e; }
}

function setting(string $k): string { return (string)(val('SELECT v FROM settings WHERE k=?', [$k]) ?: ''); }
// Everything the owner can customise. Public: sent to every visitor with the feed.
function cfg(): array {
    $d = ['name' => 'Yatii', 'tagline' => 'Deals, coins and creator collabs in one app', 'notice' => '', 'color' => '#5b2ee5', 'support' => '', 'legal_name' => 'Fitnext Wellness LLP',
        'privacy' => '', 'terms' => '', 'per_coin' => 100, 'referral' => 100, 'min_redeem' => 100, 'categories' => [], 'platforms' => [], 'show_flash' => 1, 'show_promo' => 1];
    $saved = json_decode(setting('cfg') ?: '{}', true);
    return array_merge($d, is_array($saved) ? $saved : []);
}
function platforms(): array { return array_merge(PLATFORMS, cfg()['platforms']); }
function mail_ready(): bool { return setting('mail_host') !== '' && setting('mail_user') !== '' && setting('mail_pass') !== ''; }
// Sends one plain-text message over SMTP with TLS (port 465). Returns '' on success, otherwise the reason.
function send_mail(string $to, string $subject, string $text): string {
    $user = setting('mail_user'); $pass = setting('mail_pass');
    if (preg_match('/[\s"<>\\\\]/', $to)) return 'Unsupported email address';
    $s = @stream_socket_client(getenv('PERKPOP_SMTP') ?: 'ssl://' . setting('mail_host') . ':465', $errno, $errstr, 15);
    if (!$s) return 'Cannot connect to the mail server';
    stream_set_timeout($s, 15);
    $say = function (?string $line, string $want, string $stage) use ($s): string {
        if ($line !== null) fwrite($s, $line . "\r\n");
        do { $r = fgets($s, 600); } while ($r !== false && isset($r[3]) && $r[3] === '-');
        if ($r !== false && str_starts_with($r, $want)) return '';
        return $stage . ($r !== false ? ' (' . trim(substr($r, 0, 120)) . ')' : ' (no reply)');
    };
    $domain = substr(strrchr($user, '@'), 1);
    $msg = implode("\r\n", ['Date: ' . date('r'), 'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . $domain . '>',
        'From: Yatii <' . $user . '>', 'To: <' . $to . '>', 'Subject: ' . $subject,
        'MIME-Version: 1.0', 'Content-Type: text/plain; charset=UTF-8', '', $text, '.']);
    $err = $say(null, '220', 'Mail server refused')
        ?: $say('EHLO ' . $domain, '250', 'Mail server refused')
        ?: $say('AUTH LOGIN', '334', 'Mail login not accepted')
        ?: $say(base64_encode($user), '334', 'Mail login not accepted')
        ?: $say(base64_encode($pass), '235', 'Wrong email or password')
        ?: $say('MAIL FROM:<' . $user . '>', '250', 'Sender refused')
        ?: $say('RCPT TO:<' . $to . '>', '250', 'Recipient refused')
        ?: $say('DATA', '354', 'Message refused')
        ?: $say($msg, '250', 'Message refused');
    fwrite($s, "QUIT\r\n");
    fclose($s);
    if ($err !== '') error_log('perkpop mail failed: ' . $err);
    return $err;
}
// The account an OTP is for: an email, or a mobile number (older app versions send "mobile").
function otp_target(): string {
    return login_id();
}
function issue_email_otp(string $email, bool $explain = false): void {
    if (!mail_ready()) fail('Email OTP is not switched on yet. Use a password.');
    throttle('otp:' . $email, 3);
    throttle('otpip:' . ($_SERVER['REMOTE_ADDR'] ?? ''), 15);
    throttle('mailall', 100);
    $code = (string)random_int(100000, 999999);
    q('INSERT OR REPLACE INTO otps(phone,hash,exp,tries) VALUES(?,?,?,0)', [$email, password_hash($code, PASSWORD_DEFAULT), time() + 300]);
    $err = send_mail($email, 'Your Yatii login code', "Your Yatii login code is $code\r\n\r\nIt works for 5 minutes. Do not share it with anyone.\r\nIf you did not ask for it, ignore this email.");
    if ($err !== '') fail($explain ? $err : 'Could not send the email. Try again later.', 502);
}

$a = (string)($_GET['a'] ?? '');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') { try { maybe_backup(); } catch (Throwable $e) { } }
$ip = $_SERVER['REMOTE_ADDR'] ?? '';
if ($a !== 'health' && $a !== 'img' && $a !== 'feed' && $a !== 'latest' && ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') fail('Use POST', 405);

try {
switch ($a) {

case 'health':
    db();
    out(['ok' => true, 'app' => 'perkpop', 'owner_ready' => (bool)val("SELECT COUNT(*) FROM users WHERE role='owner'")]);

case 'img': // product photos only; order proofs are never served here
    $f = (string)($_GET['f'] ?? '');
    if (!preg_match('/^p[a-f0-9]{32}\.jpg$/', $f) || !is_file(data_dir() . '/uploads/' . $f)) fail('Not found', 404);
    header('Content-Type: image/jpeg');
    header('Cache-Control: public, max-age=31536000');
    readfile(data_dir() . '/uploads/' . $f);
    exit;

case 'feed':
    out([
        'email_otp' => mail_ready(),
        'cfg' => cfg(), 'vapid' => vapid_pub(),
        'deals' => rows("SELECT id,title,platform,category,mrp,price,url,image,refund,flash,return_days,about,emoji,sample,ends FROM deals WHERE status='live' AND (ends=0 OR ends>" . time() . ") ORDER BY id DESC LIMIT 1000"),
        'ads' => rows("SELECT id,brand,text,url,category,image FROM ads WHERE status='live' ORDER BY id DESC LIMIT 20"),
        'campaigns' => rows('SELECT id,brand,title,pay FROM campaigns WHERE active=1 ORDER BY id DESC LIMIT 100'),
    ]);

case 'signup':
    throttle('signup:' . $ip, 20);
    $name = str('name', 60); $login = login_id(); $pass = str('password', 200);
    if (strlen($pass) < 8) fail('Password needs at least 8 characters');
    $setup = strtoupper(str('setup_code', 40, false)); $ref = strtoupper(str('referral', 20, false));
    $uid = tx(function () use ($name, $login, $pass, $setup, $ref) {
        if (val('SELECT COUNT(*) FROM users WHERE login=?', [$login])) fail('This account already exists. Please log in.');
        $role = 'user';
        if ($setup !== '') {
            if (!hash_equals(SETUP_HASH, hash('sha256', $setup))) fail('Wrong owner setup code');
            if (val("SELECT COUNT(*) FROM users WHERE role='owner'")) fail('The owner account already exists');
            $role = 'owner';
        }
        $by = $ref !== '' ? val('SELECT id FROM users WHERE refcode=?', [$ref]) : false;
        if ($ref !== '' && !$by) fail('Referral code not found');
        q('INSERT INTO users(name,login,pass,role,refcode,referred_by,created) VALUES(?,?,?,?,?,?,?)',
            [$name, $login, password_hash($pass, PASSWORD_DEFAULT), $role, 'POP' . strtoupper(bin2hex(random_bytes(3))), $by ?: null, time()]);
        return (int)db()->lastInsertId();
    });
    out(['token' => new_session($uid), 'user' => public_user(row('SELECT * FROM users WHERE id=?', [$uid]))]);

case 'login':
    $login = login_id(); $pass = str('password', 200);
    throttle('login:' . $ip, 30); throttle('login:' . $login, 10);
    $u = row('SELECT * FROM users WHERE login=?', [$login]);
    if (!$u || !password_verify($pass, $u['pass'])) fail('Wrong login or password', 401);
    q('DELETE FROM attempts WHERE k=?', ['login:' . $login]);
    out(['token' => new_session((int)$u['id']), 'user' => public_user($u)]);

case 'otp_send':
    $to = otp_target();
    issue_email_otp($to);
    out(['ok' => true, 'is_new' => !val('SELECT COUNT(*) FROM users WHERE login=?', [$to])]);

case 'otp_verify':
    $to = otp_target(); $code = str('code', 6);
    $name = str('name', 60, false); $ref = strtoupper(str('referral', 20, false));
    // The try is counted before checking, so parallel guesses cannot get extra attempts.
    $o = tx(function () use ($to) {
        $o = row('SELECT * FROM otps WHERE phone=? AND exp>? AND tries<5', [$to, time()]);
        if ($o) q('UPDATE otps SET tries=tries+1 WHERE phone=?', [$to]);
        return $o;
    });
    if (!$o) fail('Code expired. Request a new one.');
    if (!password_verify($code, $o['hash'])) fail('Wrong code');
    $uid = tx(function () use ($to, $name, $ref) {
        $u = row('SELECT * FROM users WHERE login=?', [$to]);
        if ($u) {
            // Someone may have registered this email or number without owning it: drop that password and its sessions.
            if (!$u['verified'] && $u['role'] !== 'owner') {
                q('UPDATE users SET pass=? WHERE id=?', [password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT), $u['id']]);
                q('DELETE FROM sessions WHERE user_id=?', [$u['id']]);
            }
            q('UPDATE users SET verified=1 WHERE id=?', [$u['id']]);
            $id = (int)$u['id'];
        } else {
            if ($name === '') fail('Please fill in: name');
            $by = $ref !== '' ? val('SELECT id FROM users WHERE refcode=?', [$ref]) : false;
            if ($ref !== '' && !$by) fail('Referral code not found');
            q('INSERT INTO users(name,login,pass,refcode,referred_by,verified,created) VALUES(?,?,?,?,?,1,?)',
                [$name, $to, password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT), 'POP' . strtoupper(bin2hex(random_bytes(3))), $by ?: null, time()]);
            $id = (int)db()->lastInsertId();
        }
        q('DELETE FROM otps WHERE phone=?', [$to]);
        return $id;
    });
    out(['token' => new_session($uid), 'user' => public_user(row('SELECT * FROM users WHERE id=?', [$uid]))]);

case 'mail_get':
    owner();
    out(['host' => setting('mail_host') ?: 'smtp.gmail.com', 'user' => setting('mail_user'), 'pass_saved' => setting('mail_pass') !== '']);

case 'mail_save':
    $u = owner();
    $host = strtolower(str('host', 100)); $user = strtolower(str('user', 120)); $pass = str('password', 200, false);
    if (!preg_match('/^[a-z0-9-]+(\.[a-z0-9-]+)+$/', $host)) fail('Enter a mail server name, like smtp.gmail.com');
    if (!filter_var($user, FILTER_VALIDATE_EMAIL) || preg_match('/[\s"<>]/', $user)) fail('Enter the sending email address');
    // A saved password is never reused with a different server or mailbox.
    if (($host !== setting('mail_host') || $user !== setting('mail_user') || setting('mail_pass') === '') && $pass === '') fail('Enter the mail password');
    if ($host === 'smtp.gmail.com') $pass = str_replace(' ', '', $pass);
    q('INSERT OR REPLACE INTO settings(k,v) VALUES(?,?)', ['mail_host', $host]);
    q('INSERT OR REPLACE INTO settings(k,v) VALUES(?,?)', ['mail_user', $user]);
    if ($pass !== '') q('INSERT OR REPLACE INTO settings(k,v) VALUES(?,?)', ['mail_pass', $pass]);
    audit($u, 'Updated email OTP settings');
    out(['ok' => true]);

case 'mail_off':
    $u = owner(); q("DELETE FROM settings WHERE k='mail_pass'"); audit($u, 'Switched email OTP off'); out(['ok' => true]);

case 'mail_test':
    owner(); $to = login_id();
    if (!str_contains($to, '@')) fail('Enter an email address');
    issue_email_otp($to, true); out(['ok' => true]);

case 'logout':
    q('DELETE FROM sessions WHERE thash=?', [hash('sha256', $_SERVER['HTTP_X_TOKEN'] ?? '')]);
    out(['ok' => true]);

case 'mine':
    $u = me(); $id = $u['id'];
    out(['user' => public_user($u),
        'orders' => rows('SELECT id,deal_id,title,platform,paid,amount,refund,order_ref,ordered_on,delivered_on,return_days,status,note,coins,utr,created,(delivery_shot<>\'\') AS has_delivery,(review_shot<>\'\') AS has_review FROM orders WHERE user_id=? ORDER BY id DESC', [$id]),
        'ledger' => rows('SELECT n,why,created FROM ledger WHERE user_id=? ORDER BY id DESC LIMIT 100', [$id]),
        'redemptions' => rows('SELECT coins,upi,status,utr,created FROM redemptions WHERE user_id=? ORDER BY id DESC LIMIT 50', [$id]),
        'applications' => rows('SELECT campaign_id,status FROM applications WHERE user_id=?', [$id])]);

case 'order_add':
    $u = me();
    $d = row("SELECT * FROM deals WHERE id=? AND status='live'", [num('deal_id')]);
    if (!$d || ((int)$d['ends'] && (int)$d['ends'] < time())) fail('This deal is no longer available');
    if ($d['sample']) fail('This is a sample deal. Orders cannot be added.');
    $ref = strtoupper(str('order_ref', 50)); $paid = num('paid');
    if ($paid < 1 || $paid > 10000000) fail('Enter the amount you paid');
    if (val("SELECT COUNT(*) FROM orders WHERE platform=? AND order_ref=? AND status<>'rejected'", [$d['platform'], $ref])) fail('This order ID has already been submitted');
    $refund = (int)$d['refund'];
    $pay_to = pay_to($u, (bool)$refund);
    $od = str('ordered_on', 10);
    $dt = DateTime::createFromFormat('!Y-m-d', $od, new DateTimeZone('Asia/Kolkata'));
    if (!$dt || $dt->format('Y-m-d') !== $od || $dt->getTimestamp() > time() || $dt->getTimestamp() < time() - 90 * 86400) fail('Enter the date you placed the order');
    $shot = save_image('order_shot', 'o', true);
    q('INSERT INTO orders(user_id,deal_id,title,platform,paid,amount,refund,order_ref,order_shot,delivery_shot,delivered_on,return_days,upi,status,note,utr,created,ordered_on) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
        [$u['id'], $d['id'], $d['title'], $d['platform'], $paid, min($paid, (int)$d['price']), $refund, $ref, $shot, '', '', $d['return_days'], $pay_to, 'awaiting_delivery', '', '', time(), $od]);
    out(['ok' => true]);

case 'order_delivered':
    $u = me();
    $o = row("SELECT * FROM orders WHERE id=? AND user_id=? AND status='awaiting_delivery'", [num('order_id'), $u['id']]);
    if (!$o) fail('Order not found');
    $day = str('delivered_on', 10);
    $dt = DateTime::createFromFormat('!Y-m-d', $day, new DateTimeZone('Asia/Kolkata'));
    if (!$dt || $dt->format('Y-m-d') !== $day || $dt->getTimestamp() > time()) fail('Enter the date it was delivered');
    $shot = save_image('delivery_shot', 'd', true);
    q("UPDATE orders SET delivery_shot=?, delivered_on=?, status='review' WHERE id=?", [$shot, $day, $o['id']]);
    out(['ok' => true]);

case 'order_review':
    // Optional record of the customer's own review. It never affects the refund or coins.
    $u = me();
    $o = row("SELECT * FROM orders WHERE id=? AND user_id=? AND status IN ('review','approved','paid')", [num('order_id'), $u['id']]);
    if (!$o) fail('Order not found');
    $shot = save_image('review_shot', 'r', true);
    q('UPDATE orders SET review_shot=? WHERE id=?', [$shot, $o['id']]);
    out(['ok' => true]);

case 'payout_save':
    $u = me(); $m = str('method', 4);
    if ($m === 'upi') { q("UPDATE users SET pay_method='upi' WHERE id=?", [$u['id']]); out(['ok' => true]); }
    if ($m !== 'bank') fail('Bad request');
    $name = preg_replace('/\s+/', ' ', str('holder', 60)); $acc = preg_replace('/\s+/', '', str('account', 40, false)); $ifsc = strtoupper(str('ifsc', 11));
    if (!preg_match('/^[A-Za-z][A-Za-z .\']{1,59}$/', $name)) fail('Enter the account holder name as on the bank account');
    if (!preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/', $ifsc)) fail('Enter a valid IFSC code, like HDFC0001234');
    if ($acc === '' && empty($u['bank_acc'])) fail('Please fill in: account');
    if ($acc !== '' && !preg_match('/^[0-9]{5,24}$/', $acc)) fail('Enter the bank account number (digits only)');
    q("UPDATE users SET pay_method='bank', bank_name=?, bank_ifsc=?, bank_acc=? WHERE id=?", [$name, $ifsc, $acc !== '' ? enc($acc) : $u['bank_acc'], $u['id']]);
    out(['ok' => true]);

case 'rzp_get':
    owner();
    out(['key' => setting('rzp_key'), 'secret_saved' => setting('rzp_secret') !== '', 'account' => setting('rzp_account'), 'whsec_saved' => setting('rzp_whsec') !== '', 'max' => (int)(setting('rzp_max') ?: 5000), 'ready' => rzp_ready()]);

case 'rzp_save':
    $u = owner();
    $key = str('key', 60); $secret = str('secret', 80, false); $acc = str('account', 30); $wh = str('whsec', 100, false); $max = max(1, min(200000, (int)str('max', 8)));
    if (!preg_match('/^rzp_(test|live)_[A-Za-z0-9]{8,}$/', $key)) fail('The Key ID should start with rzp_test_ or rzp_live_');
    if (!preg_match('/^[0-9]{6,20}$/', $acc)) fail('Enter your RazorpayX account number (digits only)');
    if ($secret === '' && (setting('rzp_secret') === '' || $key !== setting('rzp_key'))) fail('Enter the Key Secret');
    foreach (['rzp_key' => $key, 'rzp_account' => $acc, 'rzp_max' => (string)$max] as $k => $v) q('INSERT OR REPLACE INTO settings(k,v) VALUES(?,?)', [$k, $v]);
    if ($secret !== '') q('INSERT OR REPLACE INTO settings(k,v) VALUES(?,?)', ['rzp_secret', $secret]);
    if ($wh !== '') q('INSERT OR REPLACE INTO settings(k,v) VALUES(?,?)', ['rzp_whsec', $wh]);
    audit($u, 'Updated Razorpay settings'); out(['ok' => true]);

case 'rzp_off':
    $u = owner(); q("DELETE FROM settings WHERE k IN ('rzp_secret','rzp_whsec')"); audit($u, 'Switched Razorpay off'); out(['ok' => true]);

case 'rzp_test':
    owner(); if (!rzp_ready()) fail('Save your Razorpay details first');
    [$code, $r] = rzp_call('GET', '/v1/payouts?account_number=' . urlencode(setting('rzp_account')) . '&count=1');
    if ($code === 0) fail('Could not reach Razorpay from your server');
    if ($code === 401) fail('Razorpay did not accept the Key ID and Secret');
    if ($code >= 400) fail('Razorpay said: ' . ($r['error']['description'] ?? "error $code"));
    out(['ok' => true, 'mode' => strpos(setting('rzp_key'), 'rzp_live_') === 0 ? 'live' : 'test']);

case 'rzp_pay':
    $u = owner(); if (!rzp_ready()) fail('Set up Razorpay first');
    $kind = str('kind', 8); $id = num('id');
    if (!in_array($kind, ['order', 'redeem'], true)) fail('Bad request');
    $t = $kind === 'order' ? 'orders' : 'redemptions';
    $att = tx(function () use ($t, $id, $kind) {
        $r = $kind === 'order' ? row("SELECT * FROM orders WHERE id=? AND status='approved' AND refund=1", [$id]) : row("SELECT * FROM redemptions WHERE id=? AND status='requested'", [$id]);
        if (!$r) fail('This one is already handled');
        if (!in_array($r['payout_status'], ['', 'failed', 'unknown', 'reversed', 'cancelled', 'rejected'], true)) fail('A payout is already in progress');
        $key = $r['payout_status'] === 'unknown' && $r['payout_key'] !== '' ? $r['payout_key'] : uuid4();
        $n = q("UPDATE $t SET payout_status='starting', payout_key=?, payout_note='' WHERE id=? AND payout_status IN ('','failed','unknown','reversed','cancelled','rejected')", [$key, $id])->rowCount();
        if (!$n) fail('A payout is already in progress');
        return [$r, $key];
    });
    [$r, $key] = $att;
    $rupees = $kind === 'order' ? (int)$r['amount'] : (int)$r['coins'];
    $max = (int)(setting('rzp_max') ?: 5000);
    $bad = function (string $why) use ($t, $id) { q("UPDATE $t SET payout_status='failed', payout_note=?, payout_key='' WHERE id=?", [$why, $id]); fail($why); };
    if ($rupees < 1) $bad('Nothing to pay');
    if ($rupees > $max) $bad("This is above your limit of ₹$max per payout. Raise the limit in Razorpay settings.");
    $cu = row('SELECT * FROM users WHERE id=?', [$r['user_id']]);
    if (!$cu) $bad('Customer not found');
    $contact = ['name' => mb_substr($cu['name'], 0, 50), 'email' => $cu['login'], 'type' => 'customer', 'reference_id' => 'u' . $cu['id']];
    if (bank_ready($cu)) {
        $mode = 'IMPS';
        $fa = ['account_type' => 'bank_account', 'bank_account' => ['name' => $cu['bank_name'], 'ifsc' => $cu['bank_ifsc'], 'account_number' => dec($cu['bank_acc'])], 'contact' => $contact];
    } else {
        if (!preg_match('/^[A-Za-z0-9.\-_]{2,}@[A-Za-z][A-Za-z0-9]+$/', (string)$r['upi'])) $bad('This customer has no valid UPI ID. Ask them to add bank details.');
        $mode = 'UPI';
        $fa = ['account_type' => 'vpa', 'vpa' => ['address' => $r['upi']], 'contact' => $contact];
    }
    [$code, $res] = rzp_call('POST', '/v1/payouts', ['account_number' => setting('rzp_account'), 'amount' => $rupees * 100, 'currency' => 'INR', 'mode' => $mode, 'purpose' => 'payout',
        'fund_account' => $fa, 'queue_if_low_balance' => false, 'reference_id' => ($kind === 'order' ? 'o' : 'r') . $id, 'narration' => $kind === 'order' ? 'Yatii refund' : 'Yatii coin payout'], $key);
    if ($code === 0 || $code >= 500) {
        q("UPDATE $t SET payout_status='unknown' WHERE id=?", [$id]);
        fail('Razorpay did not answer. Press Check status. If it is not paid, press Pay again: it will not pay twice.');
    }
    if ($code >= 400 || empty($res['id'])) $bad('Razorpay said: ' . ($res['error']['description'] ?? "error $code"));
    q("UPDATE $t SET payout_id=?, payout_status=? WHERE id=?", [$res['id'], $res['status'] ?? 'processing', $id]);
    rzp_apply($res['id'], (string)($res['status'] ?? 'processing'), (string)($res['utr'] ?? ''), '', $t);
    audit($u, "Started Razorpay payout of ₹$rupees for $kind #$id");
    out(['ok' => true, 'status' => $res['status'] ?? 'processing']);

case 'rzp_status':
    owner(); $kind = str('kind', 8); $id = num('id'); $t = $kind === 'order' ? 'orders' : 'redemptions';
    $r = row("SELECT payout_id,payout_status FROM $t WHERE id=?", [$id]); if (!$r || $r['payout_id'] === '') fail('No payout started yet');
    [$code, $res] = rzp_call('GET', '/v1/payouts/' . rawurlencode($r['payout_id']));
    if ($code !== 200 || empty($res['status'])) fail('Could not check right now');
    rzp_apply($r['payout_id'], (string)$res['status'], (string)($res['utr'] ?? ''), (string)($res['status_details']['description'] ?? ''), $t);
    out(['ok' => true, 'status' => $res['status']]);

case 'rzp_webhook':
    $wh = setting('rzp_whsec'); $sig = $_SERVER['HTTP_X_RAZORPAY_SIGNATURE'] ?? '';
    if ($wh === '' || !hash_equals(hash_hmac('sha256', (string)$raw, $wh), $sig)) fail('Bad signature', 400);
    $eid = $_SERVER['HTTP_X_RAZORPAY_EVENT_ID'] ?? '';
    if ($eid !== '' && !q('INSERT OR IGNORE INTO rzp_events(id,created) VALUES(?,?)', [$eid, time()])->rowCount()) out(['ok' => true]);
    $e = $in['payload']['payout']['entity'] ?? null;
    if (is_array($e) && !empty($e['id'])) rzp_apply((string)$e['id'], (string)($e['status'] ?? ''), (string)($e['utr'] ?? ''), (string)($e['status_details']['description'] ?? ''));
    out(['ok' => true]);

case 'redeem':
    $u = me(); $to = pay_to($u, true);
    tx(function () use ($u, $to) {
        $c = coins((int)$u['id']);
        $min = (int)cfg()['min_redeem'];
        if ($c < $min) fail("You need at least $min coins");
        q('INSERT INTO redemptions(user_id,coins,upi,status,utr,created) VALUES(?,?,?,?,?,?)', [$u['id'], $c, $to, 'requested', '', time()]);
        credit((int)$u['id'], -$c, 'Redemption requested');
    });
    out(['ok' => true]);

case 'apply':
    $u = me(); $cid = num('campaign_id');
    if (!val('SELECT COUNT(*) FROM campaigns WHERE id=? AND active=1', [$cid])) fail('Campaign closed');
    if (val('SELECT sample FROM campaigns WHERE id=?', [$cid])) fail('This is a sample campaign');
    q('INSERT OR IGNORE INTO applications(campaign_id,user_id,handle,created) VALUES(?,?,?,?)', [$cid, $u['id'], str('handle', 80), time()]);
    out(['ok' => true]);

case 'ad_request':
    throttle('ad:' . $ip, 5);
    q("INSERT INTO ads(brand,text,url,category,contact,status,created) VALUES(?,?,?,?,?,'pending',?)",
        [str('brand', 40), str('text', 80), link_url('url', false), str('category', 40), str('contact', 100), time()]);
    out(['ok' => true]);

/* ---------- team ---------- */
case 'admin':
    $u = me();
    if ($u['role'] === 'user') fail('Not allowed', 403);
    $r = ['stats' => ['users' => (int)val('SELECT COUNT(*) FROM users'), 'deals' => (int)val("SELECT COUNT(*) FROM deals WHERE status='live'"), 'orders' => (int)val('SELECT COUNT(*) FROM orders')]];
    if (can($u, 'create') || can($u, 'edit') || can($u, 'publish') || can($u, 'del')) $r['deals'] = rows('SELECT * FROM deals ORDER BY id DESC LIMIT 1000');
    if (can($u, 'claims')) {
        $r['claims'] = rows("SELECT o.id,o.user_id,u.created AS ucreated,o.title,o.platform,o.paid,o.amount,o.refund,o.order_ref,o.delivered_on,o.return_days,o.upi,o.status,o.payout_status,o.payout_note,u.name,u.login FROM orders o JOIN users u ON u.id=o.user_id WHERE o.status='review' OR (o.status='approved' AND o.refund=1) ORDER BY o.id");
        foreach ($r['claims'] as &$cl) $cl['flags'] = claim_flags($cl);
        unset($cl);
        if ($u['role'] === 'owner') $r['rzp'] = ['ready' => rzp_ready(), 'mode' => strpos(setting('rzp_key'), 'rzp_live_') === 0 ? 'live' : 'test', 'max' => (int)(setting('rzp_max') ?: 5000)];
        $r['redemptions'] = rows("SELECT r.id,r.coins,r.upi,r.payout_status,r.payout_note,u.name,u.login FROM redemptions r JOIN users u ON u.id=r.user_id WHERE r.status='requested' ORDER BY r.id");
    }
    if (can($u, 'ads')) {
        $r['ads'] = rows('SELECT * FROM ads ORDER BY id DESC LIMIT 100');
        $r['campaigns'] = rows('SELECT * FROM campaigns ORDER BY id DESC LIMIT 100');
        $r['applications'] = rows("SELECT a.id,a.handle,a.status,c.brand,c.title,u.name,u.login FROM applications a JOIN campaigns c ON c.id=a.campaign_id JOIN users u ON u.id=a.user_id WHERE a.status='applied' ORDER BY a.id");
    }
    if ($u['role'] === 'owner') {
        $r['team'] = array_map(fn($t) => ['id' => (int)$t['id'], 'name' => $t['name'], 'login' => $t['login'], 'perms' => json_decode($t['perms'], true) ?: []], rows("SELECT * FROM users WHERE role='staff' ORDER BY name"));
        $r['log'] = rows('SELECT l.what,l.created,u.name FROM log l JOIN users u ON u.id=l.user_id ORDER BY l.id DESC LIMIT 50');
    }
    out($r);

case 'deal_save':
    $u = me(); $id = num('id');
    if (!can($u, $id ? 'edit' : 'create')) fail('You do not have this right', 403);
    $title = str('title', 100); $platform = str('platform', 30); $cat = str('category', 40);
    if (!in_array($platform, platforms(), true)) fail('Unknown platform');
    $mrp = num('mrp'); $price = num('price');
    if ($price < 1 || $mrp < $price || $mrp > 10000000) fail('Check the MRP and deal price');
    $url = link_url('url', true);
    $refund = !empty($in['refund']) ? 1 : 0;
    $days = max(0, min(60, num('return_days')));
    // Anyone without publish rights sends new and edited deals back for approval.
    $status = can($u, 'publish') ? 'live' : 'pending';
    $img = save_image('image_data', 'p', false);
    $about = str('about', 600, false);
    $ends = 0; $eo = str('ends_on', 10, false);
    if ($eo !== '') {
        $dt = DateTime::createFromFormat('!Y-m-d', $eo, new DateTimeZone('Asia/Kolkata'));
        if (!$dt || $dt->format('Y-m-d') !== $eo) fail('End date is not valid');
        $ends = $dt->getTimestamp() + 86399;
        if ($ends < time()) fail('End date is in the past');
    }
    if ($id) {
        $old = row('SELECT * FROM deals WHERE id=?', [$id]); if (!$old) fail('Deal not found');
        q('UPDATE deals SET ends=?,title=?,platform=?,category=?,mrp=?,price=?,url=?,image=?,refund=?,flash=?,return_days=?,status=?,about=?,sample=? WHERE id=?',
            [$ends, $title, $platform, $cat, $mrp, $price, $url, $img ?: $old['image'], $refund, empty($in['flash']) ? 0 : 1, $days, $status, $about, ($old['sample'] && $url === $old['url']) ? 1 : 0, $id]);
        $did = $id;
    } else {
        q('INSERT INTO deals(ends,title,platform,category,mrp,price,url,image,refund,flash,return_days,status,created_by,created,about,notified) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,0)',
            [$ends, $title, $platform, $cat, $mrp, $price, $url, $img, $refund, empty($in['flash']) ? 0 : 1, $days, $status, $u['id'], time(), $about]);
        $did = (int)db()->lastInsertId();
    }
    if ($status === 'live') register_shutdown_function('notify_deal', $did);
    audit($u, ($id ? 'Edited' : 'Created') . " deal: $title");
    out(['ok' => true, 'status' => $status]);

case 'link_fetch':
    $u = me(); if (!can($u, 'create') && !can($u, 'edit')) fail('You do not have this right', 403);
    throttle('lf:' . $u['id'], 30);
    $url = link_url('url', true);
    $html = safe_get($url, 1500000);
    if ($html === null) fail('Could not read that page. Some shops block this. Please fill the details by hand.');
    $t = meta_of($html);
    $title = mb_substr(preg_replace('/\s+/', ' ', $t['title']), 0, 100);
    $price = (int)round((float)preg_replace('/[^0-9.]/', '', str_replace(',', '', (string)$t['price'])));
    $img = '';
    if ($t['image'] !== '') {
        $iu = $t['image']; if (str_starts_with($iu, '//')) $iu = 'https:' . $iu;
        $bin = preg_match('~^https?://~i', $iu) ? safe_get($iu, 4000000, true) : null;
        if ($bin && function_exists('imagecreatefromstring') && ($im = @imagecreatefromstring($bin))) {
            $w = imagesx($im); $h = imagesy($im); $sc = min(1, 800 / max($w, $h));
            $o = imagecreatetruecolor((int)($w * $sc), (int)($h * $sc)); imagefill($o, 0, 0, imagecolorallocate($o, 255, 255, 255));
            imagecopyresampled($o, $im, 0, 0, 0, 0, (int)($w * $sc), (int)($h * $sc), $w, $h);
            ob_start(); imagejpeg($o, null, 82); $jpg = ob_get_clean();
            $img = 'data:image/jpeg;base64,' . base64_encode($jpg);
        }
    }
    out(['title' => $title, 'about' => mb_substr(preg_replace('/\s+/', ' ', $t['about']), 0, 600), 'price' => $price, 'image' => $img]);

case 'latest':
    $d = row("SELECT id,title,platform,price FROM deals WHERE status='live' AND sample=0 AND (ends=0 OR ends>" . time() . ") ORDER BY id DESC LIMIT 1");
    out($d ?: ['id' => 0]);

case 'push_sub':
    $u = me(); $e = str('endpoint', 600);
    if (!push_endpoint_ok($e)) fail('This browser cannot receive alerts');
    throttle('ps:' . $u['id'], 20);
    q('INSERT OR REPLACE INTO push_subs(user_id,endpoint,created) VALUES(?,?,?)', [$u['id'], $e, time()]); out(['ok' => true]);

case 'push_unsub':
    $u = me(); q('DELETE FROM push_subs WHERE user_id=?', [$u['id']]); out(['ok' => true]);

case 'deal_approve':
    $u = need('publish'); q("UPDATE deals SET status='live' WHERE id=?", [num('id')]); audit($u, 'Approved deal #' . num('id'));
    register_shutdown_function('notify_deal', num('id')); out(['ok' => true]);

case 'deal_delete':
    $u = need('del'); q('DELETE FROM deals WHERE id=?', [num('id')]); audit($u, 'Deleted deal #' . num('id')); out(['ok' => true]);

case 'proof':
    need('claims');
    $o = row('SELECT order_shot,delivery_shot,review_shot FROM orders WHERE id=?', [num('order_id')]); if (!$o) fail('Not found', 404);
    $r = [];
    foreach ([$o['order_shot'], $o['delivery_shot'], $o['review_shot']] as $f) if ($f && is_file(data_dir() . "/uploads/$f")) $r[] = 'data:image/jpeg;base64,' . base64_encode(file_get_contents(data_dir() . "/uploads/$f"));
    out(['images' => $r]);

case 'claim_decide':
    $u = need('claims'); $id = num('order_id'); $ok = !empty($in['approve']); $note = str('note', 200, !$ok);
    tx(function () use ($u, $id, $ok, $note) {
        $o = row("SELECT * FROM orders WHERE id=? AND status='review'", [$id]); if (!$o) fail('Already handled');
        if ($o['user_id'] == $u['id'] && $u['role'] !== 'owner') fail('You cannot approve your own order');
        if (!$ok) { q("UPDATE orders SET status='rejected', note=? WHERE id=?", [$note, $id]); audit($u, "Rejected order #$id"); return; }
        $closes = (new DateTime($o['delivered_on'], new DateTimeZone('Asia/Kolkata')))->modify('+' . ((int)$o['return_days'] + 1) . ' days');
        if ($closes->getTimestamp() > time()) fail('Return window is open. Approve on or after ' . $closes->format('d M Y'));
        $cfg = cfg(); $c = intdiv((int)$o['amount'], max(1, (int)$cfg['per_coin'])); $bonus = (int)$cfg['referral'];
        q("UPDATE orders SET status='approved', coins=? WHERE id=?", [$c, $id]);
        credit((int)$o['user_id'], $c, 'Purchase: ' . $o['title']);
        $buyer = row('SELECT * FROM users WHERE id=?', [$o['user_id']]);
        if ($buyer['referred_by'] && !$buyer['referral_paid']) {
            credit((int)$buyer['id'], $bonus, 'Referral welcome bonus');
            credit((int)$buyer['referred_by'], $bonus, 'Referral bonus for ' . $buyer['name']);
            q('UPDATE users SET referral_paid=1 WHERE id=?', [$buyer['id']]);
        }
        audit($u, "Approved order #$id");
    });
    out(['ok' => true]);

case 'refund_paid':
    $u = need('claims'); $utr = str('utr', 40);
    $n = q("UPDATE orders SET status='paid', utr=? WHERE id=? AND status='approved' AND refund=1", [$utr, num('order_id')])->rowCount();
    if (!$n) fail('Already handled');
    audit($u, 'Marked refund paid, order #' . num('order_id')); out(['ok' => true]);

case 'redeem_decide':
    $u = need('claims'); $id = num('id'); $ok = !empty($in['approve']); $utr = str('utr', 40, $ok);
    tx(function () use ($u, $id, $ok, $utr) {
        $r = row("SELECT * FROM redemptions WHERE id=? AND status='requested'", [$id]); if (!$r) fail('Already handled');
        q('UPDATE redemptions SET status=?, utr=? WHERE id=?', [$ok ? 'paid' : 'rejected', $utr, $id]);
        if (!$ok) credit((int)$r['user_id'], (int)$r['coins'], 'Redemption returned');
        audit($u, ($ok ? 'Paid' : 'Rejected') . " redemption #$id");
    });
    out(['ok' => true]);

case 'ad_status':
    $u = need('ads'); $s = str('status', 10); if (!in_array($s, ['live', 'off'], true)) fail('Bad status');
    q('UPDATE ads SET status=? WHERE id=?', [$s, num('id')]); audit($u, "Ad #" . num('id') . " set $s"); out(['ok' => true]);

case 'campaign_save':
    $u = need('ads');
    if (num('id')) q('UPDATE campaigns SET active=0 WHERE id=?', [num('id')]);
    else q('INSERT INTO campaigns(brand,title,pay,created) VALUES(?,?,?,?)', [str('brand', 40), str('title', 80), str('pay', 40), time()]);
    audit($u, 'Updated campaigns'); out(['ok' => true]);

case 'application_decide':
    $u = need('ads');
    q('UPDATE applications SET status=? WHERE id=?', [empty($in['approve']) ? 'declined' : 'selected', num('id')]); out(['ok' => true]);

case 'team_save':
    $u = owner(); $login = login_id();
    $t = row('SELECT * FROM users WHERE login=?', [$login]);
    if (!$t) fail('Ask this person to sign up first, then add them');
    if ($t['role'] === 'owner') fail('The owner already has every right');
    $perms = array_values(array_intersect(PERMS, is_array($in['perms'] ?? null) ? $in['perms'] : []));
    q('UPDATE users SET role=?, perms=? WHERE id=?', [$perms ? 'staff' : 'user', json_encode($perms), $t['id']]);
    audit($u, "Set rights for {$t['name']}: " . (implode(', ', $perms) ?: 'none'));
    out(['ok' => true]);

case 'password_reset':
    $u = owner(); $login = login_id(); $pass = str('password', 200);
    if (strlen($pass) < 8) fail('Password needs at least 8 characters');
    $t = row('SELECT id,name FROM users WHERE login=?', [$login]); if (!$t) fail('No such account');
    q('UPDATE users SET pass=? WHERE id=?', [password_hash($pass, PASSWORD_DEFAULT), $t['id']]);
    q('DELETE FROM sessions WHERE user_id=?', [$t['id']]);
    audit($u, "Reset password for {$t['name']}"); out(['ok' => true]);

case 'cfg_save':
    $u = owner(); $c = cfg();
    $c['name'] = str('name', 30); $c['tagline'] = str('tagline', 90, false); $c['notice'] = str('notice', 160, false);
    $color = strtolower(str('color', 7));
    if (!preg_match('/^#[0-9a-f]{6}$/', $color)) fail('Pick a colour');
    $c['color'] = $color;
    $c['legal_name'] = str('legal_name', 80); $c['support'] = str('support', 100, false); $c['privacy'] = str('privacy', 8000, false); $c['terms'] = str('terms', 8000, false);
    $c['per_coin'] = num('per_coin'); $c['referral'] = num('referral'); $c['min_redeem'] = num('min_redeem');
    if ($c['per_coin'] < 10 || $c['per_coin'] > 100000) fail('Spend per coin must be ₹10 or more');
    if ($c['referral'] < 0 || $c['referral'] > 1000) fail('Referral bonus must be 0 to 1000');
    if ($c['min_redeem'] < 1 || $c['min_redeem'] > 100000) fail('Check the minimum redeem');
    $c['show_flash'] = empty($in['show_flash']) ? 0 : 1; $c['show_promo'] = empty($in['show_promo']) ? 0 : 1;
    $cats = [];
    foreach (is_array($in['categories'] ?? null) ? $in['categories'] : [] as $x) {
        $n = trim((string)($x[0] ?? '')); $e = trim((string)($x[1] ?? ''));
        if ($n !== '' && strlen($n) <= 40 && strlen($e) <= 16 && !preg_match('/[<>"\\]/', $n . $e)) $cats[] = [$n, $e ?: '🛍️'];
    }
    $c['categories'] = array_slice($cats, 0, 60);
    $extra = [];
    foreach (is_array($in['platforms'] ?? null) ? $in['platforms'] : [] as $p) {
        $p = trim((string)$p);
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9 .&-]{1,29}$/', $p) && !in_array($p, PLATFORMS, true)) $extra[] = $p;
    }
    $c['platforms'] = array_slice(array_values(array_unique($extra)), 0, 20);
    q('INSERT OR REPLACE INTO settings(k,v) VALUES(?,?)', ['cfg', json_encode($c, JSON_UNESCAPED_UNICODE)]);
    audit($u, 'Updated app settings'); out(['ok' => true]);

case 'sample_load':
    $u = owner();
    $s = json_decode((string)file_get_contents(__DIR__ . '/samples.json'), true);
    tx(function () use ($s, $u) {
        if (val('SELECT COUNT(*) FROM deals WHERE sample=1')) fail('Sample data is already loaded');
        foreach ($s['deals'] as $d) q("INSERT INTO deals(title,platform,category,mrp,price,url,image,refund,flash,return_days,status,created_by,created,emoji,sample) VALUES(?,?,?,?,?,?,'',?,?,7,'live',?,?,?,1)",
            [$d['title'], $d['platform'], $d['category'], $d['mrp'], $d['price'], $d['url'], $d['refund'], $d['flash'], $u['id'], time(), $d['emoji']]);
        foreach ($s['ads'] as $a) q("INSERT INTO ads(brand,text,url,category,contact,status,created,sample) VALUES(?,?,'',?,'Sample','live',?,1)", [$a['brand'], $a['text'], $a['category'], time()]);
        foreach ($s['campaigns'] as $c) q('INSERT INTO campaigns(brand,title,pay,created,sample) VALUES(?,?,?,?,1)', [$c['brand'], $c['title'], $c['pay'], time()]);
        audit($u, 'Loaded sample data');
    });
    out(['ok' => true]);

case 'sample_remove':
    $u = owner();
    foreach (['deals', 'ads', 'campaigns'] as $t) q("DELETE FROM $t WHERE sample=1");
    audit($u, 'Removed sample data'); out(['ok' => true]);

case 'ad_save':
    $u = need('ads'); $id = num('id');
    $brand = str('brand', 40); $text = str('text', 80); $url = link_url('url', false); $cat = str('category', 40);
    $img = save_image('image_data', 'p', false);
    if ($id) q('UPDATE ads SET brand=?, text=?, url=?, category=?, image=CASE WHEN ?<>\'\' THEN ? ELSE image END, sample=0 WHERE id=?', [$brand, $text, $url, $cat, $img, $img, $id]);
    else q("INSERT INTO ads(brand,text,url,category,contact,status,created,image) VALUES(?,?,?,?,'Added by team','live',?,?)", [$brand, $text, $url, $cat, time(), $img]);
    audit($u, "Saved banner: $brand"); out(['ok' => true]);

case 'ad_delete':
    $u = need('ads'); q('DELETE FROM ads WHERE id=?', [num('id')]); audit($u, 'Deleted banner #' . num('id')); out(['ok' => true]);

case 'users':
    owner(); $s = '%' . str('search', 80, false) . '%';
    out(['users' => rows('SELECT u.id,u.name,u.login,u.role,u.blocked,u.created,(SELECT COALESCE(SUM(n),0) FROM ledger WHERE user_id=u.id) AS coins,(SELECT COUNT(*) FROM orders WHERE user_id=u.id) AS orders FROM users u WHERE u.name LIKE ? OR u.login LIKE ? ORDER BY u.id DESC LIMIT 200', [$s, $s])]);

case 'user_block':
    $u = owner(); $id = num('id');
    $t = row('SELECT * FROM users WHERE id=?', [$id]); if (!$t) fail('No such account');
    if ($t['role'] === 'owner') fail('The owner cannot be blocked');
    $b = empty($in['block']) ? 0 : 1;
    q('UPDATE users SET blocked=? WHERE id=?', [$b, $id]);
    if ($b) q('DELETE FROM sessions WHERE user_id=?', [$id]);
    audit($u, ($b ? 'Blocked ' : 'Unblocked ') . $t['name']); out(['ok' => true]);

case 'profile_save':
    $u = me(); $name = str('name', 60);
    q('UPDATE users SET name=? WHERE id=?', [$name, $u['id']]); out(['ok' => true]);

case 'account_delete':
    $u = me();
    if ($u['role'] !== 'user') fail('Team accounts are removed by the owner from the Team screen');
    if (strtoupper(str('confirm', 10)) !== 'DELETE') fail('Type DELETE to confirm');
    if ((int)val("SELECT COUNT(*) FROM orders WHERE user_id=? AND status NOT IN ('paid','rejected','cancelled')", [$u['id']]) || (int)val("SELECT COUNT(*) FROM redemptions WHERE user_id=? AND status='requested'", [$u['id']]))
        fail('You still have an order or cash-out in progress. Delete your account after it is finished.');
    tx(function () use ($u) {
        $id = (int)$u['id'];
        q('DELETE FROM sessions WHERE user_id=?', [$id]); q('DELETE FROM push_subs WHERE user_id=?', [$id]); q('DELETE FROM applications WHERE user_id=?', [$id]);
        // Finished orders stay for the owner's accounts, with the person's details removed.
        q("UPDATE orders SET upi='', order_shot='', delivery_shot='', review_shot='' WHERE user_id=?", [$id]);
        q("UPDATE users SET name='Deleted user', login=?, pass=?, blocked=1, bank_name='', bank_acc='', bank_ifsc='', refcode=? WHERE id=?",
            ['deleted-' . $id . '@deleted.invalid', password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT), 'X' . $id . bin2hex(random_bytes(3)), $id]);
    });
    out(['ok' => true]);

case 'leaders':
    me();
    $l = rows("SELECT u.name,COUNT(r.id) AS n FROM users u JOIN users r ON r.referred_by=u.id AND r.referral_paid=1 WHERE u.blocked=0 GROUP BY u.id ORDER BY n DESC,u.id LIMIT 10");
    foreach ($l as &$x) { $p = preg_split('/\s+/', trim($x['name'])); $x['name'] = $p[0] . (isset($p[1]) ? ' ' . mb_substr($p[1], 0, 1) . '.' : ''); }
    out(['leaders' => $l]);

case 'backup':
    owner();
    $f = sys_get_temp_dir() . '/yatii-' . bin2hex(random_bytes(6)) . '.sqlite';
    db()->exec("VACUUM INTO '" . str_replace("'", "''", $f) . "'");
    $b = base64_encode((string)file_get_contents($f)); @unlink($f);
    audit(me(), 'Downloaded a database backup');
    out(['file' => 'yatii-backup-' . (new DateTime('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d') . '.sqlite', 'data' => $b]);

case 'report':
    owner();
    $t = str('type', 12);
    $ist = fn($ts) => $ts ? (new DateTime('@' . (int)$ts))->setTimezone(new DateTimeZone('Asia/Kolkata'))->format('Y-m-d H:i') : '';
    $sets = [
        'orders' => ['SELECT o.id,o.created,o.ordered_on,u.name,u.login,o.platform,o.title,o.order_ref,o.paid,o.amount AS refund_amount,o.refund AS refund_deal,o.status,o.delivered_on,o.coins,o.upi,o.utr,o.note,(o.order_shot<>\'\') AS order_screenshot,(o.delivery_shot<>\'\') AS delivery_screenshot,(o.review_shot<>\'\') AS review_screenshot FROM orders o JOIN users u ON u.id=o.user_id ORDER BY o.id', ['created']],
        'users' => ['SELECT u.id,u.created,u.name,u.login,u.role,u.blocked,u.refcode,(SELECT name FROM users r WHERE r.id=u.referred_by) AS referred_by,(SELECT COUNT(*) FROM orders o WHERE o.user_id=u.id) AS orders,(SELECT COALESCE(SUM(paid),0) FROM orders o WHERE o.user_id=u.id AND o.status<>\'rejected\') AS spent,(SELECT COALESCE(SUM(n),0) FROM ledger l WHERE l.user_id=u.id) AS coins FROM users u ORDER BY u.id', ['created']],
        'redemptions' => ['SELECT r.id,r.created,u.name,u.login,r.coins,r.upi,r.status,r.utr FROM redemptions r JOIN users u ON u.id=r.user_id ORDER BY r.id', ['created']],
        'coins' => ['SELECT l.id,l.created,u.name,u.login,l.n AS coins,l.why FROM ledger l JOIN users u ON u.id=l.user_id ORDER BY l.id', ['created']],
        'deals' => ['SELECT id,created,platform,category,title,mrp,price,refund,return_days,status,sample FROM deals ORDER BY id', ['created']],
    ];
    $csv = function (string $name) use ($sets, $ist): string {
        [$sql, $dates] = $sets[$name];
        $rs = rows($sql); $f = fopen('php://temp', 'r+');
        fwrite($f, "\xEF\xBB\xBF");
        if ($rs) fputcsv($f, array_keys($rs[0]), ',', '"', '');
        foreach ($rs as $r) {
            foreach ($r as $k => $v) {
                if (in_array($k, $dates, true)) $v = $ist($v);
                if (is_string($v) && $v !== '' && strpos("=+-@\t\r", $v[0]) !== false) $v = "'" . $v;
                $r[$k] = $v;
            }
            fputcsv($f, $r, ',', '"', '');
        }
        rewind($f); $x = stream_get_contents($f); fclose($f); return $x;
    };
    if ($t === 'summary') {
        out(['users' => (int)val('SELECT COUNT(*) FROM users'), 'orders' => (int)val('SELECT COUNT(*) FROM orders'),
            'pending' => (int)val("SELECT COUNT(*) FROM orders WHERE status IN ('awaiting_delivery','review')"),
            'spent' => (int)val("SELECT COALESCE(SUM(paid),0) FROM orders WHERE status<>'rejected'"),
            'refunded' => (int)val("SELECT COALESCE(SUM(amount),0) FROM orders WHERE status='paid'"),
            'coins' => (int)val('SELECT COALESCE(SUM(n),0) FROM ledger'),
            'redeem_pending' => (int)val("SELECT COUNT(*) FROM redemptions WHERE status='pending'")]);
    }
    $stamp = (new DateTime('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
    if ($t === 'all') {
        $tmp = tempnam(sys_get_temp_dir(), 'yr'); $z = new ZipArchive();
        if ($z->open($tmp, ZipArchive::OVERWRITE) !== true) fail('Could not build the file');
        foreach (array_keys($sets) as $n) $z->addFromString("yatii-$n-$stamp.csv", $csv($n));
        $z->close(); $b = file_get_contents($tmp); @unlink($tmp);
        out(['name' => "yatii-reports-$stamp.zip", 'mime' => 'application/zip', 'data' => base64_encode($b)]);
    }
    if (!isset($sets[$t])) fail('Unknown report');
    out(['name' => "yatii-$t-$stamp.csv", 'mime' => 'text/csv', 'data' => base64_encode($csv($t))]);

case 'orders_all':
    need('claims');
    out(['orders' => rows('SELECT o.id,o.title,o.platform,o.paid,o.status,o.coins,o.utr,o.order_ref,o.created,u.name,u.login FROM orders o JOIN users u ON u.id=o.user_id ORDER BY o.id DESC LIMIT 300')]);

default:
    fail('Unknown request', 404);
}
} catch (Throwable $e) {
    error_log('perkpop: ' . $e->getMessage());
    fail('Something went wrong on the server', 500);
}
