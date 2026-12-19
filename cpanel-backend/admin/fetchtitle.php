<?php
/**
 * Fetch the page title (og:title / <title>) of an external article URL,
 * so the admin can auto-fill news/media titles instead of typing them.
 * Login + CSRF required. SSRF-guarded: only public http(s) hosts; every address the name resolves to
 * (IPv4 and IPv6) must be public, and curl is pinned to the checked address (CURLOPT_RESOLVE), so a
 * second DNS answer cannot send it elsewhere; each redirect is checked the same way; size capped.
 */
declare(strict_types=1);
require __DIR__ . '/../api/db.php';
// Never print PHP errors into replies (whatever the host's setting); they go to the server log.
@ini_set('display_errors', '0');
@ini_set('log_errors', '1');

session_set_cookie_params([
    'lifetime' => 0, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Strict',
]);
session_start();
header('Content-Type: application/json');

function out($d): void { echo json_encode($d); exit; }

// The same session limits as admin/index.php ("session limits"): at most 12 hours since sign-in, 4 hours
// without activity, and the password must not have changed since.
function title_session_ok(): bool
{
    if (empty($_SESSION['admin'])) return false;
    $now = time();
    $at = (int)($_SESSION['login_at'] ?? 0);
    if ($at <= 0 || $now - $at > 12 * 3600 || $now - (int)($_SESSION['seen_at'] ?? 0) > 4 * 3600) return false;
    try {
        $st = db()->prepare("SELECT password_hash FROM admin_users WHERE username = ? LIMIT 1");
        $st->execute([(string)$_SESSION['admin']]);
        $h = $st->fetchColumn();
        if ($h === false || !hash_equals((string)($_SESSION['pw_mark'] ?? ''), substr(hash('sha256', 'pw|' . $h), 0, 32))) return false;
    } catch (Throwable $e) { /* database unreachable: same as the admin page, keep the session */ }
    $_SESSION['seen_at'] = $now;
    return true;
}
if (!title_session_ok()) { http_response_code(401); out(['error' => 'Not logged in']); }
$body = json_decode(file_get_contents('php://input'), true) ?: [];
if (!hash_equals($_SESSION['csrf'] ?? '', $body['csrf'] ?? '')) { http_response_code(403); out(['error' => 'Bad CSRF token. Reload the page.']); }

$url = trim((string)($body['url'] ?? ''));
if ($url === '') { http_response_code(400); out(['error' => 'No URL given']); }

/** True for a public unicast address (not private, loopback, link-local, shared, documentation, multicast...). */
function ip_public(string $ip): bool
{
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return false;
    $bin = @inet_pton($ip);
    if (!is_string($bin)) return false;
    if (strlen($bin) === 16) {
        // IPv4 inside IPv6 (::ffff:a.b.c.d, ::a.b.c.d, 64:ff9b::a.b.c.d): judge the IPv4 address.
        if (substr($bin, 0, 12) === str_repeat("\0", 10) . "\xff\xff" || substr($bin, 0, 12) === str_repeat("\0", 12)
            || substr($bin, 0, 12) === "\x00\x64\xff\x9b" . str_repeat("\0", 8)) {
            $v4 = inet_ntop(substr($bin, 12));
            return is_string($v4) && $v4 !== '0.0.0.0' && ip_public($v4);
        }
        foreach (['fc00::/7', 'fe80::/10', 'fec0::/10', 'ff00::/8', '2001:db8::/32', '2001::/23', '2002::/16', '100::/64'] as $net) {
            if (ip_in($bin, $net)) return false;
        }
        return true;
    }
    foreach (['0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12', '192.0.0.0/24',
              '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/3'] as $net) {
        if (ip_in($bin, $net)) return false;
    }
    return true;
}
function ip_in(string $bin, string $cidr): bool
{
    [$net, $bits] = explode('/', $cidr);
    $nb = @inet_pton($net);
    if (!is_string($nb) || strlen($nb) !== strlen($bin)) return false;
    $bits = (int)$bits;
    $bytes = intdiv($bits, 8);
    if (substr($bin, 0, $bytes) !== substr($nb, 0, $bytes)) return false;
    $rest = $bits % 8;
    if ($rest === 0) return true;
    $mask = (0xFF << (8 - $rest)) & 0xFF;
    return (ord($bin[$bytes]) & $mask) === (ord($nb[$bytes]) & $mask);
}
/**
 * Checks a URL and resolves its host once. Returns [host, port, ip] with the address to connect to, or
 * null when the URL is not a public http(s) link. Every address the name has (A and AAAA) must be public,
 * so it does not matter which one a later lookup would give.
 */
