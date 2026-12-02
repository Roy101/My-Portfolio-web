<?php
/**
 * Province / state of a visit, from the free DB-IP Lite "IP to City" file kept on this server
 * (api/cache/geo/dbip-city-lite.mmdb, never served: api/.htaccess and api/cache/.htaccess deny it).
 * The address is looked up locally and then forgotten: it is not stored and not sent anywhere.
 * DB-IP Lite is licensed CC BY 4.0: the privacy page credits it ("IP geolocation by DB-IP").
 *
 * The admin (Visitors > Region data) downloads the file: the server fetches this month's
 * dbip-city-lite-YYYY-MM.mmdb.gz from download.db-ip.com (or last month's, early in a month),
 * unpacks it, checks that it opens and answers a lookup, then swaps it in.
 * Used by api/visit.php and admin/index.php; never served (api/.htaccess).
 */
declare(strict_types=1);

const GEO_FILE = 'dbip-city-lite.mmdb';
const GEO_URL = 'https://download.db-ip.com/free/dbip-city-lite-%s.mmdb.gz';
const GEO_MAX_BYTES = 400 * 1024 * 1024; // the unpacked file is about 125 MB

spl_autoload_register(function ($c) {
    if (strncmp($c, 'MaxMind\\Db\\', 11) !== 0) return;
    $f = __DIR__ . '/vendor/' . str_replace('\\', '/', $c) . '.php';
    if (is_file($f)) require $f;
});

function geo_dir(): string
{
    $d = __DIR__ . '/cache/geo';
    if (!is_dir($d)) @mkdir($d, 0755, true);
    if (is_dir($d) && is_writable($d)) return $d;
    if (function_exists('private_tmp_dir')) { $t = private_tmp_dir('pr-geo-', __DIR__); if ($t !== null) return $t; }
    return $d;
}
function geo_path(): string { return geo_dir() . '/' . GEO_FILE; }

/** The open reader, or null when there is no (valid) file. */
function geo_reader(): ?MaxMind\Db\Reader
{
    static $r = false;
    if ($r !== false) return $r;
    $p = geo_path();
    if (!is_file($p)) return $r = null;
    try { return $r = new MaxMind\Db\Reader($p); } catch (Throwable $e) { return $r = null; }
}

/** [country ISO code, province/state name] for an address, or null. */
function geo_lookup(string $ip): ?array
{
    if (@inet_pton($ip) === false) return null;
    $r = geo_reader();
    if ($r === null) return null;
    try { $x = $r->get($ip); } catch (Throwable $e) { return null; }
    if (!is_array($x)) return null;
    $cc = $x['country']['iso_code'] ?? '';
    $name = $x['subdivisions'][0]['names']['en'] ?? '';
    if (!is_string($cc) || !preg_match('/^[A-Z]{2}$/', $cc) || !is_string($name)) return null;
    $name = trim((string)preg_replace('/\s+/u', ' ', $name));
    if ($name === '' || mb_strlen($name, 'UTF-8') > 80) return [$cc, ''];
    return [$cc, $name];
}

/** For the admin: is the file there, how old, how big. */
function geo_status(): array
{
    $p = geo_path();
    $ok = is_file($p);
    $out = ['ok' => false, 'present' => $ok, 'size' => $ok ? (int)filesize($p) : 0, 'built' => null, 'type' => null];
    $r = $ok ? geo_reader() : null;
    if ($r !== null) {
        $m = $r->metadata();
        $out['ok'] = true;
        $out['built'] = gmdate('Y-m-d', (int)$m->buildEpoch);
        $out['type'] = (string)$m->databaseType;
    }
    return $out;
}

/**
 * Download this month's file (or last month's) and swap it in. Returns ['ok' => bool, 'error' => ?string,
 * 'month' => ?string]. Needs curl or allow_url_fopen, zlib, and about 200 MB of free space for a moment.
 */
