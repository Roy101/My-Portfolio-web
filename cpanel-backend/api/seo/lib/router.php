<?php
/**
 * URL -> page for serve.php, and the HTTP answer (headers as the static files get them today:
 * Content-Type, Cache-Control/Expires, CORS on .txt/.md/.xml, the rel=canonical Link on .md and
 * cite.bib, X-Robots-Tag: noindex on cite.bib).
 * Paths are matched against fixed patterns only; a file name never comes from the URL.
 */
declare(strict_types=1);

const SEO_PAPER_SLUG = '[a-z0-9]+(?:-[a-z0-9]+)*';

/**
 * Returns one of:
 *   ['rel' => R]                          serve page R (404 when the version has no R)
 *   ['rel' => R, 'slash' => '/x/']        301 to '/x/' when R exists (the canonical trailing slash)
 *   ['redirect' => '/x/']                 301 always
 *   ['none' => true]                      404
 * A request for '.../index.html' gets a 301 to the clean address ('/', '/about/', '/publications/<slug>/'),
 * so a search engine never sees the same page under two addresses.
 */
function seo_route(string $path): array
{
    $P = SEO_PAPER_SLUG;
    if ($path === '' || $path === '/') return ['rel' => 'index.html'];
    if ($path === '/index.html') return ['redirect' => '/'];
    if ($path === '/publications/') return ['rel' => 'publications/index.html'];
    if ($path === '/publications/index.html') return ['rel' => 'publications/index.html', 'slash' => '/publications/'];
    if ($path === '/publications') return ['redirect' => '/publications/'];
    if (preg_match("#^/publications/($P)/$#D", $path, $m) && strlen($m[1]) <= 120) return ['rel' => "publications/{$m[1]}/index.html"];
    if (preg_match("#^/publications/($P)/index\\.html$#D", $path, $m) && strlen($m[1]) <= 120) return ['rel' => "publications/{$m[1]}/index.html", 'slash' => "/publications/{$m[1]}/"];
    if (preg_match("#^/publications/($P)$#D", $path, $m) && strlen($m[1]) <= 120) return ['rel' => "publications/{$m[1]}/index.html", 'slash' => "/publications/{$m[1]}/"];
    if (preg_match("#^/publications/($P)/cite\\.bib$#D", $path, $m) && strlen($m[1]) <= 120) return ['rel' => "publications/{$m[1]}/cite.bib"];
    if (preg_match("#^/publications/($P)\\.md$#D", $path, $m) && strlen($m[1]) <= 120) return ['rel' => "publications/{$m[1]}.md"];
    if ($path === '/publications.md') return ['rel' => 'publications.md'];
    if ($path === '/blog/feed.xml') return ['rel' => 'blog/feed.xml'];
    foreach (['faq', 'about', 'photos', 'blog', 'privacy', 'leadership'] as $s) {
        if ($path === "/$s/") return ['rel' => "$s/index.html"];
        if ($path === "/$s" || $path === "/$s/index.html") return ['rel' => "$s/index.html", 'slash' => "/$s/"];
    }
    if ($path === '/faq.md') return ['rel' => 'faq.md'];
    if (preg_match('#^/blog/([^/]+)(/(?:index\.html)?)?$#D', $path, $m)) {
        $raw = $m[1];
        $slug = rawurldecode($raw);
        if (strlen($slug) > 200 || !seo_blog_slug_ok($slug)) return ['none' => true];
        $rel = "blog/$slug/index.html";
        return isset($m[2]) && $m[2] === '/' ? ['rel' => $rel] : ['rel' => $rel, 'slash' => "/blog/$raw/"];
    }
    // A paper's own PDF under the paper's address (/publications/<slug>/<file name>, as the pages announce it):
    // streamed by seo_answer_pdf() only when <file name> is that paper's PDF; anything else is a 404.
    if (preg_match("#^/publications/($P)/([A-Za-z0-9._-]+\\.[pP][dD][fF])$#D", $path, $m) && strlen($m[1]) <= 120 && strlen($m[2]) <= 200) return ['pdf' => [$m[1], $m[2]]];
    if ($path === '/sitemap.xml') return ['rel' => 'sitemap.xml'];
    if ($path === '/llms.txt') return ['rel' => 'llms.txt'];
    if ($path === '/llms-full.txt') return ['rel' => 'llms-full.txt'];
    return ['none' => true];
}