function safe_target(string $url): ?array
{
    $p = parse_url($url);
    if (!$p || !isset($p['scheme'], $p['host'])) return null;
    $scheme = strtolower($p['scheme']);
    if (!in_array($scheme, ['http', 'https'], true)) return null;
    if (isset($p['user']) || isset($p['pass'])) return null;
    $host = strtolower(trim($p['host'], '[]'));
    $port = isset($p['port']) ? (int)$p['port'] : ($scheme === 'https' ? 443 : 80);
    if ($host === '' || $port < 1 || $port > 65535) return null;
    if (filter_var($host, FILTER_VALIDATE_IP)) return ip_public($host) ? [$host, $port, $host] : null;
    $ips = [];
    $recs = function_exists('dns_get_record') ? @dns_get_record($host, DNS_A | DNS_AAAA) : false;
    if (is_array($recs)) foreach ($recs as $r) { if (isset($r['ip'])) $ips[] = (string)$r['ip']; elseif (isset($r['ipv6'])) $ips[] = (string)$r['ipv6']; }
    if (!$ips) { $v4 = @gethostbynamel($host); if (is_array($v4)) $ips = $v4; }
    $ips = array_values(array_unique(array_filter($ips, fn($ip) => filter_var($ip, FILTER_VALIDATE_IP) !== false)));
    if (!$ips) return null;
    foreach ($ips as $ip) { if (!ip_public($ip)) return null; }
    // Prefer IPv4 (shared hosts often have no IPv6 route).
    usort($ips, fn($a, $b) => (strpos($a, ':') !== false) <=> (strpos($b, ':') !== false));
    return [$host, $port, $ips[0]];
}

// Manual redirect handling so each hop is checked again (redirects can't sneak to an internal host).
function fetch_once(string $url, array $t): array
{
    [$host, $port, $ip] = $t;
    $v6 = strpos($ip, ':') !== false;
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER         => false,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT        => 8,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (compatible; PalashRoyPortfolioBot/1.0)',
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        // Connect only to the address checked above (no second DNS lookup), and never through a proxy.
        CURLOPT_RESOLVE        => [$host . ':' . $port . ':' . ($v6 ? '[' . $ip . ']' : $ip)],
        CURLOPT_IPRESOLVE      => $v6 ? CURL_IPRESOLVE_V6 : CURL_IPRESOLVE_V4,
        CURLOPT_PROXY          => '',
        CURLOPT_NOPROXY        => '*',
        CURLOPT_BUFFERSIZE     => 16384,
        CURLOPT_NOPROGRESS     => false,
        // Abort once we've read ~300 KB — titles live near the top of the document.
        CURLOPT_PROGRESSFUNCTION => function ($ch, $dltotal, $dlnow) { return $dlnow > 300000 ? 1 : 0; },
    ]);
    $bodyText = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $loc  = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL);
    $prim = (string)curl_getinfo($ch, CURLINFO_PRIMARY_IP);
    curl_close($ch);
    // Belt and braces: the address curl really used must be the checked one.
    if ($prim !== '' && @inet_pton($prim) !== @inet_pton($ip)) return [0, '', ''];
    return [$code, (string)$bodyText, $loc];
}

if (!function_exists('curl_init')) { http_response_code(500); out(['error' => 'Server is missing cURL support']); }

$html = '';
for ($hop = 0; $hop < 4; $hop++) {
    $target = safe_target($url);
    if ($target === null) { http_response_code(400); out(['error' => 'URL is not allowed (must be a public http/https link)']); }
    [$code, $html, $loc] = fetch_once($url, $target);
    if ($code >= 300 && $code < 400 && $loc !== '' && preg_match('#^https?://#i', $loc)) { $url = $loc; continue; }
    break;
}
if ($html === '') { http_response_code(502); out(['error' => 'Could not read that page']); }

$title = '';
$site  = '';
if (preg_match('/<meta[^>]+property=["\']og:title["\'][^>]*content=["\']([^"\']*)["\']/i', $html, $m)) $title = $m[1];
elseif (preg_match('/<meta[^>]+content=["\']([^"\']*)["\'][^>]*property=["\']og:title["\']/i', $html, $m)) $title = $m[1];
if ($title === '' && preg_match('/<title[^>]*>(.*?)<\/title>/is', $html, $m)) $title = trim($m[1]);
if (preg_match('/<meta[^>]+property=["\']og:site_name["\'][^>]*content=["\']([^"\']*)["\']/i', $html, $m)) $site = $m[1];

$title = trim(preg_replace('/\s+/', ' ', html_entity_decode($title, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
$site  = trim(html_entity_decode($site, ENT_QUOTES | ENT_HTML5, 'UTF-8'));

if ($title === '') { out(['ok' => false, 'error' => 'No title found on that page']); }
out(['ok' => true, 'title' => $title, 'siteName' => $site]);
