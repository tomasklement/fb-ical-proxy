<?php
/**
 * Facebook events iCal proxy for Apple Calendar (iOS/macOS).
 *
 * Fetches the Facebook iCal feed with a browser User-Agent (which iOS's
 * calendar client doesn't send) and serves it as text/calendar.
 * Caches the result and serves the last good copy if Facebook fails.
 *
 * Subscribe to:  https://your-domain.tld/fbcal.php?t=YOUR_ACCESS_TOKEN
 *
 * PHP 8.x, requires the curl extension.
 */

declare(strict_types=1);

// ---------------------------------------------------------------------------
// Configuration
// ---------------------------------------------------------------------------

// Values come from environment variables, normally set in the .env file
// (see .env.example), which compose.yaml passes to the container.

function env(string $name, ?string $default = null): ?string
{
    $value = getenv($name);
    return ($value === false || $value === '') ? $default : $value;
}

// Your Facebook feed URL (keep it secret - the key grants read access).
define('FB_URL', env('FB_URL', ''));

// Shared secret required in ?t=... so the proxy isn't public.
define('ACCESS_TOKEN', env('ACCESS_TOKEN', ''));

// How long a cached copy is considered fresh (seconds).
define('CACHE_TTL', (int) env('CACHE_TTL', '900'));

// Network timeout for the Facebook request (seconds).
define('FETCH_TIMEOUT', (int) env('FETCH_TIMEOUT', '15'));

define('USER_AGENT', env(
    'USER_AGENT',
    'Mozilla/5.0 (Macintosh; Intel Mac OS X 10.15; rv:158.0) Gecko/20100101 Firefox/158.0'
));

// ---------------------------------------------------------------------------

function fail(int $code, string $msg): never
{
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    echo $msg, "\n";
    exit;
}

function cacheFile(): string
{
    // Prefer the system temp dir (outside web root); fall back to a
    // non-guessable filename next to the script.
    $name = 'fbcal-' . substr(hash('sha256', FB_URL . ACCESS_TOKEN), 0, 24) . '.ics';
    $tmp  = sys_get_temp_dir();
    if ($tmp !== '' && @is_writable($tmp)) {
        return rtrim($tmp, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $name;
    }
    return __DIR__ . DIRECTORY_SEPARATOR . '.' . $name;
}

function isCalendar(string $body): bool
{
    // Strip UTF-8 BOM / leading whitespace before checking.
    $body = ltrim(preg_replace('/^\xEF\xBB\xBF/', '', $body) ?? $body);
    return str_starts_with($body, 'BEGIN:VCALENDAR') && str_contains($body, 'END:VCALENDAR');
}

function fetchFeed(): ?string
{
    $ch = curl_init(FB_URL);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_CONNECTTIMEOUT => FETCH_TIMEOUT,
        CURLOPT_TIMEOUT        => FETCH_TIMEOUT,
        CURLOPT_ENCODING       => '',            // accept gzip/deflate
        CURLOPT_USERAGENT      => USER_AGENT,
        // Facebook rejects (HTTP 400) requests without browser navigation headers.
        CURLOPT_HTTPHEADER     => [
            'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
            'Accept-Language: en-US,en;q=0.9',
            'Sec-GPC: 1',
            'Upgrade-Insecure-Requests: 1',
            'Sec-Fetch-Dest: document',
            'Sec-Fetch-Mode: navigate',
            'Sec-Fetch-Site: none',
            'Sec-Fetch-User: ?1',
            'Priority: u=0, i',
        ],
    ]);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    if (!is_string($body) || $code !== 200 || !isCalendar($body)) {
        error_log("fbcal: fetch failed (HTTP $code)");
        return null;
    }

    // Normalize line endings to CRLF as required by RFC 5545.
    return preg_replace("/\r?\n/", "\r\n", $body) ?? $body;
}

// ---------------------------------------------------------------------------
// Request handling
// ---------------------------------------------------------------------------

if (FB_URL === '' || ACCESS_TOKEN === '') {
    fail(500, 'Configure FB_URL and ACCESS_TOKEN first (see .env.example).');
}

$token = (string) ($_GET['t'] ?? '');
if (!hash_equals(ACCESS_TOKEN, $token)) {
    fail(403, 'Forbidden');
}

$cache    = cacheFile();
$cacheAge = is_file($cache) ? time() - (int) filemtime($cache) : PHP_INT_MAX;
$ics      = null;

if ($cacheAge < CACHE_TTL) {
    $ics = @file_get_contents($cache) ?: null;
}

if ($ics === null) {
    $ics = fetchFeed();
    if ($ics !== null) {
        @file_put_contents($cache, $ics, LOCK_EX);
    } elseif (is_file($cache)) {
        // Facebook failed - serve the last good copy rather than nothing.
        $ics = @file_get_contents($cache) ?: null;
    }
}

if ($ics === null) {
    fail(502, 'Could not fetch the Facebook calendar.');
}

header('Content-Type: text/calendar; charset=utf-8');
header('Content-Disposition: inline; filename="facebook-events.ics"');
header('Cache-Control: private, max-age=' . CACHE_TTL);
header('X-Robots-Tag: noindex');
header('Content-Length: ' . strlen($ics));

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
    echo $ics;
}