function seo_type_for(string $rel): array
{
    $ext = strtolower((string)pathinfo($rel, PATHINFO_EXTENSION));
    $canon = null;
    if (preg_match('#^publications/(' . SEO_PAPER_SLUG . ')\.md$#', $rel, $m)) $canon = "/publications/{$m[1]}/";
    elseif ($rel === 'publications.md') $canon = '/publications/';
    elseif ($rel === 'faq.md') $canon = '/faq/';
    // cite.bib: the paper page is the canonical address, and the file itself stays out of search results.
    elseif (preg_match('#^publications/(' . SEO_PAPER_SLUG . ')/cite\.bib$#', $rel, $m)) $canon = "/publications/{$m[1]}/";
    if ($rel === 'blog/feed.xml') return ['application/atom+xml; charset=utf-8', 3600, true, null];
    switch ($ext) {
        case 'html': return ['text/html; charset=utf-8', 0, false, null];
        case 'bib': return ['text/plain; charset=utf-8', 3600, false, $canon, true];
        case 'txt': return ['text/plain; charset=utf-8', 3600, true, null];
        case 'md': return ['text/markdown; charset=utf-8', 3600, true, $canon];
        case 'xml': return ['application/xml; charset=utf-8', 3600, true, null];
    }
    return ['application/octet-stream', 0, false, null];
}

/** X-SEO-Cache: hit/miss/stale/static, only when config.php sets 'seo_debug_header' => true (it would
 *  tell anyone when the database is down). The preview and the tests turn it on. */
function seo_cache_header(string $mode): void
{
    if (!empty(seo_config()['seo_debug_header'])) header('X-SEO-Cache: ' . $mode);
}
function seo_plain(int $code, string $text): void
{
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    echo $text . "\n";
    exit;
}
function seo_redirect(string $to, string $query, string $mode): void
{
    http_response_code(301);
    header('Location: ' . $to . ($query !== '' ? '?' . $query : ''));
    header('Cache-Control: max-age=0');
    header('Expires: ' . gmdate('D, d M Y H:i:s', time()) . ' GMT');
    seo_cache_header($mode);
    exit;
}
/** Strip W/ and the "-gzip" suffix mod_deflate adds, so a compressed response's ETag still matches. */
function seo_etag_matches(string $inm, string $etag): bool
{
    foreach (explode(',', $inm) as $t) {
        $t = trim($t);
        if ($t === '*') return true;
        if (strncmp($t, 'W/', 2) === 0) $t = substr($t, 2);
        $t = trim($t, '"');
        $t = preg_replace('/-(gzip|br|deflate)$/', '', $t);
        if ($t === $etag) return true;
    }
    return false;
}
function seo_send(int $status, string $rel, string $body, string $etag, int $lastMod, string $mode, string $method): void
{
    $ty = seo_type_for($rel);
    [$type, $max, $cors, $canon] = $ty;
    $noindex = $ty[4] ?? false;
    if ($status === 200 && $etag !== '') {
        $inm = (string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? '');
        $ims = (string)($_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? '');
        $not = $inm !== '' ? seo_etag_matches($inm, $etag) : ($ims !== '' && $lastMod > 0 && ($t = strtotime($ims)) !== false && $t >= $lastMod);
        if ($not) $status = 304;
    }
    http_response_code($status);
    header('Content-Type: ' . $type);
    header('Cache-Control: max-age=' . $max);
    header('Expires: ' . gmdate('D, d M Y H:i:s', time() + $max) . ' GMT');
    if ($etag !== '' && $status !== 404 && $status !== 503) header('ETag: "' . $etag . '"');
    if ($lastMod > 0 && ($status === 200 || $status === 304)) header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $lastMod) . ' GMT');
    if ($cors) header('Access-Control-Allow-Origin: *');
    if ($canon !== null) header('Link: <https://palashroy.me' . $canon . '>; rel="canonical"');
    if ($noindex) header('X-Robots-Tag: noindex');
    seo_cache_header($mode);
    if ($status === 304 || $method === 'HEAD') exit;
    echo $body;
    exit;
}

