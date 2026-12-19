<?php
/**
 * IndexNow: tell Bing, Yandex, Seznam, Naver and the other IndexNow search engines which pages changed,
 * so they re-read them within minutes instead of waiting for their next crawl.
 * Used only by the admin (admin/index.php?action=indexnow_status / indexnow_send); never served
 * (api/.htaccess denies it). Google does not use IndexNow; it reads the sitemap.
 *
 * The key proves the site is ours: IndexNow loads https://<site>/<key>.txt and checks that it holds
 * the key (palash-portfolio/public/<key>.txt). config.php may override: 'indexnow_key',
 * and 'indexnow_endpoint' (tests point it at a local fake server).
 *
 * State (api/cache/indexnow.json, never served): for each URL, its lastmod and a short hash of the
 * page's main text when it was last sent ("2026-12-19 3f9a..."), and the result of the last send, so
 * "Send changed pages" sends only what is new. The hash matters because lastmod is a whole day: a
 * second edit on the same day keeps the same lastmod but changes the hash.
 */
declare(strict_types=1);

const INDEXNOW_KEY = 'd03e9147a7df4cb3aa961cf58431e069';
const INDEXNOW_ENDPOINT = 'https://api.indexnow.org/indexnow';
const INDEXNOW_COOLDOWN = 300; // seconds between sends, so a double click never sends twice
const INDEXNOW_MAX_URLS = 10000; // IndexNow's limit per request

function indexnow_config(): array
{
    static $c = null;
    if ($c !== null) return $c;
    foreach ([__DIR__ . '/../../portfolio-config.php', __DIR__ . '/config.php'] as $p) {
        if (is_file($p)) { $v = require $p; return $c = is_array($v) ? $v : []; }
    }
    return $c = [];
}
function indexnow_key(): string
{
    $k = indexnow_config()['indexnow_key'] ?? INDEXNOW_KEY;
    return (is_string($k) && preg_match('/^[A-Za-z0-9-]{8,128}$/', $k)) ? $k : INDEXNOW_KEY;
}
function indexnow_endpoint(): string
{
    $e = indexnow_config()['indexnow_endpoint'] ?? INDEXNOW_ENDPOINT;
    return (is_string($e) && preg_match('#^https?://#', $e)) ? $e : INDEXNOW_ENDPOINT;
}
function indexnow_state_file(): string
{
    $d = __DIR__ . '/cache';
    if (!is_dir($d)) @mkdir($d, 0755, true);
    if (!is_writable($d) && function_exists('private_tmp_dir')) $d = private_tmp_dir('pr-indexnow-', __DIR__) ?? $d;
    return $d . '/indexnow.json';
}
function indexnow_state(): array
{
    $raw = @file_get_contents(indexnow_state_file());
    $s = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($s)) $s = [];
    if (!isset($s['sent']) || !is_array($s['sent'])) $s['sent'] = [];
    return $s;
}
function indexnow_state_write(array $s): bool
{
    $f = indexnow_state_file();
    $tmp = $f . '.tmp' . getmypid();
    if (@file_put_contents($tmp, json_encode($s, JSON_UNESCAPED_SLASHES)) === false) return false;
    return @rename($tmp, $f);
}

/**
 * URLs from sitemap XML: [url => lastmod or ''], only URLs of one host (the sitemap's first URL).
 * Returns [urls, host].
 */
function indexnow_parse_sitemap(string $xml): array
{
    $urls = [];
    $host = '';
    if (!preg_match_all('#<url>(.*?)</url>#s', $xml, $m)) return [[], ''];
    foreach ($m[1] as $block) {
        if (!preg_match('#<loc>\s*([^<]+?)\s*</loc>#', $block, $l)) continue;
        $u = html_entity_decode($l[1], ENT_QUOTES | ENT_XML1, 'UTF-8');
        $h = strtolower((string)parse_url($u, PHP_URL_HOST));
        if ($h === '' || !preg_match('#^https?://#', $u)) continue;
        if ($host === '') $host = $h;
        if ($h !== $host) continue;
        $lm = preg_match('#<lastmod>\s*([^<]+?)\s*</lastmod>#', $block, $x) ? $x[1] : '';
        $urls[$u] = $lm;
    }
    // Add a hash of each page's current text, when the live pages (api/seo/) are loaded.
    $hashes = indexnow_page_hashes(array_keys($urls));
    foreach ($hashes as $u => $h) $urls[$u] = $urls[$u] . ' ' . $h;
    return [$urls, $host];
}

/**
 * [url => short hash] of each page's text in the current live version (api/seo/lib/live.php), for
 * the URLs whose page is there. Only the part from <main> to </main> (else from <body>) is hashed,
 * so a new build with new asset names does not make every page look changed. Empty when the live
 * pages are not loaded or not rendered yet (then only lastmod is compared).
 */