function geo_update(?string $urlOverride = null): array
{
    @set_time_limit(600);
    if (!function_exists('gzopen')) return ['ok' => false, 'error' => 'This server has no zlib (gzip) support in PHP.'];
    $dir = geo_dir();
    if (!is_writable($dir)) return ['ok' => false, 'error' => 'The folder api/cache cannot be written. Check its permissions in cPanel (755).'];
    $months = [gmdate('Y-m'), gmdate('Y-m', strtotime(gmdate('Y-m-01') . ' -1 month'))];
    $tmpGz = $dir . '/.dl-' . bin2hex(random_bytes(6)) . '.gz';
    $tmpDb = $dir . '/.new-' . bin2hex(random_bytes(6)) . '.mmdb';
    $err = 'The download did not work.';
    $month = null;
    try {
        foreach ($months as $m) {
            $url = $urlOverride ?? sprintf(GEO_URL, $m);
            [$ok, $e] = geo_fetch($url, $tmpGz);
            if ($ok) { $month = $m; break; }
            $err = $e;
            if ($urlOverride !== null) break;
        }
        if ($month === null) return ['ok' => false, 'error' => $err];
        // Unpack in chunks (the file is too big to hold in memory on a small host).
        $in = @gzopen($tmpGz, 'rb');
        $out = @fopen($tmpDb, 'wb');
        if (!$in || !$out) return ['ok' => false, 'error' => 'Could not unpack the file.'];
        $total = 0;
        while (!gzeof($in)) {
            $buf = gzread($in, 1 << 20);
            if ($buf === false) break;
            $total += strlen($buf);
            if ($total > GEO_MAX_BYTES || fwrite($out, $buf) === false) { gzclose($in); fclose($out); return ['ok' => false, 'error' => 'The unpacked file is too large or the disk is full.']; }
        }
        gzclose($in); fclose($out);
        // Check it before it replaces the working file.
        try {
            $r = new MaxMind\Db\Reader($tmpDb);
            $type = (string)$r->metadata()->databaseType;
            $x = $r->get('8.8.8.8');
            $r->close();
            if (stripos($type, 'city') === false || !is_array($x) || empty($x['country']['iso_code'])) return ['ok' => false, 'error' => 'The downloaded file is not the expected kind (' . $type . ').'];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => 'The downloaded file could not be read: ' . $e->getMessage()];
        }
        @chmod($tmpDb, 0644);
        if (!@rename($tmpDb, geo_path())) return ['ok' => false, 'error' => 'Could not put the new file in place.'];
        return ['ok' => true, 'error' => null, 'month' => $month];
    } finally {
        @unlink($tmpGz);
        if (is_file($tmpDb)) @unlink($tmpDb);
    }
}

/** GET $url into $dest. Returns [bool, error text]. */
function geo_fetch(string $url, string $dest): array
{
    if (!preg_match('#^https?://#', $url)) return [false, 'Bad address'];
    $ua = 'palashroy.me-admin (region data)';
    if (function_exists('curl_init')) {
        $fh = @fopen($dest, 'wb');
        if (!$fh) return [false, 'Could not write the download.'];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_FILE => $fh, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3,
            CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_TIMEOUT => 500, CURLOPT_USERAGENT => $ua,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP, CURLOPT_FAILONERROR => true,
        ]);
        $ok = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $e = curl_error($ch);
        curl_close($ch); fclose($fh);
        if ($ok === false || $code !== 200) return [false, $code === 404 ? 'This month\'s file is not published yet.' : 'The download failed (' . ($e ?: 'HTTP ' . $code) . ').'];
        return [filesize($dest) > 1000000, 'The download was too small.'];
    }
    if (!filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN)) return [false, 'This server cannot download files (no curl and no allow_url_fopen).'];
    $ctx = stream_context_create(['http' => ['timeout' => 500, 'header' => "User-Agent: $ua\r\n", 'ignore_errors' => false]]);
    $in = @fopen($url, 'rb', false, $ctx);
    if (!$in) return [false, 'The download failed.'];
    $ok = @file_put_contents($dest, $in) !== false;
    fclose($in);
    return [$ok && filesize($dest) > 1000000, 'The download failed.'];
}