function seo_answer_cached(array $route, string $key, array $ix, string $mode, string $query, string $method): void
{
    $files = $ix['files'] ?? [];
    if (isset($route['pdf'])) seo_answer_pdf($route['pdf'], is_array($ix['pdfs'] ?? null) ? $ix['pdfs'] : [], seo_docroot(), $mode, $method);
    if (isset($route['redirect'])) seo_redirect($route['redirect'], $query, $mode);
    $rel = $route['rel'] ?? null;
    if ($rel !== null && isset($files[$rel])) {
        if (isset($route['slash'])) seo_redirect($route['slash'], $query, $mode);
        $body = seo_body($key, $rel);
        if ($body === null) throw new RuntimeException('cache file missing: ' . $rel);
        seo_send(200, $rel, $body, (string)$files[$rel], (int)($ix['lastMod'] ?? 0), $mode, $method);
    }
    // A paper or post whose slug changed in the admin: its old address moves permanently.
    if ($rel !== null && is_array($ix['moved'] ?? null)) {
        $to = null;
        if (preg_match('#^publications/(' . SEO_PAPER_SLUG . ')(/index\.html|/cite\.bib|\.md)$#', $rel, $m) && isset($ix['moved']['pub:' . $m[1]])) {
            $n = (string)$ix['moved']['pub:' . $m[1]];
            if (preg_match('#^' . SEO_PAPER_SLUG . '$#D', $n)) $to = ['/publications/' . $n . ($m[2] === '/index.html' ? '/' : $m[2]), 'publications/' . $n . $m[2]];
        } elseif (preg_match('#^blog/(.+)/index\.html$#', $rel, $m) && isset($ix['moved']['blog:' . $m[1]])) {
            $n = (string)$ix['moved']['blog:' . $m[1]];
            if (seo_blog_slug_ok($n)) $to = ['/blog/' . encode_uri_component($n) . '/', 'blog/' . $n . '/index.html'];
        }
        if ($to !== null && isset($files[$to[1]])) seo_redirect($to[0], $query, $mode);
    }
    // Unknown URL: the same cached 404 page for every one (nothing is rendered or written).
    $nf = seo_body($key, '404.html');
    seo_send(404, '404.html', $nf ?? 'Not Found', '', 0, $mode, $method);
}

/** The build's own copies (website upload). Used when the live layer cannot answer. */
function seo_answer_static(array $route, string $docroot, string $query, string $method): void
{
    $man = json_decode((string)@file_get_contents($docroot . '/_seo/manifest.json'), true);
    $allowed = ['index.html' => true];
    foreach ((is_array($man['staticFiles'] ?? null) ? $man['staticFiles'] : []) as $f) $allowed[(string)$f] = true;
    if (is_array($man)) {
        if (!empty($man['shells']['blogIndex'])) $allowed['blog/index.html'] = true;
        foreach (($man['shells']['blogPosts'] ?? []) as $f) $allowed[(string)$f] = true;
    } else {
        // No manifest (an older build): the generated files at their usual places.
        foreach (['publications/index.html', 'publications.md', 'faq/index.html', 'faq.md', 'about/index.html', 'photos/index.html', 'privacy/index.html', 'leadership/index.html', 'blog/feed.xml', 'blog/index.html', 'sitemap.xml', 'llms.txt', 'llms-full.txt'] as $f) $allowed[$f] = true;
        if (isset($route['rel']) && preg_match('#^(publications/' . SEO_PAPER_SLUG . '(/index\.html|/cite\.bib|\.md)|blog/[^/]+/index\.html)$#', $route['rel'])) $allowed[$route['rel']] = true;
    }
    if (isset($route['pdf'])) {
        // The build's map (manifest "pdfs"). An older build without one: a file in /papers/ whose
        // address the build's own paper page announces.
        if (is_array($man) && is_array($man['pdfs'] ?? null)) $map = $man['pdfs'];
        else {
            [$slug, $name] = $route['pdf'];
            $page = isset($allowed["publications/$slug/index.html"]) ? (string)@file_get_contents($docroot . "/publications/$slug/index.html") : '';
            $map = $page !== '' && strpos($page, "/publications/$slug/$name\"") !== false ? [$slug => "/papers/$name"] : [];
        }
        seo_answer_pdf($route['pdf'], $map, $docroot, 'static', $method);
    }
    if (isset($route['redirect'])) seo_redirect($route['redirect'], $query, 'static');
    $rel = $route['rel'] ?? null;
    if ($rel !== null && isset($allowed[$rel])) {
        $f = $docroot . '/' . $rel;
        if (is_file($f)) {
            if (isset($route['slash'])) seo_redirect($route['slash'], $query, 'static');
            $body = (string)file_get_contents($f);
            seo_send(200, $rel, $body, 'b-' . substr(sha1($body), 0, 20), (int)filemtime($f), 'static', $method);
        }
    }
    if ($rel !== null && !isset($route['none']) && preg_match('#^(publications/[^/]+/(index\.html|cite\.bib)|publications/[^/]+\.md|blog/[^/]+/index\.html|faq/index\.html|faq\.md|photos/index\.html)$#', $rel)) {
        // Possibly a page added after the build while the database is down: temporary, so search
        // engines keep the URL (a 404 would drop it).
        header('Retry-After: 300');
        $mt = (string)@file_get_contents($docroot . '/maintenance.html');
        seo_send(503, 'maintenance.html', $mt !== '' ? $mt : 'Temporarily unavailable', '', 0, 'static', $method);
    }
    $nf = (string)@file_get_contents($docroot . '/404.html');
    seo_send(404, '404.html', $nf !== '' ? $nf : 'Not Found', '', 0, 'static', $method);
}

