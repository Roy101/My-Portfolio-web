<?php
/**
 * Contact form handler — emails submissions to contact@palashroy.me.
 * Spam defenses: the endpoint is off (410) whenever the website does not show the form; JSON body
 * only (a cross-site page cannot send one without a CORS preflight, which is never approved);
 * Origin/Referer from this site only; honeypot field; required-field + email validation; length
 * caps; header-injection stripping; and a light per-network throttle.
 * No login/CSRF (public form).
 */
declare(strict_types=1);
// Never print PHP errors into replies (whatever the host's setting); they go to the server log.
@ini_set('display_errors', '0');
@ini_set('log_errors', '1');
header('Content-Type: application/json');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');

function out($d): void { echo json_encode($d); exit; }

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); header('Allow: POST'); out(['error' => 'Method not allowed']); }

require_once __DIR__ . '/db.php';

/**
 * Is the message form shown on the website? Same rule as the homepage (App.tsx): the Contact section
 * is not hidden, and either there is no booking link or "Also show the message form" is on.
 * Database not reachable: treated as off.
 */
function contact_form_on(): bool
{
    try {
        $st = db()->prepare("SELECT section, data FROM content WHERE section IN ('consultation', 'sectionsHidden')");
        $st->execute();
        $rows = [];
        foreach ($st->fetchAll() as $r) $rows[$r['section']] = json_decode((string)$r['data'], true);
    } catch (Throwable $e) {
        return false;
    }
    $hidden = $rows['sectionsHidden'] ?? null;
    if (is_array($hidden) && in_array('contact', $hidden, true)) return false;
    $c = is_array($rows['consultation'] ?? null) ? $rows['consultation'] : [];
    $show = $c['showForm'] ?? null;
    if ($show === true || $show === 1 || (is_string($show) && preg_match('/^(true|yes|1)$/i', trim($show)))) return true;
    $b = is_string($c['bookingUrl'] ?? null) ? trim($c['bookingUrl']) : '';
    $hasBooking = $b !== '' && (preg_match('#^(https?://|mailto:|tel:|/(?![/\\\\])|\#)#i', $b) || preg_match('/^[\w.-]+\.[a-z]{2,}(\/\S*)?$/i', $b));
    return !$hasBooking;
}
if (!contact_form_on()) { http_response_code(410); out(['error' => 'The message form is turned off. Please use the email address on this page.']); }

// JSON only. A plain HTML form on another site can only send form data or text/plain.
$ctype = strtolower(trim(explode(';', (string)($_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? ''))[0]));
if ($ctype !== 'application/json') { http_response_code(415); out(['error' => 'Please send the form from the website.']); }

// Same site only: the Origin (or, failing that, Referer) host must match this host.
$host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
$fromHere = false;
foreach (['HTTP_ORIGIN', 'HTTP_REFERER'] as $h) {
    $v = (string)($_SERVER[$h] ?? '');
    if ($v === '' || $v === 'null') continue;
    $p = parse_url($v);
    $vh = strtolower((string)($p['host'] ?? '')) . (isset($p['port']) ? ':' . $p['port'] : '');
    $fromHere = $host !== '' && $vh === $host;
    break; // the first header present decides
}
if (!$fromHere) { http_response_code(403); out(['error' => 'Please send the form from the website.']); }

if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 32768) { http_response_code(413); out(['error' => 'One of the fields is too long.']); }
$body = json_decode((string)file_get_contents('php://input', false, null, 0, 32769), true);
if (!is_array($body)) $body = [];

// Honeypot: real users never fill the hidden "website" field. Pretend success, drop it.
if (!empty($body['website'])) { out(['ok' => true]); }

$name    = trim(is_scalar($body['name'] ?? null) ? (string)$body['name'] : '');
$email   = trim(is_scalar($body['email'] ?? null) ? (string)$body['email'] : '');
$subject = trim(is_scalar($body['subject'] ?? null) ? (string)$body['subject'] : '');
$message = trim(is_scalar($body['message'] ?? null) ? (string)$body['message'] : '');

if ($name === '' || $email === '' || $message === '') { http_response_code(400); out(['error' => 'Please fill in your name, email and message.']); }
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { http_response_code(400); out(['error' => 'Please enter a valid email address.']); }
if (mb_strlen($name) > 120 || mb_strlen($subject) > 160 || mb_strlen($message) > 5000) { http_response_code(400); out(['error' => 'One of the fields is too long.']); }

