<?php
/**
 * Content admin for palashroy.me
 * Login-protected editor that reads/writes the `content` MySQL table.
 * Security: PDO prepared statements, password_hash/verify, CSRF tokens,
 * login lockout, HttpOnly+Secure+SameSite session cookie.
 */
declare(strict_types=1);
require __DIR__ . '/../api/db.php';

// ---- secure session ----
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'secure'   => true,
    'httponly' => true,
    'samesite' => 'Strict',
]);
session_start();

function csrf(): string
{
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}
function require_csrf(string $token): void
{
    if (!hash_equals($_SESSION['csrf'] ?? '', $token)) {
        http_response_code(403);
        echo json_encode(['error' => 'Bad CSRF token. Reload the page.']);
        exit;
    }
}
function is_logged_in(): bool { return !empty($_SESSION['admin']); }
function json_out($data): void { header('Content-Type: application/json'); echo json_encode($data); exit; }

// ---- session limits ----
// A sign-in lasts at most ADMIN_MAX_AGE, and ends after ADMIN_IDLE without any real activity (a page
// load, a save, or typing reported by the editor's keep-alive). It also ends when the password changes:
// the session keeps a mark of the password hash it signed in with (admin/upload.php and
// admin/fetchtitle.php apply the same rules).
const ADMIN_MAX_AGE = 12 * 3600;
const ADMIN_IDLE = 4 * 3600;
function admin_pw_mark(string $hash): string { return substr(hash('sha256', 'pw|' . $hash), 0, 32); }
function admin_end_session(): void
{
    $_SESSION = [];
    session_regenerate_id(true);
}
if (is_logged_in()) {
    $now = time();
    $end = (int)($_SESSION['login_at'] ?? 0) <= 0 || $now - (int)$_SESSION['login_at'] > ADMIN_MAX_AGE
        || $now - (int)($_SESSION['seen_at'] ?? 0) > ADMIN_IDLE;
    if (!$end) {
        try {
            $st = db()->prepare("SELECT password_hash FROM admin_users WHERE username = ? LIMIT 1");
            $st->execute([(string)$_SESSION['admin']]);
            $h = $st->fetchColumn();
            if ($h === false || !hash_equals((string)($_SESSION['pw_mark'] ?? ''), admin_pw_mark((string)$h))) $end = true;
        } catch (Throwable $e) { /* database unreachable: keep the session (every save fails anyway) */ }
    }
    if ($end) admin_end_session();
    elseif (($_GET['action'] ?? '') !== 'ping') $_SESSION['seen_at'] = $now; // the keep-alive alone does not count as activity
}

// ================= Live public pages (api/seo/) =================
// Every public page, sitemap.xml, llms.txt, llms-full.txt and the Markdown copies are rendered from
// the database by api/seo/ (see api/seo/lib/live.php). After each content write the admin refreshes
// that cache at once (seo_hook). Loaded lazily; a missing or broken api/seo/ never blocks a save.
function seo_lib(): bool
{
    static $ok = null;
    if ($ok !== null) return $ok;
    $f = __DIR__ . '/../api/seo/lib/live.php';
    try { if (is_file($f)) { require_once $f; return $ok = function_exists('seo_after_write'); } } catch (Throwable $e) {}
    return $ok = false;
}
function seo_hook(?string $section, ?string $old = null, ?string $new = null): ?array
{
    if (!seo_lib()) return null;
    try { return seo_after_write($section, $old, $new); } catch (Throwable $e) { return ['ok' => false, 'error' => $e->getMessage()]; }
}

// ================= Maintenance mode =================
// Apache (.htaccess) does the work on every request without PHP: while the flag file
// <web root>/.maintenance exists, visitors get /maintenance.html with HTTP 503 + Retry-After.
// The admin switches it here, and sets a bypass cookie (pr_maint_bypass) so the owner still sees the real site.
const MAINT_COOKIE = 'pr_maint_bypass';
const MAINT_PRIVATE_ROW = '_private_maintenance'; // not in ALLOWED_SECTIONS, so the public API never returns it
const MAINT_DEFAULT_MSG = 'The site is undergoing maintenance. It will be back soon.';

function maint_root(): string
{
    $root = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
    if ($root === '' || !is_dir($root)) $root = dirname(__DIR__); // admin/ lives directly in the web root
    return $root;
}
function maint_flag_on(): bool { return is_file(maint_root() . '/.maintenance'); }

// Random bypass token, kept in a private DB row (created on first use).
function maint_token(): string
{
    try {
        $st = db()->prepare("SELECT data FROM content WHERE section = ? LIMIT 1");
        $st->execute([MAINT_PRIVATE_ROW]);
        $row = $st->fetch();
        $d = $row ? json_decode((string)$row['data'], true) : null;
        if (is_array($d) && isset($d['token']) && is_string($d['token']) && preg_match('/^[a-f0-9]{48}$/', $d['token'])) return $d['token'];
        $tok = bin2hex(random_bytes(24));
        db()->prepare("INSERT INTO content (section,data) VALUES (?,?) ON DUPLICATE KEY UPDATE data=VALUES(data)")
            ->execute([MAINT_PRIVATE_ROW, json_encode(['token' => $tok, 'created' => gmdate('c')])]);
        return $tok;
    } catch (Throwable $e) {
        return '';
    }
}
// A fresh token each time maintenance is switched ON and at logout, so a copied bypass cookie
// never opens a later maintenance window. Returns the new token ('' on a database error).
function maint_rotate_token(): string
{
    try {
        $tok = bin2hex(random_bytes(24));
        db()->prepare("INSERT INTO content (section,data) VALUES (?,?) ON DUPLICATE KEY UPDATE data=VALUES(data)")
            ->execute([MAINT_PRIVATE_ROW, json_encode(['token' => $tok, 'created' => gmdate('c')])]);
        return $tok;
    } catch (Throwable $e) {
        return '';
    }
}
// Marker file /.maint-ok-<token>: .htaccess lets a bypass cookie through only when the file
// for its token exists. It exists only while maintenance is on.
function maint_ok_files(): array { return glob(maint_root() . '/.maint-ok-*') ?: []; }
function maint_sync_ok_file(bool $on): void
{
    $tok = $on ? maint_token() : '';
    $want = $tok !== '' ? maint_root() . '/.maint-ok-' . $tok : '';
    foreach (maint_ok_files() as $f) { if ($f !== $want) @unlink($f); }
    if ($want !== '' && !is_file($want)) @file_put_contents($want, '');
}
function maint_clear_cookie(): void
{
    if (headers_sent()) return;
    setcookie(MAINT_COOKIE, '', ['expires' => 1, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax']);
}
function maint_set_cookie(): void
{
    if (headers_sent()) return;
    $tok = maint_token();
    if ($tok === '') return;
    if (($_COOKIE[MAINT_COOKIE] ?? '') === $tok) return;
    setcookie(MAINT_COOKIE, $tok, [
        'expires' => time() + 60 * 60 * 24 * 30, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax',
    ]);
}

// Text shown on the maintenance page: the owner's message (or the default), HTML-escaped.
function maint_esc(string $x): string { return htmlspecialchars($x, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function maint_msg_html(string $message): string { return maint_esc(trim($message) !== '' ? trim($message) : MAINT_DEFAULT_MSG); }
function maint_until_html(string $until): string { return trim($until) !== '' ? 'Expected back: ' . maint_esc(trim($until)) . '.' : ''; }
// Replace the text between <!--NAME--> and <!--/NAME--> (first occurrence). Returns null when the region is missing.
function maint_region(string $html, string $name, string $text): ?string
{
    $re = '#<!--' . $name . '-->.*?<!--/' . $name . '-->#s';
    if (!preg_match($re, $html)) return null;
    $out = preg_replace_callback($re, fn() => '<!--' . $name . '-->' . $text . '<!--/' . $name . '-->', $html, 1);
    return is_string($out) ? $out : null;
}
// Write the message into the maintenance.html generated by the website build. Supported marker regions:
//   <!--MAINT-MESSAGE-->…<!--/MAINT-MESSAGE--> and <!--MAINT-UNTIL-->…<!--/MAINT-UNTIL--> (current build), or
//   <!--MAINT-MSG-->…<!--/MAINT-MSG--> (message and time together). If the file is missing, a plain page is written.
function maint_write_page(string $message, string $until): bool
{
    $path = maint_root() . '/maintenance.html';
    $msg = maint_msg_html($message);
    $unt = maint_until_html($until);
    $html = is_file($path) ? (string)file_get_contents($path) : '';
    $done = null;
    if ($html !== '' && ($m = maint_region($html, 'MAINT-MESSAGE', $msg)) !== null) {
        $u = maint_region($m, 'MAINT-UNTIL', $unt);
        $done = $u ?? (maint_region($html, 'MAINT-MESSAGE', trim($msg . ' ' . $unt)) ?? $m);
    } elseif ($html !== '' && ($m = maint_region($html, 'MAINT-MSG', trim($msg . ' ' . $unt))) !== null) {
        $done = $m;
    } elseif ($html !== '' && strpos($html, '<!--MAINT-MSG-->') !== false) {
        // Single marker: the default text runs from the marker to the next tag.
        $r = preg_replace_callback('#<!--MAINT-MSG-->[^<]*#', fn() => '<!--MAINT-MSG-->' . trim($msg . ' ' . $unt) . '<!--/MAINT-MSG-->', $html, 1);
        if (is_string($r)) $done = $r;
    }
    if ($done !== null) {
        $html = $done;
    } else {
        $email = 'palash.roy@usask.ca';
        $owner = 'Palash Ranjan Roy';
        try {
            $st = db()->prepare("SELECT data FROM content WHERE section = 'identity' LIMIT 1");
            $st->execute();
            $idr = ($r = $st->fetch()) ? json_decode((string)$r['data'], true) : null;
            if (is_array($idr) && is_string($idr['name'] ?? null) && trim($idr['name']) !== '') $owner = trim($idr['name']);
            if (is_array($idr) && is_string($idr['email'] ?? null) && filter_var($idr['email'], FILTER_VALIDATE_EMAIL)) $email = $idr['email'];
        } catch (Throwable $e) {}
        try {
            $st = db()->prepare("SELECT data FROM content WHERE section = 'footer' LIMIT 1");
            $st->execute();
            $f = ($r = $st->fetch()) ? json_decode((string)$r['data'], true) : null;
            if ($email === 'palash.roy@usask.ca' && is_array($f) && !empty($f['email']) && filter_var($f['email'], FILTER_VALIDATE_EMAIL)) $email = $f['email'];
        } catch (Throwable $e) {}
        $e = maint_esc($email);
        $html = "<!doctype html>\n<html lang=\"en\"><head><meta charset=\"utf-8\"><meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">"
            . "<meta name=\"robots\" content=\"noindex\"><title>Maintenance | " . maint_esc($owner) . "</title>"
            . "<style>:root{color-scheme:light dark}body{margin:0;font:17px/1.6 system-ui,sans-serif;background:#FAFAF7;color:#1A1A1A;display:flex;min-height:100vh;align-items:center;justify-content:center;padding:16px}"
            . "main{max-width:34rem}h1{font:600 30px/1.2 Georgia,serif;margin:0 0 12px}a{color:#1F4E79}"
            . "@media(prefers-color-scheme:dark){body{background:#121417;color:#E8E6E1}a{color:#8DB4DC}}</style></head>"
            . "<body><main><h1>" . maint_esc($owner) . "</h1><p><!--MAINT-MESSAGE-->" . $msg . "<!--/MAINT-MESSAGE--></p>"
            . "<p><!--MAINT-UNTIL-->" . $unt . "<!--/MAINT-UNTIL--></p>"
            . "<p>Email: <a href=\"mailto:$e\">$e</a></p></main></body></html>\n";
    }
    if (!is_string($html)) return false;
    $tmp = $path . '.tmp-' . bin2hex(random_bytes(4));
    if (@file_put_contents($tmp, $html) === false) return false;
    @chmod($tmp, 0644);
    if (!@rename($tmp, $path)) { @unlink($tmp); return false; }
    return true;
}

// ================= Login limits =================
// Failed sign-ins are counted per network (the IP address; for IPv6 its /64) and per username typed,
// in a small table of their own. LOGIN_IP_MAX failures from one network within LOGIN_WINDOW lock that
// network for LOGIN_WINDOW; LOGIN_USER_MAX failures for one username, from anywhere, lock that username.
// Guesses from one network stop after 5, and spreading guesses over many networks still stops after 20.
// (Someone who keeps failing with the real username from several networks can keep that username locked
// for everyone, the owner included, until they stop; the fix then is to wait or empty the table.) A lock that has ended starts a new count. The username is counted whether or not
// it exists, so the "Too many attempts" answer does not reveal it.
const LOGIN_WINDOW = 900;
const LOGIN_IP_MAX = 5;
const LOGIN_USER_MAX = 20;
// A bcrypt hash of a random password nobody knows: checked when the username does not exist.
const LOGIN_DUMMY_HASH = '$2y$10$EJIPbpa1DQmX/ON8.apfj.2JBISeinfS23syAh1cNeHHyrfD92Y0a';
/** [throttle key => limit] for this request's network and the typed username (sorted, so rows lock in one order). */
function login_keys(string $user): array
{
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $bin = @inet_pton($ip);
    if (is_string($bin) && strlen($bin) === 16) $bin = substr($bin, 0, 8);
    $keys = [
        'ip:' . hash('sha256', is_string($bin) ? $bin : $ip) => LOGIN_IP_MAX,
        'user:' . hash('sha256', strtolower(trim($user))) => LOGIN_USER_MAX,
    ];
    ksort($keys);
    return $keys;
}
/**
 * Counts one attempt for every key, in one transaction with the rows locked (SELECT ... FOR UPDATE),
 * and returns false (counting nothing) when any key is locked now.
 */
function login_claim(PDO $db, array $keys, int $now): bool
{
    $db->exec("CREATE TABLE IF NOT EXISTS admin_login_throttle (
        k VARCHAR(80) NOT NULL PRIMARY KEY,
        fails INT NOT NULL DEFAULT 0,
        first_at INT NOT NULL DEFAULT 0,
        locked_until INT NOT NULL DEFAULT 0
    ) ENGINE=InnoDB DEFAULT CHARSET=ascii");
    $db->beginTransaction();
    try {
        $ins = $db->prepare("INSERT IGNORE INTO admin_login_throttle (k, fails, first_at, locked_until) VALUES (?, 0, ?, 0)");
        $sel = $db->prepare("SELECT fails, first_at, locked_until FROM admin_login_throttle WHERE k = ? FOR UPDATE");
        $rows = [];
        foreach ($keys as $k => $max) {
            $ins->execute([$k, $now]);
            $sel->execute([$k]);
            $rows[$k] = $sel->fetch() ?: ['fails' => 0, 'first_at' => $now, 'locked_until' => 0];
        }
        foreach ($rows as $r) {
            if ((int)$r['locked_until'] > $now) { $db->commit(); return false; }
        }
        $upd = $db->prepare("UPDATE admin_login_throttle SET fails = ?, first_at = ?, locked_until = ? WHERE k = ?");
        foreach ($rows as $k => $r) {
            $fails = (int)$r['fails'];
            $first = (int)$r['first_at'];
            // The window is over, or an earlier lock has ended: start counting again.
            if ($fails <= 0 || $now - $first > LOGIN_WINDOW || (int)$r['locked_until'] > 0) { $fails = 0; $first = $now; }
            $fails++;
            $upd->execute([$fails, $first, $fails >= $keys[$k] ? $now + LOGIN_WINDOW : 0, $k]);
        }
        $db->commit();
        return true;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

// ================= Blog page addresses =================
// A post's address is its slug, or (when empty) its title made into a slug, as the site does. The address
// must look like "my-first-post" (lowercase letters and digits, single hyphens between them), and no two
// posts may share one. Returns plain messages for the owner; empty when everything is fine.
function blog_slugify($t): string
{
    $s = strtolower(trim(is_scalar($t) ? (string)$t : ''));
    return trim((string)preg_replace('/[^a-z0-9]+/', '-', $s), '-');
}
function blog_slug_errors($data): array
{
    $list = is_array($data) ? $data : (is_object($data) && isset($data->items) && is_array($data->items) ? $data->items : []);
    $errs = [];
    $seen = [];
    foreach ($list as $i => $p) {
        if (!is_object($p)) continue;
        $title = isset($p->title) && is_scalar($p->title) ? trim((string)$p->title) : '';
        $raw = isset($p->slug) && is_scalar($p->slug) ? (string)$p->slug : '';
        $name = 'post #' . ($i + 1) . ($title !== '' ? ' ("' . (function_exists('mb_substr') ? mb_substr($title, 0, 60, 'UTF-8') : substr($title, 0, 60)) . '")' : '');
        if ($raw === '' && $title === '') continue; // the site skips a post with neither
        $slug = $raw !== '' ? $raw : blog_slugify($title);
        if ($slug === '') { $errs[] = $name . ' needs a page address (More details > Page address), for example my-first-post'; continue; }
        if (!preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/D', $slug)) {
            $errs[] = $name . ': the page address "' . $slug . '" may use only lowercase letters, digits and single hyphens, like my-first-post';
            continue;
        }
        if (isset($seen[$slug])) { $errs[] = $name . ' has the same page address as post #' . $seen[$slug] . ' ("' . $slug . '"). Each post needs its own.'; continue; }
        $seen[$slug] = $i + 1;
    }
    return $errs;
}

$action = $_GET['action'] ?? '';

// ---- keep-alive (AJAX): keeps the session open while the editor is open, and hands back the current
// CSRF token (after a sign-in in another tab, this tab picks up the new one). {"active": true} counts as
// activity for the idle limit (the editor sends it only when the owner typed or clicked since the last ping).
if ($action === 'ping' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Cache-Control: no-store');
    if (!is_logged_in()) { http_response_code(401); json_out(['error' => 'Not logged in']); }
    $body = json_decode((string)file_get_contents('php://input'), true);
    if (is_array($body) && ($body['active'] ?? false) === true) $_SESSION['seen_at'] = time();
    json_out(['ok' => true, 'csrf' => csrf()]);
}

// ---- logout ----
if ($action === 'logout') {
    maint_clear_cookie(); // the preview cookie belongs to the signed-in owner only
    if (is_logged_in()) {
        // Any copy of the old cookie stops working at once: new token, marker file follows it.
        maint_rotate_token();
        maint_sync_ok_file(maint_flag_on());
    }
    $_SESSION = [];
    session_destroy();
    header('Location: index.php');
    exit;
}

// ---- login ----
if ($action === 'login' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = trim($_POST['username'] ?? '');
    $pass = (string)($_POST['password'] ?? '');
    require_csrf($_POST['csrf'] ?? '');
    // Verify the CAPTCHA before touching the database (blocks bots + brute force).
    $captchaOk = isset($_SESSION['captcha']) && hash_equals((string)$_SESSION['captcha'], trim((string)($_POST['captcha'] ?? '')));
    unset($_SESSION['captcha'], $_SESSION['captcha_q']);
    if (!$captchaOk) {
        $_SESSION['login_error'] = 'Incorrect answer to the verification question.';
        header('Location: index.php');
        exit;
    }
    $err = 'Invalid username or password.';
    try {
        $db = db();
        $now = time();
        $keys = login_keys($user);
        // Count this attempt before the password is checked, so parallel requests cannot get past the limit.
        if (!login_claim($db, $keys, $now)) {
            $err = 'Too many attempts. Try again in ' . (int)ceil(LOGIN_WINDOW / 60) . ' minutes.';
        } else {
            $stmt = $db->prepare("SELECT * FROM admin_users WHERE username = ? LIMIT 1");
            $stmt->execute([$user]);
            $row = $stmt->fetch();
            // The same work whether or not the username exists, so the answer time does not tell.
            $ok = password_verify($pass, $row ? (string)$row['password_hash'] : LOGIN_DUMMY_HASH) && $row;
            if ($ok) {
                session_regenerate_id(true);
                $_SESSION['admin'] = $row['username'];
                $_SESSION['login_at'] = $_SESSION['seen_at'] = $now;
                $_SESSION['pw_mark'] = admin_pw_mark((string)$row['password_hash']);
                // A good sign-in clears the count for this network and this username.
                $db->prepare("DELETE FROM admin_login_throttle WHERE k IN (?, ?)")->execute(array_keys($keys));
                $db->prepare("UPDATE admin_users SET failed_attempts=0, locked_until=0 WHERE id=?")->execute([$row['id']]);
                maint_set_cookie(); // lets the owner see the real site while maintenance mode is on
                header('Location: index.php');
                exit;
            }
        }
    } catch (Throwable $e) {
        $err = 'Server error. Check config.php / database.';
    }
    $_SESSION['login_error'] = $err;
    header('Location: index.php');
    exit;
}

// ---- save a section (AJAX, logged-in only) ----
if ($action === 'save' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!is_logged_in()) { http_response_code(401); json_out(['error' => 'Not logged in']); }
    // Decode as objects (not assoc arrays) so empty {} values are stored as {} rather than [].
    $body = json_decode((string)file_get_contents('php://input'));
    if (!is_object($body)) { $body = new stdClass(); }
    require_csrf(isset($body->csrf) && is_string($body->csrf) ? $body->csrf : '');
    $section = isset($body->section) && is_string($body->section) ? $body->section : '';
    if (!in_array($section, ALLOWED_SECTIONS, true)) { http_response_code(400); json_out(['error' => 'Unknown section']); }
    if (!property_exists($body, 'data')) { http_response_code(400); json_out(['error' => 'Invalid data']); }
    $json = json_encode($body->data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) { http_response_code(400); json_out(['error' => 'Invalid data']); }
    // The public pages are rendered from what is saved here, so data that the website build would
    // refuse (e.g. a paper without a DOI/arXiv id, a duplicate slug) is not saved; warnings are.
    $warnings = [];
    if ($section === 'publications') {
        // Do-not-publish list (config.php seo_block_title_sha256): checked here directly, so it holds
        // even when api/seo/ or the website build is missing, and a failed check refuses the save.
        try {
            $cfg = config();
            $blocked = [];
            foreach ((is_array($body->data) ? $body->data : (is_object($body->data) && isset($body->data->items) && is_array($body->data->items) ? $body->data->items : [])) as $i => $p) {
                if (is_object($p) && title_on_block_list($p->title ?? '', is_array($cfg) ? $cfg : [])) $blocked[] = 'publication #' . ($i + 1) . ' is on the do-not-publish list (config.php seo_block_title_sha256)';
            }
        } catch (Throwable $e) { $blocked = ['the do-not-publish list could not be checked (' . $e->getMessage() . ')']; }
        if ($blocked) { http_response_code(422); json_out(['error' => 'Not saved: ' . implode('; ', $blocked), 'errors' => $blocked]); }
    }
    if ($section === 'blog') {
        // Page addresses (slugs): each post needs its own, in the form the live pages accept.
        $slugErr = blog_slug_errors($body->data);
        if ($slugErr) { http_response_code(422); json_out(['error' => 'Not saved: ' . implode('; ', $slugErr), 'errors' => $slugErr]); }
    }
    if ($section === 'blog' && seo_lib()) {
        try { $warnings = seo_blog_warnings(json_decode(json_encode($body->data), true)); } catch (Throwable $e) {}
    }
    if ($section === 'publications' && seo_lib()) {
        try {
            $chk = seo_validate_save(db(), $section, $body->data);
            if ($chk['errors']) { http_response_code(422); json_out(['error' => 'Not saved: ' . implode('; ', $chk['errors']), 'errors' => $chk['errors']]); }
            $warnings = $chk['warnings'];
        } catch (Throwable $e) { /* the build checks are unavailable (the do-not-publish list was checked above) */ }
    }
    try {
        $st = db()->prepare("SELECT data FROM content WHERE section = ? LIMIT 1");
        $st->execute([$section]);
        $old = ($r = $st->fetch()) ? (string)$r['data'] : null;
        db()->prepare("INSERT INTO content (section,data) VALUES (?,?) ON DUPLICATE KEY UPDATE data=VALUES(data)")
            ->execute([$section, $json]);
    } catch (Throwable $e) {
        http_response_code(500); json_out(['error' => 'Database error']);
    }
    $seo = seo_hook($section, $old, $json);
    json_out(['ok' => true, 'warnings' => array_slice($warnings, 0, 20), 'live' => $seo === null ? null : !empty($seo['ok'])]);
}

// ---- live public pages: status, rebuild the cache, emergency static switch (AJAX, logged-in only) ----
if (in_array($action, ['seo_status', 'seo_rebuild', 'seo_static'], true) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!is_logged_in()) { http_response_code(401); json_out(['error' => 'Not logged in']); }
    $body = json_decode((string)file_get_contents('php://input'), true);
    require_csrf(is_array($body) && is_string($body['csrf'] ?? null) ? $body['csrf'] : '');
    header('Cache-Control: no-store');
    if (!seo_lib()) json_out(['ok' => false, 'error' => 'api/seo/ is not on the server; the build\'s static pages are served.']);
    if ($action === 'seo_static') {
        $flag = maint_root() . '/.seo-static';
        $on = ($body['on'] ?? false) === true;
        $ok = $on ? (is_file($flag) || @file_put_contents($flag, "static pages since " . gmdate('c') . "\n") !== false) : (!is_file($flag) || @unlink($flag));
        if (!$ok) { http_response_code(500); json_out(['error' => 'Could not change /.seo-static (web root not writable?)']); }
    }
    // "Rebuild cache now" (and the Refresh-pages step after an update or restore) renders every page again,
    // even when the content did not change (uploaded files may have).
    $r = null;
    if ($action === 'seo_rebuild') {
        if (function_exists('seo_rebuild_now')) {
            try { $r = seo_rebuild_now(); } catch (Throwable $e) { $r = ['ok' => false, 'error' => $e->getMessage()]; }
        } else $r = seo_hook(null);
    }
    json_out(['ok' => true, 'result' => $r, 'status' => seo_status()]);
}

// ---- homepage body for readers without JavaScript (AJAX, logged-in only) ----
// POST index.php?action=seo_home_snapshot with JSON {"csrf", "key", "html"}: the #root of "/" as React
// rendered it in the admin's browser after a save (see seo_home_store in api/seo/lib/live.php).
if ($action === 'seo_home_snapshot' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!is_logged_in()) { http_response_code(401); json_out(['error' => 'Not logged in']); }
    $raw = (string)file_get_contents('php://input');
    if (strlen($raw) > 3 * 1048576) { http_response_code(413); json_out(['error' => 'Too large']); }
    $body = json_decode($raw, true);
    require_csrf(is_array($body) && is_string($body['csrf'] ?? null) ? $body['csrf'] : '');
    header('Cache-Control: no-store');
    if (!seo_lib()) json_out(['ok' => false, 'error' => 'api/seo/ is not on the server']);
    $key = is_string($body['key'] ?? null) ? $body['key'] : '';
    $html = is_string($body['html'] ?? null) ? $body['html'] : '';
    try { $err = seo_home_store(db(), $key, $html); } catch (Throwable $e) { $err = 'server error: ' . $e->getMessage(); }
    if ($err !== null) json_out(['ok' => false, 'error' => $err]);
    $r = seo_hook(null);
    json_out(['ok' => true, 'live' => !empty($r['ok']), 'home' => seo_home_status(seo_build(seo_docroot()), seo_state_read())]);
}

// ---- full content backup (logged-in only) ----
// POST index.php?action=backup with JSON body {"csrf": TOKEN} -> JSON snapshot of every content row.
// (POST keeps the CSRF token out of URLs and server logs; the page turns the reply into a file download.)
// Rows are decoded as objects (not arrays) so empty {} values survive a backup/restore round trip.
if ($action === 'backup' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!is_logged_in()) { http_response_code(401); json_out(['error' => 'Not logged in']); }
    $body = json_decode((string)file_get_contents('php://input'), true);
    require_csrf(is_array($body) ? (string)($body['csrf'] ?? '') : '');
    $sections = new stdClass();
    try {
        foreach (db()->query("SELECT section, data FROM content ORDER BY section")->fetchAll() as $r) {
            if (!in_array((string)$r['section'], ALLOWED_SECTIONS, true)) continue; // private rows (e.g. the bypass token) stay out
            $sections->{(string)$r['section']} = json_decode((string)$r['data']);
        }
    } catch (Throwable $e) {
        http_response_code(500); json_out(['error' => 'Database error']);
    }
    $out = json_encode(
        ['format' => 'palashroy-content-backup', 'version' => 1, 'exported_at' => gmdate('c'), 'sections' => $sections],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT
    );
    if ($out === false) { http_response_code(500); json_out(['error' => 'Could not encode backup']); }
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo $out;
    exit;
}

// ---- visitor-country statistics (AJAX, logged-in only) ----
// POST index.php?action=visitors with JSON {"csrf"} -> per-country counts for three ranges.
// POST index.php?action=visitors_reset with JSON {"csrf"} -> deletes all counts.
// Counting happens in api/visit.php; the data stays private (the public endpoint only gives
// the number of countries, and only while the website line is switched on).
if (($action === 'visitors' || $action === 'visitors_reset') && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!is_logged_in()) { http_response_code(401); json_out(['error' => 'Not logged in']); }
    $body = json_decode((string)file_get_contents('php://input'), true);
    require_csrf(is_array($body) && is_string($body['csrf'] ?? null) ? $body['csrf'] : '');
    require_once __DIR__ . '/../api/visitlib.php';
    header('Cache-Control: no-store');
    try {
        $db = db();
        visit_ensure_tables($db);
        if ($action === 'visitors_reset') {
            $db->exec("DELETE FROM visit_stats");
            $db->exec("DELETE FROM visit_regions");
            $db->exec("DELETE FROM visit_seen");
            $db->exec("DELETE FROM visit_salt");
            json_out(['ok' => true]);
        }
        visit_purge_old($db); // yesterday's key and hashes, if no visit has come in today yet
        $today = visit_today();
        $ranges = [
            'd30' => gmdate('Y-m-d', strtotime($today . ' -29 days')),
            'm12' => gmdate('Y-m-d', strtotime($today . ' -12 months +1 day')),
            'all' => '1000-01-01',
        ];
        $names = require __DIR__ . '/../api/countrynames.php';
        $out = ['ok' => true, 'today' => $today, 'since' => null, 'ranges' => [], 'names' => []];
        $out['since'] = $db->query("SELECT MIN(day) FROM visit_stats")->fetchColumn() ?: null;
        $st = $db->prepare("SELECT country, SUM(hits) AS n FROM visit_stats WHERE day >= ? GROUP BY country ORDER BY n DESC, country");
        foreach ($ranges as $k => $from) {
            $st->execute([$from]);
            $rows = []; $total = 0;
            foreach ($st->fetchAll() as $r) {
                $cc = (string)$r['country']; $n = (int)$r['n'];
                $rows[] = [$cc, $n]; $total += $n;
                if (!isset($out['names'][$cc])) $out['names'][$cc] = is_array($names) && isset($names[$cc]) ? $names[$cc] : $cc;
            }
            $out['ranges'][$k] = ['from' => $k === 'all' ? $out['since'] : $from, 'total' => $total, 'countries' => count($rows), 'rows' => $rows];
        }
        // Provinces / states (only visits whose region was found and agreed with the country).
        $rs = $db->prepare("SELECT country, region, SUM(hits) AS n FROM visit_regions WHERE day >= ? GROUP BY country, region ORDER BY n DESC, country, region");
        foreach ($ranges as $k => $from) {
            $rs->execute([$from]);
            $rr = []; $rt = 0;
            foreach ($rs->fetchAll() as $r) {
                $cc = (string)$r['country']; $n = (int)$r['n'];
                $rr[] = [$cc, (string)$r['region'], $n]; $rt += $n;
                if (!isset($out['names'][$cc])) $out['names'][$cc] = is_array($names) && isset($names[$cc]) ? $names[$cc] : $cc;
            }
            $out['ranges'][$k]['regions'] = count($rr);
            $out['ranges'][$k]['regionTotal'] = $rt;
            $out['ranges'][$k]['regionRows'] = $rr;
        }
        $out['geo'] = is_file(__DIR__ . '/../api/geolib.php') ? (function () { require_once __DIR__ . '/../api/geolib.php'; return geo_status(); })() : ['ok' => false, 'present' => false, 'missing' => true];
        json_out($out);
    } catch (Throwable $e) {
        http_response_code(500); json_out(['error' => 'Database error']);
    }
}

// ---- live citation metrics (AJAX, logged-in only) ----
// POST index.php?action=metrics_status with JSON {"csrf", "refresh": bool}
//   -> {"ok", "auto", "data", "fetched", "tried", "error"}: what api/metrics.php serves (see api/metricslib.php).
//   "refresh": true asks OpenAlex now (only in automatic mode), instead of waiting for the daily refresh.
if ($action === 'metrics_status' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!is_logged_in()) { http_response_code(401); json_out(['error' => 'Not logged in']); }
    $body = json_decode((string)file_get_contents('php://input'), true);
    require_csrf(is_array($body) && is_string($body['csrf'] ?? null) ? $body['csrf'] : '');
    header('Cache-Control: no-store');
    if (!is_file(__DIR__ . '/../api/metricslib.php')) json_out(['ok' => false, 'error' => 'api/metricslib.php is not on the server']);
    require_once __DIR__ . '/../api/metricslib.php';
    try { $auto = metrics_auto_on(db()); } catch (Throwable $e) { $auto = false; }
    $c = ($auto && ($body['refresh'] ?? false) === true) ? metrics_get(true) : metrics_read_cache();
    json_out(['ok' => true, 'auto' => $auto, 'data' => $c['data'], 'fetched' => $c['fetched'], 'tried' => $c['tried'], 'error' => $c['error']]);
}

// ---- IndexNow: tell Bing and other search engines which pages changed (AJAX, logged-in only) ----
// POST index.php?action=indexnow_status with JSON {"csrf"} -> {"ok", "keyOk", "key", "host", "total", "changed", "last", ...}
// POST index.php?action=indexnow_send with JSON {"csrf", "all": bool} -> the same, plus {"sent", "accepted", "message"}.
// The URL list is the live sitemap.xml (or the build's copy). See api/indexnowlib.php.
function indexnow_sitemap(): string
{
    if (seo_lib()) {
        try {
            $st = seo_status();
            $key = (string)($st['version'] ?? '');
            $x = $key !== '' ? seo_body($key, 'sitemap.xml') : null;
            if ($x === null) { $r = seo_hook(null); if (!empty($r['ok']) && !empty($r['version'])) $x = seo_body((string)$r['version'], 'sitemap.xml'); }
            if (is_string($x) && $x !== '') return $x;
        } catch (Throwable $e) {}
    }
    return (string)@file_get_contents(maint_root() . '/sitemap.xml');
}
if (($action === 'indexnow_status' || $action === 'indexnow_send') && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!is_logged_in()) { http_response_code(401); json_out(['error' => 'Not logged in']); }
    $body = json_decode((string)file_get_contents('php://input'), true);
    require_csrf(is_array($body) && is_string($body['csrf'] ?? null) ? $body['csrf'] : '');
    header('Cache-Control: no-store');
    if (!is_file(__DIR__ . '/../api/indexnowlib.php')) json_out(['ok' => false, 'error' => 'api/indexnowlib.php is not on the server. Upload the backend files again.']);
    require_once __DIR__ . '/../api/indexnowlib.php';
    @set_time_limit(40);
    [$urls, $host] = indexnow_parse_sitemap(indexnow_sitemap());
    $state = indexnow_state();
    $keyOk = indexnow_keyfile_ok(maint_root());
    $out = ['ok' => true, 'key' => indexnow_key(), 'keyOk' => $keyOk, 'host' => $host, 'total' => count($urls),
        'maintenance' => maint_flag_on(), 'last' => $state['last'] ?? null, 'cooldown' => INDEXNOW_COOLDOWN];
    $changed = indexnow_changed($urls, $state);
    if ($action === 'indexnow_send') {
        $all = ($body['all'] ?? false) === true;
        $list = array_slice($all ? array_keys($urls) : $changed, 0, INDEXNOW_MAX_URLS);
        // The pause applies after an accepted send (or a "slow down"), not after a failed attempt.
        $L = $state['last'] ?? null;
        $wait = (is_array($L) && (!empty($L['accepted']) || (int)($L['code'] ?? 0) === 429)) ? INDEXNOW_COOLDOWN - (time() - (int)($L['at'] ?? 0)) : 0;
        if (!$urls || $host === '') json_out(['ok' => false, 'error' => 'Could not read the list of pages (sitemap.xml).']);
        if (!$keyOk) json_out(['ok' => false, 'error' => 'The key file ' . indexnow_key() . '.txt is not in your web root. Upload the website files (2-site.zip) again.']);
        if ($out['maintenance']) json_out(['ok' => false, 'error' => 'Maintenance mode is on, so search engines would only see the "back soon" page. Turn it off first.']);
        if ($wait > 0) json_out(['ok' => false, 'error' => 'You sent a list a moment ago. Please wait ' . max(1, (int)ceil($wait / 60)) . ' more minute(s).']);
        if (!$list) { $out['changed'] = 0; $out['message'] = 'No pages changed since the last send, so nothing was sent.'; $out['sent'] = 0; json_out($out); }
        [$code, $err] = indexnow_post($host, $list);
        [$accepted, $msg] = indexnow_explain($code, $err);
        if ($accepted) foreach ($list as $u) $state['sent'][$u] = $urls[$u];
        // Forget pages that are no longer in the sitemap.
        $state['sent'] = array_intersect_key($state['sent'], $urls);
        $state['last'] = ['at' => time(), 'count' => count($list), 'all' => $all, 'code' => $code, 'accepted' => $accepted, 'message' => $msg];
        if (!indexnow_state_write($state)) $msg .= ' (The admin could not save this send, so it may offer the same pages again.)';
        $changed = indexnow_changed($urls, $state);
        $out = array_merge($out, ['last' => $state['last'], 'sent' => count($list), 'accepted' => $accepted, 'message' => $msg]);
    }
    $out['changed'] = count($changed);
    $out['changedList'] = array_slice($changed, 0, 50);
    json_out($out);
}

// ---- Region data: download the free DB-IP Lite file onto this server (AJAX, logged-in only) ----
// POST index.php?action=geo_update with JSON {"csrf"} -> {"ok", "error", "month", "geo": status}.
if ($action === 'geo_update' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!is_logged_in()) { http_response_code(401); json_out(['error' => 'Not logged in']); }
    $body = json_decode((string)file_get_contents('php://input'), true);
    require_csrf(is_array($body) && is_string($body['csrf'] ?? null) ? $body['csrf'] : '');
    header('Cache-Control: no-store');
    if (!is_file(__DIR__ . '/../api/geolib.php')) json_out(['ok' => false, 'error' => 'api/geolib.php is not on the server. Upload the backend files again.']);
    require_once __DIR__ . '/../api/geolib.php';
    session_write_close(); // the download takes a while; do not block other admin requests
    $cfg = config();
    $r = geo_update(is_string($cfg['geo_url'] ?? null) && $cfg['geo_url'] !== '' ? $cfg['geo_url'] : null); // geo_url: tests only
    json_out($r + ['geo' => geo_status()]);
}

// ---- Files: list, and delete, the files in /uploads (AJAX, logged-in only) ----
// POST index.php?action=files_list with JSON {"csrf"} -> {"ok", "uploads": [...], "site": [...]}: every file
//   in /uploads (name, url, size, time, used: [section, ...]), and the PDF/PPTX files that came with the
//   website upload (/papers, /slides), which the admin only lists (the next website upload replaces them).
// POST index.php?action=files_delete with JSON {"csrf", "name", "force": bool} -> {"ok"} or, when the file
//   is still linked and force is not true, {"ok": false, "used": [...]}.
// Replacing a file's content (same link) is admin/upload.php with "replace".
function files_dir(): string { return dirname(__DIR__) . '/uploads'; }
// A file inside /uploads, optionally in up to three folders: "slides/poster-ab12.pdf".
function files_name_ok(string $n): bool { return (bool)preg_match('#^([a-z0-9][a-z0-9-]{0,39}/){0,3}[A-Za-z0-9][A-Za-z0-9._-]{0,180}$#D', $n) && strpos($n, '..') === false; }
function files_folder_ok(string $f): bool { return (bool)preg_match('#^[a-z0-9][a-z0-9-]{0,39}(/[a-z0-9][a-z0-9-]{0,39}){0,2}$#D', $f); }
/** Content sections whose saved text links to $url (with or without the site's address in front). */
function files_used_map(): array
{
    $rows = [];
    try { foreach (db()->query("SELECT section, data FROM content") as $r) $rows[(string)$r['section']] = (string)$r['data']; } catch (Throwable $e) {}
    return $rows;
}
function files_used_in(array $rows, string $url): array
{
    $out = [];
    // The link as typed, its percent-encoded form (a name with spaces or quotes), each also as JSON writes it.
    $forms = array_values(array_unique([$url, files_url_encode($url)]));
    foreach ($forms as $f) $forms[] = str_replace('/', '\\/', $f);
    foreach ($rows as $sec => $data) {
        if ($sec !== '' && $sec[0] === '_') continue; // private rows (backups of the homepage, maintenance, ...)
        foreach ($forms as $f) { if (strpos($data, $f) !== false) { $out[] = $sec; break; } }
    }
    return $out;
}
/** "/uploads/My Poster.pdf" -> "/uploads/My%20Poster.pdf" (each part of the path encoded on its own). */
function files_url_encode(string $url): string { return implode('/', array_map('rawurlencode', explode('/', $url))); }
/**
 * A file inside /uploads named by its path there, also when the name was not made by this admin (spaces,
 * capitals, other characters; for example uploaded with cPanel's File Manager): no hidden parts (".htaccess"),
 * no "..", and the real path must stay inside /uploads. Symbolic links are refused.
 */
function files_rel_ok(string $root, string $rel): bool
{
    if ($rel === '' || strlen($rel) > 500 || preg_match('/[\x00-\x1f\x7f\\\\]/', $rel)) return false;
    foreach (explode('/', $rel) as $part) { if ($part === '' || $part[0] === '.') return false; }
    $base = realpath($root);
    $path = $root . '/' . $rel;
    if ($base === false || is_link($path)) return false;
    $real = realpath($path);
    return $real !== false && strpos($real, $base . '/') === 0 && is_file($real);
}
if (in_array($action, ['files_list', 'files_delete', 'files_mkdir', 'files_rmdir'], true) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!is_logged_in()) { http_response_code(401); json_out(['error' => 'Not logged in']); }
    $body = json_decode((string)file_get_contents('php://input'), true);
    require_csrf(is_array($body) && is_string($body['csrf'] ?? null) ? $body['csrf'] : '');
    header('Cache-Control: no-store');
    $dir = files_dir();
    $rows = files_used_map();
    if ($action === 'files_mkdir' || $action === 'files_rmdir') {
        $folder = is_string($body['folder'] ?? null) ? trim(strtolower($body['folder']), '/') : '';
        if (!files_folder_ok($folder)) json_out(['ok' => false, 'error' => 'Use lowercase letters, digits and hyphens (for example "poster-workshop"), up to three folders deep.']);
        $path = $dir . '/' . $folder;
        if ($action === 'files_mkdir') {
            if (!is_dir($path) && !@mkdir($path, 0755, true)) json_out(['ok' => false, 'error' => 'The server could not create the folder.']);
            json_out(['ok' => true, 'folder' => $folder]);
        }
        if (!is_dir($path)) json_out(['ok' => false, 'error' => 'That folder does not exist.']);
        if (count(array_diff(scandir($path) ?: [], ['.', '..'])) > 0) json_out(['ok' => false, 'error' => 'The folder is not empty. Delete or move its files first.']);
        if (!@rmdir($path)) json_out(['ok' => false, 'error' => 'The server could not delete the folder.']);
        json_out(['ok' => true]);
    }
    if ($action === 'files_delete') {
        $name = is_string($body['name'] ?? null) ? $body['name'] : '';
        if (!files_rel_ok($dir, $name)) json_out(['ok' => false, 'error' => 'That file is not in /uploads.']);
        $used = files_used_in($rows, '/uploads/' . $name);
        if ($used && ($body['force'] ?? false) !== true) json_out(['ok' => false, 'used' => $used, 'error' => 'This file is still linked from your site.']);
        if (!@unlink($dir . '/' . $name)) json_out(['ok' => false, 'error' => 'The server could not delete the file (check the folder permissions in cPanel).']);
        json_out(['ok' => true]);
    }
    $list = function (string $base, string $urlBase, bool $recurse, ?string $only, bool $skipDotDirs = false) use ($rows): array {
        $out = [];
        if (!is_dir($base)) return $out;
        $it = $recurse ? new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS)) : new FilesystemIterator($base, FilesystemIterator::SKIP_DOTS);
        foreach ($it as $f) {
            if (!$f->isFile()) continue;
            $n = $f->getFilename();
            if ($n === '' || $n[0] === '.') continue;
            $ext = strtolower((string)pathinfo($n, PATHINFO_EXTENSION));
            if ($only !== null && !preg_match($only, $ext)) continue;
            $rel = ltrim(str_replace('\\', '/', substr($f->getPathname(), strlen($base))), '/');
            if ($skipDotDirs && (strpos('/' . $rel, '/.') !== false)) continue; // e.g. half-finished replace files
            $url = $urlBase . '/' . $rel;
            // The link the page copies is percent-encoded, so a name with spaces or brackets still works in [text](link).
            $out[] = ['name' => $rel, 'url' => files_url_encode($url), 'ext' => $ext, 'size' => (int)$f->getSize(), 'time' => (int)$f->getMTime(), 'used' => files_used_in($rows, $url)];
        }
        usort($out, fn($a, $b) => $b['time'] <=> $a['time']);
        return $out;
    };
    $root = maint_root();
    $site = array_merge($list($root . '/slides', '/slides', true, '/^(pdf|pptx)$/'), $list($root . '/papers', '/papers', true, '/^(pdf|pptx)$/'));
    $folders = [];
    if (is_dir($dir)) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
        $it->setMaxDepth(2);
        foreach ($it as $f) if ($f->isDir()) { $rel = ltrim(str_replace('\\', '/', substr($f->getPathname(), strlen($dir))), '/'); if (files_folder_ok($rel)) $folders[] = $rel; }
        sort($folders);
    }
    json_out(['ok' => true, 'uploads' => $list($dir, '/uploads', true, null, true), 'folders' => $folders, 'site' => $site,
        'maxUpload' => ini_get('upload_max_filesize'), 'maxPost' => ini_get('post_max_size')]);
}

// ---- maintenance mode on/off (AJAX, logged-in only) ----
// POST index.php?action=maintenance with JSON {"csrf", "on": bool, "message": str, "until": str}.
// Writes maintenance.html, then creates/deletes the .maintenance flag, then records the state in settings.maintenance.
if ($action === 'maintenance' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!is_logged_in()) { http_response_code(401); json_out(['error' => 'Not logged in']); }
    $body = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($body)) $body = [];
    require_csrf(is_string($body['csrf'] ?? null) ? $body['csrf'] : '');
    $on      = ($body['on'] ?? false) === true;
    $message = is_string($body['message'] ?? null) ? trim($body['message']) : '';
    $until   = is_string($body['until'] ?? null) ? trim($body['until']) : '';
    $mtitle  = is_string($body['title'] ?? null) ? trim((string)preg_replace('/\s+/u', ' ', $body['title'])) : '';
    $message = preg_replace('/\s+/u', ' ', $message) ?? '';
    $until   = preg_replace('/\s+/u', ' ', $until) ?? '';
    $len = fn(string $x): int => function_exists('mb_strlen') ? mb_strlen($x, 'UTF-8') : strlen($x);
    if ($len($message) > 500) { http_response_code(400); json_out(['error' => 'Message is too long (max 500 characters)']); }
    if ($len($until) > 80)    { http_response_code(400); json_out(['error' => 'Expected-back text is too long (max 80 characters)']); }
    if ($len($mtitle) > 80)   { http_response_code(400); json_out(['error' => 'The page title is too long (max 80 characters)']); }

    $root = maint_root();
    if (!is_writable($root)) { http_response_code(500); json_out(['error' => 'The web root is not writable, so the switch cannot be changed. Check folder permissions.']); }
    // Off: the page gets the plain default text. It is also shown during a database outage, where an old
    // "Expected back" time would be wrong. The owner's text stays in settings.maintenance for next time.
    if (!maint_write_page($on ? $message : '', $on ? $until : '')) { http_response_code(500); json_out(['error' => 'Could not write maintenance.html']); }
    $flag = $root . '/.maintenance';
    if ($on) {
        // New token for every ON switch; this response re-issues the owner's cookie (maint_set_cookie
        // below sees the changed value) and maint_sync_ok_file removes the old marker.
        if (!maint_flag_on()) maint_rotate_token();
        maint_sync_ok_file(true); // before the flag, so the owner is never locked out
        if (@file_put_contents($flag, 'on since ' . gmdate('c') . "\n") === false) { http_response_code(500); json_out(['error' => 'Could not create the .maintenance flag file']); }
    } elseif (is_file($flag) && !@unlink($flag)) {
        http_response_code(500); json_out(['error' => 'Could not delete the .maintenance flag file']);
    } else {
        maint_sync_ok_file(false);
    }

    $state = ['on' => $on, 'message' => $message, 'until' => $until, 'changed' => gmdate('c')];
    if ($mtitle !== '') $state['title'] = $mtitle;
    try {
        // Merge into the stored settings so no other setting is touched.
        $st = db()->prepare("SELECT data FROM content WHERE section = 'settings' LIMIT 1");
        $st->execute();
        $row = $st->fetch();
        $settings = $row ? json_decode((string)$row['data']) : null;
        if (!is_object($settings)) $settings = new stdClass();
        $settings->maintenance = (object)$state;
        $sj = json_encode($settings, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($sj === false) throw new RuntimeException('encode');
        db()->prepare("INSERT INTO content (section,data) VALUES ('settings',?) ON DUPLICATE KEY UPDATE data=VALUES(data)")
            ->execute([$sj]);
    } catch (Throwable $e) {
        http_response_code(500);
        json_out(['error' => 'The switch was changed (' . ($on ? 'ON' : 'OFF') . '), but saving its state in the database failed.', 'flag' => is_file($flag)]);
    }
    maint_set_cookie();
    seo_hook('settings');
    json_out(['ok' => true, 'state' => $state, 'flag' => is_file($flag)]);
}

// ---- change password (AJAX, logged-in only) ----
if ($action === 'changepw' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!is_logged_in()) { http_response_code(401); json_out(['error' => 'Not logged in']); }
    $body = json_decode(file_get_contents('php://input'), true);
    require_csrf($body['csrf'] ?? '');
    $cur = (string)($body['current'] ?? '');
    $new = (string)($body['new'] ?? '');
    if (strlen($new) < 10) { http_response_code(400); json_out(['error' => 'New password must be at least 10 characters']); }
    try {
        $stmt = db()->prepare("SELECT * FROM admin_users WHERE username = ? LIMIT 1");
        $stmt->execute([$_SESSION['admin']]);
        $row = $stmt->fetch();
        if (!$row || !password_verify($cur, $row['password_hash'])) {
            http_response_code(403); json_out(['error' => 'Current password is incorrect']);
        }
        $hash = password_hash($new, PASSWORD_DEFAULT);
        db()->prepare("UPDATE admin_users SET password_hash = ? WHERE id = ?")->execute([$hash, $row['id']]);
        // Every other session signed in with the old password ends at its next request (see "session
        // limits" above); this one continues under a new session id.
        session_regenerate_id(true);
        $_SESSION['pw_mark'] = admin_pw_mark($hash);
        json_out(['ok' => true]);
    } catch (Throwable $e) {
        http_response_code(500); json_out(['error' => 'Database error']);
    }
}

// ================= LOGIN PAGE =================
if (!is_logged_in()) {
    $err = $_SESSION['login_error'] ?? '';
    unset($_SESSION['login_error']);
    // Fresh CAPTCHA for this login attempt.
    $ca = random_int(1, 9); $cb = random_int(1, 9);
    $_SESSION['captcha'] = (string)($ca + $cb);
    $_SESSION['captcha_q'] = "$ca + $cb = ?";
    $hasGD = function_exists('imagecreatetruecolor');
    ?><!doctype html><html lang="en"><head><meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">
    <title>Admin Login</title>
    <style>body{font-family:system-ui,sans-serif;background:#0c0d16;color:#e8e8ef;display:flex;min-height:100vh;align-items:center;justify-content:center;margin:0}
    form{background:#181a22;border:1px solid #2d324b;padding:32px;border-radius:12px;width:320px}
    h1{font-size:20px;margin:0 0 20px}input{width:100%;box-sizing:border-box;padding:10px;margin-bottom:12px;background:#0c0d16;border:1px solid #2d324b;border-radius:8px;color:#fff}
    button{width:100%;padding:11px;background:linear-gradient(90deg,#35c7ff,#ff4081);border:0;border-radius:8px;color:#fff;font-weight:600;cursor:pointer}
    .err{color:#ff6b6b;font-size:13px;margin-bottom:12px}
    label{display:block;font-size:12px;color:#a2a5b9;margin:0 0 6px}
    .cap{display:flex;align-items:center;gap:10px;margin-bottom:12px}
    .cap img{border:1px solid #2d324b;border-radius:6px}
    .cap .q{font-size:15px;font-weight:600}
    .cap input{margin-bottom:0}</style></head><body>
    <form method="post" action="index.php?action=login">
      <h1>Content Admin</h1>
      <?php if ($err): ?><div class="err"><?= htmlspecialchars($err) ?></div><?php endif; ?>
      <input type="hidden" name="csrf" value="<?= csrf() ?>">
      <input name="username" placeholder="Username" autocomplete="username" required autofocus>
      <input name="password" type="password" placeholder="Password" autocomplete="current-password" required>
      <label>Verification</label>
      <div class="cap">
        <?php if ($hasGD): ?>
          <img src="captcha.php?<?= time() ?>" width="150" height="46" alt="verification question">
        <?php else: ?>
          <span class="q"><?= "$ca + $cb = ?" ?></span>
        <?php endif; ?>
        <input name="captcha" inputmode="numeric" autocomplete="off" placeholder="Answer" required>
      </div>
      <button type="submit">Log in</button>
    </form></body></html><?php
    exit;
}

// ================= EDITOR =================
$content = [];
try {
    foreach (db()->query("SELECT section, data FROM content")->fetchAll() as $r) {
        $content[$r['section']] = json_decode($r['data'], true);
    }
} catch (Throwable $e) { $content = []; }
unset($content[MAINT_PRIVATE_ROW]);
maint_set_cookie(); // (re)issue the bypass cookie for the signed-in owner before any output
if (maint_flag_on()) maint_sync_ok_file(true); // keep the marker for the current token
$maintState = [
    'flag'     => maint_flag_on(),
    'writable' => is_writable(maint_root()),
    'page'     => is_file(maint_root() . '/maintenance.html'),
];

// Content migrations shipped with the backend (admin/migrations/*.json, not web-served).
// Applied from the Maintenance panel; decoded as objects so {} stays {}.
$migrations = [];
// Natural order, so round 10 and 11 come after round 9 (not after round 1).
$migFiles = glob(__DIR__ . '/migrations/*.json') ?: [];
usort($migFiles, fn($a, $b) => strnatcmp(basename($a), basename($b)));
foreach ($migFiles as $mf) {
    $m = json_decode((string)file_get_contents($mf));
    if (is_object($m) && isset($m->operations) && is_array($m->operations)) {
        $migrations[] = ['file' => basename($mf), 'data' => $m];
    }
}
$migrationsJson = json_encode($migrations, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
if ($migrationsJson === false) $migrationsJson = '[]';

// field schemas: which keys each section's items have, and which are long text / images
$schemas = [
    'publications' => [
        'title'=>'text','authors'=>'text','venue'=>'text','year'=>'text','pages'=>'text','award'=>'text','doi'=>'text','video'=>'video','description'=>'area','preprint'=>'pdf','bibtex'=>'area',
        // 2026-11 fields (optional): paper pages, search/LLM indexes and the publication list use them
        'slug'=>'text','type'=>'select','venue_short'=>'text','arxiv'=>'text','authors_full'=>'lines','abstract'=>'area','problem'=>'area',
        'relevant_to'=>'lines','keywords'=>'lines','pdf'=>'pdf','code_url'=>'text','tool_url'=>'text','artifact_url'=>'text','dataset_url'=>'text',
        // round 2: homepage "Featured publications" + companion entries (e.g. a poster shown under its paper)
        'selected'=>'bool','companion_of'=>'text',
        // round 13: 'accepted' until the proceedings are out; the date the entry last changed (sitemap)
        'status'=>'select','updated'=>'text',
        // citation details: the paper page's citation tags (Highwire), venue line and JSON-LD use them
        'venue_full'=>'text','track'=>'text','publisher'=>'text','volume'=>'text','issue'=>'text',
        'first_page'=>'text','last_page'=>'text','published_date'=>'text','issn'=>'text',
        // round 3: talk slides + video (shown only when set), research-area tags, co-first authors, thesis handle
        'slides_url'=>'slides','tags'=>'tags','ml_topics'=>'mltags','equal_contribution'=>'csv','handle'=>'text','tool_name'=>'text','seo_title'=>'text',
        // thesis details (paper page, citation tags, JSON-LD)
        'institution'=>'text','dissertation_name'=>'text','in_support_of'=>'text','degree'=>'text',
        // round 3 (§22-23): your role, venue ranking, keyword override
        'my_role'=>'text','venue_rank'=>'text','display_keywords'=>'csv',
    ],
    'highlights'   => ['title'=>'text','year'=>'text','date'=>'text','kind'=>'select','organization'=>'text','description'=>'area','link'=>'text','paper_slug'=>'text','image'=>'image','pinned'=>'bool'],
    'news'         => ['date'=>'text','icon'=>'text','title'=>'text','description'=>'area','url'=>'url','paper_slug'=>'text','links'=>'inlinks','tag'=>'select','pinned'=>'bool'],
    'media'        => ['outlet'=>'text','date'=>'text','title'=>'text','url'=>'url'],
    'gallery'      => ['image'=>'image','title'=>'text','description'=>'area','altText'=>'text','caption'=>'area','featuresOwner'=>'tri','date'=>'text','creditText'=>'text'],
    'leadership'   => ['period'=>'text','date'=>'text','role'=>'text','organization'=>'text','place'=>'text','link'=>'text','description'=>'area','highlights'=>'lines','home_outcomes'=>'text','order'=>'text','id'=>'text','aboutOnly'=>'bool','pinned'=>'bool'],
    'service'      => ['period'=>'text','date'=>'text','role'=>'text','description'=>'area','details'=>'area','venue'=>'text','venues'=>'text','category'=>'select','under'=>'text','link'=>'text','order'=>'text','pinned'=>'bool'],
    'references'   => ['name'=>'text','title'=>'text','image'=>'image','text'=>'area'],
    'blog'         => ['title'=>'text','slug'=>'text','date'=>'text','tags'=>'text','summary'=>'area','cover'=>'image','coverAlt'=>'text','coverWidth'=>'text','coverHeight'=>'text','coverSrcset'=>'text','body'=>'area','draft'=>'bool'],
    'faq'          => ['q'=>'text','a'=>'area'], // q = question, a = answer (same keys as src/content/faq.json)
];
// Server upload limits (cPanel > MultiPHP INI Editor), shown next to the upload buttons.
$uploadLimits = ['upload_max_filesize' => (string)ini_get('upload_max_filesize'), 'post_max_size' => (string)ini_get('post_max_size')];
?><!doctype html><html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">
<title>Content Admin · palashroy.me</title>
<style>
:root{color-scheme:dark;--bg:#0d0f17;--panel:#151824;--panel2:#1a1e2c;--line:#272c40;--line2:#323852;--text:#eceef5;--muted:#a9adc2;--faint:#7a7f98;--accent:#7ec8e3;--accent2:#35c7ff;--ok:#8fe3a0;--warn:#e0b867;--bad:#ff8a8a}
*{box-sizing:border-box}
html{-webkit-text-size-adjust:100%}
body{font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;background:var(--bg);color:var(--text);margin:0;font-size:15px;line-height:1.5}
a{color:var(--accent)}
.shell{display:flex;min-height:100vh}
/* Sidebar */
.sidebar{width:272px;flex-shrink:0;background:#11131d;border-right:1px solid var(--line);display:flex;flex-direction:column;position:sticky;top:0;height:100vh}
.brand{padding:16px 18px;font-weight:700;font-size:16px;color:var(--accent);border-bottom:1px solid var(--line);display:flex;align-items:center;justify-content:space-between;gap:8px}
.brand small{display:block;color:var(--faint);font-weight:400;font-size:12px;margin-top:2px}
.brand .closeside{display:none;background:transparent;border:1px solid var(--line2);padding:4px 10px}
.side-scroll{flex:1;overflow-y:auto;padding:10px 0 24px}
.navfind{padding:4px 14px 8px}
.navfind input{font-size:14px;padding:8px 10px}
#navfind-res:empty{display:none}
#navfind-res{margin:0 14px 8px;background:var(--panel);border:1px solid var(--line2);border-radius:8px;overflow:hidden}
.grp{padding:12px 18px 4px;font-size:12px;letter-spacing:.04em;color:#8a8fa8;font-weight:600}
.navlink{display:block;padding:6px 16px 6px 15px;color:#cdd0de;text-decoration:none;font-size:14px;cursor:pointer;border-left:3px solid transparent;line-height:1.35}
.navlink:hover{background:#191c29;color:#fff}
.navlink:focus-visible{outline:2px solid var(--accent2);outline-offset:-2px}
.navlink.active{background:#1c2133;border-left-color:var(--accent2);color:#fff;font-weight:600}
.navlink.open-parent{color:#fff}
.navlink.sub{padding-left:34px;font-size:13px;color:#b5b9cb}
.navlink.sub.active{color:#fff}
.navlink.sub.collapsed{display:none}
.navfold{margin-top:6px}
.navfold>summary{cursor:pointer;list-style:none}
.navfold>summary::-webkit-details-marker{display:none}
.navfold>summary::before{content:'▸ ';color:var(--faint)}
.navfold[open]>summary::before{content:'▾ '}
/* Main */
main{flex:1;min-width:0}
.topbar{position:sticky;top:0;z-index:5;background:rgba(13,15,23,.96);border-bottom:1px solid var(--line);padding:12px 28px;display:flex;align-items:center;gap:14px;flex-wrap:wrap}
.topbar h1{font-size:18px;margin:0;font-weight:650}
.topbar .hint{color:var(--faint);font-size:13px}
.topbar .tright{margin-left:auto;display:flex;align-items:center;gap:12px;flex-wrap:wrap;font-size:13px}
.topbar .who{color:var(--faint)}
.topbar .viewsite,.topbar .logout{display:inline-block;padding:6px 12px;border:1px solid var(--line2);border-radius:8px;color:var(--text);text-decoration:none;background:var(--panel)}
.topbar .viewsite:hover{border-color:var(--accent2)}
.topbar .logout:hover{border-color:#ff6b6b;color:#ff6b6b}
.wrap{max-width:880px;margin:0 auto;padding:26px 28px 110px}
.menu-btn{display:none;background:var(--panel);border:1px solid var(--line2);color:#fff;padding:7px 12px;border-radius:8px;cursor:pointer;font-size:15px}
.scrim{display:none}
/* Page header */
#app>h2{font-size:24px;margin:0 0 6px;font-weight:700;letter-spacing:-.01em}
.pagehead{margin:0 0 18px}
.pagehead .what{font-size:15.5px;color:#d6d9e6;margin:0 0 4px}
.pagehead .where{font-size:14px;color:var(--muted);margin:0 0 6px}
.pagehead .viewlink{font-size:14px;text-decoration:none}
.pagehead .viewlink:hover{text-decoration:underline}
details.howto{margin:0 0 18px;background:transparent;border:1px solid var(--line);border-radius:10px;padding:8px 14px;color:var(--muted);font-size:14px}
details.howto>summary{cursor:pointer;color:var(--accent);font-weight:600}
details.howto[open]>summary{margin-bottom:6px}
.headbox{background:var(--panel);border:1px solid var(--line2);border-radius:10px;padding:10px 16px;margin:0 0 18px}
.headbox>summary{cursor:pointer;color:#d6d9e6;font-size:14.5px}
.headbox>summary .chg{color:var(--accent);margin-left:6px}
.headbox[open]>summary{margin-bottom:6px}
.setcard{background:var(--panel);border:1px solid var(--line2);border-radius:10px;padding:14px 16px;margin:0 0 16px}
.setcard h3{margin:0 0 6px;font-size:15px;color:var(--accent)}
.ticks label{display:flex;align-items:center;gap:8px;font-size:14px;color:var(--text);margin:6px 0}
.ticks input{width:auto}
.otherline{margin-top:22px;color:var(--faint);font-size:13.5px}
/* Cards + fields */
.item{background:var(--panel);border:1px solid var(--line2);border-radius:10px;padding:16px 18px;margin-bottom:14px}
h2{font-size:17px;margin:0 0 6px}
h3{font-size:15px}
.lead{color:var(--muted);font-size:14px;margin:0 0 16px}
label{display:block;font-size:13.5px;color:#c3c6d6;margin:12px 0 5px}
label .hint,.hint{display:block;color:var(--faint);font-size:12.5px;font-weight:400;margin-top:2px}
input,textarea,select{width:100%;padding:9px 10px;background:#0b0d14;border:1px solid var(--line2);border-radius:7px;color:#fff;font-family:inherit;font-size:14.5px}
input:focus,textarea:focus,select:focus{outline:2px solid #2b7fa3;outline-offset:0;border-color:#2b7fa3}
textarea{min-height:74px;resize:vertical;line-height:1.45}
.row{display:flex;gap:6px;margin-bottom:8px}
.item-head{display:flex;justify-content:space-between;align-items:center;margin-bottom:4px;gap:8px}
.item-head b{font-size:14px;color:var(--accent);font-weight:600;min-width:0;overflow-wrap:anywhere}
.item.coll>.item-head{cursor:pointer}
.item.coll>.item-head b::before{content:'▾ ';color:var(--faint)}
.item.coll.closed>.item-head b::before{content:'▸ '}
.item.closed>:not(.item-head){display:none!important}
.item.closed{padding-top:12px;padding-bottom:12px}
.item.closed>.item-head{margin-bottom:0}
.acts{display:flex;gap:6px;flex-shrink:0;align-items:center}
.mv{background:#2a2f45;padding:4px 10px;font-size:15px;line-height:1}
.xpbar{display:flex;gap:10px;margin:12px 0 6px}
.xplimits{display:flex;flex-wrap:wrap;gap:10px 18px;margin:6px 0 4px}.xplimits label{display:flex;align-items:center;gap:8px;text-transform:none;font-size:14px;color:#e8e8ef}
.grip{background:transparent;border:1px solid transparent;color:#8a8fa8;cursor:grab;padding:2px 6px;margin-right:6px;font-size:16px;line-height:1;touch-action:none;border-radius:6px}
.grip:hover,.grip:focus-visible{color:#e8e8ef;border-color:#3a4060;background:#22263a}
.dragging{opacity:.85;outline:2px dashed #7ec8e3;outline-offset:2px;position:relative;z-index:5;box-shadow:0 6px 20px rgba(0,0,0,.45)}
body.is-dragging,body.is-dragging *{cursor:grabbing!important;user-select:none!important}
button{background:#2a2f45;border:0;color:#fff;padding:8px 14px;border-radius:8px;cursor:pointer;font-size:14px;font-family:inherit}
button:hover{background:#343a55}
button:focus-visible{outline:2px solid var(--accent2);outline-offset:2px}
button.primary{background:linear-gradient(90deg,#35c7ff,#ff4081);font-weight:650;padding:10px 18px}
button.primary.dirty::after{content:' \2022'}
button.del{background:#3a1420;color:#ff8a8a}
button.up{background:#1c2b3a;color:var(--accent);white-space:nowrap}
.bar{display:flex;gap:10px;margin:20px 0 6px;position:sticky;bottom:0;background:var(--bg);padding:12px 0;border-top:1px solid var(--line);flex-wrap:wrap;z-index:3}
.toast{position:fixed;bottom:20px;left:50%;transform:translateX(-50%);background:var(--panel2);border:1px solid var(--line2);padding:10px 18px;border-radius:8px;opacity:0;transition:.3s;z-index:50;pointer-events:none;max-width:92vw}
.toast.show{opacity:1}
img.thumb{max-height:70px;border-radius:6px;margin-top:8px;display:block;border:1px solid var(--line2)}
.uprow{display:flex;gap:6px;flex-wrap:wrap}
.uprow input[data-k],.uprow input[data-df]{flex:1;min-width:180px}
small{color:var(--faint);display:block;margin-top:6px;font-size:12.5px}
code{background:#0b0d14;border:1px solid var(--line2);border-radius:4px;padding:1px 5px;font-size:12.5px;color:#8fd0ec}
.imgfield{margin-top:2px}
details.more,details.notused,details.tip{margin:14px 0 4px;border:1px dashed var(--line2);border-radius:8px;padding:6px 12px}
details.more>summary,details.notused>summary,details.tip>summary{cursor:pointer;color:var(--muted);font-size:13.5px}
details.notused>summary{color:var(--faint)}
details.tip{margin:0 0 16px;font-size:13.5px;color:var(--muted)}
.fgroup{margin-top:14px}
.fgroup>h4{margin:14px 0 0;font-size:13px;color:var(--faint);text-transform:uppercase;letter-spacing:.05em;font-weight:600}
.fgroup:first-child>h4{margin-top:4px}
.chip{display:inline-block;font-size:12px;border:1px solid var(--line2);border-radius:999px;padding:1px 9px;color:var(--muted);margin-left:6px;font-weight:500;vertical-align:1px}
.chip.on{border-color:#2b7fa3;color:var(--accent)}
.chip.warn{border-color:#6b5a2b;color:var(--warn)}
.chip.bad{border-color:#7a2b36;color:var(--bad)}
.offview{display:none!important}
.filtered{display:none!important}
.flash{animation:flash 1.2s ease-out}
@keyframes flash{0%{box-shadow:0 0 0 3px rgba(53,199,255,.8)}100%{box-shadow:0 0 0 0 rgba(53,199,255,0)}}
.listbar{display:flex;gap:8px;align-items:center;margin:0 0 12px;flex-wrap:wrap}
.listbar input{flex:1;min-width:180px}
.movenote{color:var(--warn);font-size:12.5px;margin-top:4px}
.ro{color:var(--muted);font-size:14px;margin:12px 0}
.linkbtn{background:none;border:0;padding:0;color:var(--accent);cursor:pointer;font-size:inherit;text-decoration:underline}
.linkbtn:hover{background:none;color:#fff}
.hgroup{margin:26px 0 10px;font-size:13px;color:var(--faint);text-transform:uppercase;letter-spacing:.06em}
/* Start page */
.chips{display:flex;flex-wrap:wrap;gap:8px;margin:4px 0 22px}
.chips .st{background:var(--panel);border:1px solid var(--line2);border-radius:999px;padding:5px 14px;font-size:13.5px;color:#d6d9e6}
.chips .st.on{border-color:#2d5a3a;color:var(--ok)}
.chips .st.bad{border-color:#7a2b36;color:var(--bad)}
.sec-title{font-size:16px;margin:28px 0 10px;color:#d6d9e6}
.tasks{display:grid;grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:10px}
button.task{display:block;text-align:left;background:var(--panel);border:1px solid var(--line2);border-radius:10px;padding:14px 16px;font-size:15px;font-weight:600;color:#fff}
button.task:hover{border-color:var(--accent2);background:var(--panel2)}
button.task span{display:block;font-weight:400;font-size:13px;color:var(--muted);margin-top:3px}
.bigfind{font-size:16px;padding:12px 14px}
.findres{margin-top:8px;background:var(--panel);border:1px solid var(--line2);border-radius:10px;overflow:hidden}
.findres:empty{display:none}
.findres button{display:block;width:100%;text-align:left;background:transparent;border-radius:0;border-bottom:1px solid var(--line);padding:9px 14px;font-size:14px}
.findres button:last-child{border-bottom:0}
.findres button:hover{background:#1f2436}
.findres button small{display:inline;margin:0 0 0 6px}
.findres .none{padding:9px 14px;color:var(--faint);font-size:13.5px}
.outline{display:flex;flex-direction:column;gap:6px}
.outline button{display:flex;justify-content:space-between;align-items:center;gap:10px;text-align:left;background:var(--panel);border:1px solid var(--line2);border-radius:8px;padding:10px 14px;font-size:14.5px}
.outline button:hover{border-color:var(--accent2)}
.outline button small{margin:0;font-size:13px;color:var(--muted);text-align:right}
.plist{list-style:none;margin:0;padding:0}
.plist li{background:var(--panel);border:1px solid var(--line2);border-radius:8px;padding:9px 14px;margin-bottom:6px;font-size:14px;display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap}
.overview li .acts a,.plist li a{font-size:13.5px}
.note-old{background:#141a2a;border:1px solid #2b4a63;border-radius:10px;padding:12px 16px;margin:0 0 20px;font-size:14px;color:#cfe3ee;display:flex;gap:12px;align-items:flex-start}
.note-old button{flex-shrink:0;padding:4px 10px}
.plist li.rowlink{cursor:pointer}
.plist li.rowlink:hover{border-color:var(--accent2)}
.venues .vrow{display:flex;gap:6px;flex-wrap:wrap;align-items:center;margin:6px 0}
.venues .vrow input{flex:1;min-width:140px}
.venues .vrow input[data-vn="name"]{flex:1 1 160px}
.venues .vrow input[data-vn="url"]{flex:2 1 220px}
.venues>button{margin-top:6px}
.badlink{color:var(--bad);font-size:12.5px;margin-top:4px}
input.isbad{border-color:var(--bad)!important}
.tips{color:var(--warn);font-size:13px;margin:8px 0 0;padding:0 0 0 18px}
.blogimg .capbox{margin-top:8px}
textarea[data-k="body"]{min-height:320px}
.layoutnote{display:block;font-weight:400;font-size:12.5px;color:var(--muted);margin-top:3px}
@media(max-width:900px){
  .wrap{padding:20px 16px 110px}
  .topbar{padding:10px 16px}
  .topbar .hint{display:none}
}
@media(max-width:760px){
  body{font-size:15.5px}
  .sidebar{position:fixed;left:-290px;width:280px;z-index:40;transition:left .2s;box-shadow:0 0 40px rgba(0,0,0,.6)}
  .sidebar.open{left:0}
  .sidebar.open~.scrim{display:block;position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:30}
  .brand .closeside{display:inline-block}
  .menu-btn{display:inline-block}
  .navlink{padding-top:9px;padding-bottom:9px;font-size:15px}
  .navlink.sub{font-size:14px}
  .topbar .who{display:none}
  #app>h2{font-size:21px}
  .row{flex-wrap:wrap}
  .item-head{flex-wrap:wrap}
  .wrap{padding-bottom:130px}
}
</style></head><body>
<div class="shell">
  <aside class="sidebar" id="sidebar" aria-label="Admin pages">
    <div class="brand"><div>Content Admin<small>palashroy.me</small></div><button type="button" class="closeside" aria-label="Close menu" onclick="document.getElementById('sidebar').classList.remove('open')">✕</button></div>
    <div class="side-scroll">
      <div class="navfind"><input id="navfind" type="search" placeholder="Find a page or an item" autocomplete="off" aria-label="Find a page or an item" oninput="runFind(this.value,'navfind-res')"></div>
      <div id="navfind-res" role="list"></div>
      <nav id="nav"></nav>
    </div>
  </aside>
  <div class="scrim" onclick="document.getElementById('sidebar').classList.remove('open')"></div>
  <main>
    <div class="topbar">
      <button class="menu-btn" aria-label="Open menu" onclick="document.getElementById('sidebar').classList.toggle('open')">☰ Menu</button>
      <h1 id="pageTitle">Start here</h1>
      <span class="hint">Saved changes show on your site right away</span>
      <span class="tright"><span class="who">Signed in as <b><?= htmlspecialchars($_SESSION['admin']) ?></b></span> <a class="viewsite" href="/" target="_blank" rel="noopener">View my site ↗</a> <a class="logout" href="index.php?action=logout">Log out</a></span>
    </div>
    <div class="wrap" id="app"></div>
  </main>
</div>
<div class="toast" id="toast"></div>
<script>
let CSRF = <?= json_encode(csrf()) ?>; // refreshed by the keep-alive after a sign-in in another tab
const SCHEMAS = <?= json_encode($schemas) ?>;
const LAND_BUILTIN = "I live and work on Treaty 6 Territory and the Homeland of the Métis.";
const PRIVACY_BUILTIN = <?= json_encode((seo_lib() && class_exists('SeoGen')) ? implode("\n\n", SeoGen::PRIVACY_DEFAULT) : '', JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>;
const DATA = <?= json_encode($content, JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>;
const LABELS = {publications:'Publications',highlights:'Awards & Honors',news:'News',media:'Press articles',gallery:'Photos',leadership:'Leadership roles',service:'Service items',references:'References',blog:'Blog posts',faq:'FAQ'};
// The content as last saved (page load, then every successful save). "Leave this page anyway" puts DATA
// back to it, so changes the owner chose to throw away are never saved later from another page.
const CLEAN = JSON.parse(JSON.stringify(DATA));
const MIGRATIONS = <?= $migrationsJson ?>;
const MAINT = <?= json_encode($maintState) ?>;
const UPLOAD_LIMITS = <?= json_encode($uploadLimits) ?>; // PHP limits on this server // live state of the maintenance switch on the server

// ==== NAV & PAGES ====
// Sidebar: the homepage from top to bottom, then the other pages, settings and the full (Advanced) editors.
// Ids with a ':' are views of one editor (the part before ':'); they show only some of its parts.
const NAV = [
  {group:'', items:[{id:'start', label:'Start here'}]},
  {group:'Your homepage, top to bottom', items:[
    {id:'hero', label:'Top of the page'},
      {id:'identity:basic', label:'Name, email and ORCID', parent:'hero'},
      {id:'settings:latest', label:'Latest list', parent:'hero'},
    {id:'documents', label:'CV and documents'},
    {id:'news', label:'News'},
      {id:'media', label:'Press articles', parent:'news'},
    {id:'about:edu', label:'Education'},
    {id:'research', label:'Research'},
    {id:'publications', label:'Publications'},
      {id:'metrics', label:'Citation numbers', parent:'publications'},
      {id:'settings:tags', label:'Topic tags', parent:'publications'},
    {id:'software', label:'Tools & Benchmarks'},
    {id:'exp', label:'Experience'},
      {id:'about:teaching', label:'Teaching & Mentoring', parent:'exp'},
      {id:'service:supervision', label:'Students you supervise', parent:'exp'},
      {id:'about:jobs', label:'Research & Professional Positions', parent:'exp'},
      {id:'leadership', label:'Leadership roles', parent:'exp'},
      {id:'service:committees', label:'Committee seats and organizing', parent:'exp'},
      {id:'service:reviewing', label:'Reviewing', parent:'exp'},
      {id:'service:talk', label:'Invited Talks', parent:'exp'},
      {id:'skills', label:'Skills & Methods', parent:'exp'},
    {id:'highlights', label:'Awards & Honors'},
    {id:'blog', label:'Blog posts'},
    {id:'consultation', label:'Contact'},
      {id:'socials', label:'Profile links', parent:'consultation'},
    {id:'footer', label:'Footer'},
  ]},
  {group:'Other pages', items:[
    {id:'about:page', label:'About page'},
    {id:'faq', label:'FAQ page'},
    {id:'gallery', label:'Photos page'},
    {id:'privacy', label:'Privacy page'},
  ]},
  {group:'Site settings', items:[
    {id:'files', label:'Files (PDFs, slides, images)'},
    {id:'layout', label:'Show or hide sections'},
    {id:'settings:seo', label:'Search and sharing'},
    {id:'indexnow', label:'Tell search engines'},
    {id:'visitors', label:'Visitors'},
    {id:'maintenance', label:'Maintenance and backups'},
    {id:'password', label:'Password'},
  ]},
  {group:'Advanced (rarely needed)', fold:true, items:[
    {id:'identity', label:'Name and IDs for search engines'},
    {id:'headings', label:'All headings in one list'},
    {id:'settings', label:'All site settings'},
    {id:'about', label:'Full biography editor'},
    {id:'service', label:'All service items'},
    {id:'custom', label:'Extra homepage sections'},
    {id:'seo', label:'Public pages check'},
    {id:'references', label:'Old references list'},
  ]},
];
const TITLES = {};
NAV.forEach(g=>g.items.forEach(i=>TITLES[i.id]=i.label));
const NAV_ITEMS = NAV.flatMap(g=>g.items.map(i=>Object.assign({group:g.group, fold:!!g.fold}, i)));
// Header text, views and save labels of every page (see the admin redesign spec).
const PAGES = {
  start:{title:'Start here', editor:null, what:'Pick what you want to change. Saved changes show on your site right away.', at:'/'},
  hero:{title:'Top of the page', what:'Your title line, intro, highlights line, photo and the icons under your name.', where:'Homepage, the top block. The title line also shows on the About page.', at:'/#top', saveText:'Save top of the page', toast:'Top of the page', sets:['st_herolinks']},
  'identity:basic':{title:'Name, email and ORCID', editor:'identity', what:'Your name, the "published as" line, your email and your ORCID.', where:'Every page: the header, the top of the homepage, Contact, the footer, the About page and paper pages.', at:'/#top', parts:['name','alt','pub','email','orcid'], saveText:'Save name and email', toast:'Name and email', other:['identity','More fields for search engines: open Name and IDs for search engines']},
  'settings:latest':{title:'Latest list', editor:'settings', what:'The short dated list next to your photo, and how many items it shows.', where:'Homepage, next to your photo.', at:'/#latest-h', parts:['latest'], saveText:'Save Latest list', toast:'Latest list', heads:[['latest','title','Title of the list'],['latest','allLabel','Link after the list (goes to News)'],['latest','allAwardsLabel','Link after the list when there is no news (goes to Awards)']], headOpen:true},
  documents:{title:'CV and documents', what:'Your CV and statements as PDF files.', where:'Buttons under your intro, the CV button in the top menu, Contact and the footer.', at:'/#hero-actions', toast:'Documents', heads:[['documents','title','Heading above your documents in Contact']]},
  research:{title:'Research', what:'Your research statement, theme cards and the "Also" line.', where:'Homepage Research, the About page and the Publications page.', at:'/#research', toast:'Research', heads:[['about','title','Section heading'],['about','nav','Name in the top menu'],['about','themesTitle','Heading above the theme cards'],['about','alsoLabel','Label before the other papers']]},
  publications:{title:'Publications', what:'Your published and accepted papers.', where:'Homepage Publications, the Publications page and one page for each paper.', at:'/#publications', addText:'+ Add paper', heads:[['portfolio','title','Section heading'],['portfolio','nav','Name in the top menu'],['portfolio','selectedTitle','Heading above the featured papers'],['portfolio','otherTitle','Heading above the other papers'],['portfolio','allTitle','Heading when no paper is featured'],['portfolio','allLinkText','Text of the link to all publications'],['portfolio','pageIntro','Intro paragraph of the Publications page']]},
  metrics:{title:'Citation numbers', what:'The small line with your citations and h-index, under the Publications heading.', where:'Homepage Publications, under the heading.', at:'/#publications', toast:'Citation numbers'},
  'settings:tags':{title:'Topic tags', editor:'settings', what:'The topic tags you can tick on each paper.', where:'The keyword chips on papers and the filter on the Publications page.', at:'/publications/', parts:['tags','mltags','topicorder'], saveText:'Save topic tags', toast:'Topic tags'},
  software:{title:'Tools & Benchmarks', what:'Tools, benchmarks and datasets: ones that come with one of your papers, and tools of your own with a website (like CiteProof).', where:'Homepage Tools & Benchmarks, and the Tools part of llms.txt for AI search.', at:'/#tools', toast:'Tools & Benchmarks', heads:[['software','title','Section heading'],['software','nav','Name in the top menu']]},
  exp:{title:'Experience', editor:null, what:'The heading of the Experience section, and the list of its parts.', where:'Homepage Experience.', at:'/#experience', toast:'Experience', heads:[['experience','title','Section heading'],['experience','nav','Name in the top menu']], headOpen:true},
  'about:edu':{title:'Education', editor:'about', what:'Your degrees, thesis and supervisor.', where:'Homepage Education section (near the top, after News) and the About page.', at:'/#education', parts:['edu'], saveText:'Save education', toast:'Education', heads:[['experience','educationTitle','Heading of this part']]},
  'about:teaching':{title:'Teaching & Mentoring', editor:'about', what:'Teaching jobs, such as teaching assistant or lab instructor.', where:'Homepage Experience, Teaching & Mentoring part, and the About page.', at:'/#experience', parts:['exp'], rows:{box:'#a_exp', keep:['teaching']}, preset:{category:'teaching'}, saveText:'Save teaching roles', toast:'Teaching & Mentoring', addText:'+ Add teaching role', heads:[['experience','teachingTitle','Heading of this part'],['experience','moreTeaching','Text of the "Show more" link']]},
  'service:supervision':{title:'Students you supervise', editor:'service', what:'Students and mentees you supervise.', where:'Homepage Experience, Teaching & Mentoring part (after your teaching roles), and the About page.', at:'/#experience', items:{keep:['supervision']}, preset:{category:'supervision'}, saveText:'Save students', toast:'Students', addText:'+ Add student', heads:[['experience','teachingTitle','Heading of this part']]},
  'about:jobs':{title:'Research & Professional Positions', editor:'about', what:'Your research and work positions, with smaller roles as bullet points.', where:'Homepage Experience, Research & Professional Positions part, and the About page.', at:'/#experience', parts:['exp'], rows:{box:'#a_exp', keep:['research']}, preset:{category:'research'}, saveText:'Save positions', toast:'Positions', addText:'+ Add position', heads:[['experience','positionsTitle','Heading of this part'],['experience','morePositions','Text of the "Show more" link']]},
  leadership:{title:'Leadership roles', what:'Leadership roles such as GSA President.', where:'Homepage Experience (the first outcomes of each role), the Leadership page (everything) and the About page.', at:'/#leadership', saveText:'Save leadership roles', addText:'+ Add leadership role', heads:[['leadership','title','Heading of this part (empty shows Leadership & Service)'],['leadershipPage','title','Heading of the Leadership page'],['leadershipPage','subtitle','Intro line of the Leadership page (optional)'],['experience','moreLeadership','Text of the "Show more" link under Leadership & Service']]},
  'service:committees':{title:'Committee seats and organizing', editor:'service', what:'Committees you sit on and events you help run. A seat can show under one of your leadership roles.', where:'Homepage Experience, Leadership & Service part, and the About page.', at:'/#leadership', items:{keep:['governance','organizing'], unknown:true}, preset:{category:'governance'}, saveText:'Save committee seats', toast:'Committee seats', addText:'+ Add committee seat', heads:[['leadership','title','Heading of this part (empty shows Leadership & Service)']]},
  'service:reviewing':{title:'Reviewing', editor:'service', what:'The journals and conferences you review for.', where:'Homepage Experience, one "Reviewer" line, and the About page.', at:'/#service', items:{keep:['reviewing']}, preset:{category:'reviewing'}, saveText:'Save reviewing', toast:'Reviewing', addText:'+ Add a separate reviewing line', newName:'reviewing line', heads:[['service','title','Heading of this part (empty shows Reviewing)']]},
  'service:talk':{title:'Invited Talks', editor:'service', what:'Talks you were invited to give.', where:'Homepage Experience, Invited Talks part, and the About page.', at:'/#experience', items:{keep:['talk']}, preset:{category:'talk'}, saveText:'Save talks', toast:'Invited Talks', addText:'+ Add talk', heads:[['experience','talksTitle','Heading of this part'],['experience','moreTalks','Text of the "Show more" link']]},
  skills:{title:'Skills & Methods', what:'Up to 3 groups of skills, one line each.', where:'Homepage Experience, the last part.', at:'/#skills', toast:'Skills & Methods', heads:[['skills','title','Heading of this part']]},
  highlights:{title:'Awards & Honors', what:'Awards, scholarships and nominations, one line each.', where:'Homepage Awards & Honors. Nominations show only on the About page.', at:'/#awards', addText:'+ Add award', heads:[['highlights','title','Section heading'],['highlights','nav','Name in the top menu'],['highlights','scholarshipsTitle','Heading above scholarships']]},
  news:{title:'News', what:'Short dated updates, such as a paper accepted or a talk given.', where:'Homepage News: the newest 5, then "Older news".', at:'/#news', addText:'+ Add news item', sets:['st_newsawards'], heads:[['news','title','Section heading'],['news','nav','Name in the top menu'],['news','olderTitle','Label of the older news list']]},
  media:{title:'Press articles', what:'Articles about you. One with the same link as an award becomes that award\'s "Press" link.', where:'Homepage News and Awards & Honors.', at:'/#news', addText:'+ Add article'},
  blog:{title:'Blog posts', what:'Your blog posts. A post stays hidden while "Draft" is ticked.', where:'The Blog page, each post page, and "From the blog" on the homepage.', at:'/blog/', addText:'+ Write a new post', sets:['st_bloginnav'], heads:[['blog','teaserTitle','Heading on the homepage'],['blog','allPostsText','Link under the posts on the homepage'],['blog','nav','Name in the top menu'],['blog','title','Heading of the Blog page'],['blog','subtitle','Intro line of the Blog page'],['blog','emptyTitle','Blog page heading while there are no posts'],['blog','emptyText','Blog page text while there are no posts']]},
  consultation:{title:'Contact', what:'The sentence under your email, the booking card with your calendar link, and the headings of the Contact section.', where:'Homepage Contact.', at:'/#contact', saveText:'Save Contact', toast:'Contact', heads:[['contact','title','Section heading'],['contact','nav','Name in the top menu'],['contact','subtitle','Line under the heading (used only when the sentence below is empty)'],['contact','formTitle','Heading above the message form (shows only when the form is on; the booking card has its own heading under Booking)'],['contact','successText','Message after someone sends the form (only with the form on)']]},
  socials:{title:'Profile links', what:'Your Google Scholar, LinkedIn, GitHub and other profile links.', where:'Homepage Contact, the footer icons, and the icons under your name.', at:'/#contact', toast:'Profile links', heads:[['contact','profilesTitle','Heading above your profile links in Contact']]},
  footer:{title:'Footer', what:'The land acknowledgement and copyright lines, the CV link text and the footer icons switch.', where:'The bottom of every page.', at:'/#footer-onpage', toast:'Footer'},
  'about:page':{title:'About page', editor:'about', what:'Your biography paragraphs, and other people\'s pages about you.', where:'The About page only.', at:'/about/', parts:['paras','news'], note:'The About page also shows your education, roles, service, talks, research themes and nominations. You edit those in Experience, Research and Awards &amp; Honors.', saveText:'Save About page', toast:'About page', heads:[['aboutPage','nav','Name of the About page in menus and links'],['aboutPage','title','Name in the page path (breadcrumb)'],['references','title','References heading'],['references','subtitle','References text'],['references','note','Extra note under References']]},
  faq:{title:'FAQ page', what:'Questions and answers about your research.', where:'The FAQ page.', at:'/faq/', addText:'+ Add question', heads:[['faq','title','Page heading'],['faq','nav','Name in the footer and links'],['faq','subtitle','Intro line']]},
  gallery:{title:'Photos page', what:'Photos with a caption.', where:'The Photos page only.', at:'/photos/', saveText:'Save Photos', addText:'+ Add photo', heads:[['photos','title','Page heading'],['photos','nav','Name in the footer and links'],['photos','subtitle','Intro line']]},
  privacy:{title:'Privacy page', editor:'privacy', what:'What your site tells visitors about the data it collects.', where:'The Privacy page, linked at the bottom of every page.', at:'/privacy/', saveText:'Save Privacy page', toast:'Privacy page', heads:[['privacy','title','Page heading'],['privacy','nav','Name of the link in the footer'],['privacy','subtitle','Intro line (optional)']]},
  layout:{title:'Show or hide sections', what:'Which homepage sections show, and in what order.', where:'Homepage and the top menu.', at:'/', saveText:'Save', toast:'Layout'},
  'settings:seo':{title:'Search and sharing', editor:'settings', what:'The title and description Google shows, and the text of link previews on social media.', where:'Search results and shared links. Not visible on your pages.', at:'/', parts:['seo'], saveText:'Save search and sharing', toast:'Search and sharing'},
  indexnow:{title:'Tell search engines', what:'Ask Bing and other search engines to visit the pages you changed, so they update in minutes instead of days.', where:'Search results on Bing, DuckDuckGo, Yahoo, Yandex and other engines that use IndexNow. Google finds your changes from the sitemap.', own:true},
  files:{title:'Files', what:'Upload PDFs, slides, images and videos, copy their links, replace a PDF with a new version, or delete files you no longer use.', where:'Wherever you paste a file\'s link: a paper, a workshop line, a news item, a blog post.', own:true},
  visitors:{title:'Visitors', what:'How many people visit, by country and by province or state, on a map, and the optional visitor line in the footer.', where:'This admin. The footer line only if you turn it on.', own:true},
  maintenance:{title:'Maintenance and backups', what:'Take the site offline for a short while, download a backup, apply an update or restore.', where:'Visitors see a short "back soon" page while it is on.', own:true},
  password:{title:'Password', what:'Change the password you use to sign in here.', where:'This admin only.', own:true},
  identity:{title:'Name and IDs for search engines', what:'Every name and profile detail, including the ones only search engines and AI tools read.', where:'Every page, and the hidden data that search engines read.', at:'/about/', toast:'Identity'},
  headings:{title:'All headings in one list', what:'Every heading and menu name on the site, on one page.', where:'Every section heading, the top menu and the footer links.', at:'/', saveText:'Save all headings', toast:'Headings'},
  settings:{title:'All site settings', what:'Every site switch on one page.', where:'Many places; each part says where.', at:'/', toast:'Settings'},
  about:{title:'Full biography editor', what:'Every part of the biography editor on one page, including old and backup fields.', where:'The About page and homepage Experience.', at:'/about/', toast:'Biography'},
  service:{title:'All service items', what:'Committee seats, reviewing, talks and students in one list.', where:'Homepage Experience and the About page.', at:'/#experience', saveText:'Save service items', addText:'+ Add service item'},
  custom:{title:'Extra homepage sections', what:'Sections you add yourself. They show before Contact.', where:'Homepage, before Contact.', at:'/', toast:'Custom sections'},
  seo:{title:'Public pages check', what:'A technical check of the pages search engines read. Only needed when something looks wrong.', where:'(technical)', own:true},
  references:{title:'Old references list', what:'Old list of references. The current site does not show it.', where:'Not shown on the site.', addText:'+ Add reference'},
};
// Old and friendly names in the address (#about, #/news, ...), so old bookmarks open something sensible.
const ALIAS = {home:'hero', top:'hero', dashboard:'start', experience:'exp', education:'about:edu', teaching:'about:teaching',
  students:'service:supervision', supervision:'service:supervision', jobs:'about:jobs', positions:'about:jobs', committees:'service:committees',
  reviewing:'service:reviewing', talks:'service:talk', latest:'settings:latest', tags:'settings:tags', sharing:'settings:seo', 'seo-text':'settings:seo',
  you:'identity:basic', name:'identity:basic', contact:'consultation', cv:'documents', awards:'highlights', press:'media', photos:'gallery',
  aboutpage:'about:page', 'about-page':'about:page', notfound:'headings', '404':'headings'};
const ALIAS_SCROLL = {notfound:'hdb_notFound', '404':'hdb_notFound'};
// Pages whose own buttons save (no leave-page warning, no savePage).
const OWN_SAVE = {visitors:1, maintenance:1, password:1, seo:1, start:1};

let current = 'start';   // the editor id (the part before ':')
let PAGE = 'start';      // the page id being shown, for example 'service:reviewing'
let DIRTY = false;       // something on this page changed and is not saved

// Page-layout (section order) editing
// Homepage sections of the 2026-11 design, in their fixed order (the website uses this order
// for built-in sections; only custom sections can be moved, and they appear before Contact).
const SECTION_LABELS = {news:'News',education:'Education (degrees, thesis, supervisor)',research:'Research',publications:'Publications',software:'Tools & Benchmarks',experience:'Experience (teaching, positions, service, Skills & Methods)',awards:'Awards & Honors',blog:'From the blog (latest posts on the homepage)',contact:'Contact'};
const DEFAULT_ORDER = ['news','education','research','publications','software','experience','awards','blog','contact'];
// Older keys still found in saved layouts; the website maps them onto the sections above.
const LEGACY_SECTIONS = {about:1,portfolio:1,leadership:1,service:1,highlights:1,media:1,pictures:1,references:1,consultation:1};
// Same rule as the website (App.tsx SOURCES): a section is hidden when its own key is hidden,
// or when all of its older keys are.
const SECTION_SOURCES = {education:['about'],research:['about'],publications:['portfolio'],software:['software'],experience:['about','leadership','service'],awards:['highlights'],news:['news'],blog:['blog'],contact:['consultation','contact']};
// Custom (user-added) sections
// Ids are only ever "custom-[a-z0-9-]"; anything else (e.g. from a crafted backup) is ignored,
// since ids end up in markup and handlers.
const CUSTOM_ID_RE=/^custom-[a-z0-9-]{1,40}$/;
const validCustom=(arr)=>(Array.isArray(arr)?arr:[]).filter(c=>c && typeof c.id==='string' && CUSTOM_ID_RE.test(c.id));
let customSections = validCustom(DATA.customSections);
// Label for any section id (built-in or custom)
function sectionLabel(id){ if(SECTION_LABELS[id]) return SECTION_LABELS[id]; const c=customSections.find(x=>x.id===id); return c ? ((c.title||c.nav||'Custom section')) : id; }
function knownSection(id){ return !!SECTION_LABELS[id] || !!LEGACY_SECTIONS[id] || customSections.some(c=>c.id===id); }
// Homepage order. A layout saved by this admin starts with the marker "v2" and orders every
// section (built-in and custom); an older saved order only ordered custom sections, so the
// recommended built-in order is used for those. Contact is always last.
function normLayout(ids){
  const ok=id=>id!=='contact' && (DEFAULT_ORDER.includes(id) || customSections.some(c=>c.id===id));
  const out=[...new Set(ids.filter(ok))];
  DEFAULT_ORDER.forEach(id=>{ if(id!=='contact' && !out.includes(id)) out.push(id); });
  customSections.forEach(c=>{ if(!out.includes(c.id)) out.push(c.id); });
  return [...out,'contact'];
}
function layoutFromData(){
  const saved=Array.isArray(DATA.sectionOrder)?DATA.sectionOrder:[];
  if(saved[0]==='v2') return normLayout(saved.slice(1));
  return normLayout([...DEFAULT_ORDER, ...saved.filter(id=>customSections.some(c=>c.id===id))]);
}
let layoutOrder = layoutFromData();
const layoutForSave=()=>['v2', ...normLayout(layoutOrder)];
let hiddenSet = new Set(Array.isArray(DATA.sectionsHidden) ? DATA.sectionsHidden.filter(knownSection) : []);
// The layout editors keep their own copies of DATA.customSections, sectionOrder and sectionsHidden: build
// them again from DATA after anything replaced those sections (a restore, an update, discarded edits).
function syncLayoutState(){
  customSections=validCustom(DATA.customSections);
  layoutOrder=layoutFromData();
  hiddenSet=new Set(Array.isArray(DATA.sectionsHidden) ? DATA.sectionsHidden.filter(knownSection) : []);
}

// Sections whose headings/descriptions are editable (the saved key order follows this list).
const HSECTIONS = [
  {id:'about',label:'Research'},
  {id:'portfolio',label:'Publications'},
  {id:'latest',label:'Latest list'},
  {id:'software',label:'Tools & Benchmarks'},
  {id:'skills',label:'Skills & Methods (in Experience)'},
  {id:'experience',label:'Experience'},
  {id:'leadership',label:'Leadership & Service (in Experience)'},
  {id:'service',label:'Reviewing (in Experience)'},
  {id:'highlights',label:'Awards & Honors'},
  {id:'news',label:'News'},
  {id:'blog',label:'Blog'},
  {id:'contact',label:'Contact'},
  {id:'documents',label:'Documents (in Contact)'},
  {id:'photos',label:'Photos page'},
  {id:'faq',label:'FAQ page'},
  {id:'aboutPage',label:'About page'},
  {id:'privacy',label:'Privacy page'},
  {id:'leadershipPage',label:'Leadership page'},
  {id:'notFound',label:'Page not found'},
  {id:'media',label:'In the News (old design)'},
  {id:'pictures',label:'Gallery (old design)'},
  {id:'references',label:'References (on the About page)'},
  {id:'consultation',label:'Collaboration (old design)'},
];
// How the full headings page groups the blocks (homepage order first).
const HS_GROUPS = [
  ['Homepage sections',['about','portfolio','software','experience','highlights','news','blog','contact']],
  ['Parts inside sections',['skills','leadership','service','documents','latest']],
  ['Other pages',['aboutPage','references','faq','photos','privacy','leadershipPage','notFound']],
];
const HS_UNUSED = ['media','pictures','consultation'];
// Blocks whose menu name and description the site uses.
const HS_NAV_USED = {about:1,portfolio:1,software:1,experience:1,highlights:1,news:1,blog:1,contact:1,photos:1,faq:1,aboutPage:1,privacy:1};
// Where each section's "Description" (subtitle) appears; the other sections do not show one.
const SUBTITLE_USE = {
  leadershipPage:'Description (an optional intro line on the Leadership page)',
  privacy:'Description (an optional intro line above the text on the Privacy page)',
  blog:'Description (the intro line on the Blog page)',
  references:'Description (the References text on the About page)',
  contact:'Description (shown in Contact only when the sentence on the Contact page is empty)',
  photos:'Description (the intro line on the Photos page; empty uses the built-in line)',
  faq:'Description (the intro line on the FAQ page; empty uses the built-in line)',
};
// Extra heading fields some sections have: [key, label, built-in text].
const HEXTRA = {
  about:[['themesTitle','Heading above the theme cards','Research themes'],['alsoLabel','Label before the other papers under the cards','Also']],
  portfolio:[['selectedTitle','Heading above the featured papers','Featured publications'],['otherTitle','Heading above the other papers','Other publications'],['allTitle','Heading when no paper is featured','All publications'],['allLinkText','Text of the link to all publications','All publications with abstracts and BibTeX'],
    ['pageIntro','Intro paragraph of the Publications page. You can use {name}, {publishedAs} and {orcid}, and links like [text](/faq/).','The built-in sentence']],
  experience:[['educationTitle','Education heading','Education'],['teachingTitle','Teaching heading','Teaching & Mentoring'],['positionsTitle','Positions heading','Research & Professional Positions'],['talksTitle','Talks heading','Invited Talks'],
    ['moreTeaching','"Show more" link under Teaching & Mentoring','More teaching and mentoring'],['morePositions','"Show more" link under Positions','Earlier positions'],
    ['moreLeadership','"Show more" link under Leadership & Service','Earlier leadership and service'],['moreTalks','"Show more" link under Invited Talks','More talks']],
  highlights:[['scholarshipsTitle','Scholarships heading','Scholarships']],
  news:[['olderTitle','Label of the older news list','Older news']],
  blog:[['teaserTitle','Heading on the homepage','From the blog'],['allPostsText','Link under the posts on the homepage','All posts'],['emptyTitle','Blog page heading while there are no posts','Posts coming soon'],['emptyText','Blog page text while there are no posts. Links like [text](/faq/) work.','The built-in sentence']],
  contact:[['profilesTitle','Heading above your profile links','Profiles'],['formTitle','Heading above the message form','Send a message'],['successText','Message after someone sends the form','Thank you. Your message has been sent.']],
  latest:[['allLabel','Link after the list (goes to News)','All news'],['allAwardsLabel','Link after the list when there is no news (goes to Awards)','All awards']],
  notFound:[['description','Description for search engines','This page does not exist.'],['text','Text under the heading. Links like [text](/) work.','There is no page at this address. It may have moved.']],
};
const H_AREA = {subtitle:1,pageIntro:1,note:1,emptyText:1,mentors:1,text:1};
// Current live values, used to prefill the editor so a first save never blanks the site.
const DEFAULT_HEADINGS = {"leadershipPage": {"nav": "Leadership", "badge": "", "title": "Leadership and service", "subtitle": ""}, "privacy": {"nav": "Privacy", "badge": "", "title": "Privacy", "subtitle": ""}, "about": {"nav": "Research", "badge": "", "title": "Research", "subtitle": ""}, "portfolio": {"nav": "Publications", "badge": "", "title": "Publications", "subtitle": "", "selectedTitle": "Featured publications", "otherTitle": "Other publications"}, "news": {"nav": "News", "badge": "", "title": "News", "subtitle": ""}, "leadership": {"nav": "Leadership", "badge": "", "title": "University Governance & Leadership", "subtitle": ""}, "service": {"nav": "Service", "badge": "", "title": "Reviewing & Service", "subtitle": ""}, "highlights": {"nav": "Awards", "badge": "", "title": "Awards & Honors", "subtitle": ""}, "media": {"nav": "Media", "badge": "", "title": "Media Coverage", "subtitle": ""}, "pictures": {"nav": "Gallery", "badge": "", "title": "Gallery", "subtitle": ""}, "references": {"nav": "References", "badge": "", "title": "References", "subtitle": "References are available on request.", "note": "Colleagues and mentors include [Dr. Kevin Schneider](https://artsandscience.usask.ca/profile/KSchneider), [Dr. Chanchal Roy](https://clones.usask.ca/), [Dr. Julita Vassileva](https://artsandscience.usask.ca/profile/JVassileva), [Dr. Farouq Al-Omari](https://www.tru.ca/science/departments/engineering/Faculty.html), [Dr. Banani Roy](https://www.cs.usask.ca/people/faculty%20profiles/banani-roy.php), [Dr. Takfarinas Saber](https://research.universityofgalway.ie/en/persons/takfarinas-saber/) and [Dr. Cody Phillips](https://www.qut.edu.au/about/our-people/academic-profiles/cody.phillips).", "mentors": ""}, "contact": {"nav": "Contact", "badge": "", "title": "Contact", "subtitle": ""}, "consultation": {"nav": "Collaborate", "badge": "", "title": "Collaboration", "subtitle": ""}, "blog": {"nav": "Blog", "badge": "", "title": "Blog", "subtitle": "Research notes and paper walkthroughs.", "teaserTitle": "From the blog"}, "experience": {"nav": "Experience", "badge": "", "title": "Experience", "subtitle": ""}, "software": {"nav": "Tools & Benchmarks", "badge": "", "title": "Tools & Benchmarks", "subtitle": ""}, "skills": {"nav": "Skills & Methods", "badge": "", "title": "Skills & Methods", "subtitle": ""}, "documents": {"nav": "Documents", "badge": "", "title": "Documents", "subtitle": ""}, "photos": {"nav": "Photos", "badge": "", "title": "Photos", "subtitle": ""}, "faq": {"nav": "Research FAQ", "badge": "", "title": "Research FAQ", "subtitle": ""}, "aboutPage": {"nav": "About", "badge": "", "title": "About", "subtitle": ""}, "latest": {"nav": "Latest", "badge": "", "title": "Latest", "subtitle": "", "allLabel": "All news"}, "notFound": {"nav": "", "badge": "", "title": "Page not found", "subtitle": ""}};

const FMT_HINT = `<details class="tip"><summary>How to add links and bold text</summary><p>Links: write <code>[text](https://address)</code>. Bold: <code>**word**</code>. Italic: <code>*word*</code>. A plain web address becomes a link by itself.</p></details>`;
// Kept so older references still work; its text now lives on Start here, under Tips.
const GEN_NOTE = '';
function toast(msg){const t=document.getElementById('toast');t.textContent=msg;t.classList.add('show');setTimeout(()=>t.classList.remove('show'),2200);}
const escA = v => (v==null?'':String(v)).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/"/g,'&quot;').replace(/'/g,'&#39;');
function v(id){ const el=document.getElementById(id); return el?el.value.trim():''; }
const app = ()=>document.getElementById('app');

function navAttr(id){ return escA(id).replace(/'/g,'&#39;'); }
function renderNav(){
  const P=NAV_ITEMS.find(i=>i.id===PAGE);
  const openParent=P ? (P.parent||P.id) : '';
  let adv=false; try{ adv=localStorage.getItem('adm.adv')==='1'; }catch(_){}
  const link=i=>{ const cls=['navlink']; if(i.parent){ cls.push('sub'); if(i.parent!==openParent) cls.push('collapsed'); }
    if(i.id===PAGE) cls.push('active'); if(!i.parent && i.id===openParent && P && P.parent) cls.push('open-parent');
    return `<a class="${cls.join(' ')}" href="#/${navAttr(i.id)}" data-s="${navAttr(i.id)}" onclick="return navClick(event,this.dataset.s)"${i.id===PAGE?' aria-current="page"':''}>${escA(i.label)}</a>`; };
  document.getElementById('nav').innerHTML = NAV.map(g=>{
    if(g.fold){ const open=g.items.some(i=>i.id===PAGE)||adv;
      return `<details class="navfold" id="navadv"${open?' open':''} ontoggle="if(!(this.open && NAV_ITEMS.some(i=>i.fold && i.id===PAGE))){try{localStorage.setItem('adm.adv',this.open?'1':'0')}catch(_){}}"><summary class="grp">${escA(g.group)}</summary>${g.items.map(link).join('')}</details>`; }
    return (g.group?`<div class="grp">${escA(g.group)}</div>`:'') + g.items.map(link).join('');
  }).join('');
}
// A link click: keep normal browser behaviour for new-tab clicks, otherwise open the page here.
window.navClick=(e,id)=>{ if(e && (e.ctrlKey||e.metaKey||e.shiftKey||e.button===1)) return true; if(e) e.preventDefault(); navGo(id); return false; };
// switchTo never asks anything (tests and internal calls use it); navGo warns about unsaved changes.
window.switchTo = (s) => {
  s = String(s || 'start');
  if (ALIAS[s] && !PAGES[s]) s = ALIAS[s];
  const P = PAGES[s];
  PAGE = s;
  current = (P && 'editor' in P) ? (P.editor || s) : s.split(':')[0];
  DIRTY = false; KEEP=null; OPEN_ROWS = new Set();
  document.getElementById('pageTitle').textContent = (P && P.title) || TITLES[s] || s;
  document.title = ((P && P.title) || TITLES[s] || s) + ' · Content Admin';
  document.getElementById('sidebar').classList.remove('open');
  HASH_SELF = true; try { history.replaceState(null, '', '#/' + s); } catch (_) {} HASH_SELF = false;
  renderNav(); renderSection(); window.scrollTo(0, 0);
};
window.navGo = (s, then) => {
  if (DIRTY && !confirm('You changed something on this page and did not save it.\n\nLeave this page anyway?')) return false;
  if (DIRTY) discardEdits();
  switchTo(s); if (typeof then === 'function') { try { then(); } catch (e) { console.warn(e); } } return true;
};
let HASH_SELF=false;
function hashPage(){
  let h=''; try{ h=decodeURIComponent(String(location.hash||'').replace(/^#\/?/,'')); }catch(_){ h=''; }
  if(!h) return null;
  if(PAGES[h]) return h;
  const k=h.toLowerCase();
  if(PAGES[k]) return k;
  if(ALIAS[k]) return ALIAS[k];
  if(TITLES[h]) return h;
  return null;
}
function hashScroll(){ let h=''; try{ h=decodeURIComponent(String(location.hash||'').replace(/^#\/?/,'')).toLowerCase(); }catch(_){}
  const id=ALIAS_SCROLL[h]; if(id) setTimeout(()=>{ const el=document.getElementById(id); if(el){ el.scrollIntoView({block:'start'}); flash(el); } },50); }
window.addEventListener('hashchange',()=>{ if(HASH_SELF) return; const p=hashPage()||'start'; if(p===PAGE) return; const sc=hashScroll; if(!navGo(p)){ HASH_SELF=true; try{ history.replaceState(null,'','#/'+PAGE); }catch(_){} HASH_SELF=false; } else sc(); });
window.addEventListener('beforeunload', e => { if (DIRTY) { e.preventDefault(); e.returnValue = ''; } });
// Typing in a page marks it as changed (the Save button gets a dot).
function markDirty(){ if(OWN_SAVE[PAGE]) return; DIRTY=true; const b=mainSave(); if(b) b.classList.add('dirty'); }
function mainSave(){ return app().querySelector('.bar button.primary'); }
// Throws away unsaved changes: DATA goes back to the last saved content, and so do the Latest-list ticks,
// the layout and the custom sections held in memory.
function discardEdits(){
  Object.keys(DATA).forEach(k=>{ if(!(k in CLEAN)) delete DATA[k]; });
  Object.keys(CLEAN).forEach(k=>{ DATA[k]=JSON.parse(JSON.stringify(CLEAN[k])); });
  LP.changed.clear(); SOC_MOVED=false;
  syncLayoutState();
}
// One save request. Returns the server's answer; {ok:true} only when the section was really saved.
// A stale CSRF token (after signing in again in another tab) is renewed once; a lost session says so.
async function apiSave(section,data,retried){
  let r, j;
  try{
    r=await fetch('index.php?action=save',{method:'POST',headers:{'Content-Type':'application/json'},credentials:'same-origin',body:JSON.stringify({csrf:CSRF,section,data})});
    try{ j=await r.json(); }catch(_){ j={error:'The server answered with an error (HTTP '+r.status+')'}; }
  }catch(e){ return {ok:false,error:'Network error',network:true}; }
  if(!j || typeof j!=='object') j={error:'failed'};
  const csrfBad=r.status===403 && /csrf/i.test(String(j.error||''));
  if(csrfBad && !retried && await refreshCsrf()) return apiSave(section,data,true);
  if(r.status===401 || csrfBad){ signedOut(); return {ok:false,error:'You are signed out',signedOut:true}; }
  if(j.ok===true){ CLEAN[section]=JSON.parse(JSON.stringify(data)); return j; }
  return Object.assign({},j,{ok:false,error:j.error||('HTTP '+r.status)});
}
async function postSection(section,data,label,extra){
  const j=await apiSave(section,data);
  if(j.network){ toast('Network error'); return false; }
  if(j.signedOut) return false;
  if(!j.ok && Array.isArray(j.errors) && j.errors.length){
    // Refused: the public pages would be built from invalid data (same check as the website build).
    alert('Not saved. Please fix:\n\n- '+j.errors.join('\n- ')); toast('Not saved'); return false;
  }
  if(!j.ok){ toast('Error: '+(j.error||'failed')); return false; }
  const w=Array.isArray(j.warnings)?j.warnings.length:0;
  // Blog notes (e.g. a short summary) are about this save only, so they are shown here.
  // Notes about other content are not shown here; papers show their tips on their own cards.
  const tipsN=section==='publications'&&Array.isArray(data)?data.filter(p=>paperTips(p).length).length:0;
  const notes=section==='blog'&&w?' Note: '+j.warnings.slice(0,2).join(' '):(tipsN?' '+(tipsN===1?'One paper has':tipsN+' papers have')+' a tip on its card.':'');
  toast(label+' saved ✓'+(j.live===false?' The public pages did not update: open Public pages check and click Rebuild cache now.':'')+(notes?notes:'')+(extra||''));
  if(j.live) homeSnapshot();
  return true;
}
// ---- Staying signed in ----
// Every 5 minutes the open editor tells the server it is still there (so the session does not run out
// while the owner writes), and whether the owner typed or clicked since the last time (only that counts
// as activity for the 4-hour idle limit). The answer carries the current CSRF token.
let LAST_ACT=Date.now(), PING_AT=Date.now(), SIGNED_OUT_SHOWN=0;
['input','keydown','pointerdown'].forEach(t=>document.addEventListener(t,()=>{ LAST_ACT=Date.now(); },true));
async function ping(){
  const active=LAST_ACT>PING_AT; PING_AT=Date.now();
  try{
    const r=await fetch('index.php?action=ping',{method:'POST',headers:{'Content-Type':'application/json'},credentials:'same-origin',cache:'no-store',body:JSON.stringify({active})});
    if(r.status===401) return {out:true};
    const j=await r.json(); if(j && j.ok && typeof j.csrf==='string' && j.csrf) CSRF=j.csrf; return j;
  }catch(_){ return null; }
}
async function refreshCsrf(){ const j=await ping(); return !!(j && j.ok); }
setInterval(async()=>{ const j=await ping(); if(j && j.out && DIRTY) signedOut(true); if(j && !j.out) SIGNED_OUT_SHOWN=0; },5*60*1000);
// Shown when a save finds the session gone. The changes stay on this page; the owner signs in again in
// another tab, comes back and saves (the next save picks up the new session and its token).
function signedOut(fromPing){
  // The background check only warns once per sign-out; a failed Save always explains itself.
  if(fromPing && SIGNED_OUT_SHOWN) return;
  if(Date.now()-SIGNED_OUT_SHOWN<15000) return; SIGNED_OUT_SHOWN=Date.now();
  if(fromPing){
    toast('You were signed out');
    alert('You were signed out of the admin.\n\nYour unsaved changes are still on this page. Do not reload or close it.\n\n1. Open the admin in a new tab and sign in there.\n2. Come back to this tab and click Save.');
    return;
  }
  toast('Not saved: you are signed out');
  alert('You are signed out, so this was not saved.\n\nYour changes are still on this page. Do not reload or close it.\n\n1. Open the admin in a new tab and sign in there.\n2. Come back to this tab and click Save again.');
}
// ---- Homepage text for readers without JavaScript ----
// The homepage is drawn by React; the server cannot draw it. After a save this page loads "/" in a
// hidden frame named "seo-home-snapshot" (the site renders there as the build's prerender does), waits
// for its "ready" message and sends the rendered page to the server, which serves it to crawlers and
// visitors without JavaScript until the next change. Runs in the background; a failure only means the
// homepage keeps the build's text for them (Public pages & SEO shows it).
let SNAP_RUN=null, SNAP_AGAIN=false;
// The key names the content the frame renders: read just before the frame loads; if the content changes
// before the frame is done, the server refuses it and the next run (queued here) makes a new one.
function homeSnapshot(force){
  if(SNAP_RUN){ SNAP_AGAIN=true; return SNAP_RUN; }
  SNAP_RUN=(async()=>{
    let st=null; try{ st=await seoCall('seo_status'); }catch(e){}
    const hm=st&&st.ok&&st.status&&st.status.home;
    if(!hm||!hm.key) return {ok:false,error:'live pages are off (see the status above)'};
    if(hm.state==='current'&&!force) return {ok:true,home:hm,unchanged:true};
    const key=hm.key;
    return await new Promise(resolve=>{
      const f=document.createElement('iframe');
      f.name='seo-home-snapshot'; f.setAttribute('aria-hidden','true'); f.tabIndex=-1; f.title='Homepage snapshot (background)';
      f.style.cssText='position:fixed;left:-20000px;top:0;width:1280px;height:1000px;border:0;opacity:0;pointer-events:none';
      let done=false;
      const finish=(res)=>{ if(done) return; done=true; window.removeEventListener('message',onMsg); clearTimeout(timer); setTimeout(()=>f.remove(),0); resolve(res); };
      const onMsg=async(e)=>{
        if(e.origin!==location.origin || e.source!==f.contentWindow || !e.data || e.data.type!=='seo-home-snapshot') return;
        try{
          const c=f.contentDocument.getElementById('root').cloneNode(true);
          c.querySelectorAll('[aria-current="location"]').forEach(el=>el.removeAttribute('aria-current'));
          const r=await fetch('index.php?action=seo_home_snapshot',{method:'POST',headers:{'Content-Type':'application/json'},credentials:'same-origin',body:JSON.stringify({csrf:CSRF,key,html:c.innerHTML})});
          finish(await r.json());
        }catch(err){ finish({ok:false,error:String(err)}); }
      };
      window.addEventListener('message',onMsg);
      const timer=setTimeout(()=>finish({ok:false,error:'the homepage did not finish loading in 25 s'}),25000);
      f.src='/?seo-home-snapshot='+Date.now();
      document.body.appendChild(f);
    });
  })().then(res=>{
    SNAP_RUN=null; window.SNAP_LAST=res;
    if(SEOP.data&&SEOP.data.status&&res&&res.home) SEOP.data.status.home=res.home;
    if(current==='seo') renderSeo();
    if(SNAP_AGAIN){ SNAP_AGAIN=false; return homeSnapshot(); }
    return res;
  });
  return SNAP_RUN;
}
window.homeSnapshot=homeSnapshot;
window.seoHomeNow=async()=>{ toast('Updating the homepage text…'); const r=await homeSnapshot(true); toast(r&&r.ok?'Homepage text updated ✓':'Homepage text not updated: '+((r&&r.error)||'unknown')); };
// Same slug rule as the website build (scripts/generate-seo.mjs slugify), for "View page" links.
const slugOf=t=>String(t==null?'':t).trim().toLowerCase().replace(/[^a-z0-9]+/g,'-').replace(/^-+|-+$/g,'');

// ---- file uploads (images + resume) ----
// ---- Upload folders: the picker's choice (UP.folder), else the folder of the page the upload comes from ----
const UP = {folder:null};
function autoFolder(kind){
  const p=PAGE||'', g=kind==='resume'?'pdf':kind;
  if(g==='headshot') return 'photos';
  if(p==='blog') return 'blog';
  if(p==='publications') return g==='pdf'?'papers':g==='slides'?'slides':g==='video'?'videos':'images';
  if(p==='gallery' || p==='hero' || p==='identity' || p==='identity:basic') return g==='image'?'photos':'documents';
  if(p==='documents' || (p==='settings' && g==='pdf')) return 'documents';
  if(p==='news' || p==='media' || p==='highlights') return 'news';
  if(p==='software') return 'tools';
  return {image:'images', pdf:'documents', slides:'slides', video:'videos'}[g] || 'documents';
}
function takeFolder(kind){ const f=UP.folder; UP.folder=null; return f!=null ? f : autoFolder(kind); }
async function uploadFile(file, kind, cb, name){
  const fd=new FormData(); fd.append('csrf',CSRF); fd.append('kind',kind); fd.append('file',file); if(name) fd.append('name',name); fd.append('folder',takeFolder(kind));
  toast('Uploading…');
  try{
    const r=await fetch('upload.php',{method:'POST',body:fd});
    const j=await r.json();
    if(j.ok){ cb(j.url); toast('Uploaded ✓'); } else toast('Error: '+(j.error||'upload failed'));
  }catch(e){ toast('Upload failed'); }
}
// Same as uploadFile, but hands the whole JSON answer to cb (the profile-photo upload returns photoSet).
async function uploadFileFull(file, kind, extra, cb){
  const fd=new FormData(); fd.append('csrf',CSRF); fd.append('kind',kind); fd.append('file',file);
  Object.keys(extra||{}).forEach(k=>fd.append(k,extra[k]));
  if(!(extra && ('replace' in extra || 'folder' in extra))) fd.append('folder',takeFolder(kind));
  toast('Uploading…');
  try{
    const r=await fetch('upload.php',{method:'POST',body:fd});
    const j=await r.json();
    if(j.ok){ cb(j); toast('Uploaded ✓'); } else toast('Error: '+(j.error||'upload failed'));
  }catch(e){ toast('Upload failed'); }
}
window.onPickBodyImage=(fi)=>{
  const f=fi.files[0]; if(!f) return;
  const box=fi.closest('.blogimg');
  const ta=fi.closest('.item').querySelector('textarea[data-k="body"]');
  uploadFile(f,'image',url=>{
    const md=`\n![](${url})\n`;
    const start=(ta.selectionStart!=null)?ta.selectionStart:ta.value.length;
    const end=(ta.selectionEnd!=null)?ta.selectionEnd:start;
    ta.value = ta.value.slice(0,start) + md + ta.value.slice(end);
    ta.selectionStart=ta.selectionEnd=start+md.length;
    ta.dispatchEvent(new Event('input',{bubbles:true}));
    // Show the caption box for this image; typing there writes the caption into the image line.
    const cb=box.querySelector('.capbox'), cap=box.querySelector('.bi_cap');
    cb.hidden=false; cap.value=''; cap.dataset.url=url; cap.dataset.prev=''; cap.focus();
  });
  fi.value='';
};
window.onBodyCaption=(inp)=>{
  const url=inp.dataset.url; if(!url) return;
  const ta=inp.closest('.item').querySelector('textarea[data-k="body"]'); if(!ta) return;
  const next=String(inp.value||'').replace(/[\[\]\n]/g,' ');
  const old='!['+(inp.dataset.prev||'')+']('+url+')';
  const i=ta.value.lastIndexOf(old); if(i<0) return;
  ta.value=ta.value.slice(0,i)+'!['+next+']('+url+')'+ta.value.slice(i+old.length);
  inp.dataset.prev=next; markDirty();
};
window.onPickImage=(fi)=>{
  const f=fi.files[0]; if(!f) return;
  const wrap=fi.closest('.imgfield');
  const txt=wrap.querySelector('input[data-k]');
  uploadFile(f,'image',url=>{
    txt.value=url;
    let thumb=wrap.querySelector('img.thumb');
    if(!thumb){ thumb=document.createElement('img'); thumb.className='thumb'; wrap.appendChild(thumb); }
    thumb.src=url;
    // A blog cover: note its size (coverWidth / coverHeight), so the post page reserves the space.
    const it=fi.closest('.item'), cw=it&&it.querySelector('input[data-k="coverWidth"]'), ch=it&&it.querySelector('input[data-k="coverHeight"]');
    if(txt.dataset.k==='cover') coverChanged(it,url);
    mark();
  });
  fi.value='';
};
// A new blog cover (uploaded or typed): the old smaller copies (coverSrcset) belong to the old
// picture, so clear them, and take the width and height from the new file.
function coverChanged(it,url){
  if(!it) return;
  const cw=it.querySelector('input[data-k="coverWidth"]'), ch=it.querySelector('input[data-k="coverHeight"]'), cs=it.querySelector('input[data-k="coverSrcset"]');
  if(cs) cs.value='';
  if(cw) cw.value=''; if(ch) ch.value='';
  if(url && cw && ch){ const im=new Image(); im.onload=()=>{ if(im.naturalWidth&&im.naturalHeight){ cw.value=String(im.naturalWidth); ch.value=String(im.naturalHeight); mark(); } }; im.src=url; }
}
document.addEventListener('change',e=>{
  const t=e.target;
  if(t && t.matches && t.matches('.imgfield input[data-k="cover"]')){ coverChanged(t.closest('.item'),(t.value||'').trim()); mark(); }
});
window.onPickMedia=(fi,kind)=>{
  const f=fi.files[0]; if(!f) return;
  const wrap=fi.closest('.imgfield');
  const txt=wrap.querySelector('input[data-k]');
  const it=fi.closest('.item'); const t=it && it.querySelector('input[data-k="slug"]');
  uploadFile(f,kind,url=>{ txt.value=url; mark(); },(t&&t.value?t.value:'')+'-'+kind);
  fi.value='';
};
window.onPickPdf=(fi)=>{
  const f=fi.files[0]; if(!f) return;
  const wrap=fi.closest('.imgfield');
  const txt=wrap.querySelector('input[data-k]');
  // Named after the paper (owner-name-<slug>-….pdf), like the other documents.
  const it=fi.closest('.item'); const sl=it&&it.querySelector('input[data-k="slug"]'); const ti=it&&it.querySelector('[data-k="title"]');
  const nm=(sl&&sl.value.trim())||(ti?autoSlug(ti.value):'');
  uploadFile(f,'pdf',url=>{ txt.value=url; },nm||undefined);
  fi.value='';
};

// Fetch an article's title from its URL and fill in the Title (and Outlet, if empty).
window.fetchTitle=async(btn)=>{
  const item=btn.closest('.item');
  const urlInput=btn.parentNode.querySelector('input[data-k]');
  const url=(urlInput.value||'').trim();
  if(!url){ toast('Enter the article URL first'); return; }
  toast('Fetching title…');
  try{
    const r=await fetch('fetchtitle.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({csrf:CSRF,url})});
    const j=await r.json();
    if(!j.ok){ toast('Error: '+(j.error||'could not fetch')); return; }
    const t=item.querySelector('input[data-k="title"]'); if(t){ t.value=j.title; t.dispatchEvent(new Event('input',{bubbles:true})); }
    const o=item.querySelector('input[data-k="outlet"]'); if(o && !o.value.trim() && j.siteName){ o.value=j.siteName; o.dispatchEvent(new Event('input',{bubbles:true})); }
    toast('Title fetched ✓');
  }catch(e){ toast('Network error'); }
};

// ---- Page Layout ----
function sectionOff(id){ return hiddenSet.has(id) || (SECTION_SOURCES[id] ? SECTION_SOURCES[id].every(k=>hiddenSet.has(k)) : false); }
function renderLayout(){
  layoutOrder=normLayout(layoutOrder);
  const movable=layoutOrder.filter(id=>id!=='contact');
  // What hiding a section does to the Latest list next to your photo (same rule as the website).
  const LNOTE={news:'Hiding News also takes its items out of the Latest list next to your photo.',
    awards:'Awards you ticked for the Latest list stay there when this is hidden.',
    experience:'Roles and talks you ticked for the Latest list stay there when this is hidden.'};
  const row=(id,label,acts,off)=>`<div class="item" data-lid="${escA(id)}" style="display:flex;justify-content:space-between;align-items:center;gap:10px;${off?'opacity:.5':''}">`+
    `<b style="color:${off?'#6b6f85':'#7ec8e3'}">${escA(label)}${off?' <span style="font-weight:400;font-size:12px">(hidden)</span>':''}${LNOTE[id]?`<span class="layoutnote">${escA(LNOTE[id])}</span>`:''}</b><span class="acts">${acts}</span></div>`;
  const showBtn=(id,off)=>`<button class="mv" title="${off?'Show on website':'Hide from website'}" data-id="${escA(id)}" onclick="toggleHidden(this.dataset.id)">${off?'Show':'Hide'}</button>`;
  app().innerHTML = `<h2>Page Layout</h2><p class="lead">Pick which homepage sections show and their order. Contact always stays last.</p>`+
    `<div>`+
    movable.map((id,i)=>{ const isCustom=!SECTION_LABELS[id]; const off=isCustom?hiddenSet.has(id):sectionOff(id); return row(id,(isCustom?'Custom: ':'')+sectionLabel(id),showBtn(id,off)+
      `<button class="mv" title="Move up" aria-label="Move ${escA(sectionLabel(id))} up" data-id="${escA(id)}" onclick="moveSection(this.dataset.id,-1)" ${i===0?'disabled':''}>↑</button>`+
      `<button class="mv" title="Move down" aria-label="Move ${escA(sectionLabel(id))} down" data-id="${escA(id)}" onclick="moveSection(this.dataset.id,1)" ${i===movable.length-1?'disabled':''}>↓</button>`,off); }).join('')+
    (()=>{ const off=sectionOff('contact'); return row('contact',SECTION_LABELS.contact,showBtn('contact',off),off); })()+
    `</div>`+
    `<div class="bar"><button class="primary" onclick="saveLayout()">Save</button> <button onclick="resetLayout()">Reset to recommended order</button></div>`;
  decorate();
}
window.moveSection=(id,dir)=>{
  const list=normLayout(layoutOrder).filter(x=>x!=='contact');
  const i=list.indexOf(id), j=i+dir; if(i<0||j<0||j>=list.length) return;
  [list[i],list[j]]=[list[j],list[i]];
  layoutOrder=normLayout(list); renderLayout(); markDirty();
};
window.resetLayout=()=>{
  if(!confirm('Put the built-in sections back in the recommended order? Your own sections go after them, and nothing is shown or hidden. Click Save to keep it.')) return;
  layoutOrder=normLayout([...DEFAULT_ORDER, ...customSections.map(c=>c.id)]); renderLayout(); markDirty();
};
window.toggleHidden=(id)=>{
  if(!sectionOff(id)){ hiddenSet.add(id); renderLayout(); markDirty(); return; }
  hiddenSet.delete(id);
  // Un-hide the older keys that still hide it, but never the shared "about" key for Experience
  // (that would also show Research); removing leadership/service is enough there.
  const src=(SECTION_SOURCES[id]||[]).filter(k=>!(id!=='research' && k==='about' && (SECTION_SOURCES[id]||[]).length>1));
  if(sectionOff(id)) src.forEach(k=>hiddenSet.delete(k));
  renderLayout(); markDirty();
};
window.saveLayout=async()=>{
  const ord=layoutForSave(), hid=[...hiddenSet];
  const a=await apiSave('sectionOrder',ord), b=await apiSave('sectionsHidden',hid);
  if(a.ok) DATA.sectionOrder=ord; if(b.ok) DATA.sectionsHidden=hid;
  if(!(a.signedOut||b.signedOut)) toast((a.ok&&b.ok)?'Layout & visibility saved ✓':('Error: '+((a.ok?b.error:a.error)||'failed')));
  if(a.live||b.live) homeSnapshot();
  return !!(a.ok&&b.ok);
};

// ---- Site settings ----
const SLIDER_SECTIONS=[['portfolio','Publications'],['leadership','Leadership'],['service','Service'],['highlights','Achievements'],['pictures','Pictures'],['references','References']];
function chk(id,on,label,help){ return `<label style="display:flex;align-items:center;gap:8px;text-transform:none;font-size:14px;color:#e8e8ef;margin-top:10px"><input type="checkbox" id="${id}" style="width:auto" ${on?'checked':''}> ${label}</label>`+(help?`<small>${help}</small>`:''); }
function heroLinksDefault(s){ s=s||DATA.settings||{}; return (Array.isArray(s.heroLinks)?s.heroLinks:['scholar','linkedin','github','email']); } // a saved empty list means no icons
function newsAwardsOn(s){ s=s||DATA.settings||{}; return s.newsShowAwards==null || String(s.newsShowAwards).trim()==='' || isTrue(s.newsShowAwards); }
function renderSettings(){
  const s = Object.assign({sliderSeconds:11,resumeUrl:'',sliderPerSection:{},themePrompt:true,blogInNav:true}, DATA.settings||{});
  const per = s.sliderPerSection||{};
  app().innerHTML = `<h2>Site Settings</h2><p class="lead intro">Switches for the whole site. Most of them also sit on the page they belong to.</p>`+
    `<div class="item" data-part="nav"><div class="item-head"><b>Top menu and display</b></div>`+
    chk('st_bloginnav', s.blogInNav!==false, 'Show "Blog" in the top menu', 'On by default. The Blog page says "Posts coming soon" until you publish a post (untick Draft on a post).')+
    chk('st_themeprompt', s.themePrompt!==false, 'Ask first-time visitors to choose light or dark display', 'A small prompt in the corner. It never shows again once a visitor picks or closes it. The menu switch is always there.')+
    `</div>`+
    `<div class="item" data-part="latest"><div class="item-head"><b>Latest list (next to your photo)</b></div>`+
    chk('st_showlatest', s.showLatest!==false, 'Show the Latest list next to your photo', 'Choose its items below. If nothing is chosen, the list is hidden.')+
    `<label for="st_latestcount">How many items the Latest list shows (1 to 3)</label><input id="st_latestcount" type="number" min="1" max="3" value="${escA(Math.min(3,Math.max(1,parseInt(s.latestCount,10)||2)))}" oninput="const b=document.querySelector('[data-latest-pick]'); if(b) b.outerHTML=lpHtml();">`+
    lpHtml()+
    `</div>`+
    `<div class="item" data-part="herolinks"><div class="item-head"><b>Icons under your name</b></div>`+
    `<label for="st_herolinks">Icons under your name, in order. Use names from Profile links, separated by commas, and 'email' for your email. Leave it empty to show no icons.</label><input id="st_herolinks" value="${escA(heroLinksDefault(s).join(', '))}" placeholder="scholar, linkedin, github, email">`+
    `<small>Each icon uses the link and label from Profile links. Hidden links are skipped. Names you can use: ${PLATFORMS.join(', ')}.</small>`+
    `</div>`+
    `<div class="item" data-part="news"><div class="item-head"><b>News</b></div>`+
    chk('st_newsawards', newsAwardsOn(s), 'Keep award and role news items in News', 'On: News items you wrote about an award or a new role stay in News (an exact repeat shows once). Off: News leaves them out, because Awards &amp; Honors and Experience already show them. Awards are never copied into News by themselves.')+
    `</div>`+
    `<div class="item" data-part="tags"><div class="item-head"><b>Research topics</b></div>`+
    `<p class="lead" style="margin:4px 0">The topics you can tick on each paper. The short tag shows on the site. The long name is optional and explains a short form, for example AI4SE means AI for Software Engineering. Renaming a tag here does not rename it on papers that already use it.</p>`+
    `<div id="st_tags">`+tagVocab().map(tagRow).join('')+`</div>`+
    `<button onclick="document.getElementById('st_tags').insertAdjacentHTML('beforeend',tagRow({tag:'',label:''}));markDirty()">+ Add tag</button>`+
    `</div>`+
    `<div class="item" data-part="mltags"><div class="item-head"><b>AI and ML topics</b></div>`+
    `<p class="lead" style="margin:4px 0">A second set of topics on each paper, so readers from machine learning find your papers. On the site they join the research topics in one keyword row per paper. The Publications page filter keeps them apart. Same rules as above.</p>`+
    `<div id="st_mltags">`+mlVocab().map(tagRow).join('')+`</div>`+
    `<button onclick="document.getElementById('st_mltags').insertAdjacentHTML('beforeend',tagRow({tag:'',label:''}));markDirty()">+ Add topic</button>`+
    `</div>`+
    `<details class="more item" data-part="topicorder"><summary>Order of topics for search engines and AI tools (rarely needed)</summary>`+
    `<label for="st_areatags">Research topics, in order (tags from the list above, separated by commas)</label><input id="st_areatags" value="${escA((Array.isArray(s.areaTags)&&s.areaTags.length?s.areaTags:DEFAULT_AREA_TAGS).join(', '))}">`+
    `<label for="st_mlareatags">AI and ML topics, in order (topics from the list above, separated by commas)</label><input id="st_mlareatags" value="${escA((Array.isArray(s.mlAreaTags)&&s.mlAreaTags.length?s.mlAreaTags:DEFAULT_ML_AREA_TAGS).join(', '))}">`+
    `<small>These lists are not shown on your pages. They set the order of your topics in the text that search engines and AI tools read. Narrow tags, such as Benchmark or Tool, can stay off these lists and still work as tags and filters.</small>`+
    `</details>`+
    `<div data-part="seo">`+seoFieldsHtml(s.seo)+seoPagesHtml(s.seo)+`</div>`+
    `<details class="more item imgfield" data-part="resume"><summary>Old CV link, used only when CV and documents has no CV</summary>`+
    `<label for="st_resume">CV file (PDF)</label>`+
    `<div class="uprow"><input data-k="resume" id="st_resume" value="${escA(s.resumeUrl)}" placeholder="/uploads/resume.pdf"><button type="button" class="up" onclick="this.nextElementSibling.click()">Upload PDF</button><input type="file" accept="application/pdf" hidden onchange="onPickResume(this)"></div>`+
    (s.resumeUrl?`<small>Current: <a href="${escA(s.resumeUrl)}" target="_blank" rel="noopener">${escA(s.resumeUrl)}</a></small>`:'')+
    `<small>Use CV and documents instead. This link is used only when that page has no CV.</small>`+
    `</details>`+
    `<details class="notused item" data-part="older"><summary>Not used by the current site (kept for safety)</summary>`+
    `<label for="st_slider">Default slider speed, in seconds</label><input id="st_slider" type="number" min="2" max="60" value="${escA(s.sliderSeconds||11)}">`+
    SLIDER_SECTIONS.map(([id,label])=>`<label>${label}</label><input class="st_per" data-sec="${id}" type="number" min="2" max="60" placeholder="default (${s.sliderSeconds||11})" value="${escA(per[id]||'')}">`).join('')+
    chk('st_yearchart', s.showYearChart!==false, 'Show the "Publications per year" bar chart')+
    chk('st_graph', s.showResearchGraph!==false, 'Show the "What I work on" research graph')+
    `</details>`+
    `<div class="bar"><button class="primary" onclick="saveSettings()">Save Settings</button></div>`;
}
// "scholar, LinkedIn, x" -> known platform names, lower case, no repeats.
function parseHeroLinks(txt){ const seen={}; return String(txt||'').split(',').map(x=>x.trim().toLowerCase()).filter(x=>x && PLATFORMS.indexOf(x)>=0 && !seen[x] && (seen[x]=1)); }
function readVocabRows(sel){ const seen={}; return [...document.querySelectorAll(sel+' [data-tg]')].map(r=>({tag:r.querySelector('[data-tgt]').value.trim(),label:r.querySelector('[data-tgl]').value.trim()})).filter(t=>t.tag && !seen[t.tag] && (seen[t.tag]=1)); }
// "A, B (x, y), C" -> known names first (longest match), then plain comma split for the rest.
function splitKnown(txt, known){
  const out=[]; let rest=String(txt||'');
  known.slice().sort((a,b)=>b.length-a.length).forEach(k=>{ const i=rest.toLowerCase().indexOf(k.toLowerCase()); if(k && i>=0){ out.push([i,k]); rest=rest.slice(0,i)+' '.repeat(k.length)+rest.slice(i+k.length); } });
  rest.split(',').forEach(x=>{ const t=x.trim(); if(t) out.push([String(txt).indexOf(t),t]); });
  const seen={}; return out.sort((a,b)=>a[0]-b[0]).map(x=>x[1]).filter(t=>!seen[t.toLowerCase()] && (seen[t.toLowerCase()]=1));
}
function tagRow(t){ t=t||{}; return `<div class="row" data-tg style="align-items:center;gap:8px"><input data-tgt value="${escA(t.tag)}" placeholder="Tag, e.g. AI4SE" style="width:170px"><input data-tgl value="${escA(t.label)}" placeholder="Long label (optional)" style="flex:1"><button class="mv" title="Move up" onclick="moveEl(this,'[data-tg]',-1)">↑</button><button class="mv" title="Move down" onclick="moveEl(this,'[data-tg]',1)">↓</button><button class="del" onclick="if(confirm('Remove this tag from the list? Papers that use it keep it until you untick it.')) this.closest('[data-tg]').remove()">✕</button></div>`; }
window.onPickResume=(fi)=>{ const f=fi.files[0]; if(!f) return; uploadFile(f,'resume',url=>{ document.getElementById('st_resume').value=url; },'cv'); fi.value=''; };
// Saves the settings section. Every control that is on this page is read; anything not on this
// page keeps its stored value, so a small copy of a switch on another page never changes the rest.
window.saveSettings=(opts)=>{
  opts=opts||{};
  const el=id=>document.getElementById(id);
  const chkOr=(id,old)=>el(id)?el(id).checked:old;
  const valOr=(id,old)=>el(id)?el(id).value.trim():old;
  const per={};
  document.querySelectorAll('.st_per').forEach(i=>{ const n=parseInt(i.value); if(n>0) per[i.dataset.sec]=n; });
  // Merge into the stored settings so keys this page doesn't show (e.g. maintenance) are kept.
  const base=(DATA.settings && typeof DATA.settings==='object' && !Array.isArray(DATA.settings)) ? DATA.settings : {};
  const data=Object.assign({}, base, {
    sliderSeconds: el('st_slider') ? (parseInt(el('st_slider').value)||11) : base.sliderSeconds,
    sliderPerSection: document.querySelector('.st_per') ? per : base.sliderPerSection,
    resumeUrl: valOr('st_resume', base.resumeUrl),
    showYearChart: chkOr('st_yearchart', base.showYearChart), showResearchGraph: chkOr('st_graph', base.showResearchGraph),
    blogInNav: chkOr('st_bloginnav', base.blogInNav), themePrompt: chkOr('st_themeprompt', base.themePrompt),
    heroLinks: el('st_herolinks') ? parseHeroLinks(el('st_herolinks').value) : base.heroLinks,
    showLatest: chkOr('st_showlatest', base.showLatest), newsShowAwards: chkOr('st_newsawards', base.newsShowAwards),
    latestCount: el('st_latestcount') ? Math.min(3,Math.max(1,parseInt(el('st_latestcount').value,10)||2)) : base.latestCount,
    tagVocabulary: el('st_tags') ? readVocabRows('#st_tags') : base.tagVocabulary,
    mlTopicVocabulary: el('st_mltags') ? readVocabRows('#st_mltags') : base.mlTopicVocabulary,
    // A comma inside a tag (e.g. "Task Arithmetic (TIES, DARE)") is not split: entries are matched against the lists.
    areaTags: el('st_areatags') ? splitKnown(v('st_areatags'), readVocabRows('#st_tags').map(t=>t.tag)) : base.areaTags,
    mlAreaTags: el('st_mlareatags') ? splitKnown(v('st_mlareatags'), readVocabRows('#st_mltags').map(t=>t.tag)) : base.mlAreaTags,
    seo: el('st_seo') ? readSeoFields(base.seo) : base.seo});
  if(el('st_seo') && !Object.keys(data.seo).length) delete data.seo;
  Object.keys(data).forEach(k=>{ if(data[k]===undefined) delete data[k]; });
  DATA.settings=data; return postSection('settings',data,opts.label||pageToast('settings','Settings'));
};

// ---- Search & sharing (homepage <title>, description, social preview) ----
const SEO_FIELDS=[['title','Homepage title (browser tab and search results; about 60 characters or fewer)',60],['description','Homepage description (search results; about 160 characters or fewer)',160],
  ['ogTitle','Title when shared on social media',90],['ogDescription','Description when shared on social media',200],['twitterTitle','Title when shared on X (Twitter)',70],['twitterDescription','Description when shared on X (Twitter)',200],
  ['imageAlt','What the sharing image shows (read aloud to people who cannot see it)',200]];
function seoFieldsHtml(seo){
  seo=(seo&&typeof seo==='object')?seo:{};
  return `<div class="item" id="st_seo"><div class="item-head"><b>Homepage in search results and shared links</b></div>`+
    `<p class="lead" style="margin:4px 0">Leave a box empty to keep the built-in text. Each paper page makes its own title from the paper.</p>`+
    SEO_FIELDS.map(([k,l,n])=>`<label for="seo_${k}">${l}</label><input id="seo_${k}" data-seo="${k}" maxlength="400" value="${escA(seo[k]||'')}" oninput="this.nextElementSibling.textContent=this.value.length+' / ${n}'"><small>${String(seo[k]||'').length} / ${n}</small>`).join('')+
    `<div class="imgfield"><label for="seo_image">Sharing image (shown when any page is shared; empty uses your photo from Top of the page)</label><div class="uprow"><input id="seo_image" data-seo="image" value="${escA(seo.image||'')}" placeholder="/uploads/img-….jpg"><button type="button" class="up" onclick="this.nextElementSibling.click()">Upload image</button><input type="file" accept="image/*" hidden onchange="onPickSeoImage(this)"></div></div>`+
    `</div>`;
}
const SEO_PAGES=[['publications','Publications page (/publications/)','Publications | your name','Publications by your name on … with BibTeX.'],['faq','Research FAQ page (/faq/)','Research FAQ: Code Clones and LLMs | your name','Answers on clone benchmarks, …'],
  ['about','About page (/about/)','About your name: Biography, Education, Awards','Biography of your name …'],['photos','Photos page (/photos/)','Photos | your name','Photos of your name …'],['blog','Blog (/blog/)','Blog | your name','Research notes … Posts by your name …'],
  ['leadership','Leadership page (/leadership/)','Leadership and service | your name','Leadership and service of your name: …'],['privacy','Privacy page (/privacy/)','Privacy | your name',"What your name's website collects about visitors, and how to ask about your data."]];
function seoPagesHtml(seo){
  seo=(seo&&typeof seo==='object')?seo:{}; const P=(seo.pages&&typeof seo.pages==='object')?seo.pages:{};
  const ka=Array.isArray(seo.knowsAbout)?seo.knowsAbout.join('\n'):String(seo.knowsAbout||'');
  return `<div class="item" id="st_seop"><div class="item-head"><b>Other pages in search results and shared links</b></div>`+
    `<p class="lead" style="margin:4px 0">Titles and descriptions of your other pages. An empty box uses the built-in text (the grey example).</p>`+
    SEO_PAGES.map(([k,l,pt,pd])=>{ const x=(P[k]&&typeof P[k]==='object')?P[k]:{}; return `<fieldset style="border:1px solid #2d324b;border-radius:8px;margin:10px 0;padding:8px 12px"><legend style="color:#7ec8e3;font-size:13px">${l}</legend>`+
      `<label for="seop_${k}_title">Title (about 60 characters)</label><input id="seop_${k}_title" data-seop="${k}.title" maxlength="200" value="${escA(x.title||'')}" placeholder="${escA(pt)}">`+
      (k!=='blog'?`<label for="seop_${k}_ogTitle">Title when shared (optional; empty uses the title)</label><input id="seop_${k}_ogTitle" data-seop="${k}.ogTitle" maxlength="200" value="${escA(x.ogTitle||'')}">`:'')+
      `<label for="seop_${k}_description">Description (about 160 characters)</label><input id="seop_${k}_description" data-seop="${k}.description" maxlength="400" value="${escA(x.description||'')}" placeholder="${escA(pd)}"></fieldset>`; }).join('')+
    `<label for="seo_websiteDescription">Short description of the whole website for search engines (empty uses "Research website of your name: publications, software and contact.")</label><input id="seo_websiteDescription" data-seo="websiteDescription" maxlength="300" value="${escA(seo.websiteDescription||'')}">`+
    `<label for="seo_knows">Topics you work on, one per line, for search engines. The topics of your papers are added by themselves. Empty uses the built-in list.</label><textarea id="seo_knows" style="min-height:120px" placeholder="Code clones&#10;Code clone detection&#10;…">${escA(ka)}</textarea>`+
    `</div>`;
}
window.onPickSeoImage=(fi)=>{ const f=fi.files[0]; if(!f) return; uploadFile(f,'image',url=>{ document.getElementById('seo_image').value=url; }); fi.value=''; };
// Starts from what is stored and changes only the keys that have a box on this page, so a value
// set another way (a backup, an update) is kept.
function readSeoFields(stored){
  const o=(stored && typeof stored==='object' && !Array.isArray(stored)) ? JSON.parse(JSON.stringify(stored)) : {};
  document.querySelectorAll('#st_seo [data-seo], #st_seop [data-seo]').forEach(i=>{ const t=i.value.trim(); if(t) o[i.dataset.seo]=t; else delete o[i.dataset.seo]; });
  const pages=(o.pages && typeof o.pages==='object' && !Array.isArray(o.pages)) ? o.pages : {};
  document.querySelectorAll('#st_seop [data-seop]').forEach(i=>{ const t=i.value.trim(); const [pg,f]=i.dataset.seop.split('.');
    if(t){ if(!pages[pg] || typeof pages[pg]!=='object') pages[pg]={}; pages[pg][f]=t; }
    else if(pages[pg] && typeof pages[pg]==='object'){ delete pages[pg][f]; if(!Object.keys(pages[pg]).length) delete pages[pg]; } });
  if(Object.keys(pages).length) o.pages=pages; else delete o.pages;
  const kn=document.getElementById('seo_knows');
  if(kn){ const ka=kn.value.split(/\r?\n/).map(x=>x.trim()).filter(Boolean); if(ka.length) o.knowsAbout=ka; else delete o.knowsAbout; }
  return o;
}

// ---- Public pages & SEO: status of the live pages, preview links, cache rebuild, static switch ----
const SEOP={data:null,err:'',busy:false};
async function seoCall(action,extra){
  const r=await fetch('index.php?action='+action,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(Object.assign({csrf:CSRF},extra||{}))});
  return r.json();
}
function renderSeo(){
  const d=SEOP.data&&SEOP.data.status;
  const when=t=>t?new Date(t*1000).toLocaleString():'not yet';
  const links=['/sitemap.xml','/llms.txt','/llms-full.txt','/publications/','/publications.md','/faq/','/faq.md','/about/','/photos/','/blog/','/'];
  let h=`<h2>Public pages check</h2><p class="lead intro">Your server builds every public page, and the files search engines and AI tools read, from what you save here. A paper, post or photo you add gets its own page at once. This page only shows whether that is working.</p>`;
  if(SEOP.err) h+=`<p class="lead" style="color:#ff6b6b">${escA(SEOP.err)}</p>`;
  if(!d){ h+=`<p class="lead">Loading…</p>`; app().innerHTML=h; decorate(); if(!SEOP.busy && !SEOP.err){ SEOP.busy=true; seoCall('seo_status').then(j=>{ SEOP.busy=false; if(j.ok) SEOP.data=j; else SEOP.err=j.error||'Could not read the status'; if(current==='seo') renderSeo(); }).catch(()=>{ SEOP.busy=false; SEOP.err='Network error'; if(current==='seo') renderSeo(); }); } return; }
  const ok=d.serveOn && d.build.ok;
  h+=`<div class="item"><div class="item-head"><b>Status</b></div>`+
    `<p class="lead" style="margin:4px 0;color:${ok?'#7ee3a1':'#e0b867'}">${d.staticSwitch?'Serving the build\'s static copies (emergency switch is on).':!d.build.ok?'Serving the build\'s static copies: '+escA(d.build.error||''):'Live: pages are made from the database.'}</p>`+
    `<small>PHP ${escA(d.php||'?')}${d.phpOk===false?' <span style="color:#e0b867">(8.1 or newer recommended; 7.4 and 8.0 work)</span>':''}${d.cacheOk===false?' · <span style="color:#ff6b6b">no writable cache folder (api/cache/seo): static copies are served</span>':''} · Website build: ${escA(d.build.builtAt||'unknown')} · content version ${escA(d.fp||'unknown')} · cache built ${when(d.cacheBuiltAt)}${d.renderMs!=null?' in '+d.renderMs+' ms':''} · ${d.files} files${d.dbError?' · <span style="color:#ff6b6b">database unreachable at the last check (the last good version is served)</span>':''}${d.writable?'':' · <span style="color:#e0b867">web root not writable: 404.html and maintenance.html keep the build version</span>'}</small></div>`;
  const hm=d.home||{};
  const hmText={current:'up to date (React’s rendering of the current content)',stale:'from an earlier save: updating it now…',build:'from the website build (no save since the upload)',unknown:'unknown'}[hm.state]||'unknown';
  h+=`<div class="item"><div class="item-head"><b>Homepage text for search engines and readers without JavaScript</b></div><p class="lead" style="margin:4px 0;color:${hm.state==='current'||hm.state==='build'?'#7ee3a1':'#e0b867'}">${escA(hmText)}${hm.at?' · '+escA(new Date(hm.at).toLocaleString()):''}</p>`+
    `<small>After every save this page renders the homepage in the background and sends it to the server (keep the admin open a few seconds after saving). Visitors with JavaScript always see the newest content.</small>`+
    `<div style="margin-top:6px"><button onclick="seoHomeNow()">Update homepage text now</button></div></div>`;
  h+=`<div class="item"><div class="item-head"><b>Open the generated files</b></div><p style="display:flex;flex-wrap:wrap;gap:8px 16px;margin:6px 0">`+links.map(u=>`<a href="${u}" target="_blank" rel="noopener" style="color:#7ec8e3">${u}</a>`).join('')+`</p><small>Each paper and post also has a "View page ↗" link in its editor.</small></div>`;
  const w=d.warnings||[];
  h+=`<div class="item"><div class="item-head"><b>Notes on the content (${w.length})</b></div>`+(w.length?`<ul style="margin:6px 0 0 18px;padding:0;font-size:13px;color:#c7cad8">`+w.slice(0,40).map(x=>`<li>${escA(x)}</li>`).join('')+`</ul>`:`<small>None.</small>`)+`<small>These do not block anything (for example a paper without an abstract). A paper that would break the pages (no title, year or venue, or the same page address as another paper) cannot be saved.</small></div>`;
  if((d.errors||[]).length) h+=`<details class="more item"><summary>Technical messages (only needed when something looks wrong)</summary><pre style="white-space:pre-wrap;font-size:12px;color:#a2a5b9;margin:8px 0 0">${escA(d.errors.join('\n'))}</pre></details>`;
  h+=`<div class="bar"><button class="primary" onclick="seoRebuild()" ${SEOP.busy?'disabled':''}>Rebuild cache now</button>`+
    `<button onclick="seoStatic(${!d.staticSwitch})" ${SEOP.busy?'disabled':''}>${d.staticSwitch?'Serve live pages again':'Serve build copies only (emergency)'}</button></div>`+
    `<small>The emergency switch makes the site show the pages from your last website upload, until you switch back. It creates the empty file <code>/.seo-static</code>.</small>`;
  app().innerHTML=h; decorate();
}
window.seoRebuild=async()=>{ SEOP.busy=true; renderSeo(); try{ const j=await seoCall('seo_rebuild'); SEOP.busy=false; if(j.ok){ SEOP.data=j; toast(j.result&&j.result.ok?'Cache rebuilt ✓':'Rebuild failed: '+((j.result&&j.result.error)||'')); } else toast('Error: '+(j.error||'failed')); }catch(e){ SEOP.busy=false; toast('Network error'); } renderSeo(); };
window.seoStatic=async(on)=>{ if(on && !confirm('Serve the pages from the last uploaded build (your saves will not show on them until you switch back)?')) return; SEOP.busy=true; renderSeo(); try{ const j=await seoCall('seo_static',{on}); SEOP.busy=false; if(j.ok){ SEOP.data=j; toast(on?'Static copies on':'Live pages on'); } else toast('Error: '+(j.error||'failed')); }catch(e){ SEOP.busy=false; toast('Network error'); } renderSeo(); };

// ---- Headings (full list, plus the small heading box on each page) ----
function hMerged(id){ const H=(DATA.headings && typeof DATA.headings==='object' && !Array.isArray(DATA.headings)) ? DATA.headings : {}; return Object.assign({}, DEFAULT_HEADINGS[id]||{}, (H[id] && typeof H[id]==='object') ? H[id] : {}); }
function hBuiltin(id,k){ const x=(HEXTRA[id]||[]).find(e=>e[0]===k); if(x && x[2]) return x[2]; const d=DEFAULT_HEADINGS[id]||{}; return d[k]||''; }
function hField(id,k,label,val,hint,phOver){
  const ph=phOver||hBuiltin(id,k), fid='hd_'+id+'_'+k;
  const ctl=H_AREA[k] ? `<textarea id="${fid}" placeholder="${escA(ph)}">${escA(val)}</textarea>` : `<input id="${fid}" value="${escA(val)}" placeholder="${escA(ph)}">`;
  return `<label for="${fid}">${escA(label)}${hint?`<span class="hint">${escA(hint)}</span>`:''}</label>${ctl}`;
}
function renderHeadings(){
  const block=id=>{
    const s=HSECTIONS.find(x=>x.id===id)||{id,label:id}; const h=hMerged(id);
    const used=[], unused=[];
    if(HS_NAV_USED[id]) used.push(hField(id,'nav','Name in the top menu',h.nav)); else unused.push(hField(id,'nav','Menu name',h.nav));
    used.push(hField(id,'title','Heading',h.title));
    if(SUBTITLE_USE[id]) used.push(hField(id,'subtitle',SUBTITLE_USE[id],h.subtitle)); else unused.push(hField(id,'subtitle','Description',h.subtitle));
    (HEXTRA[id]||[]).forEach(([k,lab])=>used.push(hField(id,k,lab,h[k])));
    if(id==='references'){ used.push(hField(id,'note','Extra note under References',h.note)); unused.push(hField(id,'mentors','Mentors line',h.mentors)); }
    unused.unshift(hField(id,'badge','Badge',h.badge));
    return `<div class="item" id="hdb_${id}"><div class="item-head"><b>${escA(s.label)}</b></div>`+used.join('')+
      `<details class="notused"><summary>Not used by the current site (kept for safety)</summary>${unused.join('')}</details></div>`;
  };
  let html = `<h2>All headings</h2><p class="lead intro">Every heading and menu name on the site. Most pages of this admin also have a small heading box at the top for their own headings.</p>`+
    `<p class="ro">Leave a box empty to use the built-in text (shown in grey).</p>`+FMT_HINT;
  HS_GROUPS.forEach(([title,ids])=>{ html += `<h3 class="hgroup">${escA(title)}</h3>`+ids.map(block).join(''); });
  html += `<details class="notused"><summary>Not used by the current site (kept for safety)</summary>`+HS_UNUSED.map(block).join('')+`</details>`;
  html += `<div class="bar"><button class="primary" onclick="saveHeadings()">Save all headings</button></div>`;
  app().innerHTML = html;
}
// Saves the headings section. A block with any of its boxes on this page is written in full (boxes
// not on this page keep the stored or built-in text, exactly as a full save would write them);
// a block with no box on this page is left exactly as stored.
window.saveHeadings=(opts)=>{
  opts=opts||{};
  const stored=(DATA.headings && typeof DATA.headings==='object' && !Array.isArray(DATA.headings)) ? DATA.headings : {};
  const out=JSON.parse(JSON.stringify(stored));
  const pv=(elId,fallback)=>{ const el=document.getElementById(elId); return el ? el.value.trim() : String(fallback==null?'':fallback).trim(); };
  HSECTIONS.forEach(s=>{
    const id=s.id;
    if(!document.querySelector('[id^="hd_'+id+'_"]')) return;
    const merged=hMerged(id);
    const f={};
    ['nav','badge','title','subtitle'].forEach(k=>{ f[k]=pv('hd_'+id+'_'+k, merged[k]); });
    (HEXTRA[id]||[]).forEach(([k])=>{ f[k]=pv('hd_'+id+'_'+k, merged[k]); });
    if(id==='references'){ f.note=pv('hd_references_note', merged.note); f.mentors=pv('hd_references_mentors', merged.mentors); }
    out[id]=Object.assign({}, (stored[id] && typeof stored[id]==='object') ? stored[id] : {}, f);
  });
  DATA.headings=out; return postSection('headings',out,opts.label||pageToast('headings','Headings'));
};
// What the site really shows for a heading (some old stored texts are ignored by the site).
function hShown(id,k){
  const val=String(hMerged(id)[k]||'').trim();
  if(id==='leadership' && k==='title' && (!val || /^university governance\s*(&|and)\s*leadership$/i.test(val))) return 'Leadership & Service';
  if(id==='service' && k==='title' && (!val || /^reviewing\s*(&|and)\s*service$/i.test(val))) return 'Reviewing';
  if(id==='skills' && k==='title' && (!val || /^methods\s*(&|and)\s*tools$/i.test(val))) return 'Skills & Methods';
  return val || hBuiltin(id,k);
}
// ==== Heading boxes ====
function headBox(P){
  if(!P || !P.heads || !P.heads.length) return '';
  const [b0,f0]=P.heads[0];
  const fields=P.heads.map(([b,f,lab])=>{
    const val=hMerged(b)[f], shown=hShown(b,f);
    // An old stored text the site ignores: show the box empty, with what the site shows as the placeholder.
    const ignored = String(val||'').trim() && shown!==String(val||'').trim() && (f==='title');
    return ignored ? hField(b,f,lab,'','Empty: the site shows "'+shown+'". Type a new heading to change it.',shown) : hField(b,f,lab,val,'');
  }).join('');
  return `<details class="headbox"${P.headOpen?' open':''}><summary>Heading on the site: <b>"${escA(hShown(b0,f0))}"</b><span class="chg">(change)</span></summary>`+
    fields+`<small>Leave a box empty to use the built-in text. The heading is saved with the main Save button below.</small></details>`;
}

// ---- Research graph (any number of nodes) ----
function rgNodes(){
  if(Array.isArray(DATA.research&&DATA.research.nodes)) return DATA.research.nodes.map(n=> typeof n==='string'?{label:n,main:false}:{label:n.label||'',main:!!n.main});
  const r=DATA.research||{};
  const hubs=Array.isArray(r.hubs)?r.hubs:['Code Clones','Large Language Models'];
  const leaves=Array.isArray(r.leaves)?r.leaves:['Clone Detection','Cross-language Clones','Green AI','Clone Refactoring'];
  return [...hubs.map(l=>({label:l,main:true})), ...leaves.map(l=>({label:l,main:false}))];
}
function rgRow(n){ n=n||{}; return `<div class="row" data-rg style="align-items:center;gap:8px"><input data-rgl value="${escA(n.label)}" placeholder="Topic label" style="flex:1"><label style="display:flex;align-items:center;gap:5px;margin:0;text-transform:none;white-space:nowrap;color:#7ec8e3;font-size:13px"><input type="checkbox" data-rgm ${n.main?'checked':''} style="width:auto"> Main</label><button class="del" onclick="this.closest('[data-rg]').remove()">✕</button></div>`; }
function rtRow(t){ t=t||{}; const pl=Array.isArray(t.paper_slugs)&&t.paper_slugs.length?t.paper_slugs:t.papers; const ps=Array.isArray(pl)?pl.join(', '):String(pl||'');
  const kw=Array.isArray(t.keywords)?t.keywords.join(', '):String(t.keywords||'');
  const known=['id','title','label','papers','paper_slugs','summary','keywords','key_result']; const extra={}; Object.keys(t).forEach(k=>{ if(known.indexOf(k)<0) extra[k]=t[k]; });
  return `<div class="item" data-rt data-id="${escA(t.id||'')}" data-extra="${escA(JSON.stringify(extra))}"><label>Theme (card title)</label><input data-rtt value="${escA(t.title||t.label||'')}" placeholder="e.g. Clone detection in the LLM era">`+
    `<label>Summary: one sentence under the title (true to the papers' abstracts)</label><input data-rts value="${escA(t.summary||'')}" placeholder="e.g. Do clone detectors and benchmarks hold up when code is written by AI?">`+
    `<label>Key result (optional, one line, numbers exactly as in the published abstract)</label><input data-rtr value="${escA(t.key_result||'')}" placeholder="e.g. Up to 81% lower CO2 emissions while keeping about 98% of clone-detection accuracy.">`+
    `<label>Keyword chips: 3 or 4, separated by commas (plain text, not links)</label><input data-rtk value="${escA(kw)}" placeholder="e.g. Code Clones, Program Comprehension, LLM-Generated Code">`+
    `<label>Papers in this theme (page addresses of the papers, separated by commas)<span class="hint">Each one shows as a short venue link on the card, like "ICSME '25". Use "Add a paper" to pick one.</span></label><input data-rtp value="${escA(ps)}" placeholder="e.g. gptclonebench, mergese">`+paperPick()+
    `<button class="del" onclick="this.closest('[data-rt]').remove()">Remove theme</button></div>`; }
function renderResearch(){
  const R=DATA.research||{};
  const also=Array.isArray(R.also)?R.also.join(', '):'';
  app().innerHTML = `<h2>Research</h2>`+FMT_HINT+
    `<div class="item"><label for="rs_statement" style="margin-top:0">Research statement<span class="hint">Two or three sentences at the top of the Research section: the questions you work on, how, and why it matters. Do not repeat your intro at the top of the page.</span></label><textarea id="rs_statement" style="min-height:110px">${escA(R.statement)}</textarea></div>`+
    `<h3 style="margin-top:28px;font-size:17px">Research themes</h3><p class="lead">The theme cards in the Research section. They also show on the About page and the Publications page. Link each theme to its papers.</p>`+
    `<div id="rtRows">`+(Array.isArray(R.themes)?R.themes:[]).map(rtRow).join('')+`</div>`+
    `<button onclick="addRtRow()">+ Add theme</button>`+
    `<label for="rs_also" style="margin-top:16px">"Also" line: other papers (page addresses, separated by commas)</label><input id="rs_also" value="${escA(also)}" placeholder="e.g. llms-threat-programming-platforms, paper-author-ranking">`+paperPick()+
    `<details class="notused" style="margin-top:20px"><summary>Not used by the current site (kept for safety)</summary>`+
    `<p class="lead">Research graph from the old design. Tick <b>Main</b> for the big circles. It is saved with the statement and themes.</p>`+
    `<div id="rgNodes">`+rgNodes().map(rgRow).join('')+`</div>`+
    `<button onclick="addRgNode()">+ Add topic</button></details>`+
    `<div class="bar"><button class="primary" onclick="saveResearch()">Save Research</button></div>`;
}
// "Add a paper" picker: appends the paper's address to the comma list just before it.
function paperPick(){ const ps=pubSlugs(); if(!ps.length) return '';
  return `<select class="pick" aria-label="Add a paper" onchange="pickPaper(this)" style="margin-top:6px"><option value="">Add a paper…</option>`+ps.map(p=>`<option value="${escA(p.slug)}">${escA(p.title.slice(0,80))}</option>`).join('')+`</select>`; }
window.pickPaper=(sel)=>{ const val=sel.value; sel.value=''; if(!val) return; let inp=sel.previousElementSibling; while(inp && inp.tagName!=='INPUT') inp=inp.previousElementSibling; if(!inp) return;
  const cur=inp.value.split(/[,\n]/).map(x=>x.trim()).filter(Boolean); if(cur.indexOf(val)<0) cur.push(val); inp.value=cur.join(', '); markDirty(); };
window.addRgNode=()=>{ document.getElementById('rgNodes').insertAdjacentHTML('beforeend', rgRow({})); markDirty(); };
window.addRtRow=()=>{ document.getElementById('rtRows').insertAdjacentHTML('beforeend', rtRow({})); openLast('#rtRows','[data-rt]'); markDirty(); };
window.saveResearch=()=>{
  const nodes=[...document.querySelectorAll('#rgNodes [data-rg]')].map(r=>({label:r.querySelector('[data-rgl]').value.trim(), main:r.querySelector('[data-rgm]').checked})).filter(n=>n.label);
  const themes=[...document.querySelectorAll('#rtRows [data-rt]')].map(r=>{
    const title=r.querySelector('[data-rtt]').value.trim();
    const papers=r.querySelector('[data-rtp]').value.split(/[,\n]/).map(x=>x.trim()).filter(Boolean);
    const id=r.getAttribute('data-id')||title.toLowerCase().replace(/[^a-z0-9]+/g,'-').replace(/^-+|-+$/g,'');
    let extra={}; try{ extra=JSON.parse(r.getAttribute('data-extra')||'{}')||{}; }catch(_){ extra={}; }
    const q=(sel)=>{ const el=r.querySelector(sel); return el?el.value.trim():''; };
    const keywords=q('[data-rtk]').split(',').map(x=>x.trim()).filter(Boolean);
    const t=Object.assign(extra,{id,title,summary:q('[data-rts]'),key_result:q('[data-rtr]'),keywords,papers});
    ['summary','key_result'].forEach(k=>{ if(!t[k]) delete t[k]; }); if(!t.keywords.length) delete t.keywords;
    return t;
  }).filter(t=>t.title);
  // Keep any other keys (older hubs/leaves) so nothing is lost.
  const also=v('rs_also').split(/[,\n]/).map(x=>x.trim()).filter(Boolean);
  const data=Object.assign({}, DATA.research||{}, {nodes, themes, statement:v('rs_statement'), also}); DATA.research=data; return postSection('research',data,'Research');
};

// ---- Documents (CV, statements): {items:[{label,url,kind}]} ----
const DOC_KINDS=[['cv','CV'],['resume','Resume'],['research_statement','Research statement'],['teaching_statement','Teaching statement'],['edi_statement','EDI statement (equity, diversity and inclusion)'],['diversity_statement','Diversity statement'],['teaching_portfolio','Teaching portfolio'],['publication_list','Publication list'],['cover_letter','Cover letter'],['other','Other (any label)']];
const DEFAULT_DOCUMENTS={items:[{label:'CV',url:'',kind:'cv'},{label:'Research Statement',url:'',kind:'research_statement'},{label:'Teaching Statement',url:'',kind:'teaching_statement'}]};
function listOf(sec,key,def){ const d=DATA[sec]; if(d && Array.isArray(d[key])) return d[key]; if(Array.isArray(d)) return d; return def[key]; }
function docRow(d){
  d=d||{label:'',url:'',kind:'other'};
  const opts=DOC_KINDS.map(([k,l])=>`<option value="${k}" ${d.kind===k?'selected':''}>${l}</option>`).join('')+(d.kind && !DOC_KINDS.some(([k])=>k===d.kind)?`<option value="${escA(d.kind)}" selected>${escA(d.kind)}</option>`:'');
  const hid=d.hidden===true||/^(true|yes|1)$/i.test(String(d.hidden||''));
  return `<div class="item imgfield" data-doc data-extra="${escA(JSON.stringify(Object.fromEntries(Object.entries(d).filter(([k])=>!['label','url','kind','hidden'].includes(k)))))}" style="${hid?'opacity:.6':''}">`+
    `<div class="item-head"><b>${escA(d.label||'Document')}</b><span class="acts"><button class="mv" title="Move up" onclick="moveEl(this,'[data-doc]',-1)">↑</button><button class="mv" title="Move down" onclick="moveEl(this,'[data-doc]',1)">↓</button><button class="del" onclick="if(confirm('Remove this document from the list?')) this.closest('[data-doc]').remove()">Remove</button></span></div>`+
    `<label>Button label</label><input data-df="label" value="${escA(d.label)}" placeholder="e.g. CV">`+
    `<label>Kind</label><select data-df="kind">${opts}</select>`+
    `<label>File link (leave empty to hide the button)</label>`+
    `<div class="uprow"><input data-df="url" data-k="url" value="${escA(d.url)}" placeholder="/uploads/… (upload a PDF) or https://…"><button type="button" class="up" onclick="this.nextElementSibling.click()">Upload PDF</button><input type="file" accept="application/pdf" hidden onchange="onPickDoc(this)"></div>`+
    (d.url?`<small>Current: <a href="${escA(d.url)}" target="_blank" rel="noopener">${escA(d.url)}</a>. To replace it, click <b>Upload PDF</b> again and save. The new file gets a new address, so nobody sees the old copy.</small>`:'<small>No file yet, so this button is hidden on the site.</small>')+
    `<label style="display:flex;align-items:center;gap:8px;text-transform:none;font-size:14px;color:#e8e8ef;margin-top:8px"><input type="checkbox" data-df="hidden" style="width:auto" ${hid?'checked':''} onchange="this.closest('[data-doc]').style.opacity=this.checked?'.6':''"> Hide this document from the site</label><small>It stays in this list for later. Anyone who already has the file's link can still open it.</small>`+
    `</div>`;
}
function renderDocuments(){
  const f=Object.assign({}, DEFAULT_FOOTER, DATA.footer||{});
  app().innerHTML=`<h2>Documents</h2><p class="lead">Upload your CV and statements as PDF files. Tick Hide to keep a file off the site without deleting it.</p>`+
    (DATA.documents?'':`<p class="lead" style="color:#e0b867">Documents are not saved yet; the rows below are the defaults. Saving stores them.</p>`)+
    `<p class="ro">The first document is the main button. Files can be up to 20 MB${UPLOAD_LIMITS && UPLOAD_LIMITS.upload_max_filesize ? ' (your server accepts up to '+escA(UPLOAD_LIMITS.upload_max_filesize)+' per file)' : ''}.</p>`+
    `<div id="docList">`+listOf('documents','items',DEFAULT_DOCUMENTS).map(docRow).join('')+`</div>`+
    `<button onclick="document.getElementById('docList').insertAdjacentHTML('beforeend',docRow());openLast('#docList','[data-doc]');markDirty()">+ Add document</button>`+
    `<p class="ro">The top menu button says "${escA(f.cvNavLabel||'CV')}" and the footer link says "${escA(f.cvLabel||'CV (PDF)')}". Change these words on <button type="button" class="linkbtn" onclick="navGo('footer')">Footer</button>.</p>`+
    ((DATA.settings&&DATA.settings.resumeUrl)?`<p class="ro">An old CV link is also set in <button type="button" class="linkbtn" onclick="navGo('settings')">All site settings</button>. It is used only when this page has no CV.</p>`:'')+
    `<div class="bar"><button class="primary" onclick="saveDocuments()">Save Documents</button></div>`;
}
window.onPickDoc=(fi)=>{
  const f=fi.files[0]; if(!f) return;
  const row=fi.closest('[data-doc]'); const txt=row.querySelector('[data-df="url"]');
  const lab=(row.querySelector('[data-df="label"]').value||row.querySelector('[data-df="kind"]').value||'document');
  uploadFile(f,'pdf',url=>{ txt.value=url; },lab);
  fi.value='';
};
window.moveEl=(btn,sel,dir)=>{ const el=btn.closest(sel); if(dir<0){ const p=el.previousElementSibling; if(p&&p.matches(sel)) el.parentNode.insertBefore(el,p); } else { const n=el.nextElementSibling; if(n&&n.matches(sel)) el.parentNode.insertBefore(n,el); } };
window.saveDocuments=()=>{
  const items=[...document.querySelectorAll('#docList [data-doc]')].map(el=>{
    const g=k=>{ const n=el.querySelector('[data-df="'+k+'"]'); return n?n.value.trim():''; };
    let extra={}; try{ extra=JSON.parse(el.dataset.extra||'{}')||{}; }catch(e){ extra={}; }
    const o=Object.assign(extra,{label:g('label'),url:g('url'),kind:g('kind')||'other'});
    if(el.querySelector('[data-df="hidden"]').checked) o.hidden=true;
    return o;
  }).filter(d=>d.label||d.url);
  const bad=items.find(d=>d.url && !/^(\/|https:\/\/)/i.test(d.url));
  if(bad){ toast('Links must start with / or https://'); return false; }
  const data=Object.assign({}, (DATA.documents && !Array.isArray(DATA.documents))?DATA.documents:{}, {items});
  DATA.documents=data; return postSection('documents',data,'Documents');
};

// ---- Software & Data: {items:[{name,description,url,code_url,paper_slug,kind}]} ----
const SW_KINDS=['tool','benchmark','dataset'];
// Shipped with the website build; shown until the section exists in the database, so a first save keeps it.
const DEFAULT_SOFTWARE = {"items": [{"name": "MergeSE", "description": "Open-source CLI and web tool for training-free merging of Hugging Face encoder checkpoints, with inspect, merge, evaluate and export steps for software engineering classification tasks.", "url": "https://mergese.usask.ca", "code_url": "https://github.com/srlabUsask/MergeSE", "artifact_url": "https://doi.org/10.5281/zenodo.21797312", "paper_slug": "mergese", "publication_kind": "tool", "kind": "tool"}, {"name": "GPTCloneBench", "description": "Benchmark of 37,149 true semantic clone pairs, 19,288 false semantic pairs and 20,770 cross-language clone pairs in Java, C, C# and Python, built from SemanticCloneBench and GPT-3.", "url": "", "code_url": "https://github.com/srlabUsask/GPTCloneBench", "dataset_url": "https://doi.org/10.5281/zenodo.8259987", "paper_slug": "gptclonebench", "publication_kind": "benchmark", "kind": "benchmark"}]};
const DEFAULT_SKILLS = {"groups": [{"group": "Research methods", "items": ["Code clone detection and clone benchmark construction", "Model merging (Task Arithmetic, TIES, DARE-TIES, WUDI, PCB)", "Model compression (neural architecture search, structured pruning, quantization, knowledge distillation)", "Empirical software engineering studies", "Prompt engineering for code generation"]}, {"group": "Machine learning", "items": ["Python", "PyTorch", "Hugging Face Transformers and Datasets", "Pre-trained code models (CodeBERT, UniXcoder)", "ONNX export", "Optuna", "CodeCarbon"]}, {"group": "Tools and infrastructure", "items": ["Flask", "Docker", "JavaScript", "Clone detectors: NiCad, PMD/CPD, Simian, Deckard, CloneWorks, StoneDetector"]}]};
const SW_KEYS=['name','description','url','code_url','dataset_url','artifact_url','paper_slug','publication_kind','kind','hidden'];
// Paper types the site never lists as a tool or benchmark paper (same rule as the website).
const SW_NOT_TOOL_PAPER=['doctoral_symposium','thesis','poster'];
function swPaper(slug){ const s=slugOf(slug); if(!s) return null;
  return (Array.isArray(DATA.publications)?DATA.publications:[]).find(p=>p && slugOf(p.slug||p.title)===s) || null; }
function swPaperType(p){ if(p.type) return String(p.type).toLowerCase();
  return (/^\s*a poster\b/i.test(p.description||'') || /\bposter\b/i.test(p.title||'')) ? 'poster' : ''; }
function pubSlugs(){ return (Array.isArray(DATA.publications)?DATA.publications:[]).map(p=>({slug:p.slug||'',title:p.title||''})).filter(p=>p.slug); }
function swRow(x){
  x=x||{publication_kind:'tool'};
  const pk=x.publication_kind||x.kind||'tool';
  const kinds=SW_KINDS.map(k=>`<option value="${k}" ${pk===k?'selected':''}>${k} paper</option>`).join('')+(SW_KINDS.indexOf(pk)<0?`<option value="${escA(pk)}" selected>${escA(pk)} (older value)</option>`:'');
  const slugs=pubSlugs(); const known=slugs.some(p=>p.slug===x.paper_slug);
  const popts=`<option value="">(no paper: a tool of its own)</option>`+slugs.map(p=>`<option value="${escA(p.slug)}" ${p.slug===x.paper_slug?'selected':''}>${escA(p.slug)}: ${escA(p.title.slice(0,70))}</option>`).join('')+
    ((x.paper_slug && !known)?`<option value="${escA(x.paper_slug)}" selected>${escA(x.paper_slug)} (not found in Publications)</option>`:'');
  const hid=x.hidden===true||/^(true|yes|1)$/i.test(String(x.hidden||''));
  const extra=Object.fromEntries(Object.entries(x).filter(([k])=>SW_KEYS.indexOf(k)<0));
  return `<div class="item" data-sw data-extra="${escA(JSON.stringify(extra))}" style="${hid?'opacity:.6':''}">`+
    `<div class="item-head"><b>${escA(x.name||'New entry')}</b><span class="acts"><button class="mv" title="Move up" onclick="moveEl(this,'[data-sw]',-1)">↑</button><button class="mv" title="Move down" onclick="moveEl(this,'[data-sw]',1)">↓</button><button class="del" onclick="if(confirm('Remove this entry?')) this.closest('[data-sw]').remove()">Remove</button></span></div>`+
    `<label>Name</label><input data-wf="name" value="${escA(x.name)}">`+
    `<label>Its own paper<span class="hint">Pick the paper about it. A tool without a paper also shows, when it has a live tool address below.</span></label><select data-wf="paper_slug">${popts}</select>`+
    `<label>Kind of paper</label><select data-wf="publication_kind">${kinds}</select>`+
    `<label>Description (one or two factual sentences)</label><textarea data-wf="description">${escA(x.description)}</textarea>`+
    `<label>Live tool address (optional)<span class="hint">Where people can use the tool online. Shows as "Live tool". A GitHub address shows as "Code".</span></label><input data-wf="url" value="${escA(x.url)}" placeholder="https://…">`+
    `<label>Code repository or package (optional)<span class="hint">Shows as "Code"; a PyPI link shows as "Python package".</span></label><input data-wf="code_url" value="${escA(x.code_url)}" placeholder="https://github.com/…">`+
    `<label>Dataset (optional, e.g. a Zenodo DOI link)<span class="hint">Shows as "Dataset".</span></label><input data-wf="dataset_url" value="${escA(x.dataset_url)}" placeholder="https://doi.org/10.5281/zenodo.…">`+
    `<label>Archived release (optional, e.g. a Zenodo DOI link)<span class="hint">Shows as "Replication package".</span></label><input data-wf="artifact_url" value="${escA(x.artifact_url)}" placeholder="https://doi.org/10.5281/zenodo.…">`+
    `<label style="display:flex;align-items:center;gap:8px;text-transform:none;font-size:14px;color:#e8e8ef;margin-top:8px"><input type="checkbox" data-wf="hidden" style="width:auto" ${hid?'checked':''} onchange="this.closest('[data-sw]').style.opacity=this.checked?'.6':''"> Hide from the site</label><small>It stays in this list for later.</small>`+
    `</div>`;
}
function renderSoftware(){
  app().innerHTML=`<h2>Tools &amp; Benchmarks</h2>`+
    `<p class="ro">Only add a tool, benchmark or dataset that has its own paper, like MergeSE or GPTCloneBench. Code and replication packages of other papers go on that paper in Publications.</p>`+
    (DATA.software?'':`<p class="lead" style="color:#e0b867">Tools &amp; Benchmarks is not saved yet. The rows below are the list built into the site; saving stores them.</p>`)+
    `<div id="swList">`+listOf('software','items',DEFAULT_SOFTWARE).map(swRow).join('')+`</div>`+
    `<button onclick="document.getElementById('swList').insertAdjacentHTML('beforeend',swRow());openLast('#swList','[data-sw]');markDirty()">+ Add tool</button>`+
    `<div class="bar"><button class="primary" onclick="saveSoftware()">Save Tools &amp; Benchmarks</button></div>`;
}
window.saveSoftware=()=>{
  const items=[...document.querySelectorAll('#swList [data-sw]')].map(el=>{
    const g=k=>{ const n=el.querySelector('[data-wf="'+k+'"]'); return n?n.value.trim():''; };
    const pk=g('publication_kind')||'tool';
    let extra={}; try{ extra=JSON.parse(el.getAttribute('data-extra')||'{}')||{}; }catch(_){ extra={}; }
    const o=Object.assign({}, extra, {name:g('name'),description:g('description'),url:g('url'),code_url:g('code_url'),dataset_url:g('dataset_url'),artifact_url:g('artifact_url'),paper_slug:g('paper_slug'),publication_kind:pk,kind:pk});
    Object.keys(o).forEach(k=>{ if(o[k]==='' && ['dataset_url','artifact_url'].indexOf(k)>=0) delete o[k]; });
    const h=el.querySelector('[data-wf="hidden"]'); if(h && h.checked) o.hidden=true; else delete o.hidden;
    return o;
  }).filter(x=>x.name);
  // The site leaves out a row it cannot list, so say so now. Hidden rows are not checked.
  const shown=items.filter(x=>!x.hidden);
  // Without a paper, only a tool with its own website shows.
  const noPaper=shown.find(x=>!x.paper_slug && !(x.publication_kind==='tool' && /^https?:\/\//i.test(x.url||'')));
  if(noPaper){ toast('"'+noPaper.name+'": choose its paper, or give the live tool address'); return false; }
  const lost=shown.find(x=>x.paper_slug && !swPaper(x.paper_slug));
  if(lost){ toast('"'+lost.name+'": its paper "'+lost.paper_slug+'" is not in Publications. Choose another paper, or tick Hide from the site.'); return false; }
  const notTool=shown.find(x=>x.paper_slug && SW_NOT_TOOL_PAPER.indexOf(swPaperType(swPaper(x.paper_slug)))>=0);
  if(notTool){ toast('"'+notTool.name+'": its paper is a thesis, poster or doctoral symposium paper, which the site does not list here. Choose its own tool or benchmark paper.'); return false; }
  const badUrl=items.find(x=>['url','code_url','dataset_url','artifact_url'].some(k=>x[k] && !/^https?:\/\//i.test(x[k])));
  if(badUrl){ toast('Links must start with https:// ("'+badUrl.name+'")'); return false; }
  const data=Object.assign({}, (DATA.software && !Array.isArray(DATA.software))?DATA.software:{}, {items});
  DATA.software=data; return postSection('software',data,'Tools & Benchmarks');
};

// ---- Methods & tools: {groups:[{group,items[]}]} ----
function skRow(g){
  g=g||{group:'',items:[]};
  return `<div class="item" data-sk>`+
    `<div class="item-head"><b>${escA(g.group||'New group')}</b><span class="acts"><button class="mv" title="Move up" onclick="moveEl(this,'[data-sk]',-1)">↑</button><button class="mv" title="Move down" onclick="moveEl(this,'[data-sk]',1)">↓</button><button class="del" onclick="if(confirm('Remove this group?')) this.closest('[data-sk]').remove()">Remove</button></span></div>`+
    `<label>Group name</label><input data-kf="group" value="${escA(g.group)}" placeholder="e.g. Research methods">`+
    `<label>Items, one per line</label><textarea data-kf="items" style="min-height:120px">${escA((Array.isArray(g.items)?g.items:[]).join('\n'))}</textarea>`+
    `</div>`;
}
function renderSkills(){
  app().innerHTML=`<h2>Skills &amp; Methods</h2>`+
    `<p class="ro">List only methods and tools that your papers and code show you used. The homepage shows up to 3 groups.</p>`+
    (DATA.skills?'':`<p class="lead" style="color:#e0b867">Skills &amp; Methods are not saved yet. The groups below are the list built into the site; saving stores them.</p>`)+
    `<div id="skList">`+listOf('skills','groups',DEFAULT_SKILLS).map(skRow).join('')+`</div>`+
    `<button onclick="document.getElementById('skList').insertAdjacentHTML('beforeend',skRow());openLast('#skList','[data-sk]');markDirty()">+ Add group</button>`+
    `<div class="bar"><button class="primary" onclick="saveSkills()">Save Skills &amp; Methods</button></div>`;
}
window.saveSkills=()=>{
  const groups=[...document.querySelectorAll('#skList [data-sk]')].map(el=>({
    group:el.querySelector('[data-kf="group"]').value.trim(),
    items:el.querySelector('[data-kf="items"]').value.split(/\r?\n/).map(x=>x.trim()).filter(Boolean)
  })).filter(g=>g.group && g.items.length);
  const data=Object.assign({}, (DATA.skills && !Array.isArray(DATA.skills))?DATA.skills:{}, {groups});
  DATA.skills=data; return postSection('skills',data,'Skills & Methods');
};

// ---- Custom sections (user-added, block-based) ----
function normBlocks(s){
  if(Array.isArray(s.blocks)) return s.blocks;
  if(s.type==='cards') return [{type:'cards',cards:s.cards||[]}];
  if(s.body!==undefined) return [{type:'text',text:s.body||''}];
  return [{type:'text',text:''}];
}
function collectCustom(){
  const out=[];
  document.querySelectorAll('#customList > [data-cs]').forEach(el=>{
    const g=(k)=>{ const n=el.querySelector('[data-f="'+k+'"]'); return n?n.value.trim():''; };
    const blocks=[...el.querySelectorAll('[data-block]')].map(bl=>{
      const t=bl.dataset.btype;
      const bg=(k)=>{ const n=bl.querySelector('[data-bf="'+k+'"]'); return n?n.value.trim():''; };
      if(t==='image') return {type:'image', image:bg('image'), caption:bg('caption')};
      if(t==='cards') return {type:'cards', cards:[...bl.querySelectorAll('[data-card]')].map(cr=>{const cg=(k)=>{const n=cr.querySelector('[data-cf="'+k+'"]');return n?n.value.trim():'';};return {title:cg('title'),description:cg('description'),link:cg('link'),image:cg('image')};}).filter(c=>c.title||c.description||c.image)};
      return {type:'text', text:bg('text')};
    }).filter(b=> b.type==='text'?b.text : b.type==='image'?b.image : (b.cards&&b.cards.length));
    out.push({ id:el.dataset.id, nav:g('nav'), badge:g('badge'), title:g('title'), subtitle:g('subtitle'), blocks });
  });
  return out;
}
function cardEditor(c){
  c=c||{};
  return `<div class="item" data-card style="background:#0c0d16">`+
    `<div class="item-head"><b>Card</b><span class="acts"><button class="del" onclick="this.closest('[data-card]').remove()">Remove</button></span></div>`+
    `<label>Title</label><input data-cf="title" value="${escA(c.title)}">`+
    `<label>Description</label><textarea data-cf="description">${escA(c.description)}</textarea>`+
    `<label>Link (optional)</label><input data-cf="link" value="${escA(c.link)}" placeholder="https://…">`+
    `<div class="imgfield"><label>Image (optional)</label>`+
    `<div class="uprow"><input data-cf="image" data-k="image" value="${escA(c.image)}" oninput="mark()"><button type="button" class="up" onclick="this.nextElementSibling.click()">Upload</button><input type="file" accept="image/*" hidden onchange="onPickImage(this)"></div>`+
    (c.image?`<img class="thumb" src="${escA(c.image)}">`:'')+`</div></div>`;
}
function blockEditor(b){
  b=b||{type:'text'};
  const head=(name)=>`<div class="item-head"><b>${name}</b><span class="acts"><button class="mv" title="Move up" onclick="moveBlock(this,-1)">↑</button><button class="mv" title="Move down" onclick="moveBlock(this,1)">↓</button><button class="del" onclick="this.closest('[data-block]').remove()">Remove</button></span></div>`;
  if(b.type==='image'){
    return `<div class="item" data-block data-btype="image" style="background:#12131c">`+head('Image block')+
      `<div class="imgfield"><div class="uprow"><input data-bf="image" data-k="image" value="${escA(b.image)}" placeholder="Upload an image" oninput="mark()"><button type="button" class="up" onclick="this.nextElementSibling.click()">Upload</button><input type="file" accept="image/*" hidden onchange="onPickImage(this)"></div>${b.image?`<img class="thumb" src="${escA(b.image)}">`:''}</div>`+
      `<label>Caption (optional)</label><input data-bf="caption" value="${escA(b.caption)}"></div>`;
  }
  if(b.type==='cards'){
    return `<div class="item" data-block data-btype="cards" style="background:#12131c">`+head('Cards block')+
      `<div class="cardlist">`+((b.cards||[]).map(cardEditor).join(''))+`</div><button onclick="addCard(this)">+ Add card</button></div>`;
  }
  return `<div class="item" data-block data-btype="text" style="background:#12131c">`+head('Text block')+
    `<textarea data-bf="text" style="min-height:120px">${escA(b.text)}</textarea></div>`;
}
function sectionEditor(s){
  return `<div class="item" data-cs data-id="${escA(s.id)}">`+
    `<div class="item-head"><b>Section</b><span class="acts"><button class="del" data-id="${escA(s.id)}" onclick="removeCustom(this.dataset.id)">Remove section</button></span></div>`+
    `<label>Name in the top menu (optional)</label><input data-f="nav" value="${escA(s.nav)}">`+
    `<label>Heading</label><input data-f="title" value="${escA(s.title)}">`+
    `<label>Description</label><textarea data-f="subtitle">${escA(s.subtitle)}</textarea>`+
    `<details class="notused"><summary>Not used by the current site (kept for safety)</summary><label>Badge</label><input data-f="badge" value="${escA(s.badge)}"></details>`+
    `<h3 style="margin:14px 0 6px;color:#7ec8e3;font-size:14px">Content blocks</h3>`+
    `<div class="blocks">`+normBlocks(s).map(blockEditor).join('')+`</div>`+
    `<div style="display:flex;gap:8px;margin-top:8px"><button onclick="addBlock(this,'text')">+ Text</button><button onclick="addBlock(this,'image')">+ Image</button><button onclick="addBlock(this,'cards')">+ Cards</button></div>`+
    `</div>`;
}
function renderCustom(){
  app().innerHTML = `<h2>Custom Sections</h2><p class="lead intro">Build your own sections.</p><p class="ro">Stack <b>text</b>, <b>image</b> and <b>card</b> blocks in any order. You can move or hide these sections on Show or hide sections, like any other section.</p>`+FMT_HINT+
    `<div style="margin-bottom:14px"><button onclick="addCustom()">+ Add section</button></div>`+
    `<div id="customList">`+ (customSections.length ? customSections.map(sectionEditor).join('') : `<p class="lead">No sections yet. Add one above.</p>`) +`</div>`+
    `<div class="bar"><button class="primary" onclick="saveCustom()">Save Custom Sections</button></div>`;
  decorate();
}
window.addCard=(btn)=>{ btn.previousElementSibling.insertAdjacentHTML('beforeend', cardEditor({})); markDirty(); };
window.addBlock=(btn,type)=>{ btn.closest('[data-cs]').querySelector('.blocks').insertAdjacentHTML('beforeend', blockEditor({type})); markDirty(); };
window.moveBlock=(btn,dir)=>{ const bl=btn.closest('[data-block]'); if(dir<0){ const p=bl.previousElementSibling; if(p&&p.matches('[data-block]')) bl.parentNode.insertBefore(bl,p); } else { const n=bl.nextElementSibling; if(n&&n.matches('[data-block]')) bl.parentNode.insertBefore(n,bl); } };
window.addCustom=()=>{ customSections=collectCustom(); const id='custom-'+Date.now().toString(36)+Math.random().toString(36).slice(2,6); customSections.push({id,nav:'',badge:'',title:'',subtitle:'',blocks:[{type:'text',text:''}]}); renderCustom(); markDirty(); };
window.removeCustom=(id)=>{ customSections=collectCustom().filter(s=>s.id!==id); renderCustom(); markDirty(); };
window.saveCustom=async()=>{
  customSections=collectCustom();
  layoutOrder=normLayout(layoutOrder);
  const valid=new Set([...Object.keys(SECTION_LABELS), ...Object.keys(LEGACY_SECTIONS), ...customSections.map(s=>s.id)]);
  hiddenSet=new Set([...hiddenSet].filter(id=>valid.has(id)));
  const cs=JSON.parse(JSON.stringify(customSections)), ord=layoutForSave(), hid=[...hiddenSet];
  const a=await apiSave('customSections',cs), b=await apiSave('sectionOrder',ord), c=await apiSave('sectionsHidden',hid);
  if(a.ok) DATA.customSections=cs; if(b.ok) DATA.sectionOrder=ord; if(c.ok) DATA.sectionsHidden=hid;
  const bad=[a,b,c].find(x=>!x.ok);
  if(!(a.signedOut||b.signedOut||c.signedOut)) toast(!bad?'Custom sections saved ✓':('Error: '+(bad.error||'failed')));
  if(a.live||b.live||c.live) homeSnapshot();
  return !bad;
};

// ---- Social links (editable, add/hide/reorder) ----
// Platforms without their own logo (e.g. bluesky, mastodon) get the globe icon; "website" fits anything else.
const PLATFORMS=['linkedin','github','scholar','orcid','dblp','researchgate','semanticscholar','openalex','instagram','facebook','x','twitter','youtube','bluesky','mastodon','email','website'];
function socialRow(l){
  l=l||{platform:'linkedin',label:'',url:'',hidden:false};
  const opts=PLATFORMS.map(p=>`<option value="${p}" ${l.platform===p?'selected':''}>${p}</option>`).join('');
  return `<div class="item" data-soc style="${l.hidden?'opacity:.55':''}">`+
    `<div class="row" style="align-items:center;gap:8px">`+
    `<select data-sf="platform" style="width:130px">${opts}</select>`+
    `<input data-sf="label" value="${escA(l.label)}" placeholder="Label (e.g. LinkedIn)" style="flex:1">`+
    `<button class="mv" title="Move up" onclick="moveSoc(this,-1)">↑</button>`+
    `<button class="mv" title="Move down" onclick="moveSoc(this,1)">↓</button>`+
    `<button class="mv" title="Show/Hide" onclick="toggleSoc(this)">${l.hidden?'Show':'Hide'}</button>`+
    `<button class="del" onclick="this.closest('[data-soc]').remove()">✕</button>`+
    `</div>`+
    `<input data-sf="url" value="${escA(l.url)}" placeholder="https://… (or mailto: for email)" style="margin-top:8px">`+
    `<input type="hidden" data-sf="hidden" value="${l.hidden?'1':''}">`+
    `</div>`;
}
// Baked defaults — shown the first time this editor is opened (before a socials row
// exists in the DB), so a first Save can't wipe the links the live site already ships.
const DEFAULT_SOCIALS=[{"platform": "scholar", "label": "Google Scholar", "url": "https://scholar.google.com/citations?user=Vy_sw5UAAAAJ&hl=en", "hidden": false}, {"platform": "linkedin", "label": "LinkedIn", "url": "https://www.linkedin.com/in/palashranjanroy/", "hidden": false}, {"platform": "github", "label": "GitHub", "url": "https://github.com/Roy101", "hidden": false}, {"platform": "orcid", "label": "ORCID", "url": "https://orcid.org/0000-0001-9470-4233", "hidden": false}, {"platform": "dblp", "label": "dblp", "url": "https://dblp.org/pid/355/4465.html", "hidden": false}, {"platform": "researchgate", "label": "ResearchGate", "url": "https://www.researchgate.net/profile/Palash_Roy", "hidden": false}, {"platform": "x", "label": "X", "url": "https://x.com/Palash16355210", "hidden": false}, {"platform": "instagram", "label": "Instagram", "url": "https://www.instagram.com/checkoutroy/?hl=en", "hidden": true}, {"platform": "facebook", "label": "Facebook", "url": "https://www.facebook.com/pial.roy.3705/", "hidden": true}];
function socLinks(){ return (DATA.socials && Array.isArray(DATA.socials.links)) ? DATA.socials.links : DEFAULT_SOCIALS; }
function renderSocials(){
  app().innerHTML = `<h2>Social Links</h2><p class="lead">Your profiles. They show in Contact, in the footer and, if ticked on Top of the page, under your name.</p>`+
    `<p class="ro">Pick the site (it sets the small logo), add a label and the link. Use the arrows to reorder. A hidden link shows nowhere.</p>`+
    `<div id="socList">`+(socLinks().length?socLinks().map(socialRow).join(''):'')+`</div>`+
    `<button onclick="addSoc()">+ Add social link</button>`+
    `<div class="bar"><button class="primary" onclick="saveSocials()">Save Social Links</button></div>`;
}
window.addSoc=()=>{ document.getElementById('socList').insertAdjacentHTML('beforeend', socialRow({platform:'linkedin',label:'',url:'',hidden:false})); markDirty(); };
let SOC_MOVED=false;
window.moveSoc=(btn,dir)=>{ SOC_MOVED=true; markDirty(); const el=btn.closest('[data-soc]'); if(dir<0){const p=el.previousElementSibling; if(p&&p.matches('[data-soc]')) el.parentNode.insertBefore(el,p);} else {const n=el.nextElementSibling; if(n&&n.matches('[data-soc]')) el.parentNode.insertBefore(n,el);} };
window.toggleSoc=(btn)=>{ const el=btn.closest('[data-soc]'); const h=el.querySelector('[data-sf="hidden"]'); const now=h.value!=='1'; h.value=now?'1':''; el.style.opacity=now?'.55':''; btn.textContent=now?'Show':'Hide'; markDirty(); };
window.saveSocials=()=>{
  const links=[...document.querySelectorAll('#socList [data-soc]')].map(el=>{
    const g=(k)=>{ const n=el.querySelector('[data-sf="'+k+'"]'); return n?n.value.trim():''; };
    return { platform:g('platform'), label:g('label'), url:g('url'), hidden: el.querySelector('[data-sf="hidden"]').value==='1' };
  }).filter(l=>l.url);
  // manualOrder: the site keeps this order (set once a link was moved; otherwise a fixed platform order).
  const data={links}; if(SOC_MOVED || (DATA.socials && DATA.socials.manualOrder===true)) data.manualOrder=true;
  DATA.socials=data; return postSection('socials',data,pageToast('socials','Social links'));
};

// ---- Identity: name, name variants, ORCID, email, organisations, scholarly IDs ----
// Used by every page: the header and hero, /about/, paper pages, the search data (JSON-LD),
// llms.txt and the sharing previews. These are the built-in values (what the site shows while the
// section is not saved); the form starts from them, so saving without edits changes nothing.
const ID_DEFAULTS = {name:'Palash Ranjan Roy', givenName:'Palash', additionalName:'Ranjan', familyName:'Roy',
  alternateNames:['Palash Roy','Palash R. Roy','Palash R Roy','P. R. Roy','পলাশ রঞ্জন রায়'], publishedAs:'Palash Roy / Palash R. Roy', showPublishedAs:true,
  orcid:'0000-0001-9470-4233', email:'palash.roy@usask.ca', jobTitle:'PhD Researcher in Computer Science', pronoun:'he',
  summary:'PhD researcher in Computer Science at the University of Saskatchewan working on code clones (detection, benchmarks and refactoring), large language models for software engineering, compression of code language models, and model merging.',
  labsLine:'He works in the Software Research Lab (SRLab) and the Interactive Software Engineering and Analytics (iSE) Lab at the University of Saskatchewan, Canada, supervised by Dr. Kevin Schneider.',
  disambiguation:'Disambiguation: he is identified by ORCID 0000-0001-9470-4233, dblp 355/4465, OpenAlex A5058812722 and Semantic Scholar 2051272535. Other researchers named Palash Roy are different people.',
  fileSlug:'palash-ranjan-roy',
  identifiers:[{propertyID:'ORCID',value:'0000-0001-9470-4233',url:'https://orcid.org/0000-0001-9470-4233'},{propertyID:'dblp',value:'355/4465',url:'https://dblp.org/pid/355/4465.html'},{propertyID:'OpenAlex',value:'A5058812722',url:'https://openalex.org/A5058812722'},{propertyID:'Semantic Scholar',value:'2051272535',url:'https://www.semanticscholar.org/author/2051272535'},{propertyID:'Wikidata',value:'Q130853775',url:'https://www.wikidata.org/wiki/Q130853775'},{propertyID:'Google Scholar',value:'Vy_sw5UAAAAJ',url:'https://scholar.google.com/citations?user=Vy_sw5UAAAAJ'}],
  affiliation:[{id:'usask',type:'CollegeOrUniversity',name:'University of Saskatchewan',url:'https://www.usask.ca/',sameAs:'https://www.wikidata.org/wiki/Q1514848'}],
  memberOf:[{name:'Software Research Lab (SRLab)',url:'https://srlab.usask.ca/'},{name:'Interactive Software Engineering and Analytics (iSE) Lab',url:'https://ise.usask.ca/'}],
  alumniOf:[{id:'brac',name:'BRAC University',url:'https://www.bracu.ac.bd/',sameAs:'https://www.wikidata.org/wiki/Q4836325'},{name:'University of Saskatchewan'}]};
const ID_ORG_FIELDS={identifiers:[['propertyID','Site name (e.g. ORCID, dblp, Wikidata)'],['value','Your ID there'],['url','Profile link (https://…)']],
  affiliation:[['name','Organisation'],['url','Website'],['sameAs','Wikidata link (optional)']],
  memberOf:[['name','Lab or group'],['url','Website']],
  alumniOf:[['name','School (use the same name as an affiliation for the same place)'],['url','Website'],['sameAs','Wikidata link (optional)']]};
function idRow(kind,o){
  o=o||{}; const keep={}; Object.keys(o).forEach(k=>{ if(!ID_ORG_FIELDS[kind].some(([f])=>f===k)) keep[k]=o[k]; });
  return `<div class="row" data-idr="${kind}" data-keep="${escA(JSON.stringify(keep))}" style="flex-wrap:wrap">`+ID_ORG_FIELDS[kind].map(([f,ph])=>`<input data-f="${f}" value="${escA(o[f])}" placeholder="${escA(ph)}" aria-label="${escA(ph)}" style="flex:1;min-width:150px">`).join('')+
    `<button class="mv" title="Move up" onclick="moveEl(this,'[data-idr]',-1)">↑</button><button class="mv" title="Move down" onclick="moveEl(this,'[data-idr]',1)">↓</button><button class="del" onclick="this.closest('[data-idr]').remove()">✕</button></div>`;
}
function renderIdentity(){
  const d=Object.assign({}, ID_DEFAULTS, (DATA.identity && typeof DATA.identity==='object' && !Array.isArray(DATA.identity)) ? DATA.identity : {});
  const t=(id,lab,val,extra,hint)=>`<label for="${id}">${lab}${hint?`<span class="hint">${hint}</span>`:''}</label><input id="${id}" value="${escA(val)}" ${extra||''}>`;
  const part=(name,html)=>`<div data-part="${name}">${html}</div>`;
  const list=(kind,title,help)=>`<div class="item" data-part="${kind}"><div class="item-head"><b>${title}</b></div>${help?`<p class="lead" style="margin:4px 0">${help}</p>`:''}<div id="idl_${kind}">${(Array.isArray(d[kind])?d[kind]:[]).map(o=>idRow(kind,o)).join('')}</div><button onclick="document.getElementById('idl_${kind}').insertAdjacentHTML('beforeend',idRow('${kind}'));markDirty()">+ Add</button></div>`;
  app().innerHTML=`<h2>Identity</h2><p class="lead intro">Your name and profile details.</p>`+
    (DATA.identity?'':`<p class="lead" style="color:#e0b867">Your name details are not saved yet; the boxes show the built-in values. Saving stores them. Nothing on the site changes unless you edit a box.</p>`)+
    `<div class="item">`+
    part('name',t('id_name','Full name',d.name,'','In the header, at the top of the homepage and in page titles.'))+
    part('alt',`<label for="id_alt">Other spellings of your name, one per line<span class="hint">Used to bold your name in author lists.</span></label><textarea id="id_alt" style="min-height:110px">${escA((Array.isArray(d.alternateNames)?d.alternateNames:[]).join('\n'))}</textarea>`)+
    part('pub',t('id_pub',"'Published as' line",d.publishedAs,'','Shown at the top of the homepage, on the About page and on paper pages.')+
      `<label style="display:flex;align-items:center;gap:8px;font-size:14px;color:#e8e8ef;margin-top:8px"><input type="checkbox" id="id_showpub" style="width:auto" ${d.showPublishedAs!==false?'checked':''}> Show the "Published as" line</label>`)+
    part('email',t('id_email','Public email',d.email,'type="email"','In Contact, the footer and every page.'))+
    part('orcid',t('id_orcid','ORCID iD (like 0000-0001-2345-678X)',d.orcid,'pattern="\\d{4}-\\d{4}-\\d{4}-\\d{3}[\\dX]"'))+
    `</div>`+
    list('identifiers','Your profile pages for search engines (Google Scholar, ORCID, DBLP and others)','Shown on the About page under "Profiles and contact". Search engines also read them. Your Profile links are added by themselves.')+
    `<details class="more item" data-part="seofold"><summary>For search engines (rarely needed)</summary>`+
    `<p class="lead" style="margin:8px 0 0">Only search engines and AI tools read these. They are not shown on your pages.</p>`+
    part('names',`<div class="row" style="flex-wrap:wrap"><div style="flex:1;min-width:140px">${t('id_given','Given name',d.givenName)}</div><div style="flex:1;min-width:140px">${t('id_additional','Middle name',d.additionalName)}</div><div style="flex:1;min-width:140px">${t('id_family','Family name',d.familyName)}</div></div>`)+
    part('pronoun',`<label for="id_pronoun">Pronoun used in sentences made for you</label><select id="id_pronoun">${[['he','he / his'],['she','she / her'],['they','they / their']].map(([k,l])=>`<option value="${k}" ${d.pronoun===k?'selected':''}>${l}</option>`).join('')}</select>`)+
    part('job',t('id_job','Job title',d.jobTitle,'','Also used in the title of shared links.'))+
    part('summary',`<label for="id_summary">Summary: finishes the sentence "${escA(d.name)} is a …"</label><textarea id="id_summary">${escA(d.summary)}</textarea>`)+
    part('labs',`<label for="id_labs">Labs and supervisor sentence</label><textarea id="id_labs">${escA(d.labsLine)}</textarea>`)+
    part('dis',`<label for="id_dis">Which person you are (tells AI tools you are not another person with the same name)</label><textarea id="id_dis">${escA(d.disambiguation)}</textarea>`)+
    list('affiliation','Where you work now','The first one is used in the title of shared links.')+
    list('memberOf','Labs and research groups','')+
    list('alumniOf','Schools you studied at','')+
    `</details>`+
    `<details class="more item" data-part="techfold"><summary>Technical</summary>`+
    part('fileslug',t('id_fileslug','Start of the file names of your uploads',d.fileSlug,'','For example palash-ranjan-roy gives palash-ranjan-roy-cv-….pdf.'))+
    `</details>`+
    `<div class="bar"><button class="primary" onclick="saveIdentity()">Save Identity</button></div>`;
}
window.saveIdentity=()=>{
  const rows=kind=>[...document.querySelectorAll('#idl_'+kind+' [data-idr]')].map(el=>{
    let o={}; try{ o=JSON.parse(el.dataset.keep||'{}')||{}; }catch(e){ o={}; }
    el.querySelectorAll('[data-f]').forEach(i=>{ const x=i.value.trim(); if(x) o[i.dataset.f]=x; else delete o[i.dataset.f]; });
    return o;
  }).filter(o=>kind==='identifiers' ? (o.propertyID && o.value) : o.name);
  const bad=['identifiers','affiliation','memberOf','alumniOf'].some(k=>rows(k).some(o=>['url','sameAs'].some(f=>o[f] && !/^https?:\/\/\S+$/i.test(o[f]))));
  if(bad){ toast('Not saved. A profile link must start with https://. Open Name and IDs for search engines to fix it.'); return false; }
  const email=v('id_email'), orcid=v('id_orcid');
  if(email && !/^[^\s@<>"'&]+@[^\s@<>"'&]+\.[^\s@<>"'&]+$/.test(email)){ toast('Please enter a valid email address'); return false; }
  if(orcid && !/^\d{4}-\d{4}-\d{4}-\d{3}[\dX]$/.test(orcid)){ toast('ORCID must look like 0000-0001-2345-678X'); return false; }
  const prev=(DATA.identity && typeof DATA.identity==='object' && !Array.isArray(DATA.identity)) ? DATA.identity : {};
  const data=Object.assign({}, prev, {name:v('id_name'), givenName:v('id_given'), additionalName:v('id_additional'), familyName:v('id_family'),
    alternateNames:document.getElementById('id_alt').value.split(/\r?\n/).map(x=>x.trim()).filter(Boolean), publishedAs:v('id_pub'), showPublishedAs:document.getElementById('id_showpub').checked,
    pronoun:document.getElementById('id_pronoun').value, email, orcid, jobTitle:v('id_job'), summary:v('id_summary'), labsLine:v('id_labs'), disambiguation:v('id_dis'), fileSlug:v('id_fileslug'),
    identifiers:rows('identifiers'), affiliation:rows('affiliation'), memberOf:rows('memberOf'), alumniOf:rows('alumniOf')});
  if(!data.name){ toast('The name cannot be empty'); return false; }
  DATA.identity=data; return postSection('identity',data,pageToast('identity','Identity'));
};

// ---- Profile photo upload (Home / Hero and Biography): resized copies made on the server ----
window.onPickHeadshot=(fi,target)=>{
  const f=fi.files[0]; if(!f) return; fi.value='';
  if(f.size>15*1024*1024){ toast('Photo too large (max 15 MB)'); return; }
  const crop=document.getElementById(target+'_crop'); 
  uploadFileFull(f,'headshot',{crop:(crop&&!crop.checked)?'none':'square'},j=>{
    document.getElementById(target+'_photo').value=j.url;
    const st=document.getElementById(target+'_photoset'); if(st) st.value=j.photoSet?JSON.stringify(j.photoSet):'';
    const msg=document.getElementById(target+'_photomsg');
    if(msg) msg.innerHTML=(j.resized?`<span style="color:#8fe3a0">Resized copies are ready (${j.photoSet.srcset.length} sizes, plus one for shared links).</span>`:'')+(j.warning?` <span style="color:#e0b867">${escA(j.warning)}</span>`:'')+' Click <b>Save</b> below to publish it.';
    markDirty();
    const wrap=document.getElementById(target+'_photo').closest('.imgfield'); let th=wrap.querySelector('img.thumb');
    if(!th){ th=document.createElement('img'); th.className='thumb'; wrap.appendChild(th); } th.src=j.url;
  });
};
function headshotField(target,photo,set,alt){
  return `<div class="item imgfield"><div class="item-head"><b>Profile photo</b></div>`+
    `<p class="lead" style="margin:4px 0">Use a clear photo, up to 15 MB. It is cropped to a square and resized for you. Leave the link empty to use the built-in photo.</p>`+
    `<div class="uprow"><input data-k="image" id="${target}_photo" value="${escA(photo||'')}" placeholder="/uploads/headshot-….jpg (empty uses the built-in photo)" aria-label="Profile photo link"><button type="button" class="up" onclick="this.nextElementSibling.click()">Upload new profile photo</button><input type="file" accept="image/jpeg,image/png,image/webp" hidden onchange="onPickHeadshot(this,'${target}')"></div>`+
    `<label style="display:flex;align-items:center;gap:8px;font-size:14px;color:#e8e8ef;margin-top:8px"><input type="checkbox" id="${target}_crop" style="width:auto" checked> Crop to a square (centred) when uploading</label>`+
    `<input type="hidden" id="${target}_photoset" value="${escA(set?JSON.stringify(set):'')}">`+
    (target==='h'?`<label for="h_photoalt">What the photo shows (read aloud to people who cannot see it; empty uses your name)</label><input id="h_photoalt" value="${escA(alt||'')}">`:'')+
    `<small id="${target}_photomsg">${set&&set.jpg===photo?'Resized copies are in use.':(photo?'One size only. Upload the photo again to get the resized copies.':'')}</small>`+
    `<div><button type="button" onclick="document.getElementById('${target}_photo').value='';document.getElementById('${target}_photoset').value='';markDirty();toast('Photo cleared: click Save to use the built-in photo')">Use the built-in photo</button></div>`+
    (photo?`<img class="thumb" src="${escA(photo)}" alt="">`:'')+`</div>`;
}

// ---- Footer ----
const DEFAULT_FOOTER = {"name": "Palash Ranjan Roy", "tagline": "PhD Researcher in Computer Science · University of Saskatchewan", "email": "palash.roy@usask.ca", "showSocials": true, "copyright": "© {year} Palash Ranjan Roy · All rights reserved"};
function renderFooter(){
  const f = Object.assign({}, DEFAULT_FOOTER, DATA.footer||{});
  app().innerHTML = `<h2>Footer</h2><p class="lead intro">The footer at the bottom of every page.</p>`+
    `<div class="item">`+
    `<label for="ft_copyright">Copyright line<span class="hint">Write {year} for the current year, so it never goes out of date. {name} is your name.</span></label><input id="ft_copyright" value="${escA(f.copyright)}" placeholder="© {year} {name} · All rights reserved">`+
    `<label for="ft_land">Land acknowledgement<span class="hint">One short line above the copyright, on every page. Empty the box to hide it.</span></label><input id="ft_land" maxlength="300" value="${escA(typeof f.landAck==='string' ? f.landAck : LAND_BUILTIN)}">`+
    `<label for="ft_cvlabel">CV link text in the footer and the phone menu (empty uses "CV (PDF)")</label><input id="ft_cvlabel" value="${escA(f.cvLabel||'')}">`+
    `<label for="ft_cvnav">CV button text in the top menu (empty uses "CV")</label><input id="ft_cvnav" value="${escA(f.cvNavLabel||'')}">`+
    `<label style="display:flex;align-items:center;gap:8px;font-size:14px;color:#e8e8ef;margin-top:14px"><input type="checkbox" id="ft_showsoc" style="width:auto" ${f.showSocials!==false?'checked':''}> Show your profile icons in the footer</label>`+
    `<details class="more"><summary>More details</summary>`+
    `<label for="ft_name">Name in the footer, only if it should differ from your name</label><input id="ft_name" value="${escA(f.name)}">`+
    `<label for="ft_email">Backup email, used only when Name, email and ORCID has no email</label><input id="ft_email" value="${escA(f.email)}">`+
    `</details>`+
    `<details class="notused"><summary>Not used by the current site (kept for safety)</summary><label for="ft_tagline">Tagline</label><input id="ft_tagline" value="${escA(f.tagline)}"></details>`+
    `</div>`+
    `<p class="ro">The icons come from <button type="button" class="linkbtn" onclick="navGo('socials')">Profile links</button>.</p>`+
    `<div class="bar"><button class="primary" onclick="saveFooter()">Save Footer</button></div>`;
}
window.saveFooter=()=>{
  const prev=(DATA.footer && typeof DATA.footer==='object' && !Array.isArray(DATA.footer)) ? DATA.footer : {};
  const data=Object.assign({}, prev, {name:v('ft_name'),tagline:v('ft_tagline'),email:v('ft_email'),copyright:v('ft_copyright'),cvLabel:v('ft_cvlabel'),cvNavLabel:v('ft_cvnav'),landAck:v('ft_land'),showSocials:document.getElementById('ft_showsoc').checked});
  DATA.footer=data; return postSection('footer',data,'Footer');
};

// ---- Privacy page (settings.privacyText; empty = the built-in text in api/seo/lib/gen.php) ----
function renderPrivacy(){
  const st=(DATA.settings && typeof DATA.settings==='object' && !Array.isArray(DATA.settings)) ? DATA.settings : {};
  const own=typeof st.privacyText==='string' ? st.privacyText.trim() : '';
  const text=own || PRIVACY_BUILTIN;
  app().innerHTML=`<h2>Privacy page</h2><p class="lead intro">What your site tells visitors about the data it collects.</p>`+
    `<div class="item">`+
    `<p class="lead" style="margin:4px 0 10px">${own?'You are using your own text.':'You are using the built-in text. It matches what the site does today.'}${st.privacyUpdated?' Last changed: '+escA(st.privacyUpdated)+'.':''}</p>`+
    `<label for="pv_text">Text of the page<span class="hint">Leave an empty line between parts. Start a line with ## for a small heading, or with - for a list. {email} is replaced by your email.</span></label>`+
    `<textarea id="pv_text" rows="22" oninput="mark()">${escA(text)}</textarea>`+
    (own && PRIVACY_BUILTIN ? `<div style="margin-top:8px"><button type="button" onclick="privacyReset()">Use the built-in text again</button></div>` : '')+
    `<small>If you change how the site works, for example add a new analytics tool, update this text too.</small>`+
    `</div>`+
    `<div class="bar"><button class="primary" onclick="savePage()">Save Privacy page</button></div>`;
}
window.privacyReset=()=>{ const t=document.getElementById('pv_text'); if(t){ t.value=PRIVACY_BUILTIN; mark(); toast('Built-in text restored. Click Save to keep it.'); } };
window.savePrivacy=()=>{
  const prev=(DATA.settings && typeof DATA.settings==='object' && !Array.isArray(DATA.settings)) ? DATA.settings : {};
  const t=(document.getElementById('pv_text')||{}).value||'';
  const norm=x=>String(x||'').replace(/\r\n?/g,'\n').trim();
  // The built-in text is not stored, so later improvements to it reach the site.
  const own=norm(t)===norm(PRIVACY_BUILTIN) ? '' : norm(t).slice(0,20000);
  if(norm(prev.privacyText)===own) return true;
  const d=new Date(), today=d.getFullYear()+'-'+String(d.getMonth()+1).padStart(2,'0')+'-'+String(d.getDate()).padStart(2,'0');
  const data=Object.assign({}, prev, {privacyText:own, privacyUpdated:today});
  DATA.settings=data; return postSection('settings',data,'Privacy page');
};

// ---- Highlights under the intro: one row per fact (text + optional link), with a live preview ----
// The rows write the old one-per-line format ("text | link") into the hidden #h_highlights box, which
// saveHero reads, so the saved data keeps its shape.
function hlEditor(hl){
  const rows=String(hl||'').split(/\r?\n/).map(l=>l.split('|').map(x=>x.trim())).filter(a=>a[0]);
  const row=([t,u])=>`<div class="row hl-row" data-hl style="align-items:center;gap:6px;flex-wrap:wrap"><input data-hl-t value="${escA(t||'')}" placeholder="For example: Distinguished Paper Award (FSE 2026)" aria-label="Highlight text" style="flex:2 1 220px" oninput="hlSync()">`+
    `<input data-hl-u value="${escA(u||'')}" placeholder="Link (optional)" aria-label="Highlight link (optional)" style="flex:1 1 160px" oninput="hlSync()">`+
    `<button type="button" onclick="hlMove(this,-1)" aria-label="Move up">↑</button><button type="button" onclick="hlMove(this,1)" aria-label="Move down">↓</button><button type="button" class="del" onclick="hlDel(this)">Remove</button></div>`;
  window.__hlRow=row;
  return `<div class="hl-edit" style="margin-top:14px"><label style="margin-top:0">Highlights under the intro (optional)<span class="hint">Two or three short facts, shown in one line under your intro, for example an award or a role. A link is optional: paste a page of your site (/publications/…) or a full address.</span></label>`+
    `<div id="h_hlrows">${rows.map(row).join('')}</div>`+
    `<button type="button" onclick="hlAdd()">+ Add highlight</button>`+
    `<textarea id="h_highlights" hidden>${escA(hl)}</textarea>`+
    `<div class="hl-preview" style="margin-top:10px;padding:10px 12px;border:1px dashed var(--line2);border-radius:8px"><small style="margin:0">Preview on your site</small><div id="h_hlprev" style="margin-top:4px">${hlPreviewHtml(rows)}</div></div></div>`;
}
function hlPreviewHtml(rows){
  return rows.length ? rows.map(([t,u])=>u?`<a href="${escA(u)}" target="_blank" rel="noopener">${escA(t)}</a>`:`<span>${escA(t)}</span>`).join('<span style="color:var(--muted)"> · </span>')
    : `<span style="color:var(--muted)">No highlights: the site shows your award line here instead.</span>`;
}
window.hlSync=()=>{
  const rows=[...document.querySelectorAll('#h_hlrows [data-hl]')].map(r=>[r.querySelector('[data-hl-t]').value.trim(), r.querySelector('[data-hl-u]').value.trim()]).filter(a=>a[0]);
  const ta=document.getElementById('h_highlights'); if(ta){ ta.value=rows.map(([t,u])=>u?t+' | '+u:t).join('\n'); ta.dispatchEvent(new Event('input',{bubbles:true})); }
  const pv=document.getElementById('h_hlprev'); if(pv) pv.innerHTML=hlPreviewHtml(rows);
  if(typeof markDirty==='function') markDirty();
};
window.hlAdd=()=>{ const box=document.getElementById('h_hlrows'); box.insertAdjacentHTML('beforeend', window.__hlRow(['',''])); const i=box.lastElementChild.querySelector('[data-hl-t]'); if(i) i.focus(); };
window.hlDel=(b)=>{ b.closest('[data-hl]').remove(); hlSync(); };
window.hlMove=(b,d)=>{ const r=b.closest('[data-hl]'); const o=d<0?r.previousElementSibling:r.nextElementSibling; if(!o) return; if(d<0) r.parentNode.insertBefore(r,o); else r.parentNode.insertBefore(o,r); hlSync(); b.focus(); };

// ---- Latest list: choose the items here (it sets "Show in the Latest list" on each item) ----
// Same rule as buildLatest in src/App.tsx: ticked items in this order (News, awards, leadership roles,
// service items, each in its list order), the first N shown. Shown items are left out of News.
const LP = {changed:new Set()};
function lpCandidates(){
  const out=[];
  const add=(sec,label,items,txt,when)=>items.forEach((x,i)=>{ if(x && txt(x)) out.push({sec,i,label,text:txt(x),when:when(x)||'',on:isTrue(x.pinned)}); });
  add('news','News', Array.isArray(DATA.news)?DATA.news:[], x=>x.title, x=>x.date);
  add('highlights','Award', (Array.isArray(DATA.highlights)?DATA.highlights:[]).filter(x=>x && (x.kind||'award')!=='nomination'), x=>x.title, x=>x.date||x.year);
  add('leadership','Role', Array.isArray(DATA.leadership)?DATA.leadership:[], x=>[x.role,x.organization].filter(Boolean).join(', '), x=>x.date||x.period);
  add('service','Service', Array.isArray(DATA.service)?DATA.service:[], x=>x.role, x=>x.date||x.period); // the site shows service items that have a role
  return out;
}
function lpHtml(){
  const s=DATA.settings||{}, n=Math.min(3,Math.max(1,parseInt((document.getElementById('st_latestcount')||{}).value||s.latestCount,10)||2));
  const c=lpCandidates(), on=c.filter(x=>x.on), shown=on.slice(0,n);
  const pv=shown.length?`<ul class="plist" style="margin:4px 0 0">`+shown.map(x=>`<li><span>${escA(x.text)}</span><small style="margin:0">${escA(x.when)}</small></li>`).join('')+`</ul>`:`<p class="lead" style="margin:4px 0">Nothing chosen, so the list is hidden.</p>`;
  const over=on.length>n?`<p class="lead" style="margin:6px 0;color:var(--warn)">${on.length} items are chosen, but the list shows ${n}. The others (${escA(on.slice(n).map(x=>x.text).join('; '))}) do not show.</p>`:'';
  const groups=['News','Award','Role','Service'].map(g=>{ const items=c.filter(x=>x.label===g); if(!items.length) return '';
    const shownItems=g==='News'?items.slice(0,15):items;
    return `<b style="display:block;font-size:13.5px;margin:12px 0 4px;color:var(--muted)">${g==='News'?'News items':g==='Award'?'Awards':g==='Role'?'Leadership roles':'Service items'}</b>`+
      shownItems.map(x=>`<label style="display:flex;align-items:flex-start;gap:8px;text-transform:none;font-size:14px;margin:4px 0;color:var(--text)"><input type="checkbox" class="nodirty" style="width:auto;margin-top:3px" ${x.on?'checked':''} onchange="lpToggle('${x.sec}',${x.i},this.checked)"> <span>${escA(x.text)}${x.when?` <small style="margin:0;display:inline">${escA(x.when)}</small>`:''}</span></label>`).join('')+
      (g==='News' && items.length>15?`<small>Showing the 15 newest news items.</small>`:'');
  }).join('');
  return `<div data-latest-pick style="margin-top:14px"><b>On your site now</b>${pv}${over}`+
    `<p class="lead" style="margin:14px 0 0">Choose what shows. They appear in this order: news first, then awards, roles and service. A news item shown here is left out of the News section, so it is not listed twice.</p>${groups}</div>`;
}
window.lpToggle=(sec,i,on)=>{
  const list=sec==='highlights' ? (DATA.highlights||[]).filter(x=>x && (x.kind||'award')!=='nomination') : DATA[sec];
  const it=list && list[i]; if(!it) return;
  if(on) it.pinned=true; else delete it.pinned;
  LP.changed.add(sec); if(typeof markDirty==='function') markDirty();
  const box=document.querySelector('[data-latest-pick]'); if(box) box.outerHTML=lpHtml();
};
async function lpSave(){
  let ok=true;
  for(const sec of [...LP.changed]){ const r=await postSection(sec, DATA[sec], 'Latest list ('+sec+')'); if(r===true) LP.changed.delete(sec); else ok=false; }
  return ok;
}

// ---- Collaboration / consultation call-to-action ----
const DEFAULT_CONSULTATION = {"description": "The best way to reach me is by email. You can also use the form below.", "points": [], "buttonLabel": "Get in touch", "bookingUrl": "", "email": "palash.roy@usask.ca"};
function renderConsultation(){
  const c = Object.assign({}, DEFAULT_CONSULTATION, DATA.consultation||{});
  if(!Array.isArray(c.points)) c.points = [];
  const em=(DATA.identity && DATA.identity.email) || ID_DEFAULTS.email;
  app().innerHTML = `<h2>Collaboration</h2><p class="lead intro">The sentence under your email in Contact.</p>`+FMT_HINT+
    `<div class="item">`+
    `<label for="cn_desc">The sentence under your email<span class="hint">One short, plain line. For example: The best way to reach me is by email.</span></label><textarea id="cn_desc">${escA(c.description)}</textarea>`+
    `<p class="ro">Your email comes from <button type="button" class="linkbtn" onclick="navGo('identity:basic')">Name, email and ORCID</button>: ${escA(em)}.</p>`+
    `<details class="more"><summary>More details</summary>`+
    `<label for="cn_email">Backup email, used only when no other email is set</label><input id="cn_email" value="${escA(c.email)}" placeholder="palash.roy@usask.ca">`+
    `</details>`+
    `</div>`+
    `<div class="item" data-booking><div class="item-head"><b>Booking</b></div>`+
    `<p class="lead" style="margin:4px 0 8px">With a booking link, Contact shows a card with your text and a button to your calendar, in place of the message form.</p>`+
    `<label for="cn_url">Booking link<span class="hint">For example your Google Calendar booking page (https://calendar.app.google/…). Leave empty to show the message form instead.</span></label><input id="cn_url" value="${escA(c.bookingUrl)}" placeholder="https://calendar.app.google/…">`+
    `<label for="cn_btitle">Heading of the card</label><input id="cn_btitle" value="${escA(c.bookingTitle||'')}" placeholder="Book a conversation">`+
    `<label for="cn_btext">Text<span class="hint">Leave an empty line between paragraphs.</span></label><textarea id="cn_btext" rows="7">${escA(c.bookingText||'')}</textarea>`+
    `<label for="cn_ptitle">Line above the topics</label><input id="cn_ptitle" value="${escA(c.pointsTitle||'')}" placeholder="You can book a time to talk about:">`+
    `<label>Topics</label>`+
    `<div id="cn_points">`+(c.points||[]).map(p=>`<div class="row" data-r><input value="${escA(p)}" style="flex:1" aria-label="Topic"><button class="del" onclick="this.parentNode.remove()">✕</button></div>`).join('')+`</div><button onclick="addCnPoint()">+ Add topic</button>`+
    `<label for="cn_close">Closing line (optional)</label><input id="cn_close" value="${escA(c.bookingClosing||'')}">`+
    `<label for="cn_btn">Button text</label><input id="cn_btn" value="${escA(c.buttonLabel)}" placeholder="Book a time">`+
    `<label for="cn_note">Small line under the button</label><input id="cn_note" value="${escA(c.bookingNote||'')}" placeholder="Opens my Google Calendar booking page. Pick a time that suits you.">`+
    chk('cn_form', c.showForm===true, 'Also show the message form under the card', 'Off: visitors use the booking button or your email.')+
    `</div>`+
    `<p class="ro">Your profile links in Contact come from <button type="button" class="linkbtn" onclick="navGo('socials')">Profile links</button>, and your documents from <button type="button" class="linkbtn" onclick="navGo('documents')">CV and documents</button>.</p>`+
    `<div class="bar"><button class="primary" onclick="saveConsultation()">Save Collaboration</button></div>`;
}
window.addCnPoint=()=>{const d=document.getElementById('cn_points');const el=document.createElement('div');el.className='row';el.setAttribute('data-r','');el.innerHTML='<input style="flex:1"><button class="del" onclick="this.parentNode.remove()">✕</button>';d.appendChild(el);};
window.saveConsultation=()=>{
  const points=[...document.querySelectorAll('#cn_points [data-r] input')].map(i=>i.value.trim()).filter(Boolean);
  const url=v('cn_url');
  if(url && !/^https:\/\/\S+$/i.test(url)){ toast('The booking link must start with https://'); return false; }
  const prev=(DATA.consultation && typeof DATA.consultation==='object' && !Array.isArray(DATA.consultation)) ? DATA.consultation : {};
  const data=Object.assign({}, prev, {description:v('cn_desc'),points,buttonLabel:v('cn_btn'),bookingUrl:url,email:v('cn_email').trim(),
    bookingTitle:v('cn_btitle'),bookingText:(document.getElementById('cn_btext')||{}).value||'',pointsTitle:v('cn_ptitle'),bookingClosing:v('cn_close'),bookingNote:v('cn_note'),
    showForm:!!(document.getElementById('cn_form')||{}).checked});
  DATA.consultation=data; return postSection('consultation',data,pageToast('consultation','Collaboration'));
};

// ---- Visitors (aggregate visitor countries; data from index.php?action=visitors) ----
const VIS = {data:null, range:'d30', err:''};
const VIS_RANGES = [['d30','Last 30 days'],['m12','Last 12 months'],['all','All time']];
function visLine(){ const s=(DATA.settings && DATA.settings.visitorLine && typeof DATA.settings.visitorLine==='object') ? DATA.settings.visitorLine : {};
  return {show:s.show===true, map:s.map===true, min:Math.max(1,parseInt(s.min,10)||10), text:(typeof s.text==='string' && s.text.trim() && s.text.trim()!=='Visitors from {n} countries') ? s.text.trim() : VIS_LINE_DEFAULT}; } // the old built-in text means "not changed"
const VIS_LINE_DEFAULT = 'Visitors from {n} countries and {r} provinces or states'; // as in api/visitlib.php and App.tsx
// World map (/worldmap.json from the website files: svg-maps/world by Victor Cazanave, CC BY 4.0), loaded once when the Visitors page opens.
async function visMap(){ if(VIS.map || VIS.mapErr) return; try{ const r=await fetch('/worldmap.json',{cache:'force-cache'}); VIS.map=await r.json(); }catch(e){ VIS.mapErr=true; } if(current==='visitors') renderVisitors(); }
function visMapSvg(rows,names){
  const m=VIS.map; if(!m || !m.paths) return '';
  const by={}; let max=1; rows.forEach(([cc,n])=>{ by[cc.toLowerCase()]=n; if(n>max) max=n; });
  const paths=Object.keys(m.paths).map(id=>{ const n=by[id.slice(0,2)]||0; const a=n? (0.25+0.75*Math.sqrt(n/max)).toFixed(2) : 0;
    const nm=(names[id.toUpperCase()]||m.paths[id].n);
    return `<path d="${m.paths[id].d}" fill="${n?'#35c7ff':'#2a2d40'}" fill-opacity="${n?a:1}" stroke="#0c0d16" stroke-width="0.4"><title>${escA(nm)}${n?': '+n.toLocaleString('en')+' visit'+(n===1?'':'s'):''}</title></path>`; }).join('');
  return `<svg viewBox="${escA(m.viewBox)}" role="img" aria-label="World map of visits by country" style="width:100%;height:auto;display:block;background:#0c0d16;border-radius:8px">${paths}</svg>`;
}
window.visGeoUpdate=async()=>{
  if(VIS.geoBusy) return;
  if(!window.confirm('Download the free DB-IP Lite region data onto your server?\n\nYour server downloads about 60 MB and keeps about 125 MB. It takes about a minute.')) return;
  VIS.geoBusy=true; VIS.geoMsg=''; renderVisitors();
  try{
    const r=await fetch('index.php?action=geo_update',{method:'POST',headers:{'Content-Type':'application/json'},credentials:'same-origin',body:JSON.stringify({csrf:CSRF})});
    const j=await r.json();
    VIS.geoMsg=j.ok?'Region data is ready ('+j.month+'). New visits now count their province or state.':'Not done: '+(j.error||'the download failed');
    VIS.geoOk=!!j.ok; if(VIS.data && j.geo) VIS.data.geo=j.geo;
  }catch(e){ VIS.geoMsg='Not done: the request did not finish. Reload the page to see if the data arrived.'; VIS.geoOk=false; }
  VIS.geoBusy=false; renderVisitors();
};
async function visLoad(){
  VIS.err='';
  try{
    const r=await fetch('index.php?action=visitors',{method:'POST',headers:{'Content-Type':'application/json'},credentials:'same-origin',cache:'no-store',body:JSON.stringify({csrf:CSRF})});
    const j=await r.json(); if(!j.ok) throw new Error(j.error||'failed'); VIS.data=j;
  }catch(e){ VIS.data=null; VIS.err=String(e.message||e); }
  if(current==='visitors') renderVisitors();
}
function renderVisitors(){
  const d=VIS.data, L=visLine();
  const rg=d && d.ranges ? d.ranges[VIS.range] : null;
  let html=`<h2>Visitors</h2><p class="lead intro">Where your visitors come from.</p><p class="ro">Roughly where your visitors come from, by country and by province or state. Counted on every page, one visit per network per day.</p>`;
  html+=`<div class="item" data-vis><div class="item-head"><b>Countries</b><div class="acts" role="group" aria-label="Time range">`+
    VIS_RANGES.map(([k,l])=>`<button type="button" aria-pressed="${VIS.range===k}" style="${VIS.range===k?'background:#35c7ff;color:#0c0d16;font-weight:600':''}" onclick="visRange('${k}')">${l}</button>`).join('')+`</div></div>`;
  if(!d && !VIS.err) html+=`<p class="lead" role="status">Loading…</p>`;
  else if(VIS.err) html+=`<p class="lead" style="color:#ff6b6b" role="alert">Could not load the statistics (${escA(VIS.err)}).</p>`;
  else {
    html+=`<div style="display:flex;gap:28px;flex-wrap:wrap;margin:8px 0 14px"><div><div style="font-size:26px;font-weight:700" data-vis-total>${rg.total.toLocaleString('en')}</div><small style="margin:0">visits</small></div>`+
      `<div><div style="font-size:26px;font-weight:700" data-vis-countries>${rg.countries.toLocaleString('en')}</div><small style="margin:0">countries</small></div></div>`;
    if(!rg.rows.length) html+=`<p class="lead">No visits counted in this period yet.</p>`;
    else {
      const max=rg.rows[0][1]||1;
      html+=`<table style="width:100%;border-collapse:collapse;font-size:14px"><thead><tr style="color:#a2a5b9;text-align:left"><th scope="col" style="padding:6px 4px;font-weight:600">Country</th><th scope="col" style="padding:6px 4px;font-weight:600;text-align:right">Visits</th><th scope="col" style="padding:6px 4px;font-weight:600;width:40%">Share</th></tr></thead><tbody>`+
        rg.rows.map(([cc,n])=>{ const pct=rg.total?Math.round(n*1000/rg.total)/10:0; return `<tr style="border-top:1px solid #23263a"><td style="padding:6px 4px">${escA(d.names[cc]||cc)}</td><td style="padding:6px 4px;text-align:right;font-variant-numeric:tabular-nums">${n.toLocaleString('en')}</td>`+
          `<td style="padding:6px 4px"><div style="display:flex;align-items:center;gap:8px"><div style="flex:1;background:#0c0d16;border:1px solid #23263a;border-radius:4px;height:10px;overflow:hidden" aria-hidden="true"><div style="height:100%;width:${Math.max(1,Math.round(n*100/max))}%;background:#35c7ff"></div></div><span style="min-width:46px;text-align:right;color:#a2a5b9;font-variant-numeric:tabular-nums">${pct}%</span></div></td></tr>`; }).join('')+
        `</tbody></table>`;
    }
    html+=`<small>${d.since?`Counting since ${escA(d.since)} (UTC days).`:'Nothing counted yet. Counting starts when the new backend files are on the server.'}</small>`;
  }
  html+=`</div>`;
  if(d && rg){
    html+=`<div class="item" data-vis-map><div class="item-head"><b>Map</b></div>`+(VIS.map?visMapSvg(rg.rows,d.names):VIS.mapErr?`<p class="lead">The map could not be loaded.</p>`:`<p class="lead" role="status">Loading the map…</p>`)+
      `<small>Darker blue means more visits. Point at a country to see its number. Map: svg-maps/world (CC BY 4.0).</small></div>`;
    const rr=rg.regionRows||[], geo=d.geo||{};
    html+=`<div class="item" data-vis-regions><div class="item-head"><b>Provinces and states</b></div>`;
    if(rr.length){
      const rmax=rr[0][2]||1;
      html+=`<div style="display:flex;gap:28px;flex-wrap:wrap;margin:8px 0 14px"><div><div style="font-size:26px;font-weight:700" data-vis-regcount>${rg.regions.toLocaleString('en')}</div><small style="margin:0">provinces or states</small></div></div>`+
        `<table style="width:100%;border-collapse:collapse;font-size:14px"><thead><tr style="color:#a2a5b9;text-align:left"><th scope="col" style="padding:6px 4px;font-weight:600">Province or state</th><th scope="col" style="padding:6px 4px;font-weight:600">Country</th><th scope="col" style="padding:6px 4px;font-weight:600;text-align:right">Visits</th><th scope="col" style="padding:6px 4px;font-weight:600;width:30%">Share</th></tr></thead><tbody>`+
        rr.slice(0,100).map(([cc,reg,n])=>`<tr style="border-top:1px solid #23263a"><td style="padding:6px 4px">${escA(reg)}</td><td style="padding:6px 4px;color:#a2a5b9">${escA(d.names[cc]||cc)}</td><td style="padding:6px 4px;text-align:right;font-variant-numeric:tabular-nums">${n.toLocaleString('en')}</td>`+
          `<td style="padding:6px 4px"><div style="background:#0c0d16;border:1px solid #23263a;border-radius:4px;height:10px;overflow:hidden" aria-hidden="true"><div style="height:100%;width:${Math.max(1,Math.round(n*100/rmax))}%;background:#35c7ff"></div></div></td></tr>`).join('')+
        `</tbody></table>`+(rr.length>100?`<small>Showing the top 100 of ${rr.length}.</small>`:'')+
        (rg.total>rg.regionTotal?`<small>${(rg.total-rg.regionTotal).toLocaleString('en')} of the ${rg.total.toLocaleString('en')} visits in this period have no province or state (counted before the region data was added, or the lookup and the time zone disagreed, for example a VPN).</small>`:'');
    } else html+=`<p class="lead">${geo.ok?'No province or state counted in this period yet. New visits are counted from now on.':'Not counted yet. Download the region data below to start.'}</p>`;
    html+=`</div>`;
    html+=`<div class="item" data-vis-geo><div class="item-head"><b>Region data</b></div>`+
      (geo.ok?`<p class="lead" style="margin:4px 0" data-geo-ok>Ready: DB-IP Lite, ${escA(geo.built||'')} (${Math.round((geo.size||0)/1048576)} MB on your server).</p>`:`<p class="lead" style="margin:4px 0" data-geo-missing>Not set up yet. Without it, only countries are counted.</p>`)+
      (VIS.geoMsg?`<p class="lead" style="margin:6px 0;color:${VIS.geoOk?'#5fd49a':'#ff6b6b'}" role="status">${escA(VIS.geoMsg)}</p>`:'')+
      `<div style="margin-top:8px"><button type="button" ${geo.ok?'':'class="primary"'} data-geo-btn ${VIS.geoBusy?'disabled':''} onclick="visGeoUpdate()">${VIS.geoBusy?'Downloading… (about a minute)':geo.ok?'Update region data':'Download region data (about 60 MB)'}</button></div>`+
      `<small>Your server looks up each visit's network address in this file, on the server itself. The address is not stored and not sent anywhere. A new version comes out each month; updating a few times a year is enough. IP geolocation by <a href="https://db-ip.com" target="_blank" rel="noopener">DB-IP</a> (CC BY 4.0).</small></div>`;
  }
  html+=`<div class="item" data-vis><div class="item-head"><b>Line on the website</b></div>`+
    chk('vis_show', L.show, 'Show "visitors from N countries and R provinces or states" on the website', 'One small line in the footer of the homepage and blog, with all-time numbers. Off by default: tick it and click Save to show it.')+
    chk('vis_map', L.map, 'Also show a small world map with the countries your visitors came from', 'A quiet map, about 240 pixels wide, under the line. It loads only when someone scrolls to the footer.')+
    `<label for="vis_min">Minimum number of countries before the line appears</label><input id="vis_min" type="number" min="1" max="250" value="${escA(L.min)}">`+
    `<label for="vis_text">Text<span class="hint">{n} is the number of countries, {r} of provinces or states. While no province or state is counted, the "and {r} …" part is left out.</span></label><input id="vis_text" maxlength="120" value="${escA(L.text)}" placeholder="${escA(VIS_LINE_DEFAULT)}">`+
    `<small>Visitors may see a change up to an hour later.</small>`+
    `<div style="margin-top:14px"><button class="primary" onclick="visSave()">Save</button></div></div>`;
  html+=`<div class="item" data-vis><div class="item-head"><b>Privacy</b></div>`+
    `<p class="lead" style="margin:4px 0">We count visits by country and by province or state. We do not store names or IP addresses.</p>`+
    `<details class="more"><summary>How visitors are counted</summary><p class="lead" style="margin:8px 0 4px">Only a date, a country, a province or state and a count are stored. The country comes from the time zone the visitor's browser reports (for example America/Regina = Canada), so VPN users or people abroad may be counted in another country. The province or state comes from looking up the visitor's address in the DB-IP Lite file on your own server; it is counted only when its country matches the time zone, and the address itself is not kept. This counter uses no cookies, stores no IP addresses or browser details in the statistics, and sends nothing to outside services. To count each network once per day, a keyed hash of a shortened IP address (the network part only: IPv4 /24, IPv6 /48) is kept for the current day only, under a random key that is deleted with the hashes the next day; both can appear in that day's database backups. Visitors with Do Not Track or Global Privacy Control switched on, and known bots, are not counted.</p>`+
    `<small>Because this counter stores nothing personal, it does not need a cookie banner of its own. (Google Analytics, which the website also loads, is separate and does set cookies.) If you like, add one sentence about the counter to your site, for example: "Visits are counted by country and province or state only; the counter stores no cookies or IP addresses."</small></details></div>`;
  html+=`<div class="item" data-vis style="border-color:#7a2b36"><div class="item-head"><b>Reset statistics</b></div><p class="lead" style="margin:4px 0">Deletes every count. This cannot be undone.</p>`+
    `<button class="del" onclick="visReset()">Reset statistics</button></div>`;
  app().innerHTML=html; decorate();
  if(!d && !VIS.err && !VIS.loading){ VIS.loading=true; visLoad().finally(()=>{ VIS.loading=false; }); }
  if(d && !VIS.map && !VIS.mapErr) visMap();
}
window.visRange=k=>{ VIS.range=k; renderVisitors(); };
window.visSave=()=>{
  const base=(DATA.settings && typeof DATA.settings==='object' && !Array.isArray(DATA.settings)) ? DATA.settings : {};
  const text=(v('vis_text')||VIS_LINE_DEFAULT).slice(0,120);
  if(text.indexOf('{n}')<0){ toast('The text needs {n} where the number goes'); return; }
  const data=Object.assign({}, base, {visitorLine:{show:document.getElementById('vis_show').checked, map:!!(document.getElementById('vis_map')||{}).checked, min:Math.min(250,Math.max(1,parseInt(v('vis_min'),10)||10)), text}});
  DATA.settings=data; postSection('settings',data,'Visitor line');
};
window.visReset=async()=>{
  if(!window.confirm('Reset visitor statistics?\n\nEvery country count is deleted. This cannot be undone.')) return;
  try{
    const r=await fetch('index.php?action=visitors_reset',{method:'POST',headers:{'Content-Type':'application/json'},credentials:'same-origin',body:JSON.stringify({csrf:CSRF})});
    const j=await r.json(); if(!j.ok){ toast('Error: '+(j.error||'failed')); return; }
    toast('Statistics reset ✓'); VIS.data=null; renderVisitors();
  }catch(e){ toast('Network error'); }
};

// ---- Tell search engines (IndexNow; data from index.php?action=indexnow_status / indexnow_send) ----
const INX = {data:null, err:'', busy:false};
async function inxCall(action, extra){
  const r=await fetch('index.php?action='+action,{method:'POST',headers:{'Content-Type':'application/json'},credentials:'same-origin',cache:'no-store',body:JSON.stringify(Object.assign({csrf:CSRF},extra||{}))});
  return r.json();
}
function inxWhen(t){ if(!t) return ''; const d=new Date(t*1000); return d.toLocaleString('en',{dateStyle:'medium',timeStyle:'short'}); }
function renderIndexNow(){
  const d=INX.data;
  let h=`<h2>Tell search engines</h2><p class="lead intro">Ask Bing and other search engines to visit the pages you changed.</p>`+
    `<p class="ro">After you change something, click <b>Send changed pages</b>. Google does not take part. It finds your changes from your sitemap by itself.</p>`;
  h+=`<div class="item" data-inx><div class="item-head"><b>Pages</b></div>`;
  if(!d && !INX.err) h+=`<p class="lead" role="status">Loading…</p>`;
  else if(INX.err) h+=`<p class="lead" style="color:#ff6b6b" role="alert">${escA(INX.err)}</p><button onclick="inxReload()">Try again</button>`;
  else {
    h+=`<div style="display:flex;gap:28px;flex-wrap:wrap;margin:8px 0 14px"><div><div style="font-size:26px;font-weight:700" data-inx-changed>${d.changed}</div><small style="margin:0">changed since the last send</small></div>`+
      `<div><div style="font-size:26px;font-weight:700" data-inx-total>${d.total}</div><small style="margin:0">pages in your sitemap</small></div></div>`;
    if(!d.keyOk) h+=`<p class="lead" style="color:#e0b867" role="alert">Your key file is not on the server yet, so search engines cannot confirm the site is yours. Upload the website files (2-site.zip) again. It should open at <b>/${escA(d.key)}.txt</b>.</p>`;
    if(d.maintenance) h+=`<p class="lead" style="color:#e0b867">Maintenance mode is on. Turn it off before you send, or search engines will only see the "back soon" page.</p>`;
    const can=d.keyOk && !d.maintenance && !INX.busy;
    h+=`<div style="display:flex;gap:10px;flex-wrap:wrap;margin:6px 0"><button class="primary" data-inx-send ${can&&d.changed?'':'disabled'} onclick="inxSend(false)">${INX.busy?'Sending…':(d.changed?`Send changed pages (${d.changed})`:'Nothing changed to send')}</button>`+
      `<button data-inx-all ${can?'':'disabled'} onclick="inxSend(true)">Send all pages (${d.total})</button></div>`;
    if(d.changed && d.changedList && d.changedList.length) h+=`<details class="more"><summary>Which pages changed</summary><ul style="margin:8px 0;padding-left:20px;font-size:14px">${d.changedList.map(u=>`<li><a href="${escA(u)}" target="_blank" rel="noopener">${escA(u.replace(/^https?:\/\/[^/]+/,'')||'/')}</a></li>`).join('')}</ul></details>`;
    h+=`<small>Use <b>Send all pages</b> once after your first upload, then <b>Send changed pages</b> after you edit something. You can send once every ${Math.round((d.cooldown||300)/60)} minutes.</small>`;
    if(d.last) h+=`<p class="lead" data-inx-last style="margin:12px 0 0;color:${d.last.accepted?'#5fd49a':'#ff6b6b'}">${d.last.accepted?'Last send':'Last try'}: ${escA(inxWhen(d.last.at))}, ${d.last.count} page${d.last.count===1?'':'s'}. ${escA(d.last.message||'')}</p>`;
    else h+=`<p class="lead" data-inx-last style="margin:12px 0 0">Nothing sent yet.</p>`;
  }
  h+=`</div>`;
  h+=`<div class="item" data-inx><div class="item-head"><b>Your IndexNow key</b></div><p class="lead" style="margin:4px 0">The key proves the site is yours. It is meant to be public.</p>`+
    (d?`<p class="lead" style="margin:4px 0"><code>${escA(d.key)}</code> · <a href="/${escA(d.key)}.txt" target="_blank" rel="noopener">Open the key file</a> ${d.keyOk?'<span style="color:#5fd49a">✓ online</span>':'<span style="color:#e0b867">not found</span>'}</p>`:'')+
    `<details class="more"><summary>How to check it worked</summary><p class="lead" style="margin:8px 0 4px">Sign in to Bing Webmaster Tools (bing.com/webmasters), add palashroy.me if it is not there yet (you can import it from Google Search Console), and open <b>IndexNow</b>. The pages you sent show there within a day.</p></details></div>`;
  app().innerHTML=h; decorate();
  if(!d && !INX.err && !INX.loading){ INX.loading=true; inxCall('indexnow_status').then(j=>{ if(j && j.ok) INX.data=j; else INX.err=(j&&j.error)||'Could not read the status'; }).catch(()=>{ INX.err='Network error. Reload the page.'; }).finally(()=>{ INX.loading=false; if(current==='indexnow') renderIndexNow(); }); }
}
window.inxReload=()=>{ INX.data=null; INX.err=''; renderIndexNow(); };
window.inxSend=async(all)=>{
  if(INX.busy) return;
  if(all && !window.confirm('Send all '+(INX.data?INX.data.total:'')+' pages to the search engines?\n\nDo this once after an upload. After that, "Send changed pages" is enough.')) return;
  INX.busy=true; renderIndexNow();
  try{
    const j=await inxCall('indexnow_send',{all:!!all});
    if(j && j.ok){ INX.data=j; toast(j.accepted===false?j.message:(j.sent?'Sent '+j.sent+' page'+(j.sent===1?'':'s')+' ✓':j.message)); }
    else toast((j&&j.error)||'Could not send');
  }catch(e){ toast('Network error'); }
  INX.busy=false; if(current==='indexnow') renderIndexNow();
};

// ---- Files (/uploads: list, upload, copy link, replace a PDF/PPTX, delete) ----
const FLS = {data:null, err:'', busy:false, loading:false};
// Where a content section shows up, for the "Used on" line (section -> admin page).
const FILE_SECTION_PAGE = {publications:['Publications','publications'], about:['Experience or About page','exp'], documents:['CV and documents','documents'],
  hero:['Top of the page','hero'], gallery:['Photos page','gallery'], blog:['Blog posts','blog'], news:['News','news'], highlights:['Awards & Honors','highlights'],
  service:['Experience','exp'], leadership:['Leadership roles','leadership'], software:['Tools & Benchmarks','software'], customSections:['Extra homepage sections','custom'],
  settings:['Site settings','settings'], identity:['Name and IDs','identity'], media:['Press articles','media'], faq:['FAQ page','faq'], research:['Research','research'],
  footer:['Footer','footer'], consultation:['Contact','consultation'], socials:['Profile links','socials'], seo:['Search and sharing','settings:seo']};
function fileSize(n){ n=+n||0; return n>=1048576 ? (Math.round(n/104857.6)/10)+' MB' : n>=1024 ? Math.round(n/1024)+' KB' : n+' bytes'; }
function fileKind(ext){ return /^(pdf|pptx)$/.test(ext) ? 'slides' : /^(mp4|webm)$/.test(ext) ? 'video' : /^(jpe?g|png|webp|gif)$/.test(ext) ? 'image' : ''; }
function fileUsed(used){
  if(!used || !used.length) return `<span class="chip">Not linked anywhere</span>`;
  return 'Used on: '+used.map(sec=>{ const m=FILE_SECTION_PAGE[sec]; return m ? `<button type="button" class="linkbtn" onclick="navGo('${m[1]}')">${escA(m[0])}</button>` : escA(sec); }).join(', ');
}
async function flsLoad(){
  FLS.err='';
  try{
    const r=await fetch('index.php?action=files_list',{method:'POST',headers:{'Content-Type':'application/json'},credentials:'same-origin',cache:'no-store',body:JSON.stringify({csrf:CSRF})});
    const j=await r.json(); if(!j.ok) throw new Error(j.error||'failed'); FLS.data=j;
  }catch(e){ FLS.data=null; FLS.err=String(e.message||e); }
  if(current==='files') renderFiles();
}
function renderFiles(){
  const d=FLS.data;
  let h=`<h2>Files</h2><p class="lead intro">Upload, replace and delete files.</p>`;
  h+=`<div class="item" data-files><div class="item-head"><b>Upload a file</b></div>`+
    `<p class="lead" style="margin:4px 0 8px">PDF or PowerPoint (up to 50 MB), image (JPG, PNG, WebP or GIF, up to 8 MB) or video (MP4 or WebM, up to 200 MB).</p>`+
    `<label for="fl_folder">Folder</label><div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center"><select id="fl_folder" class="nodirty" style="flex:1 1 200px;margin:0">`+
      `<option value="">Automatic (by file type: images, documents, slides, videos)</option>`+((d&&d.folders)||[]).map(f=>`<option value="${escA(f)}" ${FLS.folder===f?'selected':''}>uploads/${escA(f)}/</option>`).join('')+`</select>`+
      `<button type="button" onclick="flsNewFolder()">New folder</button>`+(FLS.folder?`<button type="button" class="del" data-u="${escA(FLS.folder)}" onclick="flsDelFolder(this.dataset.u)">Delete this folder</button>`:'')+`</div>`+
    `<label for="fl_name">Readable name (optional)<span class="hint">Used in the file's address, for example "poster workshop slides". Images keep a short random name.</span></label><input id="fl_name" class="nodirty" maxlength="40" placeholder="poster workshop slides">`+
    `<div style="margin-top:10px"><button type="button" class="primary" data-direct="1" ${FLS.busy?'disabled':''} onclick="document.getElementById('fl_pick').click()">${FLS.busy?'Uploading…':'Choose a file and upload'}</button>`+
    `<input type="file" id="fl_pick" class="nodirty" hidden accept=".pdf,.pptx,.jpg,.jpeg,.png,.webp,.gif,.mp4,.webm" onchange="flsUpload(this)"></div>`+
    `<div id="fl_last">${FLS.last?`<p class="lead" style="margin:10px 0 0;color:#5fd49a" role="status">Uploaded: <a href="${escA(FLS.last)}" target="_blank" rel="noopener">${escA(FLS.last)}</a> <button type="button" data-u="${escA(FLS.last)}" onclick="flsCopy(this.dataset.u)">Copy link</button></p>`:''}</div>`+
    `<details class="more"><summary>How to use a file's link</summary><p class="lead" style="margin:8px 0 4px">Click <b>Copy link</b>, then paste it into a link box, for example a paper's Slides box. In a text line, such as a workshop under Teaching &amp; Mentoring, write it as <code>[Workshop title](/uploads/…pdf)</code>.</p></details></div>`;
  h+=`<div class="item" data-files><div class="item-head"><b>Your uploaded files</b></div>`;
  if(!d && !FLS.err) h+=`<p class="lead" role="status">Loading…</p>`;
  else if(FLS.err) h+=`<p class="lead" style="color:#ff6b6b" role="alert">Could not load the files (${escA(FLS.err)}). <button type="button" onclick="flsReload()">Try again</button></p>`;
  else if(!d.uploads.length) h+=`<p class="lead">No uploaded files yet.</p>`;
  else h+=(d.uploads.length>6?`<div style="display:flex;flex-wrap:wrap;gap:8px 16px;align-items:center;margin:4px 0 8px"><input id="fl_q" class="nodirty" type="search" placeholder="Find a file by name" aria-label="Find a file by name" style="flex:1 1 220px;margin:0" oninput="flsFilter()">`+
      `<label style="display:flex;align-items:center;gap:6px;margin:0;text-transform:none;font-size:14px"><input type="checkbox" id="fl_unused" class="nodirty" style="width:auto" onchange="flsFilter()"> Only files not linked anywhere</label>`+
      `<small id="fl_count" style="margin:0">${d.uploads.length} files</small></div>`:'')+
    `<ul class="filelist" style="list-style:none;margin:0;padding:0">`+d.uploads.map(f=>{
      const canReplace=/^(pdf|pptx)$/.test(f.ext);
      return `<li data-file="${escA(f.name)}" data-unused="${f.used&&f.used.length?'0':'1'}" style="border-top:1px solid #23263a;padding:10px 0;display:flex;flex-wrap:wrap;gap:6px 14px;align-items:center">`+
        `<div style="flex:1 1 260px;min-width:0"><a href="${escA(f.url)}" target="_blank" rel="noopener" style="word-break:break-all">${escA(f.name)}</a><br><small style="margin:0">${escA(fileSize(f.size))} · ${escA(new Date(f.time*1000).toLocaleDateString('en',{dateStyle:'medium'}))} · ${fileUsed(f.used)}</small></div>`+
        `<div class="acts" style="display:flex;gap:6px;flex-wrap:wrap"><button type="button" data-u="${escA(f.url)}" onclick="flsCopy(this.dataset.u)">Copy link</button>`+
        (canReplace?`<button type="button" data-u="${escA(f.name)}" onclick="flsPickReplace(this.dataset.u)">Replace</button>`:'')+
        `<button type="button" class="del" data-u="${escA(f.name)}" onclick="flsDelete(this.dataset.u)">Delete</button></div></li>`;
    }).join('')+`</ul><input type="file" id="fl_rep" class="nodirty" hidden accept=".pdf,.pptx" onchange="flsReplace(this)">`+
    `<small>Replace keeps the same link, so nothing else needs to change. It works for PDF and PowerPoint files; for an image or video, upload a new file and change the link.</small>`;
  h+=`</div>`;
  if(d && d.site && d.site.length){
    h+=`<details class="more" data-files-site><summary>Files that come with the website upload (${d.site.length})</summary>`+
      `<p class="lead" style="margin:8px 0">Your paper PDFs and slides in /papers and /slides. They are part of the website files, so the next website upload replaces them: change them by sending the new file to whoever builds the website, or upload a new file above and change the link.</p>`+
      `<ul style="list-style:none;margin:0;padding:0">`+d.site.map(f=>`<li style="border-top:1px solid #23263a;padding:8px 0;display:flex;flex-wrap:wrap;gap:6px 14px;align-items:center"><div style="flex:1 1 260px;min-width:0"><a href="${escA(f.url)}" target="_blank" rel="noopener" style="word-break:break-all">${escA(f.url)}</a><br><small style="margin:0">${escA(fileSize(f.size))} · ${fileUsed(f.used)}</small></div><button type="button" data-u="${escA(f.url)}" onclick="flsCopy(this.dataset.u)">Copy link</button></li>`).join('')+`</ul></details>`;
  }
  app().innerHTML=h; decorate();
  const fs=document.getElementById('fl_folder'); if(fs) fs.onchange=()=>{ FLS.folder=fs.value||null; renderFiles(); };
  if(d && (FLS.folder)) flsFilter();
  if(!d && !FLS.err && !FLS.loading){ FLS.loading=true; flsLoad().finally(()=>{ FLS.loading=false; }); }
}
window.flsReload=()=>{ FLS.data=null; FLS.err=''; renderFiles(); };
async function flsPost(action, body){ const r=await fetch('index.php?action='+action,{method:'POST',headers:{'Content-Type':'application/json'},credentials:'same-origin',body:JSON.stringify(Object.assign({csrf:CSRF},body||{}))}); return r.json(); }
// New folder: lowercase letters, digits and hyphens; "talks/2026" makes a folder inside another.
async function newFolderPrompt(base){
  const raw=window.prompt('Name of the new folder (lowercase letters, digits and hyphens, for example poster-workshop):', base?base+'/':'');
  if(raw==null) return null;
  const name=String(raw).trim().toLowerCase().replace(/\s+/g,'-').replace(/^\/+|\/+$/g,'');
  if(!name) return null;
  const j=await flsPost('files_mkdir',{folder:name});
  if(!j.ok){ toast('Error: '+(j.error||'could not create the folder')); return null; }
  toast('Folder uploads/'+j.folder+'/ created ✓'); return j.folder;
}
window.flsNewFolder=async()=>{ const f=await newFolderPrompt(''); if(f){ FLS.folder=f; FLS.data=null; renderFiles(); } };
window.flsDelFolder=async(f)=>{
  if(!window.confirm('Delete the empty folder uploads/'+f+'/?')) return;
  const j=await flsPost('files_rmdir',{folder:f});
  if(j.ok){ toast('Folder deleted ✓'); FLS.folder=null; FLS.data=null; renderFiles(); } else toast('Error: '+(j.error||'could not delete'));
};
window.flsFilter=()=>{
  const q=((document.getElementById('fl_q')||{}).value||'').trim().toLowerCase(), un=!!(document.getElementById('fl_unused')||{}).checked;
  const fo=FLS.folder||'';
  let n=0; document.querySelectorAll('.filelist > li[data-file]').forEach(li=>{ const show=(!q || li.dataset.file.toLowerCase().includes(q)) && (!un || li.dataset.unused==='1') && (!fo || li.dataset.file.startsWith(fo+'/')); li.style.display=show?'':'none'; if(show) n++; });
  const c=document.getElementById('fl_count'); if(c) c.textContent=n+' of '+document.querySelectorAll('.filelist > li[data-file]').length+' files';
};
window.flsCopy=async(u)=>{
  try{ await navigator.clipboard.writeText(u); toast('Link copied: '+u); return; }catch(_){}
  // Older browsers, or no clipboard permission: copy through a hidden text box, else show the link.
  try{ const t=document.createElement('textarea'); t.value=u; t.className='nodirty'; t.setAttribute('readonly',''); t.style.position='fixed'; t.style.opacity='0'; document.body.appendChild(t); t.select();
    const done=document.execCommand('copy'); t.remove(); if(done){ toast('Link copied: '+u); return; } }catch(_){}
  window.prompt('Copy this link:', u);
};
window.flsUpload=(fi)=>{
  const f=fi.files[0]; fi.value=''; if(!f) return;
  const ext=(f.name.split('.').pop()||'').toLowerCase(); let kind=fileKind(ext);
  if(!kind){ toast('Use a PDF, PowerPoint (.pptx), image or video file'); return; }
  const nm=(document.getElementById('fl_name')||{}).value||'';
  const fold=(document.getElementById('fl_folder')||{}).value||'';
  // Automatic folder: a PDF up to 20 MB is a document (CV, statement), so it goes to documents/. A bigger one stays a slide deck.
  if(ext==='pdf' && !fold && f.size<=20*1024*1024) kind='pdf';
  FLS.busy=true; renderFiles();
  FLS.folder=fold||null;
  const extra=Object.assign({folder:fold||autoFolder(kind)}, nm && kind!=='image' ? {name:nm} : {});
  uploadFileFull(f, kind, extra, j=>{
    FLS.last=j.url; FLS.data=null; FLS.busy=false; renderFiles();
  }).finally(()=>{ if(FLS.busy){ FLS.busy=false; renderFiles(); } });
};
window.flsPickReplace=(name)=>{ FLS.replace=name; const i=document.getElementById('fl_rep'); if(i) i.click(); };
window.flsReplace=(fi)=>{
  const f=fi.files[0]; fi.value=''; const name=FLS.replace; if(!f || !name) return;
  const ext=(f.name.split('.').pop()||'').toLowerCase(), old=(name.split('.').pop()||'').toLowerCase();
  if(ext!==old){ toast('Pick a .'+old+' file to replace '+name); return; }
  if(!window.confirm('Replace '+name+' with '+f.name+'?\n\nThe link stays the same, so every page that links to it shows the new file.')) return;
  uploadFileFull(f, 'slides', {replace:name}, j=>{ toast('Replaced ✓ Same link: '+j.url); FLS.data=null; renderFiles(); });
};
window.flsDelete=async(name)=>{
  const send=async(force)=>{ const r=await fetch('index.php?action=files_delete',{method:'POST',headers:{'Content-Type':'application/json'},credentials:'same-origin',body:JSON.stringify({csrf:CSRF,name,force})}); return r.json(); };
  if(!window.confirm('Delete '+name+'?\n\nThis cannot be undone.')) return;
  try{
    let j=await send(false);
    if(!j.ok && j.used){
      const where=j.used.map(s=>(FILE_SECTION_PAGE[s]||[s])[0]).join(', ');
      if(!window.confirm(name+' is still linked from: '+where+'.\n\nIf you delete it, those links stop working. Delete anyway?')) return;
      j=await send(true);
    }
    if(j.ok){ toast('Deleted ✓'); FLS.data=null; renderFiles(); } else toast('Error: '+(j.error||'could not delete'));
  }catch(e){ toast('Network error'); }
};

// ---- File picker: every "Upload" button next to a link box opens it ----
// Shows the folder this page uploads to (autoFolder), the files already there (pick one to use its link),
// other folders, "New folder", and "Upload a new file here" (the button's own upload then runs as before).
const PICK_EXT = {image:/^(jpe?g|png|webp|gif)$/, pdf:/^pdf$/, slides:/^(pdf|pptx)$/, video:/^(mp4|webm)$/};
function pickGroup(fi){ const a=(fi.getAttribute('accept')||'').toLowerCase(); return /image/.test(a)?'image':/video|mp4|webm/.test(a)?'video':/pptx|presentation/.test(a)?'slides':'pdf'; }
const PICK = {open:false};
document.addEventListener('click', e=>{
  const b=e.target && e.target.closest ? e.target.closest('button.up') : null;
  if(!b || b.dataset.direct==='1') return;
  const fi=b.nextElementSibling; if(!fi || fi.type!=='file') return;
  e.preventDefault(); e.stopImmediatePropagation();
  openPicker(b, fi);
}, true);
async function openPicker(btn, fi){
  const group=pickGroup(fi), handler=fi.getAttribute('onchange')||'';
  const kind=/Headshot/.test(handler)?'headshot':group;
  const row=btn.parentNode, target=row ? row.querySelector('input:not([type=file])') : null;
  Object.assign(PICK, {open:true, btn, fi, group, kind, target, folder:autoFolder(kind), canUse:!!target && !/BodyImage|Headshot/.test(handler), data:null});
  pickerRender();
  try{ const j=await flsPost('files_list',{}); if(j.ok){ PICK.data=j; FLS.data=j; } else PICK.err=j.error||'failed'; }catch(_){ PICK.err='Network error'; }
  if(PICK.open) pickerRender();
}
function pickerClose(){ PICK.open=false; const m=document.getElementById('picker'); if(m) m.remove(); if(PICK.btn) PICK.btn.focus(); }
function pickerRender(){
  let m=document.getElementById('picker');
  if(!m){ m=document.createElement('div'); m.id='picker'; m.setAttribute('role','dialog'); m.setAttribute('aria-modal','true'); m.setAttribute('aria-labelledby','pk_t');
    m.style.cssText='position:fixed;inset:0;z-index:200;background:rgba(0,0,0,.6);display:flex;align-items:flex-start;justify-content:center;padding:6vh 12px;overflow:auto';
    m.addEventListener('click',e=>{ if(e.target===m) pickerClose(); });
    m.addEventListener('keydown',e=>{ if(e.key==='Escape'){ e.stopPropagation(); pickerClose(); } });
    document.body.appendChild(m); }
  const d=PICK.data, ext=PICK_EXT[PICK.group]||/./;
  const folders=[...new Set([...(d&&d.folders)||[], PICK.folder])].filter(Boolean).sort();
  const files=d ? d.uploads.filter(f=>ext.test(f.ext) && (f.name.startsWith(PICK.folder+'/'))) : [];
  const what={image:'image',pdf:'PDF',slides:'PDF or PowerPoint file',video:'video'}[PICK.group];
  m.innerHTML=`<div class="item" style="max-width:640px;width:100%;margin:0;background:var(--panel);box-shadow:0 10px 40px rgba(0,0,0,.5)">`+
    `<div class="item-head"><b id="pk_t">Choose a ${escA(what)}</b><button type="button" onclick="pickerClose()" aria-label="Close">Close</button></div>`+
    `<label for="pk_folder">Folder</label><div style="display:flex;gap:8px;flex-wrap:wrap"><select id="pk_folder" class="nodirty" style="flex:1 1 220px;margin:0">${folders.map(f=>`<option value="${escA(f)}" ${f===PICK.folder?'selected':''}>uploads/${escA(f)}/${f===autoFolder(PICK.kind)?' (this page\'s folder)':''}</option>`).join('')}</select>`+
    `<button type="button" onclick="pickerNewFolder()">New folder</button></div>`+
    `<div style="margin:14px 0"><button type="button" class="primary" id="pk_up" onclick="pickerUpload()">Upload a new ${escA(what)} to uploads/${escA(PICK.folder)}/</button></div>`+
    (PICK.canUse ? `<b style="font-size:14px">Or use a file already in this folder</b>`+
      (!d ? (PICK.err?`<p class="lead" role="alert">Could not load the files (${escA(PICK.err)}).</p>`:`<p class="lead" role="status">Loading…</p>`) :
       files.length ? `<ul style="list-style:none;margin:6px 0 0;padding:0;max-height:45vh;overflow:auto">`+files.map(f=>`<li style="border-top:1px solid var(--line);padding:8px 0;display:flex;gap:10px;align-items:center;flex-wrap:wrap"><a href="${escA(f.url)}" target="_blank" rel="noopener" style="flex:1 1 240px;min-width:0;word-break:break-all">${escA(f.name.split('/').pop())}</a><small style="margin:0">${escA(fileSize(f.size))}</small><button type="button" data-u="${escA(f.url)}" onclick="pickerUse(this.dataset.u)">Use this file</button></li>`).join('')+`</ul>`
       : `<p class="lead" style="margin:6px 0">No ${escA(what)} in this folder yet.</p>`) : '')+
    `</div>`;
  const sel=m.querySelector('#pk_folder'); if(sel) sel.onchange=()=>{ PICK.folder=sel.value; pickerRender(); };
  const first=m.querySelector('#pk_up'); if(first && !m.contains(document.activeElement)) first.focus();
}
window.pickerClose=pickerClose;
window.pickerUpload=()=>{ const fi=PICK.fi; UP.folder=PICK.folder; PICK.open=false; const m=document.getElementById('picker'); if(m) m.remove(); fi.click(); window.addEventListener('focus',()=>setTimeout(()=>{ if(!fi.files || !fi.files.length) UP.folder=null; },800),{once:true}); };
window.pickerUse=(url)=>{ const t=PICK.target; if(t){ t.value=url; t.dispatchEvent(new Event('input',{bubbles:true})); t.dispatchEvent(new Event('change',{bubbles:true})); if(typeof markDirty==='function') markDirty(); } toast('Using '+url); pickerClose(); };
window.pickerNewFolder=async()=>{ const f=await newFolderPrompt(PICK.folder); if(f){ PICK.folder=f; if(PICK.data && !PICK.data.folders.includes(f)) PICK.data.folders.push(f); pickerRender(); } };

// ---- Metrics ----
function renderMetrics(){
  const m = DATA.metrics || {citations:0,hIndex:0,works:0};
  const auto = m.auto===true;
  // In automatic mode the numbers you typed are kept under "manual", so switching back shows them again.
  const man = auto ? ((m.manual && typeof m.manual==='object') ? m.manual : {}) : m;
  const scholar=socLinks().find(x=>x && /scholar\.google/i.test(String(x.url||'')));
  const scholarUrl=(scholar && scholar.url) || man.profileUrl || 'https://scholar.google.com/citations?user=Vy_sw5UAAAAJ&hl=en';
  const opt=(val,on,title,line)=>`<label style="display:flex;align-items:flex-start;gap:10px;text-transform:none;font-size:15px;color:var(--text);margin:8px 0;padding:10px 12px;border:1px solid ${on?'var(--accent2)':'var(--line)'};border-radius:10px;cursor:pointer"><input type="radio" name="m_mode" value="${val}" style="width:auto;margin-top:4px" ${on?'checked':''} onchange="document.getElementById('m_auto').checked=(this.value==='openalex'); renderMetricsMode();"> <span><b>${title}</b><br><small style="margin:0">${line}</small></span></label>`;
  app().innerHTML = `<h2>Research Metrics</h2><p class="lead intro">Your citations and h-index, shown as one small line under the Publications heading.</p>`+
    `<div class="item">`+
    `<p class="lead" style="margin:0 0 4px" data-m-now>Your site shows: <b>${auto?'OpenAlex numbers (automatic)':escA((m.source||'Google Scholar')+' numbers you typed')}</b>.</p>`+
    `<b style="display:block;margin-top:10px">Where should your citation numbers come from?</b>`+
    opt('scholar',!auto,'Google Scholar (I type the numbers)','Usually the highest numbers. Update them whenever you like.')+
    opt('openalex',auto,'OpenAlex (automatic, once a day)','Updated by your website from your ORCID. OpenAlex usually counts fewer citations than Google Scholar.')+
    `<input type="checkbox" id="m_auto" hidden ${auto?'checked':''}>`+
    `<div id="m_live" style="${auto?'':'display:none'};margin-top:12px"><div id="m_live_box" aria-live="polite"><small>Loading the current OpenAlex numbers…</small></div></div>`+
    `<div id="m_manual" style="${auto?'display:none':''};margin-top:12px">`+
    `<p class="lead" style="margin:0 0 6px"><a href="${escA(scholarUrl)}" target="_blank" rel="noopener">Open your Google Scholar profile ↗</a> and copy the "Cited by" total (All) and the h-index (All).</p>`+
    `<label for="m_citations">Citations</label><input id="m_citations" type="number" min="0" value="${escA(man.citations??'')}" placeholder="for example 250">`+
    `<label for="m_hIndex">h-index</label><input id="m_hIndex" type="number" min="0" value="${escA(man.hIndex??'')}" placeholder="for example 6">`+
    `<label for="m_works">Number of works (optional, not shown on the homepage)</label><input id="m_works" type="number" min="0" value="${escA(man.works??'')}">`+
    `<details class="more"><summary>Source name and link</summary>`+
    `<label for="m_source">Source (named in the line on your site)</label><input id="m_source" value="${escA(man.source && !/openalex/i.test(man.source) ? man.source : 'Google Scholar')}">`+
    `<label for="m_profile">Link (where the numbers come from)</label><input id="m_profile" value="${escA(man.profileUrl || scholarUrl)}">`+
    `</details>`+
    `<label for="m_updated">Numbers as of (like 2026-11-21; shown as "updated Mon YYYY"). If you change a number and leave this date as it is, today's date is used.</label><input id="m_updated" value="${escA(man.updated||'')}" placeholder="YYYY-MM-DD">`+
    `</div></div>`+
    `<div class="bar"><button class="primary" onclick="saveMetrics()">Save Metrics</button></div>`+
    ``;
  loadMetricsLive(false);
}
window.renderMetricsMode=()=>{ const on=document.getElementById('m_auto').checked; document.getElementById('m_manual').style.display = on?'none':''; document.getElementById('m_live').style.display = on?'':'none';
  document.querySelectorAll('input[name=m_mode]').forEach(r=>{ r.closest('label').style.borderColor = r.checked?'var(--accent2)':'var(--line)'; });
  if(typeof markDirty==='function') markDirty(); };
// Current numbers served by api/metrics.php (cached on the server, refreshed once a day).
async function loadMetricsLive(refresh){
  const box=document.getElementById('m_live_box'); if(!box) return;
  if(refresh) box.innerHTML='<small>Asking OpenAlex…</small>';
  let j=null;
  try{ const r=await fetch('index.php?action=metrics_status',{method:'POST',headers:{'Content-Type':'application/json'},credentials:'same-origin',cache:'no-store',body:JSON.stringify({csrf:CSRF,refresh:!!refresh})}); j=await r.json(); }catch(e){ j=null; }
  const b=document.getElementById('m_live_box'); if(!b) return;
  const when=t=>t?new Date(t*1000).toLocaleString():'never';
  if(!j||!j.ok){ b.innerHTML='<small>Could not read the live numbers'+(j&&j.error?': '+escA(j.error):'')+'.</small>'; return; }
  if(j.auto && !j.data && !j.tried && !refresh){ loadMetricsLive(true); return; } // first use: fetch once now
  const d=j.data;
  // New numbers from 'Check OpenAlex now': refresh the homepage text that search engines read too.
  if(refresh && j.auto && d && typeof homeSnapshot==='function'){ try{ homeSnapshot(true); }catch(e){} }
  let h = d ? `<p style="margin:0 0 6px">Shown on the website now: <b>${escA(String(d.citations))}</b> citations · h-index <b>${escA(String(d.hIndex))}</b> · ${escA(String(d.works))} works <small>(numbers changed ${escA(d.updated||'?')})</small></p>`
            : `<p style="margin:0 0 6px">No OpenAlex numbers fetched yet; the website shows the numbers from the last build until the first fetch.</p>`;
  h += `<small>Last fetched from OpenAlex: ${escA(when(j.fetched))}.`+(j.error?` Last attempt (${escA(when(j.tried))}) failed: ${escA(j.error)}; the last good numbers stay on the website.`:'')+(j.auto?'':' Save with automatic on to start the daily updates.')+`</small>`;
  if(j.auto) h += `<div class="bar" style="margin-top:8px"><button type="button" onclick="loadMetricsLive(true)">Check OpenAlex now</button></div>`;
  b.innerHTML=h;
}
window.loadMetricsLive=loadMetricsLive;
window.saveMetrics=()=>{
  const prev = DATA.metrics||{};
  const auto = document.getElementById('m_auto').checked;
  if(!auto && !(parseInt(document.getElementById('m_citations').value)>=0 && document.getElementById('m_citations').value!=='')){ toast('Type your citations from Google Scholar first'); document.getElementById('m_citations').focus(); return false; }
  const prevMan = prev.auto===true ? ((prev.manual && typeof prev.manual==='object') ? prev.manual : {}) : prev;
  const num = id=>{ const t=String(document.getElementById(id).value||'').trim(); const n=parseInt(t,10); return (t!=='' && n>=0) ? n : null; };
  const man = { citations:num('m_citations'), hIndex:num('m_hIndex'), works:num('m_works'),
    source: v('m_source') || 'Google Scholar', profileUrl: v('m_profile') || 'https://scholar.google.com/citations?user=Vy_sw5UAAAAJ&hl=en' };
  // The "as of" date: the box as typed. A number that changed while the date was left as it was gets today's date.
  const changed = ['citations','hIndex','works'].some(k=>(man[k]===null?'':String(man[k]))!==(prevMan[k]==null?'':String(prevMan[k])));
  const dt = v('m_updated'); const today = new Date().toISOString().slice(0,10);
  man.updated = (/^\d{4}-\d{2}(-\d{2})?$/.test(dt) && !(changed && dt===String(prevMan.updated||''))) ? dt : (changed || !prevMan.updated ? today : String(prevMan.updated));
  ['citations','hIndex','works'].forEach(k=>{ if(man[k]===null) delete man[k]; }); // an empty box is left out (the site would show 0)
  const rest = Object.assign({}, prev); ['citations','hIndex','works','profileUrl','updated','manual'].forEach(k=>delete rest[k]);
  const data = auto
    ? Object.assign(rest, { auto:true, source:'OpenAlex', manual:man })
    : Object.assign(rest, man, { auto:false });
  DATA.metrics = data; const r=postSection('metrics',data,pageToast('metrics','Metrics')); r.then(()=>loadMetricsLive(false)); return r;
};

// ---- Change password ----
function renderPassword(){
  app().innerHTML = `<h2>Change Password</h2><p class="lead intro">Update your admin login password.</p>`+
    `<div class="item">`+
    `<label for="pw_cur">Current password</label><input id="pw_cur" type="password" autocomplete="current-password">`+
    `<label for="pw_new">New password (at least 10 characters)</label><input id="pw_new" type="password" autocomplete="new-password">`+
    `<label for="pw_new2">New password again</label><input id="pw_new2" type="password" autocomplete="new-password">`+
    `</div>`+
    `<div class="bar"><button class="primary" onclick="savePassword()">Update Password</button></div>`;
}
window.savePassword=async()=>{
  const cur=document.getElementById('pw_cur').value, nw=document.getElementById('pw_new').value, nw2=document.getElementById('pw_new2').value;
  if(nw.length<10){toast('New password must be 10+ characters');return;}
  if(nw!==nw2){toast('New passwords do not match');return;}
  try{
    const r=await fetch('index.php?action=changepw',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({csrf:CSRF,current:cur,new:nw})});
    const j=await r.json();
    if(j.ok){ toast('Password updated ✓'); ['pw_cur','pw_new','pw_new2'].forEach(id=>document.getElementById(id).value=''); }
    else toast('Error: '+(j.error||'failed'));
  }catch(e){toast('Network error');}
};

// ---- Hero ----
const DEFAULT_HERO = {"greeting": "", "name": "Palash Ranjan Roy", "line2": "PhD Researcher in Computer Science · University of Saskatchewan", "line3": "", "navHome": "Home", "badge": "", "description": "I study code clones (how they are detected, refactored and generated), model merging, and efficient large language models for software engineering. I am a PhD researcher in the [Software Research Lab (SRLab)](https://srlab.usask.ca/) and the [Interactive Software Engineering and Analytics (iSE) Lab](https://ise.usask.ca/) at the University of Saskatchewan, supervised by Dr. Kevin Schneider.", "awardText": "ACM SIGSOFT Distinguished Paper Award", "awardMeta": "FSE 2026 · Carbon-Taxed Transformers", "pills": [], "stats": [{"value": "10", "label": "Publications"}, {"value": "97", "label": "Citations"}], "highlights": [{"text": "ACM SIGSOFT Distinguished Paper (FSE 2026)", "url": "/publications/carbon-taxed-transformers/"}, {"text": "Best Doctoral Proposal Award (ICSME 2025)", "url": "/publications/jit-inclusive-clone-refactoring/"}, {"text": "2 papers at ASE 2026", "url": ""}, {"text": "Reviewer for IEEE TSE and ACM TOSEM", "url": ""}]};
function renderHero(){
  const h = DATA.hero || DEFAULT_HERO;
  const hl=(Array.isArray(h.highlights)?h.highlights:[]).map(x=>typeof x==='string'?x:[x&&x.text||'',x&&x.url||''].filter(Boolean).join(' | ')).join('\n');
  app().innerHTML = `<h2>Home / Hero</h2><p class="lead intro">The top banner of your website.</p>`+FMT_HINT+
    `<div class="item">`+
    `<input type="hidden" id="h_name" value="${escA(h.name)}">`+
    `<label for="h_line2" style="margin-top:0">Title line under your name<span class="hint">Also shown on the About page.</span></label><input id="h_line2" value="${escA(h.title||h.titleLine||h.line2)}">`+
    `<label for="h_desc">Intro paragraph<span class="hint">The paragraph under your name at the top of the homepage.</span></label><textarea id="h_desc" style="min-height:120px">${escA(h.description)}</textarea>`+
    hlEditor(hl)+
    `</div>`+headshotField('h',h.photo,h.photoSet,h.photoAlt)+
    `<div id="setslot"></div>`+
    `<p class="ro">The buttons under your intro come from <button type="button" class="linkbtn" onclick="navGo('documents')">CV and documents</button>. Your name comes from <button type="button" class="linkbtn" onclick="navGo('identity:basic')">Name, email and ORCID</button>.</p>`+
    `<details class="more"><summary>More details</summary>`+
    `<label for="h_expected">Expected PhD date, used only when the PhD row on Education has no date (like 2027-08)</label><input id="h_expected" value="${escA(h.expected)}">`+
    `<label for="h_award">Award line, used only when the line under the intro is empty</label><input id="h_award" value="${escA(h.awardText)}">`+
    `<label for="h_awardmeta">Award detail (for example FSE 2026)</label><input id="h_awardmeta" value="${escA(h.awardMeta)}">`+
    `</details>`+
    `<details class="notused"><summary>Not used by the current site (kept for safety)</summary>`+
    `<label for="h_greeting">Greeting</label><input id="h_greeting" value="${escA(h.greeting)}">`+
    `<label for="h_line3">Title line 3</label><input id="h_line3" value="${escA(h.line3)}">`+
    `<label for="h_navhome">Menu name for Home</label><input id="h_navhome" value="${escA(h.navHome||'Home')}">`+
    `<label for="h_badge">Photo badge</label><input id="h_badge" value="${escA(h.badge)}">`+
    `<h4 style="margin:14px 0 6px;color:#a2a5b9;font-size:13px">Role pills</h4><div id="h_pills">`+(h.pills||[]).map(p=>`<div class="row" data-r><input value="${escA(p)}" style="flex:1"><button class="del" onclick="this.parentNode.remove()">✕</button></div>`).join('')+`</div><button onclick="addRow('h_pills',1)">+ Add pill</button>`+
    `<h4 style="margin:14px 0 6px;color:#a2a5b9;font-size:13px">Stats</h4><div id="h_stats">`+(h.stats||[]).map(s=>`<div class="row" data-r><input placeholder="Value" value="${escA(s.value)}" style="width:90px"><input placeholder="Label" value="${escA(s.label)}" style="flex:1"><button class="del" onclick="this.parentNode.remove()">✕</button></div>`).join('')+`</div><button onclick="addRow('h_stats',2)">+ Add stat</button>`+
    `</details>`+
    `<div class="bar"><button class="primary" onclick="saveHero()">Save Home</button></div>`;
}
window.addRow=(id,cols)=>{const d=document.getElementById(id);const el=document.createElement('div');el.className='row';el.setAttribute('data-r','');el.innerHTML=(cols===2?'<input placeholder="Value" style="width:90px"><input placeholder="Label" style="flex:1">':'<input style="flex:1">')+'<button class="del" onclick="this.parentNode.remove()">✕</button>';d.appendChild(el);};
window.saveHero=()=>{
  const pills=[...document.querySelectorAll('#h_pills [data-r]')].map(r=>r.querySelector('input').value.trim()).filter(Boolean);
  const stats=[...document.querySelectorAll('#h_stats [data-r]')].map(r=>{const ins=r.querySelectorAll('input');return {value:ins[0].value.trim(),label:ins[1].value.trim()};}).filter(s=>s.value||s.label);
  // Merge into the saved hero so keys this form does not show are kept. The title line is
  // stored in every key the website reads (title / titleLine win over line2).
  const prev=(DATA.hero && typeof DATA.hero==='object' && !Array.isArray(DATA.hero)) ? DATA.hero : {};
  const line=v('h_line2');
  const highlights=(document.getElementById('h_highlights')?document.getElementById('h_highlights').value:'').split(/\r?\n/).map(l=>l.split('|').map(x=>x.trim())).filter(a=>a[0]).map(([text,url])=>({text,url:url||''}));
  let photoSet=null; try{ photoSet=JSON.parse(document.getElementById('h_photoset').value||'null'); }catch(e){ photoSet=null; }
  const data=Object.assign({}, prev, {highlights,greeting:v('h_greeting'),name:v('h_name'),line2:line,line3:v('h_line3'),navHome:v('h_navhome'),photo:v('h_photo'),photoAlt:v('h_photoalt'),badge:v('h_badge'),description:v('h_desc'),awardText:v('h_award'),awardMeta:v('h_awardmeta'),expected:v('h_expected'),pills,stats});
  if(photoSet && photoSet.jpg===data.photo) data.photoSet=photoSet; else delete data.photoSet;
  if('title' in prev) data.title=line; if('titleLine' in prev) data.titleLine=line;
  DATA.hero=data; return postSection('hero',data,pageToast('hero','Home'));
};

// ---- Biography ----
const DEFAULT_ABOUT = {"paragraphs": ["Palash Ranjan Roy (published as Palash Roy and Palash R. Roy) is a PhD researcher in Computer Science at the University of Saskatchewan, Canada. His research is on code clones (how they are detected, refactored and generated), model merging, and efficient large language models for software engineering. He works in the [Software Research Lab (SRLab)](https://srlab.usask.ca/) and the [Interactive Software Engineering and Analytics (iSE) Lab](https://ise.usask.ca/) under the supervision of Dr. Kevin Schneider, and expects to complete his PhD in August 2028.", "His papers have appeared at FSE, ASE, ICSME, ESEM and IWSC. Carbon-Taxed Transformers, a compression pipeline for language models used in software engineering (FSE 2026), received an ACM SIGSOFT Distinguished Paper Award. He has also received the GSA Research Excellence Award (STEM) and the Department of Computer Science Best Thesis Award (M.Sc.) at the University of Saskatchewan.", "From 2025 to 2026, Palash was President of the University of Saskatchewan Graduate Students' Association, which represents more than 4,000 graduate students. As its spokesperson, he represented graduate students on the University Senate, University Council and the Faculty Council of the College of Graduate and Postdoctoral Studies, and served on several university and award committees. He is also a graduate student member of the search committee for the university's next Provost.", "Originally from Bangladesh, Palash completed his undergraduate studies at BRAC University before moving to Canada for his graduate studies."], "glance": [{"icon": "", "text": "PhD Researcher in Computer Science, University of Saskatchewan"}, {"icon": "", "text": "Member of the Software Research Lab (SRLab) and the iSE Lab, supervised by Dr. Kevin Schneider"}, {"icon": "", "text": "Works on code clones, model merging and efficient large language models for software engineering"}, {"icon": "", "text": "ACM SIGSOFT Distinguished Paper Award, FSE 2026 (Carbon-Taxed Transformers)"}, {"icon": "", "text": "Two papers at ASE 2026, including the MergeSE tool"}, {"icon": "", "text": "President, Graduate Students' Association (2025-26)"}, {"icon": "", "text": "Saskatoon, Canada; originally from Bangladesh"}], "education": [{"degree": "Ph.D. in Computer Science", "place": "University of Saskatchewan | 2024 - Present", "note": "In Progress", "expected": "Aug 2028", "supervisor": "Dr. Kevin Schneider"}, {"degree": "M.Sc. in Computer Science", "place": "University of Saskatchewan | 2022 - 2024", "note": "Degree awarded June 2025", "thesis_slug": "msc-thesis-llms-code-similarity", "supervisor": "Dr. Kevin Schneider and Dr. Banani Roy"}, {"degree": "B.Sc. in Computer Science and Engineering (CSE)", "place": "BRAC University | 2018 - 2022", "note": "Completed", "thesis_title": "A Study on Paper and Author Ranking", "supervisor": "Dr. Mohammad Kaykobad"}], "expNote": "", "experience": [{"role": "Course redesign and guest lecturing, Advanced Software Engineering", "place": "University of Saskatchewan | Winter 2025", "description": "Redesigned the course with Prof. Chanchal K. Roy and two students to cover AI for software engineering and software engineering for AI, and gave some of the lectures.", "category": "teaching", "order": 1}, {"role": "Research Mentor, M.Sc. and junior Ph.D. students", "place": "Software Research Lab (SRLab) and iSE Lab, University of Saskatchewan | Present", "description": "Mentoring four M.Sc. students and junior Ph.D. students on their research.", "category": "teaching", "order": 2}, {"role": "Lead Graduate Teaching Assistant", "place": "Department of Computer Science, University of Saskatchewan | 2022 - Present", "description": "Tutorials, labs, grading and coordination.", "category": "teaching", "order": 4}, {"role": "Research Technician (Software Engineer & Systems Analyst)", "place": "Department of Computer Science, University of Saskatchewan | 2024 - Present", "description": "Research systems, lab support and grant-writing support.", "highlights": ["Assistant Lab Manager, [Software Research Lab (SRLab)](https://srlab.usask.ca/) and [Interactive Software Engineering and Analytics (iSE) Lab](https://ise.usask.ca/): maintains the CFI-funded SOAR research computing facility and hosts lab research prototypes as web services (e.g. mergese.usask.ca).", "Assistant Program Coordinator, [NSERC CREATE SOAR training program](https://soar.usask.ca)."], "category": "research", "order": 1}, {"role": "Graduate Peer Mentor (PAL)", "place": "University Library, University of Saskatchewan | 2026 - Present", "description": "Peer Assisted Learning: small-group workshops and one-to-one meetings for new graduate students.", "category": "teaching", "order": 5, "highlights": ["Workshop: Managing Procrastination in Grad School (August 2026)", "Workshop: [Working with a Supervisor](/slides/workshops/working-with-a-supervisor.pdf) (September 2026)", "Workshop: [Presentations in Grad School: The Basics](/slides/workshops/presentations-in-grad-school-the-basics.pdf) (September 2026)", "Workshop: [Designing a Research Poster](/slides/workshops/designing-a-research-poster.pdf) (September 2026)"]}, {"role": "Visiting Research Student", "place": "University of Saskatchewan | May 2022 - Aug 2022", "description": "Built software engineering research tools and published research on code clones and large language models.", "category": "research"}], "inTheNews": [{"title": "Celebrating Excellence: Computer Science Professor and Graduate Students Receive GSA Awards", "url": "https://www.cs.usask.ca/news/2025/celebrating-excellence-computer-science-professor-and-graduate-students-receive-gsa-awards.php", "publisher": "Department of Computer Science, University of Saskatchewan", "date": "2025-04-08", "kind": "article"}, {"title": "Graduate Student Award Recipients", "url": "https://www.cs.usask.ca/news/2024/graduate-student-award-recipients.php", "publisher": "Department of Computer Science, University of Saskatchewan", "date": "2024-07-29", "kind": "article"}, {"title": "USask ‘clones’ researcher wins international award", "url": "https://news.usask.ca/articles/colleges/2023/usask-clones-researcher-wins-international-award.php", "publisher": "University of Saskatchewan (USask News)", "date": "2023-10-16", "kind": "article"}, {"title": "SRLab members", "url": "https://srlab.usask.ca/members/", "publisher": "Software Research Lab (SRLab), University of Saskatchewan", "date": "", "kind": "profile"}, {"title": "iSE Lab team", "url": "https://ise.usask.ca/team/", "publisher": "Interactive Software Engineering and Analytics (iSE) Lab, University of Saskatchewan", "date": "", "kind": "profile"}]};
function renderAbout(){
  const a = DATA.about || DEFAULT_ABOUT;
  const para=p=>`<div class="row" data-r style="align-items:flex-start"><textarea style="flex:1" aria-label="Paragraph">${escA(p)}</textarea><button class="del" onclick="this.parentNode.remove();markDirty()">✕</button></div>`;
  app().innerHTML = `<h2>Biography</h2><p class="lead intro">Your biography, education, positions and pages about you.</p>`+FMT_HINT+
    `<div data-part="paras"><h3 class="parthead">Biography paragraphs</h3><p class="lead" style="margin-bottom:8px">Shown on the About page, not on the homepage.</p><div id="a_paras">`+(a.paragraphs||[]).map(para).join('')+`</div><button onclick="addPara()">+ Add paragraph</button></div>`+
    `<div data-part="edu"><h3 class="parthead">Education</h3><p class="lead" style="margin-bottom:8px">The expected end date of your PhD (like Aug 2028) also shows after your title at the top of the homepage. Leave it empty to hide it.</p><div id="a_edu">`+(a.education||[]).map(e=>eduRow(e)).join('')+`</div><button onclick="addEdu()">+ Add education</button></div>`+
    `<div data-part="exp"><h3 class="parthead">Positions and teaching roles</h3><p class="lead" style="margin-bottom:8px">Add each role only once on the site. "Shows under" decides the part of Experience it shows in. GSA and other leadership roles go in Leadership roles instead.</p>`+
    `<div id="a_exp" style="margin-top:8px">`+(a.experience||[]).map(x=>expRow(x)).join('')+`</div><button onclick="addExp()">+ Add position or teaching role</button></div>`+
    `<div data-part="news"><h3 class="parthead">Pages about you</h3><p class="lead" style="margin-bottom:8px">Articles and lab pages about you, listed on the About page under "In the news". This is not the same list as Press articles in News. For a news article, use its own headline and date.</p>`+
    `<div id="a_news" style="margin-top:8px">`+(Array.isArray(a.inTheNews)?a.inTheNews:[]).map(n=>newsRow(n)).join('')+`</div><button onclick="addNewsRow()">+ Add page</button></div>`+
    `<details class="more" data-part="photo"><summary>Backup photo, used only when Top of the page has no photo</summary>`+headshotField('a',a.photo,null)+`</details>`+
    `<details class="notused" data-part="notused"><summary>Not used by the current site (kept for safety)</summary>`+
    `<div data-part="glance"><h4 style="margin:14px 0 6px;color:#a2a5b9;font-size:13px">At a Glance</h4><div id="a_glance">`+(a.glance||[]).map(g=>`<div class="row" data-r><input placeholder="Icon" value="${escA(g.icon)}" style="width:60px"><input placeholder="Text" value="${escA(g.text)}" style="flex:1"><button class="del" onclick="this.parentNode.remove()">✕</button></div>`).join('')+`</div><button onclick="addGlance()">+ Add item</button></div>`+
    `<div data-part="expnote"><label for="a_expnote">Intro note above the positions (leave it empty)</label><textarea id="a_expnote">${escA(a.expNote)}</textarea></div>`+
    `</details>`+
    `<div class="bar"><button class="primary" onclick="saveAbout()">Save Biography</button></div>`;
}
const rowHead=(a,b)=>`<div class="item-head"><b>${escA([a,b].map(x=>String(x||'').trim()).filter(Boolean).join(' · ')||'New row')}</b></div>`;
function eduRow(e){ e=e||{}; const known=['degree','place','note','expected','thesis_slug','supervisor','thesis_title']; const extra={}; Object.keys(e).forEach(k=>{ if(known.indexOf(k)<0) extra[k]=e[k]; });
  return `<div class="item" data-r data-extra="${escA(JSON.stringify(extra))}">${rowHead(e.degree,e.place)}<label>Degree</label><input placeholder="Degree" value="${escA(e.degree)}"><label>Where and when (Place | Years)</label><input placeholder="Place | Years" value="${escA(e.place)}"><label>Note (optional)</label><input placeholder="Note (optional)" value="${escA(e.note)}"><label>Expected end date (optional, like Aug 2028)</label><input placeholder="Expected end date (optional)" value="${escA(e.expected)}"><label>Thesis paper (optional, pick from the list)<span class="hint">Shown as "Thesis: title" on this row.</span></label><input placeholder="Page address of the thesis in Publications (optional)" list="dl_papers" value="${escA(e.thesis_slug)}"><label>Thesis title (when the thesis is not in Publications)</label><input placeholder="Thesis title (optional)" value="${escA(e.thesis_title)}"><label>Supervisor or supervisors (optional)</label><input placeholder="e.g. Dr. Kevin Schneider and Dr. Banani Roy" value="${escA(e.supervisor)}"><button class="del" onclick="this.parentNode.remove();markDirty()">Remove</button></div>`; }
const EXP_CATS=[['research','Research & Professional Positions'],['teaching','Teaching & Mentoring']];
// Which homepage part a job shows under (same rule as the website): a set kind decides, otherwise the job title.
const RE_TEACH = /\b(teach\w*|mentor\w*|supervis\w*|tutor\w*|instructor|lecturer|marker|grader)\b/i;
function expSide(cat,role){ cat=String(cat==null?'':cat).trim().toLowerCase(); return (cat ? /^(teaching|mentoring|supervision)$/.test(cat) : RE_TEACH.test(String(role||''))) ? 'teaching' : 'research'; }
function expRow(x){ x=x||{}; const cur=String(x.category==null?'':x.category).trim();
  const opts=`<option value="" ${cur===''?'selected':''}>Automatic (from the job title)</option>`+EXP_CATS.map(([k,l])=>`<option value="${k}" ${cur===k?'selected':''}>${l}</option>`).join('')+
    (cur && !EXP_CATS.some(([k])=>k===cur) ? `<option value="${escA(cur)}" selected>${escA(cur)} (current value, shows under ${expSide(cur,'')==='teaching'?'Teaching &amp; Mentoring':'Positions'})</option>` : '');
  const known=['role','place','description','category','order','highlights']; const extra={}; Object.keys(x).forEach(k=>{ if(known.indexOf(k)<0) extra[k]=x[k]; });
  const hl=Array.isArray(x.highlights)?x.highlights.map(h=>String(h==null?'':h)).join('\n'):(typeof x.highlights==='string'?x.highlights:'');
  return `<div class="item" data-r data-extra="${escA(JSON.stringify(extra))}">${rowHead(x.role,x.place)}<label>Job title</label><input placeholder="Role" value="${escA(x.role)}"><label>Where and when (Place | Years)</label><input placeholder="Place | Years" value="${escA(x.place)}"><label>One-line description</label><textarea placeholder="Description (one line)">${escA(x.description)}</textarea><label>Smaller roles inside this job (optional, one per line)<span class="hint">Shown as bullet points under this job, so they are not listed as separate rows. Links as [text](https://address).</span></label><textarea data-hl placeholder="One bullet per line (optional)">${escA(hl)}</textarea><label>Shows under</label><select data-cat>${opts}</select><label>Order (1 comes first; empty sorts by date)</label><input data-ord placeholder="e.g. 1" value="${escA(x.order==null?'':x.order)}" style="width:120px"><button class="del" onclick="this.parentNode.remove();markDirty()">Remove</button></div>`; }
const NEWS_KINDS=[['article','News article'],['profile','Lab profile page']];
function newsRow(n){ n=n||{}; const known=['title','url','publisher','date','kind']; const extra={}; Object.keys(n).forEach(k=>{ if(known.indexOf(k)<0) extra[k]=n[k]; });
  const opts=NEWS_KINDS.map(([k,l])=>`<option value="${k}" ${(n.kind||'article')===k?'selected':''}>${l}</option>`).join('');
  return `<div class="item" data-r data-extra="${escA(JSON.stringify(extra))}">${rowHead(n.title,n.publisher)}<label>Headline (as on the page)</label><input data-nk="title" placeholder="Headline" value="${escA(n.title)}"><label>Link</label><input data-nk="url" placeholder="https://…" value="${escA(n.url)}"><label>Publisher</label><input data-nk="publisher" placeholder="e.g. Department of Computer Science, University of Saskatchewan" value="${escA(n.publisher)}"><label>Date (like 2025-04-08; needed for a news article)</label><input data-nk="date" placeholder="2025-04-08" value="${escA(n.date)}" style="width:160px"><label>Kind</label><select data-nk="kind">${opts}</select><button class="del" onclick="this.parentNode.remove();markDirty()">Remove</button></div>`; }
window.addNewsRow=()=>{ document.getElementById('a_news').insertAdjacentHTML('beforeend', newsRow({})); openLast('#a_news'); markDirty(); };
window.addEdu=()=>{ document.getElementById('a_edu').insertAdjacentHTML('beforeend', eduRow({})); openLast('#a_edu'); markDirty(); };
window.addExp=(preset)=>{ const p=(preset && typeof preset==='object') ? preset : ((PAGES[PAGE] && PAGES[PAGE].preset) || {}); document.getElementById('a_exp').insertAdjacentHTML('beforeend', expRow(Object.assign({}, p))); openLast('#a_exp'); markDirty(); };
window.addPara=()=>{const d=document.getElementById('a_paras');const el=document.createElement('div');el.className='row';el.setAttribute('data-r','');el.style.alignItems='flex-start';el.innerHTML='<textarea style="flex:1" aria-label="Paragraph"></textarea><button class="del" onclick="this.parentNode.remove();markDirty()">✕</button>';d.appendChild(el);el.querySelector('textarea').focus();markDirty();};
window.addGlance=()=>{const d=document.getElementById('a_glance');const el=document.createElement('div');el.className='row';el.setAttribute('data-r','');el.innerHTML='<input placeholder="Icon" style="width:60px"><input placeholder="Text" style="flex:1"><button class="del" onclick="this.parentNode.remove()">✕</button>';d.appendChild(el);markDirty();};
window.saveAbout=()=>{
  const paragraphs=[...document.querySelectorAll('#a_paras [data-r]')].map(r=>r.querySelector('textarea').value.trim()).filter(Boolean);
  const glance=[...document.querySelectorAll('#a_glance [data-r]')].map(r=>{const ins=r.querySelectorAll('input');return {icon:ins[0].value.trim(),text:ins[1].value.trim()};}).filter(g=>g.text);
  const education=[...document.querySelectorAll('#a_edu [data-r]')].map(r=>{const ins=r.querySelectorAll('input');let extra={};try{extra=JSON.parse(r.getAttribute('data-extra')||'{}')||{};}catch(_){extra={};}const e=Object.assign({},extra,{degree:ins[0].value.trim(),place:ins[1].value.trim(),note:ins[2].value.trim()});const ex=ins[3]?ins[3].value.trim():'';if(ex)e.expected=ex;else if(/^ph\.?d/i.test(e.degree))e.expected='';const th=ins[4]?ins[4].value.trim():'';if(th)e.thesis_slug=th;else delete e.thesis_slug;const tt=ins[5]?ins[5].value.trim():'';if(tt)e.thesis_title=tt;else delete e.thesis_title;const sv=ins[6]?ins[6].value.trim():'';if(sv)e.supervisor=sv;else delete e.supervisor;return e;}).filter(e=>e.degree);
  const experience=[...document.querySelectorAll('#a_exp [data-r]')].map(r=>{const ins=r.querySelectorAll('input');const ta=r.querySelector('textarea:not([data-hl])');const hlEl=r.querySelector('textarea[data-hl]');const c=r.querySelector('[data-cat]');let extra={};try{extra=JSON.parse(r.getAttribute('data-extra')||'{}')||{};}catch(_){extra={};}const o=Object.assign(extra,{role:ins[0].value.trim(),place:ins[1].value.trim(),description:ta?ta.value.trim():'',category:c?c.value:''});if(!o.category)delete o.category;const od=r.querySelector('[data-ord]');const n=od?od.value.trim():'';if(n!==''&&isFinite(Number(n)))o.order=Number(n);else delete o.order;const hls=hlEl?hlEl.value.split('\n').map(t=>t.trim()).filter(Boolean):[];if(hls.length)o.highlights=hls;else delete o.highlights;return o;}).filter(x=>x.role);
  // Keep keys this page doesn't show (e.g. statement), so a save never drops them.
  const base=(DATA.about && typeof DATA.about==='object' && !Array.isArray(DATA.about)) ? DATA.about : {};
  const inTheNews=[...document.querySelectorAll('#a_news [data-r]')].map(r=>{let extra={};try{extra=JSON.parse(r.getAttribute('data-extra')||'{}')||{};}catch(_){extra={};}const g=k=>{const el=r.querySelector('[data-nk="'+k+'"]');return el?el.value.trim():'';};return Object.assign(extra,{title:g('title'),url:g('url'),publisher:g('publisher'),date:g('date'),kind:g('kind')||'article'});}).filter(n=>n.title&&n.url);
  const bad=inTheNews.find(n=>!/^https?:\/\//i.test(n.url)||(n.date&&!/^\d{4}-\d{2}-\d{2}$/.test(n.date))||(n.kind==='article'&&!n.date));
  if(bad){ alert('Not saved. On the About page, under "Pages about you", "'+bad.title+'" needs a link that starts with https:// and, for a news article, a date like 2026-11-21. Open the About page to fix it.'); return false; }
  const data=Object.assign({}, base, {photo:v('a_photo'),paragraphs,glance,education,expNote:v('a_expnote'),experience,inTheNews});
  DATA.about=data; return postSection('about',data,pageToast('about','Biography'));
};

// ---- Generic list sections (publications, gallery, …) ----
// ==== Lists ====
// Plain names and short hints for the fields of the list editors: [label, hint].
const FIELD_LABELS = {
  _:{ title:['Title'], date:['Date','Like 2026-11-21. A year alone also works.'], pinned:['Show in the Latest list next to your photo','Up to the number set on Latest list.'],
    paper_slug:['Paper this is about','Pick from the list.'], link:['Link','Starts with https:// or /.'], url:['Link','Starts with https:// or /.'], order:['Order','1 comes first. Empty sorts by date.'], description:['Description'] },
  publications:{
    authors:['Authors, as on the paper'], venue:['Where it was published'], venue_short:['Short venue name','For example: FSE 2026.'], year:['Year'],
    type:['Kind of paper','Doctoral Symposium papers and theses get their own label on the site.'], selected:['Feature on the homepage','Featured papers show first.'],
    award:['Award for this paper'], venue_rank:['Venue ranking','For example: CORE A*.'],
    doi:['DOI','Just the number, like 10.1145/3510003.'], arxiv:['arXiv number','Like 2401.01234.'],
    pdf:['PDF of the paper','For IEEE papers, upload your accepted version, not the IEEE PDF.'],
    slides_url:['Slides','Upload a PDF or PPTX, or paste a link (SpeakerDeck, SlideShare, Google Slides). Shows only when filled in.'],
    video:['Video','Upload an MP4 or WebM, or paste a YouTube or Vimeo link. Shows only when filled in.'],
    code_url:['Code repository','For example a GitHub link. Shows as "Replication package" when the Replication package box is empty.'], tool_url:['Tool link','Not shown on the paper. A GitHub link here is used as the Replication package only when the two boxes above are empty. Hosted tools go under Tools & Benchmarks, where they show as "Live tool".'], artifact_url:['Replication package','For example a Zenodo link. Every paper shows at most one "Replication package" link.'], dataset_url:['Dataset','Not shown on the paper. Used as the Replication package only when nothing above is set. Datasets go under Tools & Benchmarks.'],
    abstract:['Abstract','The official abstract.'], description:['Short summary','Used when there is no abstract.'],
    tags:['Research topics','Change the list on Topic tags.'], ml_topics:['AI and ML topics','Change the list on Topic tags.'], my_role:['Your role','Optional. One short line, shown as "Role: …" under featured papers and on the paper page.'],
    slug:['Page address','Filled in from the title. Do not change it after publishing.'], authors_full:['Full author names, one per line','Used in citations, in the published order.'],
    equal_contribution:['Joint first authors','Names as in the full author names, separated by commas. Each gets an asterisk.'],
    companion_of:['Belongs to this paper','For a poster or short version. Pick the main paper.'], track:['Track','For example: Research Track, Tool Track, Doctoral Symposium.'],
    keywords:['Keywords for search engines','One per line.'], display_keywords:['Keywords to show instead of the tags','Optional. Separated by commas.'],
    relevant_to:['Who this helps','One per line. Used by search tools.'], problem:['The problem it solves','One sentence. Used by search tools.'],
    seo_title:['Short title for search results (optional)','At most 60 characters, for example "LLMs for Generating Semantic and Cross-Language Clones". Search engines show it; your pages and shared links keep the full title.'], tool_name:['Name of the tool from this paper','For example CLEAR. Kept for your records; papers no longer show tool links.'], bibtex:['BibTeX','Made for you when empty.'],
    pages:['Pages'], first_page:['First page'], last_page:['Last page'], venue_full:['Full venue name','For example: Proceedings of the ACM on Software Engineering.'],
    publisher:['Publisher','For example: IEEE or ACM.'], volume:['Volume'], issue:['Issue'], published_date:['Date published','Like 2026-07-15.'], issn:['ISSN'],
    status:['Status','"Accepted, to appear" shows that wording before the venue. Switch it to Published when the proceedings are out and you add the DOI.'],
    updated:['Date this entry last changed','Optional, like 2026-12-18. Tells search engines to visit the paper page again. Change it when you add a PDF, DOI or other details.'],
    handle:['Library link','For a thesis, like https://hdl.handle.net/10388/16429. A thesis needs this instead of a DOI.'], institution:['University','The university that gave the degree.'],
    dissertation_name:['Thesis title as filed','For example: M.Sc. thesis.'], in_support_of:['In support of','For example: M.Sc. in Computer Science.'], degree:['Degree','Optional. Short degree name shown before "thesis", like M.Sc.'],
    preprint:['Old PDF link','Use PDF of the paper instead.'] },
  highlights:{ kind:['Kind'], organization:['Given by'], year:['Year','Shown in Awards & Honors, like 2026.'], description:['Note','Shown only for nominations, on the About page.'],
    link:['Link','The press article or award page, shown as "Press". Starts with https:// or /.'], paper_slug:['Paper this is about','Pick from the list. Leave empty if the award is not for a paper.'], image:['Image'],
    date:['Exact date','Optional, like 2026-03-05. Used to sort the Latest list.'] },
  news:{ date:['Date shown on the site (you can change it)','Pick a day from the calendar, click Today, or type it (2026-11-21; a month like 2026-11 or a year also works). Newer dates show first.'], tag:['Label','Leave on "Pick for me" if unsure.'], url:['Link'],
    links:['Extra links','One per line: text, then a bar, then the link. The text must appear in the title. For example: research track | /publications/…/'], icon:['Icon'],
    paper_slug:['Paper this is about','Optional. Pick from the list.'] },
  media:{ outlet:['Published by','For example: USask News.'], title:['Article title','Shown in News only when its link matches no award.'],
    url:['Link','If it is the same as an award\'s link, the article shows as that award\'s Press link. Change both links together.'] },
  gallery:{ image:['Photo'], altText:['What the photo shows','Read aloud to people who cannot see it. Name yourself when you are in it.'], caption:['Caption','Optional line under the photo. When empty, the text above is used.'],
    featuresOwner:['Are you in this photo?'], creditText:['Photo credit','Optional, like the photographer or "University of Saskatchewan".'], date:['Date','A year or a month, like 2026 or Jun 2026. Leave empty if unsure.'] },
  leadership:{ role:['Role'], organization:['Organization'], period:['When','Shown as written, like 2025 – 2026.'], place:['Where'],
    description:['One line under the role','For example: Elected to lead the association for more than 4,000 graduate students.'], highlights:['Outcomes of this role','One per line. All of them show on the Leadership page; the homepage shows the first few.'], home_outcomes:['Outcomes shown on the homepage','How many of the outcomes above show on the homepage (default 3; 0 shows none). A link leads to the Leadership page with all of them and the committee seats.'],
    id:['Short name','So committee seats can show under this role. For example: gsa.'], aboutOnly:['Show only on the About page'], date:['Start date','Optional, like 2025-05-01. Used to sort the Latest list.'] },
  service:{ role:['Role'], category:['Kind','Changing it moves this item to another page.'], venues:['Journals and conferences'],
    venue:['Event or venue'], details:['Longer note','Shown only on the About page.'], under:['Shown under this role'],
    period:['When','Shown as written, like Feb 2026 or 2023 – 2026. For a role held several times, list every period here.'], description:['Description','One line on the homepage.'],
    date:['Exact date','Optional, like the day of a talk (2026-11-21). Used to sort the Latest list.'], link:['Link','Optional, like a talk page or a recording.'] },
  blog:{ summary:['Short summary','Shown in lists and in search results.'], cover:['Cover image'], coverAlt:['Cover image description','Optional. A few words on what the picture shows, read out by screen readers and used by search engines. If you leave it empty, the site uses "Cover image for" and the post title.'], coverWidth:['Cover width','Filled in for you when you upload a cover.'],
    coverHeight:['Cover height','Filled in for you when you upload a cover.'], coverSrcset:['Cover sizes','Filled in for you when you upload a cover. Leave it as it is.'],
    body:['Text of the post'], draft:['Draft: keep this post hidden from visitors','Its own page opens only while you are signed in to this admin, so you can preview it here.'], tags:['Tags','Separated by commas.'],
    slug:['Page address','Filled in from the title. Do not change it after publishing.'] },
  faq:{ q:['Question'], a:['Answer','Plain and factual. Links as [text](https://address).'] },
  references:{ name:['Name'], title:['Job title'], image:['Photo'], text:['Text'] },
};
// Labels that change on one view of an editor.
const VIEW_LABELS = {
  'service:talk':{ description:['Talk title'], venue:['Event'] },
  'service:reviewing':{ venues:['Journals and conferences'] },
  'service:committees':{ under:['Shown under this role'], description:['Description','Shown on the About page. A seat shown under a role shows only its name on the homepage.'] },
};
// Field groups in each list row: open groups first, then folds. Any field not listed goes into More details.
const FIELD_GROUPS = {
  publications:{ open:[['The basics',['title','authors','venue','venue_short','year','type','status','selected','award','venue_rank']],['Links and files',['pdf','arxiv','slides_url','video','doi','artifact_url','code_url','tool_url','dataset_url']],['Summary and topics',['abstract','description','tags','ml_topics','my_role']]],
    more:['seo_title','slug','authors_full','equal_contribution','companion_of','track','keywords','display_keywords','relevant_to','problem','tool_name','bibtex'],
    closed:[['Citation details',['pages','venue_full','publisher','volume','issue','first_page','last_page','published_date','updated','issn']],['Only for a thesis',['handle','institution','dissertation_name','in_support_of','degree']]], notused:['preprint'] },
  highlights:{ open:[['',['title','year','date','kind','organization','link','paper_slug','pinned']]], more:['description'], notused:['image'] },
  news:{ open:[['',['date','title','url','paper_slug','tag','pinned']]], more:['links'], notused:['icon','description'] },
  media:{ open:[['',['outlet','date','title','url']]] },
  gallery:{ open:[['',['image','title','caption','altText','description']]], more:['featuresOwner','date','creditText'] },
  leadership:{ open:[['',['role','organization','period','place','link','description','highlights','home_outcomes','pinned']]], more:['id','order','date','aboutOnly'] },
  service:{ open:[['',['role','period','description','venue','venues','category','under','link','pinned']]], more:['details','order','date'] },
  blog:{ open:[['',['title','date','summary','cover','coverAlt','body','draft','tags']]], more:['slug','coverWidth','coverHeight','coverSrcset'] },
  faq:{ open:[['',['q','a']]] },
  references:{ open:[['',['name','title','image','text']]] },
};
const VIEW_GROUPS = {
  'service:committees':{ open:[['',['role','period','description','under','link','pinned','category']]], more:['venue','venues','details','order','date'] },
  'service:reviewing':{ open:[['',['role','venues','period','link','pinned','category']]], more:['description','venue','details','under','order','date'] },
  'service:talk':{ open:[['',['description','venue','period','date','link','pinned','category']]], more:['role','venues','details','under','order'] },
  'service:supervision':{ open:[['',['role','description','period','link','pinned','category']]], more:['venue','venues','details','under','order','date'] },
};
// Choices for 'select' fields. A value not in the list (typed by hand earlier) is kept as an extra option.
const SELECT_OPTS = {
  publications:{ status:[['','Published'],['accepted','Accepted, to appear']], type:[['conference','Conference paper'],['journal','Journal article'],['workshop','Workshop paper'],['poster','Poster'],['doctoral_symposium','Doctoral Symposium paper'],['thesis','Thesis']] },
  highlights:{ kind:[['award','Award'],['scholarship','Scholarship'],['nomination','Nomination (shows only on the About page)']] },
  news:{ tag:[['','Pick for me'],['Paper','Paper'],['Award','Award'],['Role','Role'],['Service','Service'],['Talk','Talk'],['Release','Release'],['Press','Press'],['News','News']] },
  service:{ category:[['governance','Committee seat (can show under a role)'],['organizing','Organizing role'],['reviewing','Reviewing'],['talk','Invited talk'],['supervision','Student you supervise']] },
};
// Which page shows a service item of each kind.
const SERVICE_PAGE = {governance:'service:committees', organizing:'service:committees', reviewing:'service:reviewing', talk:'service:talk', supervision:'service:supervision'};
const EXP_PAGE = {research:'about:jobs', teaching:'about:teaching'};
// Research-area tags (settings.tagVocabulary); this list is used until the vocabulary is saved.
const DEFAULT_TAG_VOCAB = [{"tag":"Software Maintenance & Evolution","label":""},{"tag":"Program Comprehension","label":""},{"tag":"Code Clones","label":""},{"tag":"Refactoring","label":""},{"tag":"Empirical SE","label":"Empirical Software Engineering"},{"tag":"AI4SE","label":"AI for Software Engineering"},{"tag":"SE4AI","label":"Software Engineering for AI"},{"tag":"Green & Sustainable SE","label":""},{"tag":"Model Merging","label":""},{"tag":"OOD Generalization","label":"Out-of-Distribution Generalization"},{"tag":"Benchmark","label":""},{"tag":"Tool","label":""},{"tag":"Scientometrics","label":""}];
const DEFAULT_ML_VOCAB = ["Model Merging","Task Arithmetic (TIES, DARE)","Out-of-Distribution Generalization","Multi-Task Learning","Code Language Models","Hugging Face Tooling","Model Compression","Pruning","Quantization","Knowledge Distillation","Efficient & Green LLMs","LLM-Generated Code","Large Language Models","LLM Evaluation","Benchmarks & Datasets","Prompting","Prompting (Few-Shot)"].map(tag=>({tag,label:''}));
const DEFAULT_AREA_TAGS = ["Software Maintenance & Evolution","Program Comprehension","Code Clones","Refactoring","Empirical SE","AI4SE","SE4AI","Green & Sustainable SE"];
const DEFAULT_ML_AREA_TAGS = ["Model Merging","Model Compression","Out-of-Distribution Generalization","Code Language Models","LLM-Generated Code","Efficient & Green LLMs"];
function tagVocab(){ const v=DATA.settings && Array.isArray(DATA.settings.tagVocabulary) ? DATA.settings.tagVocabulary : DEFAULT_TAG_VOCAB; return v.filter(t=>t && String(t.tag||'').trim()); }
function mlVocab(){ const v=DATA.settings && Array.isArray(DATA.settings.mlTopicVocabulary) ? DATA.settings.mlTopicVocabulary : DEFAULT_ML_VOCAB; return v.filter(t=>t && String(t.tag||'').trim()); }
// "Files up to N MB work on your server": the smaller of the site's own limit and the server's upload limit.
function sizeNote(maxMb){
  const raw=String((UPLOAD_LIMITS&&UPLOAD_LIMITS.upload_max_filesize)||'').trim(); const m=/^(\d+(?:\.\d+)?)\s*([kmg]?)/i.exec(raw);
  let mb=parseFloat(maxMb)||0;
  if(m){ const n=parseFloat(m[1]), u=(m[2]||'').toLowerCase(); const srv=u==='g'?n*1024:u==='m'?n:u==='k'?n/1024:n/1048576; if(srv>0 && srv<mb) return `Files up to ${Math.round(srv*10)/10} MB work on your server. For a bigger file, ask your web host to raise the upload limit.`; }
  return `Files up to ${mb} MB work on your server.`;
}
const LIMIT_NOTE = () => `Your server accepts files up to ${escA(UPLOAD_LIMITS.upload_max_filesize||'?')}. For a bigger file, ask your web host to raise the upload limit.`;
const SINGULAR = {publications:'Paper',highlights:'Award',news:'News item',media:'Article',gallery:'Photo',leadership:'Leadership role',service:'Service item',references:'Reference',blog:'Blog post',faq:'Question'};
const isTrue = x => x===true || /^(yes|true|1|on)$/i.test(String(x==null?'':x).trim());
function humanize(k){ return String(k).replace(/_/g,' ').replace(/([a-z])([A-Z])/g,'$1 $2').toLowerCase().replace(/^./,c=>c.toUpperCase()); }
function labelPair(section,key){
  const vl=VIEW_LABELS[PAGE] && current===section && VIEW_LABELS[PAGE][key];
  return vl || (FIELD_LABELS[section] && FIELD_LABELS[section][key]) || FIELD_LABELS._[key] || [humanize(key)];
}
function fieldLabel(section,key){ const [l,h]=labelPair(section,key); return escA(l)+(h?`<span class="hint">${escA(h)}</span>`:''); }
// "Shown under this role": a leadership role's short name, or nothing (own line). Stores the same text as before.
// The words for a leadership role's short name, like "GSA President" for "gsa".
function underName(id){
  id=String(id==null?'':id).trim(); if(!id) return '';
  const l=(Array.isArray(DATA.leadership)?DATA.leadership:[]).find(x=>x && String(x.id||'').trim()===id);
  if(!l) return 'A role that is not on Leadership roles any more';
  const org=String(l.organization||'').trim(), role=String(l.role||'').trim(); const ab=/\(([A-Z][A-Za-z&]{1,9})\)/.exec(org);
  return ab && role ? ab[1]+' '+role : [role,org].filter(Boolean).join(', ') || 'A leadership role';
}
function underSelect(val){
  const cur=val==null?'':String(val).trim();
  const opts=[['','On its own line']];
  (Array.isArray(DATA.leadership)?DATA.leadership:[]).forEach(l=>{ const id=String((l&&l.id)||'').trim(); if(id && !opts.some(o=>o[0]===id)) opts.push([id, underName(id)]); });
  (Array.isArray(DATA.service)?DATA.service:[]).forEach(x=>{ const u=String((x&&x.under)||'').trim(); if(u && !opts.some(o=>o[0]===u)) opts.push([u, underName(u)]); });
  if(cur && !opts.some(o=>o[0]===cur)) opts.push([cur,cur]);
  return `<select data-k="under" onchange="mark()">${opts.map(([k,l])=>`<option value="${escA(k)}" ${k===cur?'selected':''}>${escA(l)}</option>`).join('')}</select>`+
    `<small>To show seats under another role, give that role a short name on Leadership roles (More details).</small>`;
}
// ---- Reviewing venues: a list of Name and Link boxes. They are saved as the same one line as before,
// "[name](link) · [name](link)", in the hidden box (data-k="venues"), which only changes when a box here changes.
function parseVenues(str){
  const t=String(str==null?'':str).trim(); if(!t) return [];
  return t.split(/\s*·\s*/).map(x=>x.trim()).filter(Boolean).map(x=>{ const m=/^\[([^\]]*)\]\(([^)\s]*)\)$/.exec(x); return m ? {name:m[1],url:m[2]} : {name:x,url:''}; });
}
function joinVenues(rows){ return rows.map(r=>({name:String(r.name||'').trim(),url:String(r.url||'').trim()})).filter(r=>r.name).map(r=>r.url?`[${r.name.replace(/[\[\]]/g,'')}](${r.url})`:r.name).join(' · '); }
function venueRow(r){ r=r||{};
  return `<div class="vrow"><input data-vn="name" value="${escA(r.name)}" placeholder="Name, like IEEE TSE" aria-label="Venue name"><input data-vn="url" value="${escA(r.url)}" placeholder="Link (optional), like https://…" aria-label="Venue link">`+
    `<button type="button" class="mv" title="Move up" aria-label="Move up" onclick="moveVenue(this,-1)">↑</button><button type="button" class="mv" title="Move down" aria-label="Move down" onclick="moveVenue(this,1)">↓</button><button type="button" class="del" onclick="delVenue(this)">Remove</button></div>`; }
function venuesHtml(val){
  const s0=val==null?'':(typeof val==='string'?val:String(val));
  return `<div class="venues" data-venues><input type="hidden" data-k="venues" value="${escA(s0)}"><div class="vrows">${parseVenues(s0).map(venueRow).join('')}</div>`+
    `<button type="button" onclick="addVenue(this)">+ Add venue</button><small>Each venue shows as one name on the Reviewer line, in this order. The link is optional.</small></div>`;
}
function syncVenues(box){ if(!box) return; const h=box.querySelector('input[data-k="venues"]'); if(!h) return;
  h.value=joinVenues([...box.querySelectorAll('.vrow')].map(r=>({name:r.querySelector('[data-vn="name"]').value,url:r.querySelector('[data-vn="url"]').value}))); markDirty(); }
document.addEventListener('input',e=>{ const t=e.target; if(t && t.matches && t.matches('[data-venues] [data-vn]')) syncVenues(t.closest('[data-venues]')); });
window.addVenue=(btn)=>{ const box=btn.closest('[data-venues]'); box.querySelector('.vrows').insertAdjacentHTML('beforeend',venueRow({})); const rows=box.querySelectorAll('.vrow'); const f=rows[rows.length-1].querySelector('[data-vn="name"]'); try{ f.scrollIntoView({block:'center'}); }catch(_){} f.focus(); markDirty(); };
window.delVenue=(btn)=>{ const box=btn.closest('[data-venues]'); btn.closest('.vrow').remove(); syncVenues(box); };
window.moveVenue=(btn,dir)=>{ const r=btn.closest('.vrow'), box=r.closest('[data-venues]'); const o=dir<0?r.previousElementSibling:r.nextElementSibling; if(!o) return; if(dir<0) o.before(r); else o.after(r); syncVenues(box); };
function fieldHtml(section, idx, key, type, val){
  const L=`<label>${fieldLabel(section,key)}</label>`;
  if(section==='service' && key==='under') return L+underSelect(val);
  if(section==='service' && key==='venues') return L+venuesHtml(val);
  if(type==='select'){
    const opts=((SELECT_OPTS[section]||{})[key])||[];
    const cur=val==null?'':String(val);
    const known=opts.some(([k])=>k===cur);
    const o=opts.map(([k,l])=>`<option value="${escA(k)}" ${k===cur?'selected':''}>${escA(l)}</option>`).join('')+
      ((!known)?`<option value="${escA(cur)}" selected>${cur?escA(cur)+' (current value)':'(not set)'}</option>`:'');
    return L+`<select data-k="${key}" onchange="mark()">${o}</select>`;
  }
  if(type==='tags' || type==='mltags'){
    const cur=(Array.isArray(val)?val:String(val==null?'':val).split(type==='mltags'?/[;\n]/:',')).map(x=>String(x).trim()).filter(Boolean);
    const vocab=type==='mltags'?mlVocab():tagVocab(); const names=vocab.map(t=>t.tag);
    const extra=cur.filter(t=>names.indexOf(t)<0);
    const box=(t,label,on,unknown)=>`<label style="display:inline-flex;align-items:center;gap:6px;font-size:13.5px;color:#e8e8ef;margin:4px 14px 4px 0"><input type="checkbox" value="${escA(t)}" ${on?'checked':''} style="width:auto" onchange="mark()"> ${escA(t)}${label?` <span style="color:#7a7f98">(${escA(label)})</span>`:''}${unknown?' <span style="color:#e0b867">(not in the tag list)</span>':''}</label>`;
    // data-order keeps the saved order of the ticked tags (the website picks keywords in that order).
    return L+`<div data-k="${key}" data-t="tags" data-order="${escA(JSON.stringify(cur))}" style="padding:4px 0">`+
      vocab.map(t=>box(t.tag,t.label,cur.indexOf(t.tag)>=0,false)).join('')+extra.map(t=>box(t,'',true,true)).join('')+`</div>`;
  }
  if(type==='slides' || type==='video'){
    const v0=val==null?'':String(val);
    const acc=type==='slides' ? '.pdf,.pptx,application/pdf,application/vnd.openxmlformats-officedocument.presentationml.presentation' : '.mp4,.webm,video/mp4,video/webm';
    const btn=type==='slides' ? 'Upload PDF / PPTX' : 'Upload MP4 / WebM';
    const max=type==='slides' ? '50 MB' : '200 MB';
    return `<div class="imgfield">${L}`+
      `<div class="uprow"><input data-k="${key}" value="${escA(v0)}" placeholder="${type==='slides'?'/uploads/… or https://speakerdeck.com/…':'/uploads/… or https://www.youtube.com/watch?v=…'}" oninput="mark()"><button type="button" class="up" onclick="this.nextElementSibling.click()">${btn}</button><input type="file" accept="${acc}" hidden onchange="onPickMedia(this,'${type}')"><button type="button" class="del" title="Clear: the link disappears from the website" onclick="const i=this.closest('.uprow').querySelector('input[data-k]');i.value='';mark();markDirty()">Clear</button></div>`+
      (v0?`<small>Current: <a href="${escA(v0)}" target="_blank" rel="noopener">${escA(v0)}</a></small>`:`<small>Empty: no ${type==='slides'?'Slides':'Video'} link shows for this paper.</small>`)+
      `<small>${sizeNote(max)}</small></div>`;
  }
  if(type==='tri'){
    // yes / no / automatic: "no" is stored as false, "automatic" leaves the key out.
    const cur = val===true || /^(true|yes|1)$/i.test(String(val??'')) ? 'yes' : (val===false || /^(false|no|0)$/i.test(String(val??'')) ? 'no' : '');
    const o=(x,l)=>`<option value="${x}" ${cur===x?'selected':''}>${l}</option>`;
    return L+`<select data-k="${key}" data-t="tri" onchange="mark()">${o('','Automatic (yes if the title, the description or "What the photo shows" names you)')}${o('yes','Yes, I am in this photo')}${o('no','No, I am not in this photo')}</select>`;
  }
  if(type==='bool'){
    return `<label style="display:flex;align-items:flex-start;gap:8px;font-size:14px;color:#e8e8ef;margin-top:14px"><input type="checkbox" data-k="${key}" data-t="bool" style="width:auto;margin-top:3px" ${isTrue(val)?'checked':''} onchange="mark()"> <span>${fieldLabel(section,key)}</span></label>`;
  }
  if(type==='inlinks'){
    const txt=(Array.isArray(val)?val:[]).map(l=>typeof l==='string'?l:[l&&l.text||'',l&&l.url||'',l&&l.label||''].filter((x,i)=>x||i<2).join(' | ')).join('\n');
    return L+`<textarea data-k="${key}" data-t="inlinks" oninput="mark()" placeholder="research track | /publications/…/ | ASE 2026 research track paper: …">${escA(txt)}</textarea>`;
  }
  if(type==='csv' || type==='lines'){
    const sep = type==='csv' ? ', ' : '\n';
    const txt = Array.isArray(val) ? val.join(sep) : (val == null ? '' : String(val));
    if(type==='csv') return L+`<input data-k="${key}" data-t="csv" value="${escA(txt)}" oninput="mark()">`;
    return L+`<textarea data-k="${key}" data-t="lines" oninput="mark()">${escA(txt)}</textarea>`;
  }
  val = val == null ? '' : (typeof val === 'object' ? JSON.stringify(val) : String(val));
  if(type==='area'){
    if(section==='blog' && key==='body'){
      // The text box first and tall; the image upload under it. The caption box shows after an image is added.
      return L+`<textarea data-k="${key}" rows="15" oninput="mark()" placeholder="Write your post here.">${escA(val)}</textarea>`+
        `<div class="blogimg" style="margin:8px 0 2px;padding:8px 10px;border:1px dashed #33334a;border-radius:8px;background:#161622">`+
        `<div class="uprow" style="align-items:center"><b style="font-size:13.5px;font-weight:600;color:var(--muted);flex:1">Add an image to the post</b>`+
        `<button type="button" class="up" onclick="this.parentNode.querySelector('.bi_file').click()">Upload image</button>`+
        `<input type="file" class="bi_file" accept="image/*" hidden onchange="onPickBodyImage(this)">`+
        `</div>`+
        `<div class="capbox" hidden><label>Caption for this image (optional)<span class="hint">It shows under the image.</span></label><input type="text" class="bi_cap nodirty" oninput="onBodyCaption(this)"></div>`+
        `<small>The image goes where your cursor is in the text. Paste a YouTube or PDF link on its own line to show it in the post.</small>`+
        `</div>`;
    }
    return L+`<textarea data-k="${key}" oninput="mark()">${escA(val)}</textarea>`;
  }
  if(type==='image'){
    const thumb = val ? `<img class="thumb" src="${escA(val)}" alt="">` : '';
    return `<div class="imgfield">${L}`+
      `<div class="uprow"><input data-k="${key}" value="${escA(val)}" oninput="mark()"><button type="button" class="up" onclick="this.nextElementSibling.click()">Upload</button><input type="file" accept="image/*" hidden onchange="onPickImage(this)"></div>`+
      `${thumb}</div>`;
  }
  // Dates of news, awards, blog posts and press articles: a text box (a day, a month like 2026-11, or a
  // year all work), a calendar to pick a day, and Today. The text box is what gets saved.
  if(key==='date' && /^(news|highlights|blog|media)$/.test(section)){
    const iso=/^\d{4}-\d{2}-\d{2}$/.test(String(val||'')) ? String(val) : '';
    return L+`<div class="uprow date-row"><input data-k="date" value="${escA(val)}" placeholder="YYYY-MM-DD" oninput="mark(); const c=this.parentNode.querySelector('.date-cal'); if(c) c.value=/^\\d{4}-\\d{2}-\\d{2}$/.test(this.value)?this.value:'';">`+
      `<input type="date" class="date-cal nodirty" value="${escA(iso)}" aria-label="Pick a date from a calendar" title="Pick a date" style="flex:0 0 auto;width:auto" onchange="if(this.value){ const t=this.parentNode.querySelector('[data-k=date]'); t.value=this.value; t.dispatchEvent(new Event('input',{bubbles:true})); }">`+
      `<button type="button" class="up" onclick="const t=this.parentNode.querySelector('[data-k=date]'); t.value=todayISO(); t.dispatchEvent(new Event('input',{bubbles:true}));">Today</button></div>`;
  }
  if(type==='url'){
    return L+`<div class="uprow"><input data-k="${key}" value="${escA(val)}" placeholder="https://…" oninput="mark()"><button type="button" class="up" onclick="fetchTitle(this)">Fetch title</button></div>`+
      `<small>Paste the link, then click Fetch title to fill in the title from the page.</small>`;
  }
  if(type==='pdf'){
    return `<div class="imgfield">${L}`+
      `<div class="uprow"><input data-k="${key}" value="${escA(val)}" placeholder="Upload a PDF, or paste an arXiv or DOI link" oninput="mark()"><button type="button" class="up" onclick="this.nextElementSibling.click()">Upload PDF</button><input type="file" accept="application/pdf" hidden onchange="onPickPdf(this)"></div>`+
      (val?`<small>Current: <a href="${escA(val)}" target="_blank" rel="noopener">${escA(val)}</a></small>`:'')+`</div>`;
  }
  const dl=(key==='paper_slug' || key==='companion_of') ? ' list="dl_papers"' : '';
  return L+`<input data-k="${key}" value="${escA(val)}"${dl} oninput="mark()">`;
}
// "How to update this page" (a closed fold under each page's header).
const HOWTO = {
  hero:'Change the text and click <b>Save top of the page</b>. For a new photo, click <b>Upload new profile photo</b>, pick a file, then save.',
  'identity:basic':'Change a field and click <b>Save name and email</b>. Every page uses the new value at once.',
  identity:'Change a field and click <b>Save Identity</b>. Most fields here are only read by search engines and AI tools.',
  'settings:latest':'Tick the items you want under "Choose what shows", set how many show, then click Save.',
  documents:'Click <b>+ Add document</b>, pick the kind, click <b>Upload PDF</b>, then <b>Save Documents</b>. To replace a file, upload again on that row and save.',
  research:'Edit the statement or a theme card, then <b>Save Research</b>. Use <b>Add a paper</b> to link a theme to its papers.',
  publications:'Click <b>+ Add paper</b>. Fill in title, authors, venue and year, then <b>Save Publications</b>. Tick <b>Feature on the homepage</b> for your top papers. Only add published or accepted papers.<br><br>The page address is filled in from the title on the first save. Keep it afterwards so links keep working. Put a replication package (for example on Zenodo) in <b>Replication package</b> on its paper, not as a new entry. A thesis needs a library link instead of a DOI. A paper that would break the pages is refused, and you are told why.',
  metrics:'With automatic updates on, the numbers come from OpenAlex once a day, and <b>Check OpenAlex now</b> updates them at once. With it off, type your numbers and click <b>Save Metrics</b>.',
  'settings:tags':'Add, rename or reorder tags, then <b>Save topic tags</b>. Renaming a tag here does not rename it on papers that already use it.',
  software:'Pick the paper the tool comes from, add its links, then save. Only tools with their own paper show.',
  exp:'Open a part below to change it. Change the heading here and click <b>Save heading</b>.',
  'about:edu':'Change a row or click <b>+ Add education</b>, then <b>Save education</b>. The PhD row\'s expected date also shows at the top of the homepage.',
  'about:teaching':'Change a row or click <b>+ Add teaching role</b>, then <b>Save teaching roles</b>. Add each role only once on the site.',
  'about:jobs':'Change a row or click <b>+ Add position</b>, then <b>Save positions</b>. Put smaller roles inside a job as bullet points, not as new rows.',
  leadership:'Click <b>+ Add leadership role</b>, fill in role, organization and when, then save. Give a role a short name (More details) if committee seats should show under it.',
  'service:committees':'Click <b>+ Add committee seat</b>, fill in role and when, pick the role it shows under, then <b>Save committee seats</b>.',
  'service:reviewing':'Open the Reviewer card, click <b>+ Add venue</b>, type the name and its link, then <b>Save reviewing</b>. All venues show on one Reviewer line. Use <b>+ Add a separate reviewing line</b> only for a second line on the site.',
  'service:talk':'Click <b>+ Add talk</b>, write the talk title and the event, then <b>Save talks</b>.',
  'service:supervision':'Click <b>+ Add student</b>, write who and when, then <b>Save students</b>. They show under Teaching &amp; Mentoring.',
  service:'This page shows every service item. The parts of Experience show the same items sorted by kind.',
  skills:'Write up to 3 groups, one skill list each, then save.',
  highlights:'Click <b>+ Add award</b>, fill in the name, who gave it and the year, then save. A nomination shows only on the About page.',
  news:'Click <b>+ Add news item</b>. It goes at the top with today\'s date. Write the title, then <b>Save News</b>. Keep the list newest first, like the site.',
  media:'Click <b>+ Add article</b>, paste the link and click <b>Fetch title</b>, then save.',
  blog:'Click <b>+ Write a new post</b>, give it a title, add a cover and the text, untick <b>Draft</b> when it is ready, then save.',
  consultation:'Change the sentence or a heading, then <b>Save Contact</b>.',
  socials:'Click <b>+ Add social link</b>, pick the site, paste your profile link, then save.',
  footer:'Change a field and click <b>Save Footer</b>. Write {year} in the copyright line so it never goes out of date.',
  'about:page':'Change a paragraph or click <b>+ Add paragraph</b>, then <b>Save About page</b>.',
  faq:'Click <b>+ Add question</b>, write the question and answer, then save.',
  gallery:'Click <b>+ Add photo</b>, upload the image, say what it shows and add a caption, then save.',
  layout:'Use ↑ ↓ to move a section, or Hide to take it off the homepage. Then save. Contact always stays last.<br><br>The hidden sections keep their content, so you can bring them back at any time. A section with nothing in it (for example News with no items) is left out by itself. Photos are on their own Photos page, so they have no switch here.',
  'settings:seo':'Change a title or description, then <b>Save search and sharing</b>. Empty boxes use the built-in text.',
  headings:'Change a heading and click <b>Save all headings</b>. Empty boxes use the built-in text. Most pages also have a heading box at the top.',
  settings:'Change a switch and click <b>Save Settings</b>. Most switches also sit on the page they belong to.',
  about:'This page shows every part of the biography editor. The Experience parts and the About page show the same data in smaller pieces.',
  custom:'Click <b>+ Add section</b>, give it a title and content, then save. It shows before Contact.',
  maintenance:'Turn maintenance mode on before a big change and off when you are done. Download a backup first if you are unsure.',
  visitors:'Pick a time range to see the numbers. To show a visitor line in the footer, tick the box and click <b>Save</b>.',
  password:'Type your current password, then the new one twice, and click <b>Update Password</b>.',
  references:'The current site does not show this list. You do not need to change it.',
  seo:'You only need this page when a saved change does not show on your site. Click <b>Rebuild cache now</b>, wait a moment, then look at your site again.',
};

// ==== Page header, views and saving ====
let KEEP=null;               // the page id of the last render (to keep heading box edits across a re-render)
let OPEN_ROWS=new Set();     // rows the person opened on this page
function pageToast(section,def){ const P=PAGES[PAGE]; if(P && current===section && P.toast) return P.toast; return def; }
function renderSection(){
  if(!DIRTY) siteSortLists();
  const keep = (KEEP===PAGE) ? snapCopies() : null;
  renderSectionInner();
  decorate();
  if(keep) restoreCopies(keep);
  KEEP=PAGE;
}
// The small copies of headings and switches (same ids as on the full pages).
function snapCopies(){ const o={}; app().querySelectorAll('.headbox [id], .setcard input[id]').forEach(el=>{ o[el.id]= el.type==='checkbox' ? {c:el.checked} : {v:el.value}; }); return o; }
function restoreCopies(o){ Object.keys(o).forEach(id=>{ const el=document.getElementById(id); if(!el) return; if('c' in o[id]) el.checked=o[id].c; else el.value=o[id].v; });
  if(document.getElementById('st_herolinks')) syncHeroTicksFromInput(); }
// Adds the page header, the view filter, the heading box, the setting copies and the Save wiring.
// Safe to call more than once (editors that redraw themselves call it again).
function decorate(){
  const root=app(); if(!root || root.querySelector(':scope > .pagehead')) return;
  const P=PAGES[PAGE]||{};
  applyView(P);
  collapseRows();
  pageHeader(P);
  wireSave(P);
  addDatalist();
  addGrips();
  addOrderNote();
}
// One line above a list saying how the site orders it, with a way back to automatic order.
function addOrderNote(){
  const root=app(); if(!root || root.querySelector('.ordnote')) return;
  const box=root.querySelector('#items') || root.querySelector('#socList'); if(!box) return;
  let html='';
  if(box.id==='socList') html = (DATA.socials && DATA.socials.manualOrder===true) ? 'The site shows your links in this order. <button type="button" class="linkbtn" onclick="autoSocOrder()">Use the standard order</button>' : 'The site shows your links in a standard order (Google Scholar, ORCID, DBLP, GitHub, LinkedIn ...). Drag a link (⠿) to set your own order.';
  else if(MANUAL_SECS.indexOf(current)>=0) html = isManual(current) ? 'The site shows these in this order (you moved items). New items you add at the top show first. <button type="button" class="linkbtn" onclick="autoOrder()">Go back to newest first</button>' : 'The site shows these newest first, as listed here. Drag an item (⠿) to set your own order.';
  else if(current==='blog') html='Posts show newest first by their date. To move a post, change its date.';
  else if(current==='media') html='Press articles show in News by their date. To move one, change its date.';
  if(!html) return;
  const bar=box.previousElementSibling && box.previousElementSibling.classList.contains('listbar') ? box.previousElementSibling : box;
  bar.insertAdjacentHTML('beforebegin', `<p class="ro ordnote nodirty">${html}</p>`);
}
window.autoOrder=()=>{ if(!confirm('Show these newest first again? Your own order is removed. Click Save to keep it.')) return;
  DATA[current]=collectRaw(); DATA[current].forEach(x=>{ if(x && typeof x==='object') delete x.order; });
  OPEN_ROWS.clear(); siteSortLists(); NOSORT=true; try{ renderSection(); } finally { NOSORT=false; } markDirty(); };
window.autoSocOrder=()=>{ if(!confirm('Show your links in the standard order again? Click Save to keep it.')) return;
  const links=[...document.querySelectorAll('#socList [data-soc]')].map(el=>{ const g=(k)=>{ const n=el.querySelector('[data-sf="'+k+'"]'); return n?n.value.trim():''; }; return { platform:g('platform'), label:g('label'), url:g('url'), hidden: (el.querySelector('[data-sf="hidden"]')||{}).value==='1' }; });
  DATA.socials={links}; SOC_MOVED=false; siteSortLists(); NOSORT=true; try{ renderSection(); } finally { NOSORT=false; } markDirty(); };
function pageHeader(P){
  const root=app(); const h2=root.querySelector('h2'); if(!h2) return;
  if(P.title) h2.textContent=P.title;
  if(P.what){ const intro=root.querySelector(':scope > p.intro'); if(intro) intro.remove(); }
  let html=`<div class="pagehead">`+(P.what?`<p class="what">${escA(P.what)}</p>`:'')+(P.where?`<p class="where"><b>Shows on:</b> ${escA(P.where)}</p>`:'')+
    (P.at?`<a class="viewlink" href="${escA(P.at)}" target="_blank" rel="noopener">View on site ↗</a>`:'')+`</div>`;
  html+=headBox(P);
  const how=HOWTO[PAGE]||HOWTO[current];
  if(how) html+=`<details class="lead howto"><summary>How to update this page</summary><p style="margin:6px 0 0">${how}</p></details>`;
  if(P.note) html+=`<p class="ro">${P.note}</p>`;
  h2.insertAdjacentHTML('afterend',html);
  if(P.sets){
    const cards=setCards(P), slot=root.querySelector('#setslot');
    if(slot) slot.outerHTML=cards;
    else { const anchor=root.querySelector(':scope > details.howto') || root.querySelector(':scope > .headbox') || root.querySelector(':scope > .pagehead'); anchor.insertAdjacentHTML('afterend',cards); }
  }
}
function wireSave(P){
  if(P.own) return;
  const b=mainSave(); if(!b) return;
  if(P.saveText) b.textContent=P.saveText;
  b.removeAttribute('onclick'); b.onclick=()=>{ savePage(); };
  if(DIRTY) b.classList.add('dirty');
  if(P.addText){ const ab=[...app().querySelectorAll('button[onclick^="addItem("],button[onclick^="addExp("]')].find(x=>!x.closest('.offview')); if(ab) ab.textContent=P.addText; }
}
// One datalist of all papers, for the "paper" boxes (they stay plain text boxes).
function addDatalist(){
  const root=app(); if(!root.querySelector('[list="dl_papers"]') || document.getElementById('dl_papers')) return;
  root.insertAdjacentHTML('beforeend',`<datalist id="dl_papers">${pubSlugs().map(p=>`<option value="${escA(p.slug)}">${escA(p.title.slice(0,90))}</option>`).join('')}</datalist>`);
}
// ==== Views ====
// A view hides parts of an editor; nothing is removed, so the editor's own save still saves everything.
function applyView(P){
  const root=app();
  if(P.parts){
    root.querySelectorAll('[data-part]').forEach(el=>{ if(P.parts.indexOf(el.dataset.part)<0) el.classList.add('offview'); });
    if(P.parts.length===1) root.querySelectorAll('.parthead').forEach(h=>h.classList.add('offview'));
  }
  if(P.rows){
    root.querySelectorAll(P.rows.box+' > [data-r]').forEach(r=>{ const c=r.querySelector('[data-cat]'); const ro=r.querySelector('input'); if(P.rows.keep.indexOf(expSide(c?c.value:'', ro?ro.value:''))<0) r.classList.add('offview'); });
  }
  if(P.items){
    root.querySelectorAll('#items > .item').forEach(it=>{
      const c=it.querySelector('select[data-k="category"]'); const val=c?c.value:'';
      if(P.items.keep.indexOf(val)>=0) return;
      if(P.items.unknown && !SERVICE_PAGE[val]){ const b=it.querySelector('.item-head b'); if(b) b.insertAdjacentHTML('beforeend',' <span class="chip warn">Kind not set</span>'); return; }
      it.classList.add('offview');
    });
  }
  if(P.rows||P.items){
    root.querySelectorAll('.item .item-head .mv').forEach(b=>b.classList.add('offview'));
    const box=root.querySelector(P.rows?P.rows.box:'#items');
    if(box && ![...box.children].some(r=>!r.classList.contains('offview'))) box.insertAdjacentHTML('beforeend',`<p class="ro emptyview">Nothing here yet. Use the add button below to add one.</p>`);
  }
  if(P.editor && P.editor!==PAGE && (P.parts||P.rows||P.items)){
    const o=P.other||[P.editor,'Other fields of this editor: open '+((PAGES[P.editor]&&PAGES[P.editor].title)||P.editor)];
    const bar=root.querySelector('.bar'); const line=`<p class="otherline"><button type="button" class="linkbtn" onclick="navGo('${o[0]}')">${escA(o[1])}</button></p>`;
    if(bar) bar.insertAdjacentHTML('beforebegin',line); else root.insertAdjacentHTML('beforeend',line);
  }
}
// A row's kind changed on a filtered page: say where it goes after saving.
document.addEventListener('change',e=>{
  const t=e.target, P=PAGES[PAGE]; if(!t || !t.matches || !P || !(P.items||P.rows)) return;
  let dest=null;
  if(P.items && t.matches('#items select[data-k="category"]')) dest=SERVICE_PAGE[t.value]||'service:committees';
  else if(P.rows && t.matches('[data-cat]')){ const it=t.closest('[data-r]'); const ro=it&&it.querySelector('input'); dest=EXP_PAGE[expSide(t.value, ro?ro.value:'')]||'about:jobs'; }
  else return;
  const old=t.parentNode.querySelector('.movenote'); if(old) old.remove();
  if(dest && dest!==PAGE) t.insertAdjacentHTML('afterend',`<div class="movenote">After you save, this item moves to the ${escA((PAGES[dest]&&PAGES[dest].title)||dest)} page.</div>`);
});
// ==== Lists (collapsible rows) ====
const ROW_BOXES=[['#items','.item'],['#a_edu','[data-r]'],['#a_exp','[data-r]'],['#a_news','[data-r]']];
function rowKey(box,r){ return box+':'+(r.dataset.i!=null?r.dataset.i:[...r.parentNode.children].indexOf(r)); }
// Order of the Experience parts on the homepage (settings.experienceOrder; App.tsx EXP_PARTS).
const EXP_PARTS=['positions','teaching','leadership','talks','reviewing','skills'];
function expOrder(){ const s=(DATA.settings&&Array.isArray(DATA.settings.experienceOrder))?DATA.settings.experienceOrder:[]; const out=s.filter((k,i)=>EXP_PARTS.indexOf(k)>=0 && s.indexOf(k)===i); EXP_PARTS.forEach(k=>{ if(out.indexOf(k)<0) out.push(k); }); return out; }
const XP_LIMIT_DEFAULTS={teaching:3,positions:0,leadership:3,talks:3};
const XP_LIMIT_KEYS=[['positions','Positions'],['teaching','Teaching & Mentoring'],['leadership','Leadership & Service'],['talks','Invited Talks']];
function xpLimit(k){ const L=(DATA.settings&&DATA.settings.experienceLimits)||{}; const v=L[k]; return (v!==undefined && v!=='' && isFinite(Number(v)) && Number(v)>=0) ? Math.floor(Number(v)) : XP_LIMIT_DEFAULTS[k]; }
window.moveXp=(b,d)=>{ const r=b.closest('[data-xp]'); const o=d<0?r.previousElementSibling:r.nextElementSibling; if(!o||!o.matches('[data-xp]')) return; if(d<0) o.before(r); else o.after(r); xpButtons(); markDirty(); b.focus(); };
function xpButtons(){ const rows=[...document.querySelectorAll('#expParts > [data-xp]')]; rows.forEach((r,i)=>{ const [u,dn]=r.querySelectorAll('.acts .mv'); if(u) u.disabled=i===0; if(dn) dn.disabled=i===rows.length-1; }); }
window.saveXpOrder=async()=>{ const list=[...document.querySelectorAll('#expParts > [data-xp]')].map(r=>r.dataset.xp);
  const lim={}; document.querySelectorAll('[data-xl]').forEach(i=>{ const v=String(i.value).trim(); if(v!=='' && isFinite(Number(v)) && Number(v)>=0) lim[i.dataset.xl]=Math.floor(Number(v)); });
  const st=Object.assign({}, DATA.settings||{}, {experienceOrder:list, experienceLimits:lim});
  if(await postSection('settings',st,'Experience order')){ DATA.settings=st; DIRTY=false; toast('Saved ✓'); } };
window.resetXpOrder=()=>{ DATA.settings=Object.assign({}, DATA.settings||{}); const keep=DATA.settings.experienceOrder; DATA.settings.experienceOrder=EXP_PARTS.slice(); renderSection(); DATA.settings.experienceOrder=keep; markDirty(); toast('Click Save order to keep it'); };
// The site orders rows inside Experience by their "order" number, then newest first. The admin lists
// show them in that same order, and dragging a row numbers the rows of that list (1, 2, 3 ...).
function yrsOf(t){ t=String(t||''); const y=(t.match(/\b(?:19|20)\d{2}\b/g)||[]).map(Number); const now=/present|now|ongoing|current/i.test(t); return {latest:now?9999:(y.length?Math.max(...y):0), start:y.length?Math.min(...y):0, nowOnly:now&&!y.length?1:0}; }
function ordOf(v){ const t=String(v==null?'':v).trim(); return t!=='' && isFinite(Number(t)) ? Number(t) : Infinity; }
function siteCmp(per){ return (a,b)=>{ const oa=ordOf(a&&a.order), ob=ordOf(b&&b.order); const d=(oa===ob)?0:(oa<ob?-1:1); if(d) return d; const A=yrsOf(per(a)), B=yrsOf(per(b)); return (B.nowOnly-A.nowOnly)||(B.latest-A.latest)||(B.start-A.start); }; }
let NOSORT=false;
const ADM_PLATFORMS=['scholar','orcid','dblp','github','linkedin','researchgate','semanticscholar','openalex','x','twitter','facebook','instagram','youtube','website'];
function dateKey(t){ t=String(t||'').trim(); const m=t.match(/^(\d{4})-(\d{2})(?:-(\d{2}))?/); if(m) return (+m[1])*10000+(+m[2])*100+(+(m[3]||0)); const y=yrsOf(t); return (y.latest>=9999?new Date().getFullYear():y.latest)*10000; }
const byKeyDesc=(f)=>(a,b)=>f(b)-f(a);
function siteSortLists(){
  if(NOSORT) return;
  // Lists the site shows newest first: the admin shows them the same way (until the owner sets their own order).
  if(Array.isArray(DATA.news) && !isManual('news')) DATA.news.sort(byKeyDesc(x=>dateKey(x&&x.date)));
  if(Array.isArray(DATA.highlights) && !isManual('highlights')) DATA.highlights.sort(byKeyDesc(x=>{ const y=yrsOf([x&&x.title,x&&x.year,x&&x.date].join(' ')); return y.latest>=9999?0:y.latest; }));
  if(Array.isArray(DATA.media)) DATA.media.sort(byKeyDesc(x=>dateKey(x&&x.date)));
  if(Array.isArray(DATA.blog)) DATA.blog.sort((a,b)=>String((b&&b.date)||'').localeCompare(String((a&&a.date)||'')));
  if(DATA.socials && Array.isArray(DATA.socials.links) && DATA.socials.manualOrder!==true){ const r=x=>{ const i=ADM_PLATFORMS.indexOf(String((x&&x.platform)||'website').toLowerCase()); return i<0?99:i; }; DATA.socials.links.sort((a,b)=>r(a)-r(b)); }
  if(Array.isArray(DATA.leadership)) DATA.leadership.sort(siteCmp(x=>x&&x.period));
  if(Array.isArray(DATA.service)) DATA.service.sort(siteCmp(x=>x&&x.period));
  if(DATA.about && Array.isArray(DATA.about.experience)) DATA.about.experience.sort(siteCmp(x=>x&&(String(x.place||'').split('|')[1]||x.period)));
}
// Committee seats come after leadership roles, and students after teaching roles (they share a part).
const svcBase=c=>(c==='lead'||c==='talk'||c==='reviewing')?0:1000;
// Rows the site shows in one list share one count: talks, reviewing, teaching-type rows, and the rest
// (committee seats, organizing and other service, shown together under Leadership & Service).
function svcGroup(c){ c=String(c||'').toLowerCase(); if(c==='lead') return 'lead'; if(c==='talk') return 'talk'; if(/^(review|reviewing)$/.test(c)) return 'review'; if(/^(teaching|mentoring|mentorship|supervision)$/.test(c)) return 'teach'; return 'gov'; }
function numberService(a){ const n={}; a.forEach(x=>{ if(!x||typeof x!=='object') return; const c=String(x.category||''), g=svcGroup(c); n[g]=(n[g]||0)+1; x.order=svcBase(c)+n[g]; }); return a; }
function renumberRows(r){
  if(r.matches('#a_exp > [data-r]')){ [...r.parentNode.children].filter(x=>x.matches('[data-r]') && !x.classList.contains('offview')).forEach((x,i)=>{ const o=x.querySelector('[data-ord]'); if(o) o.value=String(i+1); }); return; }
  if(r.matches('#items > .item') && (current==='leadership' || current==='service')){
    // Each list the site shows is numbered on its own: committee seats, organizing and students from
    // 1001 (after leadership and teaching roles), talks and reviewing from 1.
    const n={};
    [...r.parentNode.children].filter(x=>x.matches('.item') && !x.classList.contains('offview')).forEach(x=>{ const o=x.querySelector('[data-k="order"]'); if(!o) return;
      const c=current==='leadership' ? 'lead' : (((x.querySelector('select[data-k="category"]')||{}).value)||''), g=svcGroup(c); n[g]=(n[g]||0)+1; o.value=String(svcBase(c)+n[g]); });
  }
}

// ---- Drag to reorder (every list that has ↑/↓ buttons) ----
// A ⠿ handle is added to each row that has a "Move up" button. Dragging it moves the row live;
// on release the list is saved the same way the arrows save it. Arrow keys on the handle also move.
const DND_ROWS='#items > .item, #a_exp > [data-r], #a_edu > [data-r], #expParts > [data-xp], [data-lid], [data-doc], [data-sw], [data-sk], [data-tg], [data-idr], [data-block], [data-soc], [data-hl], .vrow';
const DND_UP='button[title="Move up"], button[aria-label="Move up"], button[aria-label^="Move "][aria-label$=" up"]';
function dndKind(r){ return DND_ROWS.split(',').map(x=>x.trim()).find(x=>r.matches(x)); }
function dndUp(r){ return [...r.querySelectorAll(DND_UP)].find(b=>b.closest(DND_ROWS)===r); }
function hasGrip(r){ return [...r.querySelectorAll('.grip')].some(g=>g.closest(DND_ROWS)===r); }
function addGrips(){
  const root=app(); if(!root) return;
  root.querySelectorAll('#a_exp > [data-r], #a_edu > [data-r]').forEach(r=>{ if(hasGrip(r)) return; const h=r.querySelector(':scope > .item-head'); if(!h) return;
    const g=document.createElement('button'); g.type='button'; g.className='grip nodirty'; g.dataset.for='1'; g.textContent='⠿'; g.title='Drag to move (or use the arrow keys)'; g.setAttribute('aria-label','Drag to move. Arrow keys move it up or down.'); h.insertBefore(g,h.firstChild); });
  root.querySelectorAll(DND_UP).forEach(up=>{
    const r=up.closest(DND_ROWS); if(!r || hasGrip(r)) return;
    const g=document.createElement('button'); g.type='button'; g.className='grip nodirty'; g.dataset.for='1'; g.textContent='⠿';
    g.title='Drag to move (or use the arrow keys)'; g.setAttribute('aria-label','Drag to move. Arrow keys move it up or down.');
    const head=r.querySelector(':scope > .item-head');
    const lab=r.matches('[data-lid]') ? r.querySelector(':scope > b') : r.matches('[data-xp]') ? r : null;
    if(head) head.insertBefore(g, head.firstChild); else if(lab) lab.insertBefore(g, lab.firstChild); else up.parentNode.insertBefore(g, up);
  });
}
// After a drop: save the new order the way the arrows do for that list.
function dndCommit(r){
  renumberRows(r);
  if(r.matches('[data-xp]')){ xpButtons(); markDirty(); return; }
  if(r.matches('#items > .item')){
    const els=[...document.querySelectorAll('#items > .item')], olds=els.map(e=>parseInt(e.dataset.i,10));
    const open=new Set(olds.map((o,n)=>OPEN_ROWS.has('#items:'+o)?n:-1).filter(n=>n>=0));
    DATA[current]=collect();
    if(MANUAL_SECS.indexOf(current)>=0) numberAll(DATA[current]);
    olds.forEach(o=>OPEN_ROWS.delete('#items:'+o)); open.forEach(n=>OPEN_ROWS.add('#items:'+n));
    NOSORT=true; try{ renderSection(); } finally { NOSORT=false; } markDirty(); return;
  }
  if(r.matches('[data-lid]')){
    const list=[...r.parentNode.querySelectorAll(':scope > [data-lid]')].map(e=>e.dataset.lid).filter(x=>x!=='contact');
    layoutOrder=normLayout(list); renderLayout(); markDirty(); return;
  }
  if(r.matches('[data-soc]')) SOC_MOVED=true;
  if(r.matches('[data-hl]') && typeof hlSync==='function') hlSync();
  if(r.matches('.vrow') && typeof syncVenues==='function') syncVenues(r.closest('[data-venues]'));
  if(typeof markDirty==='function') markDirty();
}
let DND=null;
document.addEventListener('pointerdown',e=>{
  const g=e.target.closest && e.target.closest('.grip'); if(!g || e.button>0) return;
  const r=g.closest(DND_ROWS); if(!r) return;
  e.preventDefault();
  const kind=dndKind(r), before=[...r.parentNode.children].indexOf(r);
  DND={r,kind,before,id:e.pointerId,y:e.clientY,moved:false};
  r.classList.add('dragging'); document.body.classList.add('is-dragging');
  try{ g.setPointerCapture(e.pointerId); }catch(_){}
});
document.addEventListener('pointermove',e=>{
  if(!DND || e.pointerId!==DND.id) return;
  DND.y=e.clientY; dndPlace(e.clientY);
});
function dndPlace(y){
  const {r,kind}=DND, sibs=[...r.parentNode.children].filter(c=>c!==r && c.matches(kind) && hasGrip(c) && c.offsetParent!==null);
  for(const c of sibs){
    const b=c.getBoundingClientRect(), mid=b.top+b.height/2;
    const isBefore=r.compareDocumentPosition(c)&Node.DOCUMENT_POSITION_PRECEDING;
    if(isBefore && y<mid){ c.before(r); DND.moved=true; return; }
    if(!isBefore && y>mid){ c.after(r); DND.moved=true; }
  }
}
// Scroll the page while a row is held near the top or bottom edge (long lists).
setInterval(()=>{ if(!DND) return; const m=60, h=window.innerHeight; const d=DND.y<m ? -14 : DND.y>h-m ? 14 : 0; if(d){ window.scrollBy(0,d); dndPlace(DND.y); } },30);
function dndEnd(e){
  if(!DND || (e && e.pointerId!==DND.id)) return;
  const {r,before}=DND; DND=null;
  r.classList.remove('dragging'); document.body.classList.remove('is-dragging');
  if([...r.parentNode.children].indexOf(r)!==before) dndCommit(r);
}
document.addEventListener('pointerup',dndEnd); document.addEventListener('pointercancel',dndEnd);
document.addEventListener('keydown',e=>{
  const g=e.target; if(!g || !g.classList || !g.classList.contains('grip')) return;
  if(e.key!=='ArrowUp' && e.key!=='ArrowDown') return;
  e.preventDefault();
  const r=g.closest(DND_ROWS); if(!r) return;
  const kind=dndKind(r); let o=e.key==='ArrowUp'?r.previousElementSibling:r.nextElementSibling;
  while(o && (o.classList.contains('offview') || o.offsetParent===null)) o=e.key==='ArrowUp'?o.previousElementSibling:o.nextElementSibling;
  if(!o || !o.matches(kind) || !hasGrip(o)) return;
  if(e.key==='ArrowUp') o.before(r); else o.after(r);
  const key=r.matches('#items > .item') ? null : r.matches('[data-lid]') ? r.dataset.lid : '';
  const at=key===null ? [...document.querySelectorAll('#items > .item')].indexOf(r) : -1;
  dndCommit(r);
  if(key===null){ const g2=document.querySelector('#items > .item[data-i="'+at+'"] .grip'); if(g2){ g2.focus(); return; } }
  // Keep the keyboard on the handle of the moved row.
  const again=key===null ? null : key ? document.querySelector('[data-lid="'+CSS.escape(key)+'"] .grip') : r.querySelector('.grip');
  if(again) again.focus(); else toast('Moved');
});
new MutationObserver(()=>{ if(!DND) addGrips(); }).observe(document.body,{childList:true,subtree:true});

function collapseRows(){
  const root=app();
  ROW_BOXES.forEach(([sel,rs])=>{
    const box=root.querySelector(sel); if(!box) return;
    const rows=[...box.children].filter(r=>r.matches(rs));
    const vis=rows.filter(r=>!r.classList.contains('offview'));
    rows.forEach(r=>{ r.classList.add('coll'); const h=r.querySelector(':scope > .item-head'); if(h){ h.setAttribute('tabindex','0'); h.setAttribute('role','button'); }
      // Long lists start closed. Blog posts are long, so only the first (newest) post starts open.
      const many = (current==='blog' && sel==='#items') ? r!==vis[0] : vis.length>3;
      if(many && !OPEN_ROWS.has(rowKey(sel,r))) r.classList.add('closed');
      if(h) h.setAttribute('aria-expanded', r.classList.contains('closed')?'false':'true'); });
    if(vis.length>3 && !box.previousElementSibling?.classList?.contains('listbar'))
      box.insertAdjacentHTML('beforebegin',`<div class="listbar nodirty"><button type="button" onclick="toggleAllRows(this,'${sel}')">Open all</button><input type="search" placeholder="Find in this list" aria-label="Find in this list" oninput="filterRows(this,'${sel}')"></div>`);
  });
}
function rememberRow(r){ const box=r.parentNode; const sel=box && box.id ? '#'+box.id : ''; if(!sel) return; const k=rowKey(sel,r); if(r.classList.contains('closed')) OPEN_ROWS.delete(k); else OPEN_ROWS.add(k);
  const h=r.querySelector(':scope > .item-head'); if(h) h.setAttribute('aria-expanded', r.classList.contains('closed')?'false':'true'); }
function toggleRow(r){ r.classList.toggle('closed'); rememberRow(r); }
document.addEventListener('click',e=>{
  const t=e.target; if(!t || !t.closest) return;
  const head=t.closest('.item.coll > .item-head'); if(!head) return;
  if(t.closest('button,a,input,select,textarea,label')) return;
  toggleRow(head.parentNode);
});
document.addEventListener('keydown',e=>{
  const t=e.target; if(!t || !t.matches || !t.matches('.item.coll > .item-head')) return;
  if(e.key==='Enter' || e.key===' '){ e.preventDefault(); toggleRow(t.parentNode); }
});
window.toggleAllRows=(btn,sel)=>{ const box=document.querySelector(sel); if(!box) return; const open=btn.textContent==='Open all';
  [...box.children].filter(r=>r.classList.contains('coll')).forEach(r=>{ r.classList.toggle('closed',!open); rememberRow(r); }); btn.textContent=open?'Close all':'Open all'; };
window.filterRows=(inp,sel)=>{ const q=inp.value.trim().toLowerCase(); const box=document.querySelector(sel); if(!box) return;
  [...box.children].filter(r=>r.classList.contains('coll')).forEach(r=>{
    const txt=(r.querySelector('.item-head')?r.querySelector('.item-head').textContent:'')+' '+[...r.querySelectorAll('input,textarea,select')].map(x=>x.value||'').join(' ');
    r.classList.toggle('filtered', !!q && txt.toLowerCase().indexOf(q)<0); }); };
function flash(el){ if(!el) return; el.classList.remove('flash'); void el.offsetWidth; el.classList.add('flash'); setTimeout(()=>el.classList.remove('flash'),1300); }
function openRow(r){
  if(!r) return;
  r.classList.remove('closed','filtered'); if(r.classList.contains('coll')) rememberRow(r);
  try{ r.scrollIntoView({block:'start'}); window.scrollBy(0,-80); }catch(_){}
  flash(r);
  const f=r.querySelector('[data-k="title"],[data-k="q"],[data-k="role"],[data-k="date"],[data-k="description"],input:not([type=hidden]):not([type=file]):not([type=checkbox]),textarea');
  if(f){ try{ f.focus({preventScroll:true}); }catch(_){ f.focus(); } }
}
// Opens, scrolls to and highlights the last row of a list (after "+ Add").
function openLast(box,sel){ const el=document.querySelector(box); if(!el) return; const rows=[...el.children].filter(r=>r.matches(sel||'.item,[data-r]')); openRow(rows[rows.length-1]); }
function focusEl(id){ const el=document.getElementById(id); if(!el) return; try{ el.scrollIntoView({block:'center'}); }catch(_){} flash(el); el.focus(); }
const todayISO=()=>{ const d=new Date(); return d.getFullYear()+'-'+String(d.getMonth()+1).padStart(2,'0')+'-'+String(d.getDate()).padStart(2,'0'); };

// ==== Settings copies ====
function setCards(P){
  const s=DATA.settings||{}; let h='';
  (P.sets||[]).forEach(id=>{
    if(id==='st_herolinks') h+=heroLinksCard(s);
    if(id==='st_newsawards') h+=`<div class="setcard">`+chk('st_newsawards', newsAwardsOn(s), 'Keep award and role news items in News', 'On: News items you wrote about an award or a new role stay in News. Off: News leaves them out, because Awards &amp; Honors and Experience already show them. Awards are never copied into News by themselves. Saved with the main Save button.')+`</div>`;
    if(id==='st_bloginnav') h+=`<div class="setcard">`+chk('st_bloginnav', s.blogInNav!==false, 'Show "Blog" in the top menu', 'Saved with the main Save button.')+`</div>`;
  });
  return h;
}
function heroLinksCard(s){
  const cur=heroLinksDefault(s).map(x=>String(x).trim().toLowerCase()).filter(Boolean);
  const opts=[];
  socLinks().filter(l=>l && !l.hidden && l.platform && PLATFORMS.indexOf(l.platform)>=0).forEach(l=>{ if(!opts.some(o=>o[0]===l.platform)) opts.push([l.platform, l.label||l.platform]); });
  if(!opts.some(o=>o[0]==='email')) opts.push(['email','Email']);
  cur.forEach(c=>{ if(!opts.some(o=>o[0]===c) && PLATFORMS.indexOf(c)>=0) opts.push([c, c+' (no visible link on Profile links)']); });
  const ordered=[...cur.map(c=>opts.find(o=>o[0]===c)).filter(Boolean), ...opts.filter(o=>cur.indexOf(o[0])<0)];
  return `<div class="setcard" id="herolinks-card"><h3>Icons under your name</h3><div class="ticks">`+
    ordered.map(([k,l])=>`<label><input type="checkbox" data-hl-tick="${escA(k)}" ${cur.indexOf(k)>=0?'checked':''} onchange="syncHeroTicks()"> ${escA(l)}</label>`).join('')+`</div>`+
    `<input id="st_herolinks" type="text" style="display:none" value="${escA(cur.join(', '))}" aria-hidden="true" tabindex="-1">`+
    `<small>A new icon goes to the end. To change the order, use <button type="button" class="linkbtn" onclick="navGo('settings')">All site settings</button>. The links come from <button type="button" class="linkbtn" onclick="navGo('socials')">Profile links</button>.</small></div>`;
}
window.syncHeroTicks=()=>{ const inp=document.getElementById('st_herolinks'); if(!inp) return;
  const ticked=[...document.querySelectorAll('[data-hl-tick]')].filter(c=>c.checked).map(c=>c.dataset.hlTick);
  let cur=inp.value.split(',').map(x=>x.trim().toLowerCase()).filter(Boolean);
  cur=cur.filter(c=>ticked.indexOf(c)>=0); ticked.forEach(t=>{ if(cur.indexOf(t)<0) cur.push(t); });
  inp.value=cur.join(', '); markDirty(); };
function syncHeroTicksFromInput(){ const inp=document.getElementById('st_herolinks'); if(!inp) return; const cur=inp.value.split(',').map(x=>x.trim().toLowerCase());
  document.querySelectorAll('[data-hl-tick]').forEach(c=>{ c.checked=cur.indexOf(c.dataset.hlTick)>=0; }); }

// ==== Saving ====
function changedAny(ids){ return ids.some(id=>{ const el=document.getElementById(id); if(!el) return false;
  if(el.type==='checkbox') return el.checked!==el.defaultChecked;
  if(el.tagName==='SELECT') return [...el.options].some(o=>o.selected!==o.defaultSelected);
  return el.value!==el.defaultValue; }); }
function commitDefaults(ids){ ids.forEach(id=>{ const el=document.getElementById(id); if(!el) return; if(el.type==='checkbox') el.defaultChecked=el.checked; else if(el.tagName!=='SELECT') el.defaultValue=el.value; }); }
function headIds(P){ return (P.heads||[]).map(([b,f])=>'hd_'+b+'_'+f); }
const SAVERS = {hero:()=>saveHero(), identity:()=>saveIdentity(), about:()=>saveAbout(), research:()=>saveResearch(), documents:()=>saveDocuments(),
  software:()=>saveSoftware(), skills:()=>saveSkills(), socials:()=>saveSocials(), footer:()=>saveFooter(), consultation:()=>saveConsultation(),
  settings:()=>saveSettings(), headings:()=>saveHeadings(), metrics:()=>saveMetrics(), layout:()=>saveLayout(), custom:()=>saveCustom(), privacy:()=>savePrivacy()};
// The main Save button of every page: saves the page's own section, then the heading box and the
// switch copies only when one of them changed (so an ordinary save sends one request).
window.savePage = async () => {
  const P = PAGES[PAGE] || {};
  const label = P.toast || P.title || LABELS[current] || current;
  let ok = true;
  if (P.editor !== null) {
    const fn = SAVERS[current] || ((Array.isArray(DATA[current]) || SCHEMAS[current]) ? save : null);
    // Only a real success counts: anything else (a refusal, a lost session, a network error) keeps the
    // page marked as changed, so the leave-page warning still protects the edits.
    if (fn) { const r = await fn(); if (r !== true) return false; }
  }
  const setsChanged = !!(P.sets && changedAny(P.sets));
  if (setsChanged) { const r = await saveSettings({partial:true, label:label+' settings'}); if (r === true) commitDefaults(P.sets); ok = r === true && ok; }
  if (P.heads && changedAny(headIds(P))) { const r = await saveHeadings({partial:true, label:label+' heading'}); if (r === true) { commitDefaults(headIds(P)); refreshHeadSummary(P); } ok = r === true && ok; }
  else if (P.editor === null && !setsChanged) toast('Nothing to save');
  if (LP.changed.size) { const r = await lpSave(); ok = r === true && ok; }
  if (ok) { DIRTY = false; const b = mainSave(); if (b) b.classList.remove('dirty'); }
  return ok;
};
function refreshHeadSummary(P){ const s=app().querySelector('.headbox > summary b'); if(s && P.heads && P.heads[0]) s.textContent='"'+hShown(P.heads[0][0],P.heads[0][1])+'"'; }

function renderSectionInner(){
  if(current==='start'){ renderStart(); return; }
  if(current==='exp'){ renderExp(); return; }
  if(current==='identity'){ renderIdentity(); return; }
  if(current==='hero'){ renderHero(); return; }
  if(current==='about'){ renderAbout(); return; }
  if(current==='headings'){ renderHeadings(); return; }
  if(current==='research'){ renderResearch(); return; }
  if(current==='custom'){ renderCustom(); return; }
  if(current==='socials'){ renderSocials(); return; }
  if(current==='footer'){ renderFooter(); return; }
  if(current==='privacy'){ renderPrivacy(); return; }
  if(current==='consultation'){ renderConsultation(); return; }
  if(current==='layout'){ renderLayout(); return; }
  if(current==='settings'){ renderSettings(); return; }
  if(current==='seo'){ SEOP.data=null; SEOP.err=''; renderSeo(); return; }
  if(current==='metrics'){ renderMetrics(); return; }
  if(current==='password'){ renderPassword(); return; }
  if(current==='maintenance'){ renderMaintenance(); return; }
  if(current==='visitors'){ VIS.data=null; VIS.err=''; renderVisitors(); return; }
  if(current==='indexnow'){ INX.data=null; INX.err=''; renderIndexNow(); return; }
  if(current==='files'){ FLS.data=null; FLS.err=''; renderFiles(); return; }
  if(current==='documents'){ renderDocuments(); return; }
  if(current==='software'){ renderSoftware(); return; }
  if(current==='skills'){ renderSkills(); return; }
  const items = Array.isArray(DATA[current]) ? DATA[current] : [];
  let note = '';
  if(current==='faq'){
    note = `<p class="lead">Questions and answers for the FAQ page. Keep answers short and factual.</p>`+FMT_HINT;
    if(!Array.isArray(DATA.faq)) note += `<p class="lead" style="color:#e0b867">The FAQ is not saved here yet, so the site uses the FAQ from its last upload. To copy it here, apply the redesign update on Maintenance and backups. Saving this page first would replace it with only the questions below.</p>`;
  }
  if(current==='publications') note = `<p class="lead">Only list published or accepted papers. For IEEE papers, upload your accepted version, not the IEEE PDF.</p>`;
  if(current==='gallery') note = `<p class="lead">Photos for the Photos page. They do not show on the homepage.</p>`;
  if(current==='highlights') note = `<p class="lead">One line for each award, newest first. Put the press article's link in Link, so it shows as a Press link.</p>`;
  if(current==='references') note = `<p class="lead">The current site does not show this list. The References text on the About page is in the heading box of <button type="button" class="linkbtn" onclick="navGo('about:page')">About page</button>.</p>`;
  if(current==='media') note = `<p class="lead">Articles about you. If an article's link is the same as an award's link, it shows as that award's Press link. Other articles show in News. This is not the same list as Pages about you on the About page.</p>`;
  if(current==='news') note = `<p class="lead">Short updates, such as a paper or a talk. A new item goes at the top with today's date. The site shows News newest first.</p>`;
  if(current==='blog') note = `<p class="lead">Posts show on the Blog page and the newest 2 show on the homepage. A draft is hidden from visitors.</p>`+FMT_HINT;
  if(current==='leadership') note = `<p class="lead">Committee seats you hold as part of a role go in <button type="button" class="linkbtn" onclick="navGo('service:committees')">Committee seats and organizing</button>, where you can pick the role they show under.</p>`;
  app().innerHTML = `<h2>${escA(LABELS[current]||TITLES[current]||current)}</h2><p class="lead intro">Add, edit, reorder or remove items.</p>` + note +
    `<div id="items">` + items.map((it,i)=>itemHtml(current,i,it)).join('') + `</div>` +
    `<div class="bar"><button onclick="addItem(null${ADD_TOP[current]?",'top'":''})">+ Add ${SINGULAR[current]||'item'}</button>` +
    `<button class="primary" onclick="save()">Save ${escA(LABELS[current]||TITLES[current]||current)}</button></div>`;
}
// A short, readable title for a list row.
function itemTitle(section,it){
  const j=(...a)=>a.map(x=>String(x==null?'':x).trim()).filter(Boolean).join(' · ');
  const strip=x=>String(x==null?'':x).replace(/\[([^\]]*)\]\([^)]*\)/g,'$1');
  if(section==='publications') return j(it.title, j(it.venue_short, it.venue_short?'':it.year));
  if(section==='news') return j(it.date, it.title);
  if(section==='highlights') return j(it.title, it.organization, it.year);
  if(section==='leadership') return j(it.role, it.organization, it.period);
  if(section==='service') return j(it.role||strip(it.description), strip(it.venues||it.venue), it.period);
  if(section==='blog') return j(it.title, isTrue(it.draft)?'Draft':'Published', it.date);
  if(section==='faq') return j(it.q);
  if(section==='gallery') return j(it.title||it.caption);
  if(section==='media') return j(it.date, it.outlet, it.title);
  if(section==='references') return j(it.name);
  return j(it.title||it.name||it.role||it.q||it.date);
}
// What a new row is called on this page: "New committee seat", "New talk", "New paper".
function newName(section){
  const P=PAGES[PAGE]||{};
  if(current===section && P.newName) return P.newName;
  if(current===section && P.addText){ const n=String(P.addText).replace(/^\+\s*/,'').replace(/^(add|write)\s+/i,'').replace(/^(a\s+new|a|an)\s+/i,''); if(n) return n.toLowerCase(); }
  return (SINGULAR[section]||'item').toLowerCase();
}
// Plain tips for a paper (things that are missing). They do not block saving.
function paperTips(it){
  const t=[], has=k=>String((it&&it[k])||'').trim()!=='';
  if(!has('title')) return t;
  if(!has('doi') && !has('arxiv') && !(String(it.type||'')==='thesis' && has('handle'))) t.push(String(it.type||'')==='thesis'?'No library link yet: add it when you have it.':'No DOI yet: add it when you have it.');
  if(!has('abstract')) t.push('No abstract yet: Google Scholar needs one to list the paper well.');
  if(!(Array.isArray(it.authors_full)?it.authors_full.length:has('authors_full'))) t.push('No full author names yet (More details): citations use the short author line until then.');
  return t;
}
function itemHtml(section,i,it){
  const schema = SCHEMAS[section] || {};
  const groups = (current===section && VIEW_GROUPS[PAGE]) || FIELD_GROUPS[section];
  const f = k => fieldHtml(section,i,k,schema[k],it[k]);
  let fields='';
  if(!groups) fields = Object.keys(schema).map(f).join('');
  else {
    const used=new Set(); const take=keys=>(keys||[]).filter(k=>Object.prototype.hasOwnProperty.call(schema,k) && !used.has(k) && (used.add(k),true));
    const notused=take(groups.notused);
    (groups.open||[]).forEach(([title,keys])=>{ const ks=take(keys); if(ks.length) fields+=`<div class="fgroup">${title?`<h4>${escA(title)}</h4>`:''}${ks.map(f).join('')}</div>`; });
    const closed=(groups.closed||[]).map(([title,keys])=>[title,take(keys)]);
    const more=take(groups.more).concat(Object.keys(schema).filter(k=>!used.has(k)));
    if(more.length) fields+=`<details class="more"><summary>More details</summary>${more.map(f).join('')}</details>`;
    closed.forEach(([title,ks])=>{ if(ks.length) fields+=`<details class="more"><summary>${escA(title)}</summary>${ks.map(f).join('')}</details>`; });
    if(notused.length) fields+=`<details class="notused"><summary>Not used by the current site (kept for safety)</summary>${notused.map(f).join('')}</details>`;
  }
  const title = itemTitle(section,it) || ('New '+newName(section));
  const chips = (section==='service' && String(it.under||'').trim() ? `<span class="chip">Under: ${escA(underName(it.under))}</span>` : '') + (section==='publications' && isTrue(it.selected) ? '<span class="chip on">Featured</span>' : '') + (isTrue(it.pinned) ? '<span class="chip on">In Latest</span>' : '') + (section==='blog' && isTrue(it.draft) ? '<span class="chip warn">Draft</span>' : '');
  const pt = section==='publications' ? paperTips(it) : [];
  const tips = pt.length ? `<ul class="tips">${pt.map(x=>`<li>${escA(x)}</li>`).join('')}</ul>` : '';
  const thumb = section==='gallery' && it.image ? `<img src="${escA(it.image)}" alt="" style="width:32px;height:32px;object-fit:cover;border-radius:4px;vertical-align:middle;margin-right:8px">` : '';
  // Saved papers and posts have a public page; the link opens it (the address follows the slug).
  const saved = Array.isArray(DATA[section]) && DATA[section][i]===it;
  const slug = section==='publications' ? (String(it.slug||'').trim()||slugOf(it.title)) : section==='blog' ? (String(it.slug||'').trim()||slugOf(it.title)) : '';
  const view = saved && slug ? `<a href="/${section==='blog'?'blog':'publications'}/${encodeURIComponent(slug)}/" target="_blank" rel="noopener" style="font-size:12.5px;margin-right:6px">View page ↗</a>` : '';
  return `<div class="item" data-i="${i}"><div class="item-head"><b>${thumb}${escA(title)}${chips}</b>`+
    `<span class="acts">`+view+
    // Blog posts and press articles are placed by their date on the site: no move buttons there.
    ((section==='blog'||section==='media') ? '' : `<button class="mv" title="Move up" aria-label="Move up" onclick="moveItem(${i},-1)">↑</button>`+
    `<button class="mv" title="Move down" aria-label="Move down" onclick="moveItem(${i},1)">↓</button>`)+
    `<button class="del" onclick="delItem(${i})">Remove</button></span></div>${tips}${fields}</div>`;
}
// News and awards: once the owner moved one (any `order` number), the site follows the list order;
// every save then numbers the whole list 1, 2, 3 ... (a new item added at the top gets 1).
const MANUAL_SECS=['news','highlights'];
function isManual(sec){ const a=DATA[sec]; return Array.isArray(a) && a.some(x=>x && typeof x==='object' && ordOf(x.order)!==Infinity); }
function numberAll(a){ a.forEach((x,k)=>{ if(x && typeof x==='object') x.order=k+1; }); return a; }
function collect(){ const a=collectRaw(); if(MANUAL_SECS.indexOf(current)>=0 && a.some(x=>x && ordOf(x.order)!==Infinity)) numberAll(a); return a; }
function collectRaw(){
  const schema = SCHEMAS[current] || {};
  const src = Array.isArray(DATA[current]) ? DATA[current] : [];
  return [...document.querySelectorAll('#items > .item')].map(el=>{
    const o={};
    // Keep fields this form doesn't show (e.g. venue_full, published_date), so a save never drops them.
    const orig = src[parseInt(el.dataset.i,10)];
    if(orig && typeof orig==='object'){
      Object.keys(orig).forEach(k=>{ if(!Object.prototype.hasOwnProperty.call(schema,k)) o[k]=orig[k]; });
    }
    el.querySelectorAll('[data-k]').forEach(inp=>{
      const t=inp.dataset.t;
      if(t==='bool'){ if(inp.checked) o[inp.dataset.k]=true; return; }
      if(t==='tri'){ if(inp.value==='yes') o[inp.dataset.k]=true; else if(inp.value==='no') o[inp.dataset.k]=false; return; }
      if(t==='tags'){ let ord=[]; try{ ord=JSON.parse(inp.getAttribute('data-order')||'[]')||[]; }catch(_){ ord=[]; }
        const rank=v=>{ const i=ord.indexOf(v); return i<0?1e6:i; };
        const arr=[...inp.querySelectorAll('input[type=checkbox]')].filter(c=>c.checked).map(c=>c.value).map((v,i)=>[v,i]).sort((a,b)=>(rank(a[0])-rank(b[0]))||(a[1]-b[1])).map(x=>x[0]);
        if(arr.length) o[inp.dataset.k]=arr; return; }
      if(t==='inlinks'){
        const arr=inp.value.split(/\r?\n/).map(x=>x.split('|').map(y=>y.trim())).filter(a=>a[0]&&a[1]).map(([text,url,label])=>label?{text,url,label}:{text,url});
        if(arr.length) o[inp.dataset.k]=arr;
        return;
      }
      if(t==='csv' || t==='lines'){
        const arr=inp.value.split(t==='csv' ? ',' : /\r?\n/).map(x=>x.trim()).filter(Boolean);
        if(arr.length) o[inp.dataset.k]=arr;
        return;
      }
      const val=inp.value.trim(); if(val!=='') o[inp.dataset.k]=(inp.dataset.k==='order' && isFinite(Number(val))) ? Number(val) : val;
    });
    return o;
  });
}
// addItem(): a new empty row at the end. On a view page the view's preset (for example the kind) is added.
// addItem(preset,'top'): the row goes first instead (News and Blog, which are kept newest first), with today's date.
const ADD_TOP = {news:1, blog:1};
window.addItem = (preset, where)=>{
  DATA[current]=collect();
  const P=PAGES[PAGE]||{};
  const base=(P.preset && (P.editor===current)) ? P.preset : {};
  const row=Object.assign({}, base, (preset && typeof preset==='object') ? preset : {});
  if(where==='top'){
    if(!row.date) row.date=todayISO();
    if(current==='blog' && row.draft==null) row.draft=true;
    DATA[current].unshift(row);
    // Rows are known by their place in the list: move the open ones down by one.
    const moved=new Set(); OPEN_ROWS.forEach(k=>{ const m=/^#items:(\d+)$/.exec(k); moved.add(m?'#items:'+(Number(m[1])+1):k); }); OPEN_ROWS=moved;
    OPEN_ROWS.add('#items:0');
    renderSection(); openRow(document.querySelector('#items > .item[data-i="0"]')); markDirty(); return;
  }
  DATA[current].push(row);
  renderSection(); openLast('#items','.item'); markDirty();
};
window.delItem = i=>{ if(!confirm('Remove this item? It leaves the site only after you click Save.')) return; DATA[current]=collect(); DATA[current].splice(i,1); renderSection(); markDirty(); };
window.moveItem = (i,dir)=>{ DATA[current]=collect(); const j=i+dir; if(j<0||j>=DATA[current].length) return; const a=DATA[current]; [a[i],a[j]]=[a[j],a[i]];
  if(current==='leadership' || MANUAL_SECS.indexOf(current)>=0) numberAll(a);
  if(current==='service') numberService(a);
  const wasOpen=OPEN_ROWS.has('#items:'+i), otherOpen=OPEN_ROWS.has('#items:'+j); OPEN_ROWS.delete('#items:'+i); OPEN_ROWS.delete('#items:'+j); if(wasOpen) OPEN_ROWS.add('#items:'+j); if(otherOpen) OPEN_ROWS.add('#items:'+i);
  NOSORT=true; try{ renderSection(); } finally { NOSORT=false; } markDirty(); };
window.mark = ()=>markDirty();
// The text that makes a row worth keeping, per list. A new row left empty (only its kind, date or
// role filled in for you) is left out when saving, so it never comes back as an empty card.
const MAIN_FIELDS = {publications:['title'], highlights:['title'], news:['title'], media:['url','title'], gallery:['image'], leadership:['role'],
  service:['role','description','venues'], blog:['title','body'], faq:['q','a'], references:['name','text']};
const AUTO_FIELDS = {category:1, under:1, date:1, kind:1, year:1, draft:1, pinned:1, order:1, type:1, tag:1};
function emptyRow(section,o){ const m=MAIN_FIELDS[section]; if(!m || !o) return false;
  if(m.some(k=>String(o[k]==null?'':o[k]).trim()!=='')) return false;
  return Object.keys(o).every(k=>AUTO_FIELDS[k] || String(o[k]==null?'':o[k]).trim()===''); }
// Boxes that hold a link. Anything else typed there (like a name) would be dropped by the site.
const LINK_KEYS = ['link','url','code_url','tool_url','artifact_url','dataset_url','slides_url','video','handle','pdf','preprint'];
const LINK_HINT = 'Links start with https:// or /';
const looksLink = x => { x=String(x==null?'':x).trim(); return !x || /^(\/|https?:\/\/|mailto:|#)/i.test(x); };
function linkCheck(inp){
  if(!inp || !inp.matches || !inp.matches('#items input[data-k]') || LINK_KEYS.indexOf(inp.dataset.k)<0) return true;
  const ok=looksLink(inp.value); const host=inp.closest('.uprow')||inp; const n=host.nextElementSibling;
  if(n && n.classList && n.classList.contains('badlink')) n.remove();
  inp.classList.toggle('isbad',!ok);
  if(!ok) host.insertAdjacentHTML('afterend',`<div class="badlink" role="alert">This does not look like a link. ${LINK_HINT}.</div>`);
  return ok;
}
document.addEventListener('focusout',e=>linkCheck(e.target));
window.save = ()=>{
  const before=collect();
  const items=before.filter(o=>!emptyRow(current,o));
  const dropped=before.length-items.length;
  // Links: stop and point at the first box that is not a link.
  const badBox=[...document.querySelectorAll('#items > .item input[data-k]')].find(inp=>!linkCheck(inp));
  if(badBox){ const r=badBox.closest('.item'); openRow(r); try{ badBox.scrollIntoView({block:'center'}); }catch(_){} badBox.focus();
    toast('Not saved: one link box has text that is not a link. '+LINK_HINT+'.'); return false; }
  if(current==='publications'){
    const bad=items.find(p=>['slides_url','video','handle','pdf','preprint'].some(k=>p[k] && !/^(\/|https:\/\/|http:\/\/)/i.test(p[k])));
    if(bad){ toast('Links must start with / or https:// ('+String(bad.title||'').slice(0,40)+')'); return false; }
    const dup={}; const d=items.find(p=>p.slug && (dup[p.slug]=(dup[p.slug]||0)+1)>1);
    if(d){ toast('Two papers use the page address "'+d.slug+'". Each paper needs its own.'); return false; }
  }
  // A paper's or post's address comes from its slug. One left empty is filled in from the title now,
  // so fixing a typo in the title later never moves a published page (the slug field shows it).
  let filled=false;
  if(current==='publications'||current==='blog') items.forEach(p=>{
    if(p && !String(p.slug||'').trim() && String(p.title||'').trim()){ p.slug=autoSlug(p.title); filled=true; }
  });
  // A post's page address must be usable and its own (the website skips a post whose address is not).
  if(current==='blog'){
    const rows=[...document.querySelectorAll('#items > .item')];
    const rowOf=p=>rows[before.indexOf(p)];
    const seen={}; let msg='', bad=null;
    for(const p of items){
      if(!p) continue;
      const sl=String(p.slug||'').trim(); p.slug=sl;
      const nm=String(p.title||'').trim().slice(0,40)||'a post';
      if(!sl){ msg='"'+nm+'" needs a page address (More details > Page address), like my-first-post.'; bad=p; break; }
      if(!/^[a-z0-9]+(-[a-z0-9]+)*$/.test(sl)){ msg='The page address "'+sl+'" may use only small letters, digits and single hyphens, like my-first-post.'; bad=p; break; }
      if(seen[sl]){ msg='Two posts use the page address "'+sl+'". Each post needs its own.'; bad=p; break; }
      seen[sl]=1;
    }
    if(bad){
      const r=rowOf(bad); if(filled) items.forEach(p=>{ const el=rows[before.indexOf(p)]; const i=el&&el.querySelector('input[data-k="slug"]'); if(i&&!i.value.trim()) i.value=p.slug||''; });
      if(r){ openRow(r); const d=r.querySelector('details.more'); const i=r.querySelector('input[data-k="slug"]');
        if(i){ if(d && d.contains(i)) d.open=true; try{ i.focus(); }catch(_){} } }
      toast('Not saved: '+msg); return false;
    }
  }
  DATA[current]=items; const r=postSection(current,DATA[current],pageToast(current,LABELS[current]||current),
    dropped ? ' '+(dropped===1?'One empty new item was left out.':dropped+' empty new items were left out.') : '');
  if(filled || dropped) renderSection();
  else if(current==='publications'){ // refresh the tips on each card, without redrawing the list
    const rows=[...document.querySelectorAll('#items > .item')];
    items.forEach((p,i)=>{ const el=rows[i]; if(!el) return; const old=el.querySelector(':scope > ul.tips'); if(old) old.remove(); const t=paperTips(p);
      if(t.length) el.querySelector(':scope > .item-head').insertAdjacentHTML('afterend',`<ul class="tips">${t.map(x=>`<li>${escA(x)}</li>`).join('')}</ul>`); });
  }
  return r;
};

// ==== Experience overview ====
function plural(n,one,many){ return n+' '+(n===1?one:(many||one+'s')); }
function renderExp(){
  const a=DATA.about||DEFAULT_ABOUT, sv=Array.isArray(DATA.service)?DATA.service:[], ld=Array.isArray(DATA.leadership)?DATA.leadership:[];
  const ex=Array.isArray(a.experience)?a.experience:[], ed=Array.isArray(a.education)?a.education:[];
  const cnt=c=>sv.filter(x=>x && (x.category||'')===c).length;
  const teach=ex.filter(x=>x && expSide(x.category,x.role)==='teaching').length, jobs=ex.length-teach;
  const seats=sv.filter(x=>x && !['reviewing','talk','supervision'].includes(x.category||'')).length;
  const sk=listOf('skills','groups',DEFAULT_SKILLS).length;
  const open=(page,txt)=>`<button type="button" class="linkbtn" onclick="navGo('${page}')">${escA(txt||'Open')}</button>`;
  const reviewCount=()=>{ const n=sv.filter(x=>x && x.category==='reviewing').reduce((t,x)=>t+parseVenues(x.venues).length,0); return plural(n,'venue'); };
  // The whole row opens its first page; the small buttons open a given page.
  const li=(name,count,links,page)=>`<li class="rowlink" tabindex="0" role="link" data-go="${escA(page)}" onclick="if(!event.target.closest('button'))navGo(this.dataset.go)" onkeydown="if((event.key==='Enter'||event.key===' ')&&event.target===this){event.preventDefault();navGo(this.dataset.go)}"><span><b>${escA(name)}</b> <small style="display:inline;margin-left:6px">${escA(count)}</small></span><span class="acts" style="gap:14px">${links}</span></li>`;
  const P={teaching:()=>li(hShown('experience','teachingTitle'), plural(teach,'teaching role')+' + '+plural(cnt('supervision'),'student'), open('about:teaching','Teaching roles')+open('service:supervision','Students'), 'about:teaching'),positions:()=>li(hShown('experience','positionsTitle'), plural(jobs,'position'), open('about:jobs'), 'about:jobs'),leadership:()=>li(hShown('leadership','title'), plural(ld.length,'role')+', '+plural(seats,'committee seat'), open('leadership','Roles')+open('service:committees','Committee seats'), 'leadership'),reviewing:()=>li(hShown('service','title'), reviewCount(), open('service:reviewing'), 'service:reviewing'),talks:()=>li(hShown('experience','talksTitle'), plural(cnt('talk'),'talk'), open('service:talk'), 'service:talk'),skills:()=>li(hShown('skills','title'), plural(sk,'group'), open('skills'), 'skills')};
  const ord=expOrder();
  app().innerHTML=`<h2>Experience</h2>`+
    `<h3 class="sec-title">The parts of Experience, in the order the site shows them</h3>`+
    `<p class="ro">Drag a part by its ⠿ handle (or use the arrows) to change the order on the homepage, then click <b>Save order</b>. Inside each part, open it and drag the rows the same way.</p>`+
    `<ul class="plist overview" id="expParts">`+
    ord.map((k,i)=>P[k]().replace('<li class="rowlink"','<li data-xp="'+k+'" class="rowlink"').replace(/<\/li>$/,'<span class="acts"><button type="button" class="mv" title="Move up" onclick="moveXp(this,-1)" '+(i===0?'disabled':'')+'>↑</button><button type="button" class="mv" title="Move down" onclick="moveXp(this,1)" '+(i===ord.length-1?'disabled':'')+'>↓</button></span></li>')).join('')+
    `</ul>`+
    `<h3 class="sec-title">Rows shown before "Show more"</h3><p class="ro">Long parts show their first rows; visitors click a link to see the rest. 0 shows every row.</p>`+
    `<div class="xplimits">`+XP_LIMIT_KEYS.map(([k,l])=>`<label>${escA(l)} <input type="number" min="0" max="50" data-xl="${k}" value="${escA(String(xpLimit(k)))}" oninput="markDirty()" style="width:80px"></label>`).join('')+`</div>`+
    `<div class="xpbar"><button class="primary" onclick="saveXpOrder()">Save order and rows shown</button> <button type="button" onclick="resetXpOrder()">Reset to recommended order</button></div>`+
    `<h3 class="sec-title">Education</h3><ul class="plist overview">`+li(hShown('experience','educationTitle'), plural(ed.length,'row'), open('about:edu'), 'about:edu')+`</ul>`+
    `<p class="ro">Education is its own section near the top of the homepage. Move it on <button type="button" class="linkbtn" onclick="navGo('layout')">Show or hide sections</button>.</p>`+
    `<p class="ro">Add each role once. Jobs and teaching roles go in their own parts. GSA and other leadership roles go in Leadership roles. Committee seats go in Committee seats and can show under a role.</p>`+
    `<div class="bar"><button class="primary" onclick="savePage()">Save heading</button></div>`;
}

// ==== Start page ====
function renderStart(){
  const arr=k=>Array.isArray(DATA[k])?DATA[k]:[];
  const pubs=arr('publications'), news=arr('news'), blog=arr('blog');
  const drafts=blog.filter(b=>isTrue(b&&b.draft)).length;
  const docs=listOf('documents','items',DEFAULT_DOCUMENTS); const cv=docs.find(d=>d && d.kind==='cv' && d.url && !isTrue(d.hidden));
  const on=!!MAINT.flag;
  let note=true; try{ note=localStorage.getItem('adm.newnav')!=='1'; }catch(_){}
  const tile=(t,line,act)=>`<button type="button" class="task" onclick="${act}">${escA(t)}<span>${escA(line)}</span></button>`;
  const a=DATA.about||DEFAULT_ABOUT, sv=arr('service'), ld=arr('leadership');
  const hero=DATA.hero||DEFAULT_HERO;
  const themes=((DATA.research||{}).themes||[]).length, feat=pubs.filter(p=>isTrue(p&&p.selected)).length;
  const tools=listOf('software','items',DEFAULT_SOFTWARE).length;
  const awards=arr('highlights').filter(x=>x && (x.kind||'award')!=='nomination').length;
  const newest=news.map(n=>String((n&&n.date)||'')).filter(Boolean).sort().pop()||'';
  const ob=(label,summary,page,sec)=>`<button type="button" onclick="navGo('${page}')"><span>${escA(label)}${sec&&sectionOff(sec)?' <span class="chip warn">Hidden</span>':''}</span><small>${escA(summary)}</small></button>`;
  const hl=heroLinksDefault();
  const pinned=[];
  const pin=(k,page,txt,when)=>arr(k).forEach(x=>{ if(x && isTrue(x.pinned)) pinned.push({page,txt:txt(x),when:when(x)}); });
  pin('news','news',x=>x.title,x=>x.date); pin('highlights','highlights',x=>x.title,x=>x.date||x.year); pin('leadership','leadership',x=>[x.role,x.organization].filter(Boolean).join(', '),x=>x.date||x.period);
  pin('service','service',x=>x.role||x.description,x=>x.date||x.period);
  const s=DATA.settings||{};
  let h=`<h2>Start here</h2>`;
  if(note) h+=`<div class="note-old" id="newnav-note"><div>The menu on the left follows your homepage from top to bottom. News and Education come right after the top of the page. Jobs, teaching, leadership and reviewing are all under Experience. Each page has its heading in a small box at the top. Pages you rarely need are under Advanced.</div><button type="button" onclick="closeNewNav()">Close</button></div>`;
  h+=`<div class="chips">`+
    (on?`<span class="st bad">Maintenance mode is on: visitors see the "back soon" page. <button type="button" class="linkbtn" onclick="navGo('maintenance')">Turn it off</button></span>`:`<span class="st on">Your site is online</span>`)+
    `<span class="st">${plural(pubs.length,'paper')} · ${plural(news.length,'news item')} · ${plural(drafts,'blog draft')}</span>`+
    (cv?`<span class="st">CV: ${escA(String(cv.url).split('/').pop())} <a href="${escA(cv.url)}" target="_blank" rel="noopener">Open</a></span>`:`<span class="st">No CV file yet</span>`)+
    `</div>`;
  h+=`<h3 class="sec-title">Common jobs</h3><div class="tasks">`+
    tile('Add a paper','Shows in Publications',"openNew('publications',{})")+
    tile('Add a news item','Shows in News',"openNew('news',{date:todayISO()})")+
    tile('Add an award','Awards and scholarships',"openNew('highlights',{kind:'award',year:String(new Date().getFullYear())})")+
    tile('Write a blog post','It starts as a draft',"openNew('blog',{draft:true,date:todayISO()})")+
    tile('Upload a new CV','Replaces your CV file',"startTask('cv')")+
    tile('Upload or replace a file','PDFs, slides, images',"navGo('files')")+
    tile('Change your intro or photo','Top of the page',"navGo('hero',()=>focusEl('h_desc'))")+
    tile('Add a job or role','Experience',"navGo('exp')")+
    tile('Add a talk','Experience, Invited Talks',"openNew('service:talk',{})")+
    tile('Add a reviewing venue','Experience, Reviewing',"startTask('reviewing')")+
    `</div>`;
  h+=`<h3 class="sec-title">Find anything</h3><input id="startfind" class="bigfind nodirty" type="search" placeholder="Find a paper, news item, role or award" autocomplete="off" aria-label="Find a paper, news item, role or award" oninput="runFind(this.value,'startfind-res')"><div id="startfind-res" class="findres" role="list"></div>`;
  h+=`<h3 class="sec-title">Your homepage, top to bottom</h3><div class="outline">`+
    ob('Top of the page','Intro, photo and '+plural(hl.length,'link'),'hero')+
    ob(hShown('about','title'),plural(themes,'theme'),'research','research')+
    ob(hShown('portfolio','title'),plural(pubs.length,'paper')+', '+feat+' featured','publications','publications')+
    ob(hShown('software','title'),plural(tools,'tool'),'software','software')+
    ob(hShown('experience','title'),(()=>{ const ex=Array.isArray(a.experience)?a.experience:[]; const te=ex.filter(x=>x && expSide(x.category,x.role)==='teaching').length; return plural((a.education||[]).length,'education row')+', '+plural(ex.length-te,'position')+', '+plural(te,'teaching role')+', '+plural(ld.length,'leadership role')+', '+plural(sv.length,'service item'); })(),'exp','experience')+
    ob(hShown('highlights','title'),plural(awards,'award'),'highlights','awards')+
    ob(hShown('news','title'),newest?'Newest: '+newest:'No items yet','news','news')+
    ob(hShown('blog','teaserTitle'),plural(blog.length-drafts,'post')+', '+plural(drafts,'draft'),'blog','blog')+
    ob(hShown('contact','title'),'Your email, a sentence and your profile links','consultation','contact')+
    ob('Footer','Copyright line and CV link','footer')+
    `</div>`;
  h+=`<h3 class="sec-title">Latest list right now</h3>`+
    (s.showLatest===false?`<p class="ro">The Latest list is switched off.</p>`:'')+
    (pinned.length?`<ul class="plist">`+pinned.map(p=>`<li><span>${escA(p.txt||'')}</span><small style="margin:0">${escA(p.when||'')}</small></li>`).join('')+`</ul><p class="ro">The site shows the newest ${escA(Math.min(3,Math.max(1,parseInt(s.latestCount,10)||2)))}.</p>`:`<p class="ro">Nothing is ticked for the Latest list, so it is hidden.</p>`)+
    `<button type="button" onclick="navGo('settings:latest')">Change the Latest list</button>`;
  const op=(label,page,url)=>`<li><span>${escA(label)}</span><span class="acts" style="gap:14px"><button type="button" class="linkbtn" onclick="navGo('${page}')">Edit</button><a href="${url}" target="_blank" rel="noopener">View ↗</a></span></li>`;
  h+=`<h3 class="sec-title">Other pages</h3><ul class="plist">`+op('About page','about:page','/about/')+op('FAQ page','faq','/faq/')+op('Photos page','gallery','/photos/')+op('Blog','blog','/blog/')+`</ul>`;
  h+=`<details class="lead howto" style="margin-top:24px"><summary>Tips</summary><ul style="margin:6px 0 0 18px;padding:0">`+
    `<li>Links in text: write [text](https://address). Bold: **word**. A plain web address becomes a link by itself.</li>`+
    `<li>Saved changes show on every page of your site right away, including the pages search engines read. You never need to upload or rebuild anything for text changes.</li>`+
    `<li>Before a big change, turn on maintenance mode and download a backup (Site settings, Maintenance and backups).</li></ul></details>`;
  app().innerHTML=h;
}
window.closeNewNav=()=>{ try{ localStorage.setItem('adm.newnav','1'); }catch(_){} const n=document.getElementById('newnav-note'); if(n) n.remove(); };
window.openNew=(page,preset)=>{ if(!navGo(page)) return; addItem(preset, ADD_TOP[current]?'top':undefined); };
window.startTask=(k)=>{
  if(k==='cv') navGo('documents',()=>{ const r=[...document.querySelectorAll('#docList [data-doc]')].find(x=>{ const s=x.querySelector('[data-df="kind"]'); return s && s.value==='cv'; });
    if(r){ try{ r.scrollIntoView({block:'center'}); }catch(_){} flash(r); const f=r.querySelector('input[type=file]'); if(f) f.click(); } });
  if(k==='reviewing') navGo('service:reviewing',()=>{ const it=[...document.querySelectorAll('#items > .item')].find(x=>!x.classList.contains('offview'));
    if(it){ openRow(it); const ab=it.querySelector('[data-venues] > button'); if(ab) addVenue(ab); } });
};

// ==== Find ====
const KEYWORDS = {'service:reviewing':'reviewer journal conference TSE TOSEM program committee', documents:'cv resume pdf statement', highlights:'award prize scholarship nomination',
  leadership:'gsa president', 'service:committees':'committee senate council seat', hero:'intro photo picture headshot title', 'settings:seo':'google search title description sharing',
  layout:'hide show order', consultation:'email contact form', socials:'scholar linkedin github orcid profile', visitors:'statistics countries', files:'files upload delete replace pdf slides pptx powerpoint image video document', footer:'land acknowledgement treaty copyright', privacy:'privacy cookies gdpr data analytics policy', indexnow:'indexnow bing index crawl submit search engines update', maintenance:'backup restore offline update',
  metrics:'citations h-index openalex', 'settings:latest':'pinned latest', 'settings:tags':'tags topics keywords', 'about:page':'biography about', 'identity:basic':'name email orcid published'};
let FIND_RES=[];
function findIndex(){
  const out=[]; const arr=k=>Array.isArray(DATA[k])?DATA[k]:[];
  const strip=x=>String(x==null?'':x).replace(/\[([^\]]*)\]\([^)]*\)/g,'$1');
  const add=(text,page,where,open)=>{ text=strip(text).trim(); if(text) out.push({text,page,where,open}); };
  arr('publications').forEach((p,i)=>add(p&&p.title,'publications','Publications',{box:'#items',i}));
  arr('news').forEach((p,i)=>add(p&&p.title,'news','News',{box:'#items',i}));
  arr('highlights').forEach((p,i)=>add(p&&p.title,'highlights','Awards & Honors',{box:'#items',i}));
  arr('media').forEach((p,i)=>add(p&&(p.title||p.outlet),'media','Press articles',{box:'#items',i}));
  arr('leadership').forEach((p,i)=>add(p&&[p.role,p.organization].filter(Boolean).join(', '),'leadership','Experience, Leadership roles',{box:'#items',i}));
  arr('service').forEach((p,i)=>{ if(!p) return; const pg=SERVICE_PAGE[p.category]||'service:committees'; add([p.role,p.description,p.venues,p.venue].filter(Boolean).join(' · '),pg,'Experience, '+TITLES[pg],{box:'#items',i}); });
  arr('blog').forEach((p,i)=>add(p&&p.title,'blog','Blog posts',{box:'#items',i}));
  arr('faq').forEach((p,i)=>add(p&&p.q,'faq','FAQ page',{box:'#items',i}));
  arr('gallery').forEach((p,i)=>add(p&&(p.title||p.caption),'gallery','Photos page',{box:'#items',i}));
  const a=DATA.about||DEFAULT_ABOUT;
  (Array.isArray(a.education)?a.education:[]).forEach((e,i)=>add(e&&[e.degree,e.place].filter(Boolean).join(', '),'about:edu','Experience, Education',{box:'#a_edu',i}));
  (Array.isArray(a.experience)?a.experience:[]).forEach((e,i)=>{ if(!e) return; const pg=EXP_PAGE[expSide(e.category,e.role)]||'about:jobs'; add([e.role,e.place].filter(Boolean).join(', '),pg,'Experience, '+TITLES[pg],{box:'#a_exp',i}); });
  (Array.isArray(a.inTheNews)?a.inTheNews:[]).forEach((e,i)=>add(e&&e.title,'about:page','About page, Pages about you',{box:'#a_news',i}));
  (((DATA.research||{}).themes)||[]).forEach((t,i)=>add(t&&(t.title||t.label),'research','Research themes',{box:'#rtRows',i}));
  listOf('software','items',DEFAULT_SOFTWARE).forEach((t,i)=>add(t&&t.name,'software','Tools & Benchmarks',{box:'#swList',i}));
  return out;
}
window.runFind=(q,resId)=>{
  const box=document.getElementById(resId); if(!box) return;
  q=String(q||'').trim().toLowerCase();
  if(q.length<2){ box.innerHTML=''; return; }
  const words=q.split(/\s+/).filter(Boolean);
  const hit=t=>{ t=String(t||'').toLowerCase(); return words.every(w=>t.indexOf(w)>=0); };
  const pages=NAV_ITEMS.filter(i=>i.id!=='start' && hit(i.label+' '+(KEYWORDS[i.id]||''))).map(i=>({text:i.label,page:i.id,where:i.group||'Page'}));
  const items=findIndex().filter(r=>hit(r.text+' '+r.where));
  FIND_RES=[...pages,...items].slice(0,8);
  box.innerHTML=FIND_RES.length ? FIND_RES.map((r,n)=>`<button type="button" role="listitem" onclick="findGo(${n},'${resId}')">${escA(r.text.length>90?r.text.slice(0,88)+'…':r.text)}<small>· ${escA(r.where)}</small></button>`).join('')
    : `<div class="none">Nothing found. Try another word.</div>`;
};
window.findGo=(n,resId)=>{
  const r=FIND_RES[n]; if(!r) return;
  const box=document.getElementById(resId); if(box) box.innerHTML='';
  const nf=document.getElementById('navfind'); if(nf) nf.value='';
  navGo(r.page,()=>{ if(!r.open) return;
    const root=document.querySelector(r.open.box); if(!root) return;
    const row=r.open.box==='#items' ? root.querySelector(':scope > .item[data-i="'+r.open.i+'"]') : [...root.children].filter(c=>c.matches('[data-r],[data-rt],[data-sw]'))[r.open.i];
    openRow(row); });
};
document.addEventListener('keydown',e=>{ if(e.key==='Escape' && e.target && (e.target.id==='navfind' || e.target.id==='startfind')){ e.target.value=''; runFind('', e.target.id+'-res'); } });

// slugOf(title), cut at a word boundary to at most 80 characters (paper URLs allow 120).
function autoSlug(t){ let s=slugOf(t); if(s.length>80){ s=s.slice(0,80); const i=s.lastIndexOf('-'); if(i>40) s=s.slice(0,i); s=s.replace(/-+$/,''); } return s; }

// ================= Maintenance: backup, restore, content migrations =================
// A migration (admin/migrations/*.json) is a list of operations:
//   set_fields          {section, fields:{"path.to.key":{from,to}}, base_if_missing}
//   patch_items         {section, match_by:[keys], update:[{match,set:{k:{from,to} or {from,to,force} or {find,replace}}}], remove:[{match}], add:[{index,item}], base_if_missing}
//   upsert_publications {section:'publications', items, corrections:{slug:{k:{from,to}}}, remove_matching:[text], remove_title_sha256:[{words,sha256}], sort, clear_links_to:[paths], base_if_missing}
//   (patch_items also takes clear_links_to: link fields pointing at a listed same-site file are removed,
//    even when you wrote them yourself, because the file is no longer on the site.)
//   replace_items       {section, list_key?, match_by, replace:[{label,match_any,match_prefix,with}], add:[{item,before,index}], base_if_missing}
//   (patch_items and replace_items take list_key when the list is inside an object section, e.g. software.items)
//   set_hidden          {add:[section ids]}
//   seed_if_missing     {section, data}
// "from" is the value the website shipped with. A change is pre-selected when the current
// database value still equals "from" (or both are empty); otherwise it is a conflict, left
// unselected. An empty value where "from" was not empty counts as a conflict: it was cleared
// on purpose (by you or by a later update), so an older update must not fill it back in.
// Applied updates are recorded in settings.appliedMigrations; the list marks them, preselects
// the first update not applied yet, and asks before an older update is applied after a newer one.
// Writes go through the normal authenticated save endpoint, one section at a time, after a
// full backup has been downloaded.
const maint = {snapshot:null, plan:null, mig:0, restore:null, busy:false, log:[]};
// Synchronous SHA-256 of a UTF-8 string, hex (used by remove_title_sha256).
function mSha256(str){
  const K=[0x428a2f98,0x71374491,0xb5c0fbcf,0xe9b5dba5,0x3956c25b,0x59f111f1,0x923f82a4,0xab1c5ed5,0xd807aa98,0x12835b01,0x243185be,0x550c7dc3,0x72be5d74,0x80deb1fe,0x9bdc06a7,0xc19bf174,0xe49b69c1,0xefbe4786,0x0fc19dc6,0x240ca1cc,0x2de92c6f,0x4a7484aa,0x5cb0a9dc,0x76f988da,0x983e5152,0xa831c66d,0xb00327c8,0xbf597fc7,0xc6e00bf3,0xd5a79147,0x06ca6351,0x14292967,0x27b70a85,0x2e1b2138,0x4d2c6dfc,0x53380d13,0x650a7354,0x766a0abb,0x81c2c92e,0x92722c85,0xa2bfe8a1,0xa81a664b,0xc24b8b70,0xc76c51a3,0xd192e819,0xd6990624,0xf40e3585,0x106aa070,0x19a4c116,0x1e376c08,0x2748774c,0x34b0bcb5,0x391c0cb3,0x4ed8aa4a,0x5b9cca4f,0x682e6ff3,0x748f82ee,0x78a5636f,0x84c87814,0x8cc70208,0x90befffa,0xa4506ceb,0xbef9a3f7,0xc67178f2];
  const b=Array.from(new TextEncoder().encode(str)); const l=b.length*8;
  b.push(0x80); while(b.length%64!==56) b.push(0);
  for(let i=7;i>=0;i--) b.push(i>3?0:(l>>>(i*8))&255);
  let H=[0x6a09e667,0xbb67ae85,0x3c6ef372,0xa54ff53a,0x510e527f,0x9b05688c,0x1f83d9ab,0x5be0cd19];
  const r=(x,n)=>(x>>>n)|(x<<(32-n)); const W=new Array(64);
  for(let o=0;o<b.length;o+=64){
    for(let t=0;t<16;t++) W[t]=(b[o+4*t]<<24)|(b[o+4*t+1]<<16)|(b[o+4*t+2]<<8)|b[o+4*t+3];
    for(let t=16;t<64;t++){ const s0=r(W[t-15],7)^r(W[t-15],18)^(W[t-15]>>>3), s1=r(W[t-2],17)^r(W[t-2],19)^(W[t-2]>>>10); W[t]=(W[t-16]+s0+W[t-7]+s1)|0; }
    let [a,b2,c,d,e,f,g,h]=H;
    for(let t=0;t<64;t++){ const S1=r(e,6)^r(e,11)^r(e,25), ch=(e&f)^(~e&g), t1=(h+S1+ch+K[t]+W[t])|0, S0=r(a,2)^r(a,13)^r(a,22), mj=(a&b2)^(a&c)^(b2&c), t2=(S0+mj)|0; h=g; g=f; f=e; e=(d+t1)|0; d=c; c=b2; b2=a; a=(t1+t2)|0; }
    H=[(H[0]+a)|0,(H[1]+b2)|0,(H[2]+c)|0,(H[3]+d)|0,(H[4]+e)|0,(H[5]+f)|0,(H[6]+g)|0,(H[7]+h)|0];
  }
  return H.map(x=>(x>>>0).toString(16).padStart(8,'0')).join('');
}
function mClone(x){ return x===undefined ? undefined : JSON.parse(JSON.stringify(x)); }
function mStable(x){
  if(Array.isArray(x)) return '['+x.map(mStable).join(',')+']';
  if(x && typeof x==='object') return '{'+Object.keys(x).sort().map(k=>JSON.stringify(k)+':'+mStable(x[k])).join(',')+'}';
  return JSON.stringify(x===undefined ? null : x);
}
function mEq(a,b){ return mStable(a)===mStable(b); }
function mEmpty(x){ return x===undefined || x===null || x==='' || (Array.isArray(x) && x.length===0); }
function mObj(x){ return !!x && typeof x==='object' && !Array.isArray(x); }
function mNormT(s){ return String(s==null?'':s).toLowerCase().replace(/[^a-z0-9]/g,''); }
function mNormDoi(d){ return String(d==null?'':d).trim().replace(/^https?:\/\/(dx\.)?doi\.org\//i,'').toLowerCase(); }
function mGet(o,path){ return path.split('.').reduce((a,k)=>mObj(a) ? a[k] : undefined, o); }
function mSet(o,path,val){
  const ks=path.split('.'); let a=o;
  for(let i=0;i<ks.length-1;i++){ if(!mObj(a[ks[i]])) a[ks[i]]={}; a=a[ks[i]]; }
  const last=ks[ks.length-1];
  if(val===undefined || val===null) delete a[last]; else a[last]=mClone(val);
}
function mShow(x){
  if(x===undefined || x===null) return '(empty)';
  const s = typeof x==='string' ? x : JSON.stringify(x);
  return s==='' ? '(empty)' : s;
}
function mStamp(){ const d=new Date(); const p=n=>String(n).padStart(2,'0'); return d.getFullYear()+p(d.getMonth()+1)+p(d.getDate())+'-'+p(d.getHours())+p(d.getMinutes())+p(d.getSeconds()); }
function mDownload(obj,name){
  const blob=new Blob([JSON.stringify(obj,null,2)],{type:'application/json'});
  const url=URL.createObjectURL(blob); const a=document.createElement('a');
  a.href=url; a.download=name; document.body.appendChild(a); a.click();
  setTimeout(()=>{ URL.revokeObjectURL(url); a.remove(); },1500);
}
async function mFetchSnapshot(){
  const r=await fetch('index.php?action=backup',{method:'POST',headers:{'Content-Type':'application/json'},credentials:'same-origin',cache:'no-store',body:JSON.stringify({csrf:CSRF})});
  const j=await r.json();
  if(!r.ok || !j || !mObj(j.sections)) throw new Error((j&&j.error)||('HTTP '+r.status));
  return j;
}
async function mSave(section,data){
  const j=await apiSave(section,data);
  if(j.ok && j.live) homeSnapshot();
  return j.ok ? {ok:true} : {ok:false,error:(Array.isArray(j.errors)&&j.errors.length?j.errors.join('; '):j.error)||'failed'};
}

// ---- build a plan: one group per operation, each with selectable changes and an apply function
function mFindItem(list,matchBy,match){
  for(let i=0;i<list.length;i++){
    const it=list[i]; if(!mObj(it)) continue;
    if(matchBy.every(k=>mNormT(it[k])===mNormT(match[k]))) return i;
  }
  return -1;
}
// Same-site paths a migration has deleted: any link field ending in one of them goes.
function mDeadLinks(op,list,keys,changes,sec){
  const dead=(op.clear_links_to||[]).map(p=>String(p).toLowerCase());
  if(!dead.length || !Array.isArray(list)) return;
  const norm=u=>{ let s=String(u==null?'':u).trim().replace(/^https?:\/\/(www\.)?palashroy\.me/i,'').replace(/[?#].*$/,''); try{ s=decodeURI(s); }catch(e){} return s.toLowerCase(); };
  list.forEach((it,i)=>{
    if(!mObj(it)) return;
    keys.forEach(k=>{
      const now=it[k]; if(typeof now!=='string' || !now.trim()) return;
      const p=norm(now);
      if(!dead.some(d=>p===d || p.endsWith(d))) return;
      if(changes.some(c=>c.idx===i && c.key===k)) return; // already handled by a listed correction
      changes.push({kind:'change',label:'Remove link to deleted file from '+sec+' #'+(i+1)+' ('+String(it.title||'').slice(0,60)+') → '+k,from:now,to:null,expected:now,checked:true,idx:i,key:k});
    });
  });
}
function mStatus(cur,from){ return (mEq(cur,from) || (mEmpty(cur) && mEmpty(from))) ? 'change' : 'conflict'; }
// patch_items on one list (a top-level array section, or obj[list_key]).
function mPlanPatch(op,list,where,changes,g,put,sec){
  const mb=op.match_by||['title'];
  (op.update||[]).forEach(u=>{
    const i=mFindItem(list,mb,u.match);
    if(i<0){
      // Already updated earlier (the match keys now hold their new values)? Then skip quietly.
      const after={}; mb.forEach(k=>{ after[k]=(u.set&&u.set[k]) ? u.set[k].to : u.match[k]; });
      if(mFindItem(list,mb,after)<0) g.info.push('Not found (skipped): '+mb.map(k=>u.match[k]).join(' / '));
      return;
    }
    Object.keys(u.set||{}).forEach(k=>{
      const f=u.set[k], now=list[i][k];
      if(typeof f.find==='string'){
        // Text edit inside a longer field: replace one phrase, keep the rest (even if you edited it).
        const txt=typeof now==='string' ? now : '';
        if(txt.indexOf(f.find)<0){ if(txt.indexOf(f.replace)<0) g.info.push(where+' #'+(i+1)+' → '+k+': phrase not found (skipped): '+f.find.slice(0,80)); return; }
        changes.push({kind:'change',label:where+' #'+(i+1)+' ('+String(list[i][mb[0]]||'').slice(0,60)+') → '+k+' (one phrase)',from:now,to:txt.split(f.find).join(f.replace),expected:now,checked:true,idx:i,key:k});
        return;
      }
      if(mEq(now,f.to) || (mEmpty(now)&&mEmpty(f.to))) return;
      // A number saved by the editor comes back as text ("1600"): the same value, nothing to change.
      if(typeof f.to==='number' && typeof now==='string' && now.trim()!=='' && Number(now.trim())===f.to) return;
      const st=f.force ? 'change' : mStatus(now,f.from); // force: the live value is not known (e.g. an older post body)
      const re=f.force && M_REAPPLY;
      changes.push({kind:st,label:where+' #'+(i+1)+' ('+String(list[i][mb[0]]||'').slice(0,60)+') → '+k+(re?' (applied before: tick to overwrite your later edit)':''),from:now,to:f.to,expected:f.from,checked:st==='change' && !re,idx:i,key:k});
    });
  });
  (op.remove||[]).forEach(r=>{
    const i=mFindItem(list,mb,r.match);
    if(i<0) return;
    changes.push({kind:'remove',label:'Remove from '+where+': '+String(list[i][mb[0]]||r.label||''),from:list[i],to:undefined,checked:true,idx:i});
  });
  (op.add||[]).forEach(a=>{
    if(mFindItem(list,mb,a.item)>=0) return; // already there
    changes.push({kind:'add',label:'Add to '+where+': '+String(a.item[mb[0]]||a.item.title||''),from:undefined,to:a.item,checked:true,index:a.index});
  });
  mDeadLinks(op,list,['link','url','image','pdf'],changes,sec);
  g.apply=(st)=>{
    const l=mClone(list), drop={};
    changes.forEach(c=>{ if(!c.checked) return;
      if(c.key!==undefined){ if(c.to===undefined||c.to===null) delete l[c.idx][c.key]; else l[c.idx][c.key]=mClone(c.to); }
      else if(c.kind==='remove') drop[c.idx]=true;
    });
    const out=l.filter((_,i)=>!drop[i]);
    changes.filter(c=>c.checked && c.kind==='add').sort((a,b)=>a.index-b.index).forEach(c=>{ out.splice(Math.min(Math.max(0,c.index|0),out.length),0,mClone(c.to)); });
    put(st,out);
  };
  return g;
}
// replace_items: swap old entries for new ones, and add entries at a position.
//   replace: [{label, match_any:[{key:value}], match_prefix:{key:'starts with'}, with:[items]}]
//     every entry matching one of match_any (normalized equality) AND every match_prefix is
//     replaced, in place, by the "with" items that are not in the list yet (by match_by).
//     Nothing matches and the "with" items are already there: done before, skipped quietly.
//   add: [{item, before:{key:value}, index}]  inserted before the first entry matching
//     "before" (else at index, else at the end); skipped when already there (by match_by).
function mPlanReplace(op,list,where,changes,g,put){
  const mb=op.match_by||['title'];
  const has=(it)=>mFindItem(list,mb,it)>=0;
  const pre=(it,mp)=>Object.keys(mp||{}).every(k=>mNormT(it[k]).indexOf(mNormT(mp[k]))===0);
  const taken={};
  (op.replace||[]).forEach(r=>{
    const alts=Array.isArray(r.match_any)&&r.match_any.length ? r.match_any : [r.match||{}];
    const idxs=[];
    list.forEach((it,i)=>{
      if(!mObj(it) || taken[i]) return;
      const eq=alts.some(m=>Object.keys(m).every(k=>mNormT(it[k])===mNormT(m[k])));
      if(eq && pre(it,r.match_prefix)) idxs.push(i);
    });
    const missing=(r.with||[]).filter(w=>!has(w));
    if(!idxs.length){
      if(missing.length) g.info.push('Not found (skipped): '+(r.label||JSON.stringify(alts[0])));
      return;
    }
    idxs.forEach(i=>{ taken[i]=true; });
    changes.push({kind:'replace',label:(r.label||('Replace in '+where))+' ('+idxs.length+' → '+missing.length+' entr'+(missing.length===1?'y':'ies')+')',
      from:idxs.map(i=>list[i]),to:missing,checked:true,idxs});
  });
  (op.add||[]).forEach(a=>{
    if(has(a.item)) return;
    changes.push({kind:'add',label:'Add to '+where+': '+String(a.item[mb[0]]||a.item.title||''),from:undefined,to:a.item,checked:true,add:a});
  });
  g.apply=(st)=>{
    const out=[], first={}, drop={};
    changes.forEach(c=>{ if(c.checked && c.idxs){ first[c.idxs[0]]=c; c.idxs.forEach(i=>{ drop[i]=true; }); } });
    list.forEach((it,i)=>{
      if(first[i]) first[i].to.forEach(w=>out.push(mClone(w)));
      if(!drop[i]) out.push(mClone(it));
    });
    changes.forEach(c=>{
      if(!c.checked || !c.add) return;
      const a=c.add; let at=-1;
      if(mObj(a.before)){ const keys=Object.keys(a.before); at=out.findIndex(it=>mObj(it) && keys.every(k=>mNormT(it[k])===mNormT(a.before[k]))); }
      if(at<0 && typeof a.index==='number') at=Math.min(Math.max(0,a.index),out.length);
      if(at<0) out.push(mClone(c.to)); else out.splice(at,0,mClone(c.to));
    });
    put(st,out);
  };
  return g;
}
function mPlanOp(op,snap){
  const sec=op.section, cur=snap[sec], changes=[];
  const g={op:op.op, section:sec, changes, apply:null, info:[]};
  const create=(base,why)=>{ changes.push({kind:'create',label:why,from:undefined,to:base,checked:true}); g.apply=(st)=>{ if(changes[0].checked) st[sec]=mClone(base); }; };

  if(op.op==='set_fields'){
    if(!mObj(cur)){ create(op.base_if_missing,'Section "'+sec+'" is not in the database yet: create it from the new content'); return g; }
    Object.keys(op.fields||{}).forEach(path=>{
      const f=op.fields[path], now=mGet(cur,path);
      if(mEq(now,f.to) || (mEmpty(now)&&mEmpty(f.to))) return;
      const st=f.force ? 'change' : mStatus(now,f.from); // force: placeholder text that must go
      changes.push({kind:st,label:sec+' → '+path,from:now,to:f.to,expected:f.from,checked:st==='change',path});
    });
    g.apply=(st)=>{ const o=mObj(st[sec])?st[sec]:mClone(cur); changes.forEach(c=>{ if(c.checked) mSet(o,c.path,c.to); }); st[sec]=o; };
    return g;
  }

  if(op.op==='patch_items' || op.op==='replace_items'){
    // list_key: the list lives inside an object section (e.g. software.items, about.education).
    const lk=op.list_key;
    if(lk){
      if(!mObj(cur)){ create(op.base_if_missing,'Section "'+sec+'" is not in the database yet: create it from the new content'); return g; }
      if(!Array.isArray(cur[lk])){
        const base=mObj(op.base_if_missing) && Array.isArray(op.base_if_missing[lk]) ? op.base_if_missing[lk] : [];
        changes.push({kind:'create',label:'"'+sec+'.'+lk+'" is not in the database yet: create it from the new content',from:undefined,to:base,checked:true});
        g.apply=(st)=>{ if(!changes[0].checked) return; const o=mObj(st[sec])?st[sec]:mClone(cur); o[lk]=mClone(base); st[sec]=o; };
        return g;
      }
    } else if(!Array.isArray(cur)){ create(op.base_if_missing,'Section "'+sec+'" is not in the database yet: create it from the new content'); return g; }
    const list0=lk ? cur[lk] : cur;
    const where=lk ? sec+'.'+lk : sec;
    // Write the result back: an object section keeps its other keys (and earlier operations' results).
    const put=(st,out)=>{ if(!lk){ st[sec]=out; return; } const o=mObj(st[sec])?st[sec]:mClone(cur); o[lk]=out; st[sec]=o; };
    if(op.op==='replace_items'){ mPlanReplace(op,list0,where,changes,g,put); return g; }
    return mPlanPatch(op,list0,where,changes,g,put,sec);
  }
  if(op.op==='upsert_publications'){
    if(!Array.isArray(cur)){ create(op.base_if_missing,'Publications are not in the database yet: create them from the new list'); return g; }
    const corrAll=op.corrections||{}, used={};
    (op.items||[]).forEach(n=>{
      const corr=corrAll[n.slug]||{};
      let i=-1;
      const nd=mNormDoi(n.doi);
      for(let j=0;j<cur.length && i<0;j++){ if(!used[j] && nd && mNormDoi(cur[j].doi)===nd) i=j; }
      for(let j=0;j<cur.length && i<0;j++){ if(!used[j] && n.slug && cur[j].slug===n.slug) i=j; }
      const titles=[mNormT(n.title)]; if(corr.title && corr.title.from) titles.push(mNormT(corr.title.from));
      for(let j=0;j<cur.length && i<0;j++){ if(!used[j] && titles.indexOf(mNormT(cur[j].title))>=0) i=j; }
      if(i<0){ changes.push({kind:'add',label:'Add paper: '+n.title+' ('+n.year+')',from:undefined,to:n,checked:true,order:(op.items||[]).indexOf(n)}); return; }
      used[i]=true;
      const e=cur[i], fills=[], keys=Object.keys(n); let kept=0;
      Object.keys(corr).forEach(k=>{ if(keys.indexOf(k)<0) keys.push(k); });
      keys.forEach(k=>{
        if(Object.prototype.hasOwnProperty.call(corr,k)){
          const to=corr[k].to, now=e[k];
          if(mEq(now,to) || (mEmpty(now)&&mEmpty(to))) return;
          const st=mStatus(now,corr[k].from);
          changes.push({kind:st,label:'Correct "'+String(e.title).slice(0,60)+'" → '+k,from:now,to:to,expected:corr[k].from,checked:st==='change',idx:i,key:k});
        } else if(mEmpty(e[k]) && !mEmpty(n[k])) fills.push(k);
        else if(!mEq(e[k],n[k])) kept++;
      });
      if(fills.length) changes.push({kind:'fill',label:'Fill '+fills.length+' empty field(s) on "'+String(e.title).slice(0,60)+'": '+fills.join(', '),from:undefined,to:fills.reduce((o,k)=>{o[k]=n[k];return o;},{}),checked:true,idx:i,fills});
      if(kept) g.info.push('"'+String(e.title).slice(0,60)+'": kept '+kept+' field(s) you wrote yourself.');
    });
    mDeadLinks(op,cur,['preprint','pdf','video','artifact_url','dataset_url','code_url','tool_url'],changes,sec);
    const pats=(op.remove_matching||[]).map(p=>String(p).toLowerCase());
    // remove_title_sha256: [{words:n, sha256}] matches a run of n title words (lower case,
    // split on anything but a-z/0-9, joined by one space) by its SHA-256, so a migration
    // file can drop a row without naming its title.
    const hashed=(op.remove_title_sha256||[]).filter(h=>h && h.sha256 && (h.words|0)>0);
    const titleHit=(title)=>{
      if(!hashed.length) return false;
      const w=String(title||'').toLowerCase().normalize('NFKD').split(/[^a-z0-9]+/).filter(Boolean);
      return hashed.some(h=>{ const n=h.words|0; for(let k=0;k+n<=w.length;k++){ if(mSha256(w.slice(k,k+n).join(' '))===String(h.sha256).toLowerCase()) return true; } return false; });
    };
    cur.forEach((e,i)=>{
      const t=String((e&&e.title)||'').toLowerCase();
      if(pats.some(p=>t.indexOf(p)>=0) || titleHit(e&&e.title)) changes.push({kind:'remove',label:'Remove (not published or accepted): '+e.title,from:e,to:undefined,checked:true,idx:i});
    });
    const yr=p=>parseInt(p&&p.year,10)||0;
    const sortedNow=cur.every((p,i)=>i===0 || yr(cur[i-1])>=yr(p));
    if(op.sort==='year_desc' && (!sortedNow || changes.some(c=>c.kind==='add'))) changes.push({kind:'change',label:'Sort publications by year, newest first (order within a year is kept)',from:undefined,to:undefined,checked:true,sort:true});
    g.apply=(st)=>{
      const list=mClone(cur), drop={};
      changes.forEach(c=>{ if(!c.checked || c.idx===undefined) return;
        if(c.kind==='remove'){ drop[c.idx]=true; return; }
        if(c.fills){ c.fills.forEach(k=>{ list[c.idx][k]=mClone(c.to[k]); }); return; }
        if(c.key!==undefined){ if(c.to===undefined||c.to===null) delete list[c.idx][c.key]; else list[c.idx][c.key]=mClone(c.to); }
      });
      let out=list.filter((_,i)=>!drop[i]);
      // Insert each new paper just before the next paper that follows it in the update's own list.
      const later=(c)=>(op.items||[]).slice(c.order+1).map(x=>mNormDoi(x.doi)).filter(Boolean);
      changes.filter(c=>c.checked && c.kind==='add').sort((a,b)=>b.order-a.order).forEach(c=>{
        const ds=later(c); let at=-1;
        for(let j=0;j<out.length && at<0;j++){ if(ds.indexOf(mNormDoi(out[j].doi))>=0) at=j; }
        if(at<0) out.push(mClone(c.to)); else out.splice(at,0,mClone(c.to));
      });
      const sortC=changes.filter(c=>c.sort)[0];
      if(sortC && sortC.checked){
        out=out.map((p,i)=>({p,i})).sort((a,b)=>((parseInt(b.p.year,10)||0)-(parseInt(a.p.year,10)||0)) || (a.i-b.i)).map(x=>x.p);
      }
      st[sec]=out;
    };
    return g;
  }

  if(op.op==='set_hidden'){
    g.section='sectionsHidden';
    // Nothing saved yet: the site hides Pictures and References by default (App.tsx DEFAULT_HIDDEN).
    const now=Array.isArray(snap.sectionsHidden) ? snap.sectionsHidden : ['pictures','references'];
    (op.add||[]).forEach(id=>{ if(now.indexOf(id)<0) changes.push({kind:'change',label:'Hide the "'+id+'" section (its content is kept; show it again on Show or hide sections)',from:undefined,to:id,checked:true}); });
    // Nothing ticked: leave the section exactly as it is (also when it is not saved yet).
    g.apply=(st)=>{ if(!changes.some(c=>c.checked)) return; const out=now.slice(); changes.forEach(c=>{ if(c.checked && out.indexOf(c.to)<0) out.push(c.to); }); st.sectionsHidden=out; };
    return g;
  }

  // set_order: move the given sections to the top of a saved homepage order ("v2" layouts);
  // the owner's order of everything else is kept. An unsaved order already uses the new default.
  if(op.op==='set_order'){
    g.section='sectionOrder';
    const now=Array.isArray(snap.sectionOrder) ? snap.sectionOrder : [];
    const front=(op.front||[]).filter(x=>typeof x==='string');
    g.apply=()=>{};
    if(now[0]!=='v2'){ g.info.push('Your homepage uses the recommended order, which already has this change.'); return g; }
    const rest=now.slice(1).filter(x=>front.indexOf(x)<0);
    const want=['v2',...front,...rest];
    if(mEq(now,want)) return g;
    changes.push({kind:'change',label:op.label||('Homepage order: '+front.join(', ')+' move to the top'),from:now,to:want,checked:true});
    g.apply=(st)=>{ if(changes[0].checked) st.sectionOrder=want.slice(); };
    return g;
  }

  if(op.op==='seed_if_missing'){
    if(cur===undefined || cur===null) create(op.data,'Section "'+sec+'" is not in the database yet: copy it from the new website content');
    else g.apply=()=>{};
    return g;
  }

  g.info.push('Unknown operation "'+op.op+'" (skipped).');
  g.apply=()=>{};
  return g;
}
// M_REAPPLY: this update was applied before, so its forced values (which skip the usual check
// against the expected old value) are offered unticked: a later edit is never overwritten by default.
let M_REAPPLY=false;
// Two list operations (patch_items / replace_items) on the same list in one update would each start
// from the saved list, so the later one would undo the earlier one. Such a second operation is shown
// as skipped instead of silently losing changes (update files keep one operation per list).
function mBuildPlan(mig,snap){
  M_REAPPLY=mApplied().some(x=>x.id===mig.id);
  const seen={};
  return (mig.operations||[]).map(op=>{
    const g=mPlanOp(op,snap);
    if(op && (op.op==='patch_items' || op.op==='replace_items')){
      const k=String(op.section||'')+'|'+String(op.list_key||'');
      if(seen[k]){
        (g.changes||[]).forEach(c=>{ c.checked=false; });
        g.info=(g.info||[]); g.info.push('This update changes the same list twice ('+String(op.section)+(op.list_key?'.'+op.list_key:'')+'): this second part is skipped so it cannot undo the first. Please report it.');
        g.apply=()=>{};
      }
      seen[k]=true;
    }
    return g;
  });
}
function mResult(plan,snap){
  const st=mClone(snap);
  plan.forEach(g=>{ if(g.apply) g.apply(st); });
  const changed=Object.keys(st).filter(k=>!mEq(st[k],snap[k]));
  return {state:st, changed};
}

// ---- rendering
const M_KIND={change:['update','#7ec8e3'],replace:['replace','#7ec8e3'],fill:['fill empty','#7ec8e3'],add:['add','#8fe3a0'],remove:['remove','#ff8a8a'],create:['create section','#8fe3a0'],conflict:['you edited this','#e0b867']};
function mChangeHtml(gi,ci,c){
  const k=M_KIND[c.kind]||[c.kind,'#a2a5b9'];
  const detail = (c.kind==='conflict')
    ? `<div><small>Shipped value: ${escA(mShow(c.expected).slice(0,600))}</small></div>` : '';
  const showFrom = !(c.kind==='add' || c.kind==='create' || c.fills || c.sort || c.from===undefined);
  const showTo = !(c.kind==='remove' || c.sort || c.to===undefined || (typeof c.to==='string' && c.label.indexOf('Hide the')===0));
  return `<div style="border-top:1px solid #23263a;padding:8px 0">`+
    `<label style="display:flex;gap:8px;align-items:flex-start;text-transform:none;font-size:13px;color:#e8e8ef;margin:0">`+
    `<input type="checkbox" style="width:auto;margin-top:3px" ${c.checked?'checked':''} onchange="mToggle(${gi},${ci},this.checked)">`+
    `<span><span style="color:${k[1]};font-size:11px;border:1px solid ${k[1]};border-radius:4px;padding:0 5px;margin-right:6px">${k[0]}</span>${escA(c.label)}</span></label>`+
    `<details style="margin:4px 0 0 24px"><summary style="cursor:pointer;color:#6b6f85;font-size:12px">details</summary>`+
    (showFrom?`<div><small>Now: ${escA(mShow(c.from).slice(0,1500))}</small></div>`:'')+
    (showTo?`<div><small>New: ${escA(mShow(c.to).slice(0,1500))}</small></div>`:'')+
    detail+`</details></div>`;
}
function mPlanHtml(){
  const p=maint.plan; if(!p) return '';
  let total=0, sel=0, conf=0;
  p.forEach(g=>g.changes.forEach(c=>{ total++; if(c.checked) sel++; if(c.kind==='conflict') conf++; }));
  let html=`<div class="item"><div class="item-head"><b>Preview</b></div>`+
    `<p class="lead" style="margin:4px 0">${total} possible change(s), ${sel} selected${conf?`, ${conf} conflict(s) left unselected because you edited those fields yourself`:''}. Untick anything you want to keep as it is.</p>`;
  if(!total) html+=`<p class="lead">Nothing to do: your content already matches this update.</p>`+
    (maint.mig>=0 && !mIsApplied((Array.isArray(MIGRATIONS)?MIGRATIONS:[])[maint.mig]) ? `<button type="button" class="primary" data-mark-done onclick="mMarkDone()">Mark this update as done</button>` : '');
  p.forEach((g,gi)=>{
    if(!g.changes.length && !g.info.length) return;
    html+=`<div style="margin-top:12px"><b style="font-size:13px;color:#7ec8e3">${escA(g.section||'')}</b> <small style="display:inline;color:#6b6f85">${escA(g.op)}</small>`+
      g.changes.map((c,ci)=>mChangeHtml(gi,ci,c)).join('')+
      g.info.map(t=>`<small>${escA(t)}</small>`).join('')+`</div>`;
  });
  html+=`</div>`;
  if(total) html+=`<div class="bar"><button class="primary" onclick="mApply()" ${maint.busy?'disabled':''}>Download backup, then apply ${sel} selected change(s)</button><button onclick="mPreview()">Refresh preview</button></div>`;
  return html;
}
// ---- maintenance mode switch (server writes the .maintenance flag + maintenance.html)
function mmHtml(){
  const st=(DATA.settings && DATA.settings.maintenance && typeof DATA.settings.maintenance==='object') ? DATA.settings.maintenance : {};
  const on=!!MAINT.flag;
  const col=on?'#ff8a8a':'#8fe3a0';
  let html=`<div class="item" data-mm style="border-color:${on?'#7a2b36':'#2d324b'}"><div class="item-head"><b>1. Take the site offline for a while</b>`+
    `<span style="color:${col};border:1px solid ${col};border-radius:6px;padding:2px 10px;font-size:13px;font-weight:600" role="status">${on?'ON: visitors see the maintenance page':'OFF: the site is live'}</span></div>`+
    `<p class="lead" style="margin:4px 0">Visitors see a short 'back soon' page, and search engines are told to come back later, so your place in search results is kept. This admin keeps working, and <b>you</b> still see the real site in this browser.</p>`;
  if(!!st.on!==on) html+=`<p class="lead" style="color:#e0b867">The saved setting says ${st.on?'ON':'OFF'}, but the server flag file says ${on?'ON':'OFF'}. The flag file is what visitors get. Switch again to bring them in line.</p>`;
  if(!MAINT.writable) html+=`<p class="lead" style="color:#ff8a8a">The web root folder is not writable by PHP, so the switch cannot work. Fix the folder permissions in cPanel (public_html should be 755).</p>`;
  if(!MAINT.page) html+=`<p class="lead" style="color:#e0b867">maintenance.html is not on the server yet (it comes with the next website upload). Until then a plain page is created when you switch on.</p>`;
  html+=`<label for="mm_msg">Message (optional, plain text, up to 500 characters)</label><textarea id="mm_msg" maxlength="500" placeholder="The site is undergoing maintenance. It will be back soon.">${escA(st.message)}</textarea>`+
    `<label for="mm_until">Expected back (optional)</label><input id="mm_until" maxlength="80" value="${escA(st.until)}" placeholder="e.g. 22 Nov 2026, 6 pm CST">`+
    `<label for="mm_title">Title in the browser tab (optional; empty uses "Back soon")</label><input id="mm_title" maxlength="80" value="${escA(st.title)}" placeholder="Back soon">`+
    `<div style="display:flex;gap:10px;margin-top:12px;flex-wrap:wrap">`+
    (on ? `<button class="primary" onclick="mmSend(false)">Turn maintenance mode OFF</button><button onclick="mmSend(true,true)">Update message</button>`
        : `<button class="del" onclick="mmSend(true)">Turn maintenance mode ON</button>`)+
    `</div>`+
    `<small>A new website upload puts back the default text of the "back soon" page. If maintenance mode is on at that time, click <b>Update message</b> again.</small>`+
    (st.changed?`<small>Last changed: ${escA(st.changed)}</small>`:'')+
    `</div>`;
  return html;
}
window.mmSend=async(on,update)=>{
  const message=v('mm_msg'), until=v('mm_until'), title=v('mm_title');
  if(!update){
    const q = on ? 'Turn maintenance mode ON?\n\nVisitors will see a short "back soon" page until you turn it off, and search engines are told to come back later. You will still see the real site in this browser.'
                 : 'Turn maintenance mode OFF and make the site live again?';
    if(!window.confirm(q)) return;
  }
  try{
    const r=await fetch('index.php?action=maintenance',{method:'POST',headers:{'Content-Type':'application/json'},credentials:'same-origin',body:JSON.stringify({csrf:CSRF,on:!!on,message,until,title})});
    const j=await r.json();
    if(typeof j.flag==='boolean') MAINT.flag=j.flag;
    if(!j.ok){ toast('Error: '+(j.error||'failed')); renderMaintenance(); return; }
    DATA.settings=Object.assign({}, (DATA.settings && typeof DATA.settings==='object' && !Array.isArray(DATA.settings))?DATA.settings:{}, {maintenance:j.state});
    CLEAN.settings=Object.assign({}, mObj(CLEAN.settings)?CLEAN.settings:{}, {maintenance:mClone(j.state)});
    MAINT.page=true;
    homeSnapshot(); // the switch changed the settings row, so the homepage text for crawlers is renewed
    toast(update?'Message updated ✓':(j.flag?'Maintenance mode is ON':'Maintenance mode is OFF: the site is live'));
    renderMaintenance();
  }catch(e){ toast('Network error'); }
};
function mApplied(){ const a=DATA.settings && DATA.settings.appliedMigrations; return Array.isArray(a) ? a.filter(x=>x && x.id) : []; }
function mIsApplied(m){ const id=m && m.data && m.data.id; return !!id && mApplied().some(x=>x.id===id); }
// A newer update that is already applied, if any. "Newer" = later "created" date, or the same
// date and a later file in the list (files are listed in name order: 2026-11-redesign, 2026-11-round2).
function mNewerApplied(m){
  const migs=Array.isArray(MIGRATIONS)?MIGRATIONS:[];
  const key=o=>String((o&&o.data&&o.data.created)||'')+'|'+String(migs.indexOf(o)).padStart(4,'0');
  return migs.find(o=>o!==m && mIsApplied(o) && key(o)>key(m) && (o.data.id||'')!==((m.data&&m.data.id)||'')) || null;
}
let mDefaulted=false;
function renderMaintenance(){
  const migs=Array.isArray(MIGRATIONS)?MIGRATIONS:[];
  // Start on the first update not applied yet (updates go in order, oldest first). When every update
  // is applied, start on "All updates are applied" (value -1, listed last so the other values stay the list index).
  if(!mDefaulted){ mDefaulted=true; const i=migs.findIndex(m=>!mIsApplied(m)); maint.mig = i>=0 ? i : -1; }
  const allDone = migs.length>0 && migs.every(mIsApplied);
  const opts=migs.map((m,i)=>`<option value="${i}" ${i===maint.mig?'selected':''}>${escA((m.data&&m.data.title)||m.file)}${mIsApplied(m)?' (already applied)':''}</option>`).join('')+
    (allDone?`<option value="-1" ${maint.mig===-1?'selected':''}>All updates are applied</option>`:'');
  const selM=migs[maint.mig];
  const appliedNote = selM && mIsApplied(selM)
    ? `<p class="lead" style="margin:4px 0;color:#e0b867">This update was already applied${(mApplied().find(x=>x.id===selM.data.id)||{}).at?' on '+escA(mApplied().find(x=>x.id===selM.data.id).at):''}. Applying it again is usually not needed.</p>` : '';
  const newerNote = selM && mNewerApplied(selM)
    ? `<p class="lead" style="margin:4px 0;color:#ff8a8a">A newer update ("${escA(mNewerApplied(selM).data.title||mNewerApplied(selM).file)}") is already applied. Applying this older one can undo parts of it; you will be asked to confirm.</p>` : '';
  const notes=(selM && Array.isArray(selM.data.notes)) ? selM.data.notes.map(n=>`<li>${escA(n)}</li>`).join('') : '';
  app().innerHTML=`<h2>Maintenance Mode &amp; Backup</h2><p class="lead intro">Maintenance and backups.</p>`+
    mmHtml()+
    `<div class="item"><div class="item-head"><b>2. Download a backup</b></div>`+
    `<p class="lead" style="margin:4px 0">Downloads everything you saved here (papers, texts, headings, layout, blog and more) as one backup file. Keep it somewhere safe.</p>`+
    `<button onclick="mBackupNow()">Download full content backup</button></div>`+
    `<div class="item"><div class="item-head"><b>3. Apply a content update</b></div>`+
    `<p class="lead" style="margin:4px 0">A content update comes with a new version of the website. It changes your saved content to match.</p>`+
    (migs.length
      ? `<label for="mt_mig">Update</label><select id="mt_mig" onchange="maint.mig=(v=>isNaN(v)?0:v)(parseInt(this.value,10));maint.plan=null;renderMaintenance()" style="width:100%;padding:8px;background:#0c0d16;border:1px solid #2d324b;border-radius:6px;color:#fff">${opts}</select>`+
        (selM
          ? (notes?`<details class="more"><summary>What this update changes</summary><ul style="color:#a2a5b9;font-size:13px;padding-left:18px">${notes}</ul></details>`:'')+appliedNote+newerNote+
            `<p class="lead" style="margin:4px 0">Apply updates in the order of the list. Nothing changes until you confirm. A backup downloads first (if your browser blocks that download, use part 2 above first).</p>`+
            `<button onclick="mPreview()" ${maint.busy?'disabled':''}>Preview changes</button>`
          : `<p class="lead" style="margin:4px 0;color:#8fe3a0">All content updates are applied. There is nothing to do here.</p>`)
      : `<p class="lead">No content updates are available.</p>`)+
    `</div>`+
    `<div id="mt_plan">${mPlanHtml()}</div>`+
    `<div id="mt_log">${maint.log.length?`<div class="item"><div class="item-head"><b>Result</b></div>${maint.log.map(l=>`<small style="color:${l.ok?'#8fe3a0':'#ff8a8a'}">${escA(l.text)}</small>`).join('')}<div style="margin-top:10px"><button onclick="location.reload()">Reload the admin</button></div></div>`:''}</div>`+
    `<div class="item"><div class="item-head"><b>4. Restore from a backup</b></div>`+
    `<p class="lead" style="margin:4px 0">Choose a backup you downloaded from this page. You can pick which parts to restore. A backup of what you have now downloads first.</p>`+
    `<input type="file" accept="application/json,.json" onchange="mPickRestore(this)" style="padding:6px" aria-label="Backup file">`+
    `<div id="mt_restore">${mRestoreHtml()}</div></div>`;
  decorate();
}
window.mBackupNow=async()=>{
  try{ const snap=await mFetchSnapshot(); mDownload(snap,'content-backup-'+mStamp()+'.json'); toast('Backup downloaded'); }
  catch(e){ toast('Backup failed: '+e.message); }
};
window.mToggle=(gi,ci,on)=>{ if(maint.plan && maint.plan[gi] && maint.plan[gi].changes[ci]) maint.plan[gi].changes[ci].checked=!!on; document.getElementById('mt_plan').innerHTML=mPlanHtml(); };
window.mPreview=async()=>{
  const mig=MIGRATIONS[maint.mig]; if(!mig) return;
  maint.log=[]; toast('Reading current content…');
  try{
    const snap=await mFetchSnapshot();
    maint.snapshot=snap; maint.plan=mBuildPlan(mig.data,snap.sections);
    renderMaintenance();
  }catch(e){ toast('Could not read the current content: '+e.message); }
};
// After an update or a restore: rebuild the public pages and the homepage text at once.
async function mRefreshPages(){
  let ok=false;
  try{ const j=await seoCall('seo_rebuild'); ok=!!(j && j.ok && (!j.result || j.result.ok!==false)); }catch(_){ ok=false; }
  try{ homeSnapshot(true); }catch(_){}
  return {ok, text: ok ? 'Public pages rebuilt. The homepage text is updating in the background.' : 'The public pages did not rebuild. Open Public pages check (under Advanced) and click Rebuild cache now.'};
}
// Saves the sections one by one; one line per section ({ok, sec, text}).
async function mWriteSections(state,sections){
  const log=[];
  for(let i=0;i<sections.length;i++){
    const s=sections[i];
    const r=await mSave(s,state[s]);
    log.push({ok:r.ok,sec:s,text:(r.ok?'Saved ':'FAILED ')+s+(r.ok?'':(': '+r.error))});
    if(r.ok) DATA[s]=mClone(state[s]);
  }
  return log;
}
// The first line of the result: how many sections were saved, and which were not.
function mSummary(log,label,extra){
  const bad=log.filter(l=>!l.ok).map(l=>l.sec);
  const n=log.length;
  return {ok:!bad.length, text:label+': '+(n-bad.length)+' of '+n+' section(s) saved'+
    (bad.length ? '. Not saved: '+bad.join(', ')+'. The sections marked "Saved" below did change. To undo everything, restore the backup that was just downloaded (part 4).'
                : '. Changes are live now.')+(extra||'')};
}
// An update with nothing to change: record it as applied (no content changes, so no backup needed).
window.mMarkDone=async()=>{
  const mig=(Array.isArray(MIGRATIONS)?MIGRATIONS:[])[maint.mig]; if(!mig || !mig.data || !mig.data.id) return;
  const s0=(DATA.settings && typeof DATA.settings==='object' && !Array.isArray(DATA.settings)) ? DATA.settings : {};
  const list=(Array.isArray(s0.appliedMigrations)?s0.appliedMigrations:[]).filter(x=>x && x.id!==mig.data.id);
  list.push({id:mig.data.id, created:mig.data.created||'', at:new Date().toISOString().slice(0,10)});
  const data=Object.assign({}, s0, {appliedMigrations:list});
  const r=await postSection('settings', data, 'Update "'+(mig.data.title||mig.file)+'" marked as done');
  if(r!==false){ DATA.settings=data; maint.plan=null; mDefaulted=false; renderMaintenance(); }
};
window.mApply=async()=>{
  if(maint.busy || !maint.plan || !maint.snapshot) return;
  const mig=MIGRATIONS[maint.mig];
  // Re-read the database: if anything changed since the preview, ask for a fresh preview.
  let fresh;
  try{ fresh=await mFetchSnapshot(); }catch(e){ toast('Could not read the current content: '+e.message); return; }
  if(!mEq(fresh.sections,maint.snapshot.sections)){ toast('Content changed since the preview. Showing a fresh preview.'); maint.snapshot=fresh; maint.plan=mBuildPlan(mig.data,fresh.sections); renderMaintenance(); return; }
  const res=mResult(maint.plan,fresh.sections);
  if(!res.changed.length){ toast('Nothing selected to change'); return; }
  const newer=mNewerApplied(mig);
  if(newer && !window.confirm('The newer update "'+(newer.data.title||newer.file)+'" is already applied.\n\nApplying this OLDER update can undo parts of it. Continue anyway?')) return;
  if(!window.confirm('Apply the selected changes to: '+res.changed.join(', ')+'?\n\nA full backup will download first. The website shows the new content right away.')) return;
  maint.busy=true;
  mDownload(fresh,'content-backup-'+mStamp()+'-before-'+(mig.data.id||'update')+'.json');
  // The content sections first. Settings go last, and record the update as applied (appliedMigrations)
  // only when every other section was saved; otherwise the update stays open, so it can be applied again.
  const label='Update "'+(mig.data.title||mig.file)+'"';
  const log=await mWriteSections(res.state,res.changed.filter(s=>s!=='settings'));
  const allOk=log.every(l=>l.ok);
  let st=res.changed.indexOf('settings')>=0 ? res.state.settings : null;
  if(mig.data.id && allOk){
    const s0=mObj(st) ? st : (mObj(fresh.sections.settings) ? fresh.sections.settings : {});
    const list=(Array.isArray(s0.appliedMigrations)?s0.appliedMigrations:[]).filter(x=>x && x.id!==mig.data.id);
    list.push({id:mig.data.id, created:mig.data.created||'', at:new Date().toISOString().slice(0,10)});
    st=Object.assign({}, s0, {appliedMigrations:list});
  }
  if(st) log.push(...await mWriteSections({settings:st},['settings']));
  const marked=allOk && !!mig.data.id && log.every(l=>l.ok);
  maint.log=[mSummary(log,label,(!marked && mig.data.id)?' This update is not marked as applied, so you can apply it again.':''), ...log];
  maint.log.push(await mRefreshPages());
  maint.busy=false; maint.plan=null; maint.snapshot=null;
  syncLayoutState();
  renderMaintenance();
};

// ---- restore
function mRestoreHtml(){
  const r=maint.restore; if(!r) return '';
  const keys=Object.keys(r.sections);
  return `<p class="lead" style="margin:8px 0">Backup from ${escA(r.when||'unknown date')}: ${keys.length} section(s).</p>`+
    keys.map(k=>`<label style="display:flex;gap:8px;align-items:center;text-transform:none;font-size:13px;color:#e8e8ef;margin:4px 0"><input type="checkbox" style="width:auto" data-rs="${escA(k)}" checked> ${escA(k)}</label>`).join('')+
    `<div class="bar"><button class="primary" onclick="mRestore()" ${maint.busy?'disabled':''}>Download current backup, then restore the ticked sections</button></div>`;
}
window.mPickRestore=(fi)=>{
  const f=fi.files[0]; if(!f) return;
  const rd=new FileReader();
  rd.onload=()=>{
    try{
      const j=JSON.parse(String(rd.result));
      const sections = (j && j.format==='palashroy-content-backup' && mObj(j.sections)) ? j.sections : (mObj(j) ? j : null);
      if(!sections) throw new Error('not a backup file');
      if('customSections' in sections) sections.customSections=validCustom(sections.customSections);
      maint.restore={sections, when:j.exported_at||''};
    }catch(e){ maint.restore=null; toast('Could not read that file: '+e.message); }
    document.getElementById('mt_restore').innerHTML=mRestoreHtml();
  };
  rd.readAsText(f);
};
window.mRestore=async()=>{
  const r=maint.restore; if(!r || maint.busy) return;
  const pick=[...document.querySelectorAll('#mt_restore [data-rs]')].filter(x=>x.checked).map(x=>x.dataset.rs);
  if(!pick.length){ toast('Tick at least one section'); return; }
  if(!window.confirm('Replace these sections with the backup copy?\n\n'+pick.join(', ')+'\n\nA backup of the current content downloads first.')) return;
  let fresh;
  try{ fresh=await mFetchSnapshot(); }catch(e){ toast('Could not read the current content: '+e.message); return; }
  maint.busy=true;
  mDownload(fresh,'content-backup-'+mStamp()+'-before-restore.json');
  const log=await mWriteSections(r.sections,pick);
  maint.log=[mSummary(log,'Restore'), ...log];
  maint.log.push(await mRefreshPages());
  maint.busy=false; maint.restore=null;
  syncLayoutState(); // so the next Layout or Custom-sections save does not undo the restore
  renderMaintenance();
};

// Typing on a page marks it as changed (the leave-page warning and the dot on Save use it).
app().addEventListener('input',e=>{ if(e.target && e.target.closest && e.target.closest('.nodirty')) return; markDirty(); },true);
app().addEventListener('change',e=>{ if(e.target && e.target.closest && e.target.closest('.nodirty,.pick')) return; markDirty(); },true);
// Removing or moving a row is a change too. Runs after the button's own handler: a move always counts,
// a remove counts only when the row really went away (so a cancelled "Are you sure?" does not).
app().addEventListener('click',e=>{
  const b=e.target && e.target.closest && e.target.closest('button.del,button.mv');
  if(!b || b.closest('.nodirty')) return;
  if(/^(fls|mm|vis)/.test(b.getAttribute('onclick')||'')) return;
  setTimeout(()=>{ if(b.classList.contains('mv') || !b.isConnected) markDirty(); },0);
},true);
renderNav(); switchTo(hashPage() || 'start'); hashScroll();
// A change saved elsewhere (or a snapshot that did not finish) left the homepage text behind: renew it.
setTimeout(()=>{ seoCall('seo_status').then(j=>{ const h=j&&j.ok&&j.status&&j.status.home; if(h&&h.state==='stale') homeSnapshot(); }).catch(()=>{}); },1500);
</script></body></html>
