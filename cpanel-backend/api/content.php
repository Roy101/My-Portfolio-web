<?php
// Public, read-only content API. The website fetches this to render the latest content.
require __DIR__ . '/db.php';

header('Content-Type: application/json; charset=utf-8');
$c = config();
header('Access-Control-Allow-Origin: ' . $c['allowed_origin']);
header('Access-Control-Allow-Methods: GET');
// Revalidated on every load (ETag below), so an admin save shows on the next page view while
// repeat visits still cost only a 304. (Was max-age=60: edits used to appear within a minute.)
header('Cache-Control: no-cache');
// Crawlers may fetch this (robots.txt allows it so they can render the pages), but the JSON
// itself is never listed in search results.
header('X-Robots-Tag: noindex');

/**
 * Is this request from the signed-in owner (the admin's session cookie)? Then draft blog posts are
 * sent too, so the owner can preview them. The session is only read, never started or changed.
 */
function content_is_admin(): bool
{
    if (!isset($_COOKIE[session_name()]) || !is_string($_COOKIE[session_name()]) || session_status() !== PHP_SESSION_NONE) return false;
    try {
        session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Strict']);
        session_cache_limiter(''); // keep this file's own Cache-Control / ETag headers
        if (!@session_start(['read_and_close' => true])) return false;
        return !empty($_SESSION['admin']);
    } catch (Throwable $e) {
        return false;
    }
}
/** A draft blog post: same rule as app_is_draft (api/seo/lib/shells.php). */
function content_is_draft($p): bool
{
    if (!is_object($p) || !property_exists($p, 'draft')) return false;
    $v = $p->draft;
    if ($v === true) return true;
    if (is_array($v)) $v = implode(',', array_map(fn($x) => is_scalar($x) ? (is_bool($x) ? ($x ? 'true' : 'false') : (string)$x) : '', $v));
    if (is_int($v) || is_float($v)) return $v == 1;
    $d = is_string($v) ? (function_exists('mb_strtolower') ? mb_strtolower($v, 'UTF-8') : strtolower($v)) : '';
    return $d === 'yes' || $d === 'true' || $d === '1';
}

try {
    $rows = db()->query("SELECT section, data FROM content")->fetchAll();
    $out = [];
    foreach ($rows as $r) {
        // Only public content sections; private rows (e.g. the maintenance bypass token) are never returned.
        if (!in_array($r['section'], ALLOWED_SECTIONS, true)) continue;
        $out[$r['section']] = json_decode($r['data']);
    }
    // Never sent, whatever is stored: papers on the do-not-publish list (config.php
    // seo_block_title_sha256) and documents marked "hidden" in the admin.
    if (isset($out['publications']) && is_array($out['publications'])) {
        $out['publications'] = array_values(array_filter($out['publications'], fn($p) => !(is_object($p) && title_on_block_list($p->title ?? '', $c))));
    }
    $hiddenOff = function ($list) {
        return array_values(array_filter($list, fn($d) => !(is_object($d) && isset($d->hidden) && ($d->hidden === true || (is_string($d->hidden) && preg_match('/^(true|yes|1)$/i', trim($d->hidden)))))));
    };
    if (isset($out['documents'])) {
        if (is_array($out['documents'])) $out['documents'] = $hiddenOff($out['documents']);
        elseif (is_object($out['documents']) && isset($out['documents']->items) && is_array($out['documents']->items)) $out['documents']->items = $hiddenOff($out['documents']->items);
    }
    // Tells the website that api/visit.php (visitor-country counter) is on this server, so an
    // older backend never gets a request it would answer with 404.
    // Draft blog posts are hidden from visitors (only the signed-in owner gets them).
    header('Vary: Cookie');
    if (isset($out['blog']) && !content_is_admin()) {
        // When two posts share an address the first one wins everywhere (drafts included), so a
        // published post hidden behind an earlier draft is left out too, the same as on the server pages.
        $publicPosts = function (array $list): array {
            $seen = [];
            $keep = [];
            $slugOk = is_file(__DIR__ . '/seo/lib/shells.php');
            if ($slugOk) { require_once __DIR__ . '/seo/lib/js.php'; require_once __DIR__ . '/seo/lib/shells.php'; }
            foreach ($list as $p) {
                $k = $slugOk && function_exists('app_eslug') ? app_eslug($p) : null;
                $dup = $k !== null && isset($seen[$k]);
                if ($k !== null) $seen[$k] = true;
                if (!$dup && !content_is_draft($p)) $keep[] = $p;
            }
            return $keep;
        };
        if (is_array($out['blog'])) $out['blog'] = $publicPosts($out['blog']);
        elseif (is_object($out['blog']) && isset($out['blog']->items) && is_array($out['blog']->items)) $out['blog']->items = $publicPosts($out['blog']->items);
    } elseif (isset($out['blog'])) {
        header('Cache-Control: private, no-cache');
    }
    // The owner's address is never written out in plain text (robots read this too): in identity,
    // footer and consultation, "email" is sent as "email_b64r" (base64 of the reversed address),
    // the same scrambling the pages use. The website turns it back into the address.
    foreach (['identity', 'footer', 'consultation'] as $sec) {
        if (!isset($out[$sec]) || !is_object($out[$sec]) || !isset($out[$sec]->email) || !is_string($out[$sec]->email)) continue;
        $out[$sec]->email_b64r = base64_encode(strrev($out[$sec]->email));
        unset($out[$sec]->email);
    }
    $out['_visit'] = is_file(__DIR__ . '/visit.php');
    // Same for api/metrics.php (live OpenAlex citation numbers, used in automatic metrics mode).
    $out['_metrics'] = is_file(__DIR__ . '/metrics.php');
    $json = json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $etag = 'c-' . substr(sha1((string)$json), 0, 20);
    header('ETag: "' . $etag . '"');
    // mod_deflate appends "-gzip" to the ETag of a compressed response; compare without it.
    $inm = (string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? '');
    foreach (explode(',', $inm) as $t) {
        $t = trim(preg_replace('/^W\//', '', trim($t)), '"');
        if ($t !== '' && preg_replace('/-(gzip|br|deflate)$/', '', $t) === $etag) { http_response_code(304); exit; }
    }
    echo $json;
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => 'server error']);
}