/**
 * Light per-network throttle: 1 message / 20 s from the same IPv4 address or IPv6 /64.
 * The file name is a keyed hash (HMAC-SHA256) of the network, so it cannot be turned back into the
 * address. Key: config.php 'contact_secret', else one made from this install's database settings.
 * Files live in api/cache/ (never served) and are deleted after CONTACT_KEEP seconds.
 * Fails open when no private folder can be written.
 */
const CONTACT_WAIT = 20;
const CONTACT_KEEP = 120;
function contact_throttle_dir(): ?string
{
    $d = __DIR__ . '/cache';
    if (!is_dir($d)) @mkdir($d, 0755, true);
    if (is_dir($d) && is_writable($d)) return $d;
    return private_tmp_dir('pr-contact-', __DIR__);
}
function contact_net(string $ip): string
{
    $bin = @inet_pton($ip);
    if ($bin === false) return $ip;
    return strlen($bin) === 16 ? substr($bin, 0, 8) : $bin;
}
$cfg = config();
$secret = is_string($cfg['contact_secret'] ?? null) && strlen($cfg['contact_secret']) >= 16
    ? $cfg['contact_secret']
    : hash('sha256', 'contact-throttle|' . ($cfg['db_pass'] ?? '') . '|' . ($cfg['db_user'] ?? '') . '|' . ($cfg['db_name'] ?? '') . '|' . __DIR__);
$dir = contact_throttle_dir();
if ($dir !== null) {
    $now = time();
    // Delete old throttle files (they are only needed for a short time).
    foreach (glob($dir . '/contact-*.t') ?: [] as $f) {
        if ($now - (int)@filemtime($f) > CONTACT_KEEP) @unlink($f);
    }
    $throttle = $dir . '/contact-' . substr(hash_hmac('sha256', contact_net((string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0')), $secret), 0, 32) . '.t';
    clearstatcache(true, $throttle);
    if (is_file($throttle) && ($now - (int)@filemtime($throttle)) < CONTACT_WAIT) {
        http_response_code(429); out(['error' => 'Please wait a moment before sending another message.']);
    }
    @touch($throttle);
}

// Strip CR/LF so the values can't inject extra mail headers.
$oneLine = fn(string $s): string => str_replace(["\r", "\n"], ' ', $s);
$name = $oneLine($name);
$email = $oneLine($email);
$subject = $oneLine($subject);

$to      = 'contact@palashroy.me';
$subj    = '[palashroy.me] ' . ($subject !== '' ? $subject : ('New message from ' . $name));
$bodyTxt = "New message from your website contact form.\n\n"
    . "Name: {$name}\n"
    . "Email: {$email}\n"
    . ($subject !== '' ? "Subject: {$subject}\n" : '')
    . "\nMessage:\n{$message}\n";

// Header-safe text: the subject and the name are encoded (RFC 2047) when they are not plain ASCII.
// The name in Reply-To loses characters that have a meaning in an address (, ; < > " and so on), so
// it can never add a second address or change the checked one.
function mail_header_text(string $s): string
{
    if (!preg_match('/[^\x20-\x7E]/', $s)) return $s;
    return function_exists('mb_encode_mimeheader') ? mb_encode_mimeheader($s, 'UTF-8', 'B', "\r\n") : '=?UTF-8?B?' . base64_encode($s) . '?=';
}
$disp = trim((string)preg_replace('/\s+/u', ' ', (string)preg_replace('/["<>,;:\\\\()\[\]@]/u', '', $name)));
if ($disp !== '' && !preg_match('/[^\x20-\x7E]/', $disp)) $disp = '"' . $disp . '"';
elseif ($disp !== '') $disp = mail_header_text($disp);

// From must be on your own domain for SPF/DMARC; replies go to the sender.
$headers = implode("\r\n", [
    'From: Website Contact <contact@palashroy.me>',
    'Reply-To: ' . ($disp !== '' ? $disp . ' <' . $email . '>' : $email),
    'MIME-Version: 1.0',
    'Content-Type: text/plain; charset=UTF-8',
    'Content-Transfer-Encoding: 8bit',
    'X-Mailer: palashroy.me contact form',
]);

// The 5th arg sets the envelope sender (Return-Path) to your own domain so SPF/DKIM
// align with the From address — the single biggest thing that keeps this out of spam.
// (Constant value, never user input, so it's safe to pass to sendmail.)
if (!@mail($to, mail_header_text($subj), $bodyTxt, $headers, '-f contact@palashroy.me')) {
    http_response_code(500);
    // No address here: this reply is public JSON, and the owner's address is never written out in plain
    // text. The page shows it (scrambled for robots) next to the form.
    out(['error' => 'Sorry, the message could not be sent. Please email me directly. The address is on this page.']);
}
out(['ok' => true]);