function indexnow_page_hashes(array $urlList): array
{
    if (!function_exists('seo_status') || !function_exists('seo_version_index') || !function_exists('seo_body')) return [];
    try {
        $key = (string)(seo_status()['version'] ?? '');
        $ix = $key !== '' ? seo_version_index($key) : null;
        if (!is_array($ix) || !is_array($ix['files'] ?? null)) return [];
        $out = [];
        foreach ($urlList as $u) {
            $path = (string)parse_url((string)$u, PHP_URL_PATH);
            $rel = ltrim(rawurldecode($path === '' ? '/' : $path), '/');
            if ($rel === '' || substr($rel, -1) === '/') $rel .= 'index.html';
            if (!isset($ix['files'][$rel])) continue;
            $b = seo_body($key, $rel);
            if ($b === null) continue;
            $i = stripos($b, '<main');
            $j = strripos($b, '</main>');
            if ($i !== false && $j !== false && $j > $i) $b = substr($b, $i, $j - $i);
            elseif (($i = stripos($b, '<body')) !== false) $b = substr($b, $i);
            $out[$u] = substr(sha1($b), 0, 12);
        }
        return $out;
    } catch (Throwable $e) {
        return [];
    }
}

/** Which URLs are new or changed since they were last sent. */
function indexnow_changed(array $urls, array $state): array
{
    $out = [];
    foreach ($urls as $u => $v) {
        // New, or its lastmod or page hash moved since it was sent. A URL without either counts once (when new).
        if (!array_key_exists($u, $state['sent'])) { $out[] = $u; continue; }
        $was = (string)$state['sent'][$u];
        $now = (string)$v;
        // When one side has no hash (sent before hashes were kept, or the live pages are not rendered
        // right now), compare the lastmod part alone.
        if ((strpos($was, ' ') === false) !== (strpos($now, ' ') === false)) {
            $was = explode(' ', $was)[0];
            $now = explode(' ', $now)[0];
        }
        if ($was !== $now) $out[] = $u;
    }
    return $out;
}

/** Is the key file online in the web root with the right content? */
function indexnow_keyfile_ok(string $docroot): bool
{
    $k = indexnow_key();
    $b = @file_get_contents(rtrim($docroot, '/') . '/' . $k . '.txt');
    return is_string($b) && trim($b) === $k;
}

/** POST the URL list. Returns [httpCode (0 = no answer), error text or null]. */
function indexnow_post(string $host, array $urlList): array
{
    $key = indexnow_key();
    $payload = json_encode(['host' => $host, 'key' => $key, 'keyLocation' => 'https://' . $host . '/' . $key . '.txt', 'urlList' => array_values($urlList)], JSON_UNESCAPED_SLASHES);
    $url = indexnow_endpoint();
    $ua = 'palashroy.me-admin (IndexNow)';
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_USERAGENT      => $ua,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json; charset=utf-8'],
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS | CURLPROTO_HTTP,
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($body === false) return [0, $err ?: 'request failed'];
        return [$code, null];
    }
    if (!filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN)) return [0, 'neither curl nor allow_url_fopen is available on the server'];
    $ctx = stream_context_create(['http' => [
        'method' => 'POST', 'timeout' => 15, 'ignore_errors' => true, 'follow_location' => 0,
        'header' => "User-Agent: $ua\r\nContent-Type: application/json; charset=utf-8\r\n", 'content' => $payload,
    ]]);
    $body = @file_get_contents($url, false, $ctx);
    $code = isset($http_response_header[0]) && preg_match('#\s(\d{3})\b#', $http_response_header[0], $m) ? (int)$m[1] : 0;
    if ($body === false && $code === 0) return [0, 'request failed'];
    return [$code, null];
}

/** Plain-English meaning of IndexNow's answer. */
function indexnow_explain(int $code, ?string $err): array
{
    if ($code === 200 || $code === 202) return [true, 'Sent. The search engines accepted the list and will visit these pages soon.'];
    if ($code === 0) return [false, 'Your server could not reach IndexNow (' . ($err ?? 'no answer') . '). Try again later.'];
    if ($code === 400) return [false, 'IndexNow said the request was not valid (400).'];
    if ($code === 403) return [false, 'IndexNow could not confirm your key (403). Check that the key file opens on your site, then try again.'];
    if ($code === 422) return [false, 'IndexNow said the links do not belong to your site or the key does not match (422).'];
    if ($code === 429) return [false, 'IndexNow asked us to slow down (429). Wait an hour and try again.'];
    return [false, 'IndexNow answered with an unexpected code (' . $code . '). Try again later.'];
}