/**
 * The real file of a paper's PDF: its site path ("/papers/CTT.pdf", "/uploads/documents/doc-1.pdf"),
 * resolved with realpath and accepted only inside the web root's /papers/ or /uploads/ and ending in .pdf.
 */
function seo_pdf_file(string $docroot, string $site): ?string
{
    if ($docroot === '' || $site === '' || $site[0] !== '/' || strpos($site, "\0") !== false) return null;
    $root = realpath($docroot);
    if ($root === false) return null;
    $rel = safe_decode($site);
    if (strpos($rel, "\0") !== false) return null;
    $f = realpath($root . $rel);
    if ($f === false || !is_file($f) || !preg_match('/\.pdf$/i', $f)) return null;
    foreach (['/papers/', '/uploads/'] as $dir) if (strncmp($f, $root . $dir, strlen($root . $dir)) === 0) return $f;
    return null;
}

/**
 * /publications/<slug>/<name>: stream the paper's PDF when <name> is the file name of the PDF the pages
 * announce for <slug> ($map: slug => site path, from the version index or the build manifest). Returns
 * (for the caller's 404) when it is not.
 */
function seo_answer_pdf(array $want, array $map, string $docroot, string $mode, string $method): void
{
    [$slug, $name] = $want;
    $site = is_string($map[$slug] ?? null) ? $map[$slug] : '';
    if ($site === '' || SeoGen::localPdfName($site) !== $name) return;
    $file = seo_pdf_file($docroot, $site);
    if ($file === null) return;
    $st = @stat($file);
    if ($st === false) return;
    $size = (int)$st['size'];
    $lastMod = (int)$st['mtime'];
    $etag = 'p-' . substr(sha1($site . '|' . $size . '|' . $lastMod), 0, 20);
    $status = 200;
    $inm = (string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? '');
    $ims = (string)($_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? '');
    if ($inm !== '' ? seo_etag_matches($inm, $etag) : ($ims !== '' && ($t = strtotime($ims)) !== false && $t >= $lastMod)) $status = 304;
    http_response_code($status);
    header('Content-Type: application/pdf');
    header('ETag: "' . $etag . '"');
    header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $lastMod) . ' GMT');
    header('Accept-Ranges: none');
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: inline; filename="' . $name . '"');
    // The same file is also reachable at its storage address; this one is the address to index.
    header('Link: <https://palashroy.me/publications/' . $slug . '/' . $name . '>; rel="canonical"');
    // As the files themselves: /uploads/ PDFs revalidate on every use (uploads/.htaccess: no-cache,
    // a replaced upload keeps its name); /papers/ PDFs get no Cache-Control (Apache sends none).
    if (strncmp($site, '/uploads/', 9) === 0) header('Cache-Control: no-cache');
    seo_cache_header($mode);
    if ($status === 304) exit;
    header('Content-Length: ' . $size);
    if ($method === 'HEAD') exit;
    while (ob_get_level() > 0) ob_end_clean();
    readfile($file);
    exit;
}
