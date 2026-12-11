<?php
declare(strict_types=1);
require_once __DIR__.'/validation.php';
if (PHP_VERSION_ID < 80200) { http_response_code(500); exit('PHP 8.2 oder neuer wird benoetigt.'); }
$configFile = __DIR__.'/config.php';
if (!is_file($configFile)) { header('Location: setup.php'); exit; }
$config = require $configFile;
date_default_timezone_set(validTimezone((string) ($config['timezone'] ?? '')) ? (string) $config['timezone'] : DEFAULT_TIMEZONE);
session_name('djws_'.substr(hash('sha256', (string) $config['app_key']), 0, 12));
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
    'httponly' => true,
    'samesite' => 'Lax',
]);
if (!defined('DJWS_NO_SESSION') && session_status() !== PHP_SESSION_ACTIVE) session_start();
header('Cache-Control: no-store, private');
if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') header('Strict-Transport-Security: max-age=31536000');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
header("Content-Security-Policy: default-src 'self'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'; img-src 'self' data:; style-src 'self'; script-src 'self'; object-src 'none'");

// ---- Basics: escaping, database, schema ----

function h(string $v): string {
    return htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function db(): PDO {
    static $p = null;
    global $config;
    if ($p instanceof PDO) return $p;
    $dsn = 'mysql:host='.$config['db_host'].';dbname='.$config['db_name'].';charset=utf8mb4';
    $p = new PDO($dsn, $config['db_user'], $config['db_pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_TIMEOUT => 5,
    ]);
    return $p;
}

const SCHEMA_VERSION = 2;

function schemaIsCurrent(): bool {
    global $config;
    return (int) ($config['schema_version'] ?? 1) >= SCHEMA_VERSION;
}

function schemaMigrations(array $columns): array {
    $m = [];
    if (!in_array('claim', $columns, true)) $m[] = "ALTER TABLE workshop ADD COLUMN claim VARCHAR(120) NOT NULL DEFAULT 'Just Vinyl.' AFTER title";
    if (!in_array('venue_site_url', $columns, true)) $m[] = "ALTER TABLE workshop ADD COLUMN venue_site_url VARCHAR(500) NOT NULL DEFAULT '' AFTER venue_url";
    return $m;
}

function migrateSchema(PDO $p): void {
    $columns = array_column($p->query('SHOW COLUMNS FROM workshop')->fetchAll(PDO::FETCH_ASSOC), 'Field');
    foreach (schemaMigrations($columns) as $sql) {
        try {
            $p->exec($sql);
        } catch (PDOException $e) {
            // 1060: duplicate column, i.e. another request already added it.
            if (($e->errorInfo[1] ?? null) !== 1060) throw $e;
        }
    }
}

// ---- Sessions: CSRF, redirects, flash messages ----

function csrfToken(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return (string) $_SESSION['csrf'];
}

function csrfField(): string {
    return '<input type="hidden" name="csrf" value="'.h(csrfToken()).'">';
}

function requireCsrf(): void {
    $s = (string) ($_POST['csrf'] ?? '');
    if ($s === '' || !hash_equals(csrfToken(), $s)) {
        http_response_code(400);
        exit('Ungültige Sitzung. Bitte lade die Seite neu.');
    }
}

function redirectTo(string $p): never {
    header('Location: '.$p, true, 303);
    exit;
}

/** $extra adds optional keys to the message, e.g. 'calendar' => booked slot for a calendar link. */
function flash(string $k, string $m, array $extra = []): void {
    $_SESSION['flash'] = ['kind' => $k, 'message' => $m] + $extra;
}

function takeFlash(): ?array {
    $v = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return is_array($v) ? $v : null;
}

// ---- Workshop, slots and time ----

function workshop(): array {
    $r = db()->query('SELECT * FROM workshop WHERE id=1')->fetch();
    if (!$r) throw new RuntimeException('Workshop-Einstellungen fehlen.');
    return withWorkshopDefaults($r);
}

function withWorkshopDefaults(array $r): array {
    return $r + ['claim' => 'Just Vinyl.', 'venue_site_url' => ''];
}

function slotStarts(?array $e = null): array {
    $e ??= workshop();
    $z = appTimezone();
    $s = new DateTimeImmutable($e['workshop_date'].' '.$e['start_time'], $z);
    $n = (int) $e['duration_minutes'] + (int) $e['break_minutes'];
    $a = [];
    for ($i = 0; $i < (int) $e['slot_count']; $i++) $a[] = $s->modify('+'.($i * $n).' minutes')->format('Y-m-d H:i:s');
    return $a;
}

function formatSlot(string $v, string $f = 'H:i'): string {
    return (new DateTimeImmutable($v, appTimezone()))->format($f);
}

function displayDate(string $v): string {
    $m = [1 => 'Januar', 2 => 'Februar', 3 => 'März', 4 => 'April', 5 => 'Mai', 6 => 'Juni', 7 => 'Juli', 8 => 'August', 9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Dezember'];
    $d = new DateTimeImmutable($v.' 12:00:00', appTimezone());
    return $d->format('d.').' '.$m[(int) $d->format('n')].' '.$d->format('Y');
}

// ---- Bookings: DJ names and management tokens ----

function djNameNorm(string $v): string {
    return function_exists('mb_strtolower') ? mb_strtolower(trim($v), 'UTF-8') : strtolower(trim($v));
}

function validDjName(string $v): bool {
    return preg_match('/^[\p{L}\p{N} _.-]{2,32}$/u', $v) === 1;
}

function randomToken(): string {
    return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
}

function tokenHash(string $v): string {
    return hash('sha256', $v);
}

function tokenFromHash(string $v): ?array {
    $s = db()->prepare('SELECT * FROM bookings WHERE manage_hash=? LIMIT 1');
    $s->execute([$v]);
    $r = $s->fetch();
    return $r ?: null;
}

function appTimezone(): DateTimeZone {
    return new DateTimeZone(date_default_timezone_get());
}

function currentTime(): DateTimeImmutable {
    return new DateTimeImmutable('now', appTimezone());
}

function adminStatsStartDate(?DateTimeImmutable $now = null): string {
    return ($now ?? currentTime())->setTime(0, 0)->modify('-29 days')->format('Y-m-d');
}

function eventEnd(array $event): DateTimeImmutable {
    $slots = slotStarts($event);
    return (new DateTimeImmutable(end($slots), appTimezone()))->modify('+'.(int) $event['duration_minutes'].' minutes');
}

function isPastPurgeDate(array $event): bool {
    return currentTime() >= eventEnd($event)->modify('+7 days');
}

/** Signup stays open while at least one slot has not started yet, also during the workshop. */
function signupOpen(array $event, ?DateTimeImmutable $now = null): bool {
    $now ??= currentTime();
    foreach (slotStarts($event) as $slot) {
        if (new DateTimeImmutable($slot, appTimezone()) > $now) return true;
    }
    return false;
}

// ---- Live view ----

/** Selectable live visuals; keys match SCENES in assets/live-visuals.mjs. */
const LIVE_VISUAL_STYLES = ['nebula' => 'Nebel', 'waves' => 'Wellen', 'particles' => 'Partikel', 'grooves' => 'Rillen', 'bars' => 'Spektrum', 'orbits' => 'Orbits', 'grid' => 'Raster', 'aurora' => 'Polarlicht', 'lissajous' => 'Lissajous', 'pulse' => 'Puls'];

/** Live view background visuals (admin setting in config.php). Mic gain in percent, 10-400. */
function liveVisualSettings(array $config): array {
    $v = (array) ($config['live_visuals'] ?? []);
    $style = (string) ($v['style'] ?? '');
    return [
        'enabled' => (bool) ($v['enabled'] ?? true),
        'style' => isset(LIVE_VISUAL_STYLES[$style]) ? $style : 'nebula',
        'rotate' => (bool) ($v['rotate'] ?? false),
        'mic' => (bool) ($v['mic'] ?? true),
        'mic_gain' => max(10, min(400, (int) ($v['mic_gain'] ?? 100))),
    ];
}

/** Public pages show DJ names until the bookings are purged, seven days after the workshop. */
function djNamesVisible(array $event): bool {
    return !isPastPurgeDate($event);
}

function publicDjNames(array $event, array $bookingRows): array {
    if (!djNamesVisible($event)) return [];
    return array_values(array_unique(array_column($bookingRows, 'dj_name')));
}

/**
 * Live board for the projector view: which slot is running now and what comes next, based on $now.
 * After the workshop, 'later' holds the booked line-up of the day.
 */
function slotBoard(array $event, array $djBySlot, DateTimeImmutable $now, int $laterLimit = 3): array {
    $tz = appTimezone();
    $now = $now->setTimezone($tz);
    $duration = (int) $event['duration_minutes'];
    $slots = [];
    foreach (slotStarts($event) as $start) {
        $startAt = new DateTimeImmutable($start, $tz);
        $slots[] = ['start' => $startAt, 'end' => $startAt->modify('+' . $duration . ' minutes'), 'dj' => $djBySlot[$start] ?? null];
    }
    $board = ['state' => 'after', 'current' => null, 'next' => null, 'later' => [], 'countdown_to' => null];
    if (!$slots) return $board;
    if ($now >= end($slots)['end']) {
        $board['later'] = array_values(array_filter($slots, fn (array $slot) => $slot['dj'] !== null));
        return $board;
    }
    $nextIndex = null;
    foreach ($slots as $i => $slot) {
        if ($slot['start'] <= $now && $now < $slot['end']) $board['current'] = $slot;
        if ($nextIndex === null && $slot['start'] > $now) $nextIndex = $i;
    }
    if ($nextIndex !== null) {
        $board['next'] = $slots[$nextIndex];
        $board['later'] = array_slice($slots, $nextIndex + 1, $laterLimit);
    }
    if ($board['current']) {
        $board['state'] = 'running';
        $board['countdown_to'] = $board['current']['end'];
    } else {
        $board['state'] = $now < $slots[0]['start'] ? 'before' : 'break';
        $board['countdown_to'] = $board['next']['start'];
    }
    return $board;
}
function formatRemaining(int $seconds): string {
    $seconds = max(0, $seconds);
    $h = intdiv($seconds, 3600);
    $m = intdiv($seconds % 3600, 60);
    $s = $seconds % 60;
    return $h > 0 ? sprintf('%d:%02d:%02d', $h, $m, $s) : sprintf('%02d:%02d', $m, $s);
}

// ---- Calendar file for a booked slot ----

/** Escapes a TEXT value for iCalendar (RFC 5545, 3.3.11). */
function icsText(string $v): string {
    return str_replace(["\\", ';', ',', "\r\n", "\n", "\r"], ["\\\\", '\;', '\,', '\n', '\n', '\n'], $v);
}

/** Folds a content line to at most 75 octets without splitting a UTF-8 character. */
function icsFold(string $line): string {
    $out = '';
    $len = 0;
    foreach (preg_split('//u', $line, -1, PREG_SPLIT_NO_EMPTY) as $char) {
        if ($len + strlen($char) > 75) {
            $out .= "\r\n ";
            $len = 1;
        }
        $out .= $char;
        $len += strlen($char);
    }
    return $out;
}

/**
 * Calendar entry for one slot. It holds only public workshop data (no DJ name, no
 * management link), so it may be served to anyone who knows the slot time.
 */
function slotCalendar(array $event, string $slot, string $url, DateTimeImmutable $stamp): string {
    $utc = new DateTimeZone('UTC');
    $start = new DateTimeImmutable($slot, appTimezone());
    $end = $start->modify('+'.(int) $event['duration_minutes'].' minutes');
    $host = (string) (parse_url($url, PHP_URL_HOST) ?: 'dj-workshop');
    $title = (string) $event['title'];
    $venue = (string) ($event['venue'] ?? '');
    $description = 'Dein DJ-Slot: '.$title.'. Bring ein paar Platten mit.'."\n".$url;
    $lines = [
        'BEGIN:VCALENDAR',
        'VERSION:2.0',
        'PRODID:-//DJ Workshop//Slot//DE',
        'CALSCALE:GREGORIAN',
        'METHOD:PUBLISH',
        'BEGIN:VEVENT',
        'UID:slot-'.substr(hash('sha256', $url.'|'.$slot), 0, 24).'@'.$host,
        'DTSTAMP:'.$stamp->setTimezone($utc)->format('Ymd\THis\Z'),
        'DTSTART:'.$start->setTimezone($utc)->format('Ymd\THis\Z'),
        'DTEND:'.$end->setTimezone($utc)->format('Ymd\THis\Z'),
        'SUMMARY:'.icsText('DJ-Slot · '.$title),
    ];
    if ($venue !== '') $lines[] = 'LOCATION:'.icsText($venue);
    array_push($lines,
        'DESCRIPTION:'.icsText($description),
        'URL:'.$url,
        'BEGIN:VALARM',
        'ACTION:DISPLAY',
        'TRIGGER:-PT2H',
        'DESCRIPTION:'.icsText('In zwei Stunden beginnt dein DJ-Slot: '.$title),
        'END:VALARM',
        'END:VEVENT',
        'END:VCALENDAR',
    );
    return implode("\r\n", array_map('icsFold', $lines))."\r\n";
}

function calendarUrl(string $slot): string {
    return 'calendar.php?slot='.rawurlencode($slot);
}

// ---- Admin access: statistics and login rate limit ----

function recordAdminAccess(bool $ok): void {
    $s = db()->prepare('INSERT INTO admin_access_stats(access_day,success_count,failure_count) VALUES(?,?,?) ON DUPLICATE KEY UPDATE success_count=success_count+VALUES(success_count),failure_count=failure_count+VALUES(failure_count)');
    $s->execute([currentTime()->format('Y-m-d'), $ok ? 1 : 0, $ok ? 0 : 1]);
}

/** Keyed hash of the client IP: the raw address is never stored. */
function clientIpHash(): string {
    global $config;
    return hash_hmac('sha256', (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown'), (string) $config['app_key']);
}

function mayAttemptAdminLogin(): bool {
    $s = db()->prepare('SELECT COUNT(*) FROM admin_rate_limits WHERE ip_hash=? AND attempted_at>=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 15 MINUTE)');
    $s->execute([clientIpHash()]);
    return (int) $s->fetchColumn() < 5;
}

function recordFailedAdminAttempt(): void {
    $p = db();
    $p->exec('DELETE FROM admin_rate_limits WHERE attempted_at<DATE_SUB(UTC_TIMESTAMP(),INTERVAL 24 HOUR)');
    $s = $p->prepare('INSERT INTO admin_rate_limits(ip_hash,attempted_at) VALUES(?,UTC_TIMESTAMP())');
    $s->execute([clientIpHash()]);
}

// ---- Mail ----

function mailSubject(string $v): string {
    return '=?UTF-8?B?'.base64_encode($v).'?=';
}

function sendBookingMail(string $to, string $url, bool $test = false, ?array $bookingInfo = null): bool {
    global $config;
    $mail = $config['mail'];
    $from = (string) ($mail['from_email'] ?? '');
    $fromName = (string) ($mail['from_name'] ?? 'DJ Workshop');
    if (!filter_var($to, FILTER_VALIDATE_EMAIL) || !filter_var($from, FILTER_VALIDATE_EMAIL)) return false;

    $subject = mailSubject($test ? 'DJ Workshop - Testmail' : 'Deine DJ-Workshop-Buchung');
    if ($test) {
        $body = "Dies ist eine Testmail. Der E-Mail-Versand ist erreichbar.\r\n\r\n" . $fromName;
    } else {
        $details = '';
        if ($bookingInfo && isset($bookingInfo['slot'])) {
            $details = "Workshop: " . (string) ($bookingInfo['title'] ?? 'DJ Workshop') . "\r\n";
            $details .= "Datum: " . displayDate(substr((string) $bookingInfo['slot'], 0, 10)) . "\r\n";
            $details .= "Slot: " . formatSlot((string) $bookingInfo['slot']) . " Uhr\r\n\r\n";
        }
        $body = "Hallo,\r\n\r\nDein Platz ist reserviert.\r\n" . $details;
        $body .= "Ueber diesen persoenlichen Link kannst du deine Buchung aendern oder absagen:\r\n\r\n";
        $body .= $url . "\r\n\r\nDer Link ist bis sieben Tage nach Ende des Workshops gueltig. Bitte behandle ihn wie einen Schluessel.\r\n\r\n" . $fromName;
    }

    if (($mail['method'] ?? 'smtp') === 'mail') {
        $encodedName = '=?UTF-8?B?' . base64_encode($fromName) . '?=';
        $headers = 'From: ' . $encodedName . ' <' . $from . ">\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit";
        return @mail($to, $subject, $body, $headers);
    }
    return sendSmtpMail($to, $from, $fromName, $subject, $body, $mail);
}

function smtpRead($s): string {
    $r = '';
    do {
        $l = fgets($s, 515);
        if ($l === false) throw new RuntimeException('SMTP-Verbindung beendet.');
        $r .= $l;
    } while (strlen($l) >= 4 && $l[3] === '-'); // "250-" marks a continuation line
    return $r;
}

function smtpExpect($s, array $codes): string {
    $r = smtpRead($s);
    if (!in_array((int) substr($r, 0, 3), $codes, true)) throw new RuntimeException('SMTP-Antwort unerwartet.');
    return $r;
}

function smtpCommand($s, string $c, array $codes): string {
    if (fwrite($s, $c."\r\n") === false) throw new RuntimeException('SMTP-Schreiben fehlgeschlagen.');
    return smtpExpect($s, $codes);
}

/** Minimal SMTP client: STARTTLS or implicit TLS with certificate checks, optional AUTH LOGIN, one plain-text message. */
function sendSmtpMail(string $to, string $from, string $name, string $subject, string $body, array $m): bool {
    $host = trim((string) ($m['smtp_host'] ?? ''));
    $port = (int) ($m['smtp_port'] ?? 587);
    $security = (string) ($m['smtp_security'] ?? 'tls');
    if (!validSmtpHost($host) || $port < 1 || $port > 65535) return false;
    $target = ($security === 'ssl' ? 'ssl://' : 'tcp://').$host.':'.$port;
    $s = @stream_socket_client($target, $errno, $errstr, 10, STREAM_CLIENT_CONNECT, stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host]]));
    if (!$s) return false;
    stream_set_timeout($s, 10);
    try {
        smtpExpect($s, [220]);
        $hello = preg_replace('/[^A-Za-z0-9.-]/', '', (string) gethostname());
        smtpCommand($s, 'EHLO '.$hello, [250]);
        if ($security === 'tls') {
            smtpCommand($s, 'STARTTLS', [220]);
            if (stream_socket_enable_crypto($s, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) !== true) throw new RuntimeException('TLS konnte nicht aktiviert werden.');
            smtpCommand($s, 'EHLO '.$hello, [250]);
        }
        $u = (string) ($m['smtp_user'] ?? '');
        if ($u !== '') {
            smtpCommand($s, 'AUTH LOGIN', [334]);
            smtpCommand($s, base64_encode($u), [334]);
            smtpCommand($s, base64_encode((string) ($m['smtp_pass'] ?? '')), [235]);
        }
        smtpCommand($s, 'MAIL FROM:<'.$from.'>', [250]);
        smtpCommand($s, 'RCPT TO:<'.$to.'>', [250, 251]);
        smtpCommand($s, 'DATA', [354]);
        $n = '=?UTF-8?B?'.base64_encode($name).'?=';
        $msg = 'From: '.$n.' <'.$from.">\r\nTo: <".$to.">\r\nSubject: ".$subject."\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n".quoted_printable_encode($body);
        // Dot-stuffing and normalised CRLF line endings, as DATA requires.
        $msg = preg_replace('/(?m)^\./', '..', str_replace(["\r\n", "\r"], "\n", $msg));
        $msg = str_replace("\n", "\r\n", $msg);
        if (fwrite($s, $msg."\r\n.\r\n") === false) throw new RuntimeException('SMTP-Nachricht nicht gesendet.');
        smtpExpect($s, [250]);
        smtpCommand($s, 'QUIT', [221]);
        fclose($s);
        return true;
    } catch (Throwable $e) {
        fclose($s);
        return false;
    }
}

// ---- URLs, admin session, retention ----

function appBaseUrl(): string {
    global $config;
    return rtrim((string) $config['base_url'], '/');
}

function manageUrl(string $t): string {
    return appBaseUrl().'/manage.php#manage='.rawurlencode($t);
}

function adminLoggedIn(): bool {
    return !empty($_SESSION['admin_ok']);
}

function requireAdmin(): void {
    if (!adminLoggedIn()) redirectTo('admin.php');
}

/** Daily cleanup: bookings seven days after the workshop, statistics after 30 days, rate-limit entries after 24 hours. */
function purgeOldData(bool $force = false): array {
    $p = db();
    $e = workshop();
    $count = 0;
    if ($force || isPastPurgeDate($e)) {
        $count = (int) $p->query('SELECT COUNT(*) FROM bookings')->fetchColumn();
        $p->exec('DELETE FROM bookings');
    }
    $s = $p->prepare('DELETE FROM admin_access_stats WHERE access_day<?');
    $s->execute([adminStatsStartDate()]);
    $p->exec('DELETE FROM admin_rate_limits WHERE attempted_at<DATE_SUB(UTC_TIMESTAMP(),INTERVAL 24 HOUR)');
    return ['bookings' => $count];
}
