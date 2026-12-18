<?php
declare(strict_types=1);
require_once __DIR__.'/validation.php';
if (PHP_VERSION_ID < 80200) { http_response_code(500); exit('PHP 8.2 oder neuer wird benötigt.'); }
$configFile = __DIR__.'/config.php';
if (!is_file($configFile)) { header('Location: setup.php'); exit; }
$config = require $configFile;
require_once __DIR__.'/translations.php';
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

const SCHEMA_VERSION = 3;

function schemaIsCurrent(): bool {
    global $config;
    return (int) ($config['schema_version'] ?? 1) >= SCHEMA_VERSION;
}

/**
 * DDL to bring an older install up to date. $columns: the workshop table's columns;
 * $slotStartNullable: whether bookings.slot_start already allows NULL (lottery entries not drawn yet).
 */
function schemaMigrations(array $columns, bool $slotStartNullable = true): array {
    $m = [];
    if (!in_array('claim', $columns, true)) $m[] = "ALTER TABLE workshop ADD COLUMN claim VARCHAR(120) NOT NULL DEFAULT 'Just Vinyl.' AFTER title";
    if (!in_array('venue_site_url', $columns, true)) $m[] = "ALTER TABLE workshop ADD COLUMN venue_site_url VARCHAR(500) NOT NULL DEFAULT '' AFTER venue_url";
    if (!in_array('booking_mode', $columns, true)) $m[] = "ALTER TABLE workshop ADD COLUMN booking_mode VARCHAR(10) NOT NULL DEFAULT 'slots' AFTER break_minutes";
    if (!$slotStartNullable) $m[] = 'ALTER TABLE bookings MODIFY slot_start DATETIME NULL';
    return $m;
}

function migrateSchema(PDO $p): void {
    $columns = array_column($p->query('SHOW COLUMNS FROM workshop')->fetchAll(PDO::FETCH_ASSOC), 'Field');
    $slotStart = $p->query("SHOW COLUMNS FROM bookings LIKE 'slot_start'")->fetch(PDO::FETCH_ASSOC);
    foreach (schemaMigrations($columns, ($slotStart['Null'] ?? 'YES') === 'YES') as $sql) {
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
        exit(tr('Ungültige Sitzung. Bitte lade die Seite neu.'));
    }
}

function redirectTo(string $p): never {
    header('Location: '.$p, true, 303);
    exit;
}

/** $m is shown as-is: pass it through tr(). $extra adds optional keys to the message, e.g. 'calendar' => booked slot for a calendar link. */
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
    return $r + ['claim' => 'Just Vinyl.', 'venue_site_url' => '', 'booking_mode' => 'slots'];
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
    $m = [1 => tr('Januar'), 2 => tr('Februar'), 3 => tr('März'), 4 => tr('April'), 5 => tr('Mai'), 6 => tr('Juni'), 7 => tr('Juli'), 8 => tr('August'), 9 => tr('September'), 10 => tr('Oktober'), 11 => tr('November'), 12 => tr('Dezember')];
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

function slotEnd(string $slot, array $event): DateTimeImmutable {
    return (new DateTimeImmutable($slot, appTimezone()))->modify('+'.(int) $event['duration_minutes'].' minutes');
}

function eventEnd(array $event): DateTimeImmutable {
    $slots = slotStarts($event);
    return slotEnd(end($slots), $event);
}

function isPastPurgeDate(array $event): bool {
    return currentTime() >= eventEnd($event)->modify('+7 days');
}

/** The workshop is running from the start of the first slot until the last slot ends. */
function workshopRunning(array $event, DateTimeImmutable $now): bool {
    $slots = slotStarts($event);
    if (!$slots) return false;
    return $now >= new DateTimeImmutable($slots[0], appTimezone()) && $now < eventEnd($event);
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
    $slots = [];
    foreach (slotStarts($event) as $start) {
        $slots[] = ['start' => new DateTimeImmutable($start, $tz), 'end' => slotEnd($start, $event)->setTimezone($tz), 'dj' => $djBySlot[$start] ?? null];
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

// ---- Lottery mode ("Lostopf") ----

/** Booking modes; the admin can only switch while there are no bookings or applications. */
const BOOKING_MODES = ['slots' => 'Slot wählen (Standard)', 'lottery' => 'Lostopf – zufällige Reihenfolge'];

function isLottery(array $event): bool {
    return ($event['booking_mode'] ?? 'slots') === 'lottery';
}

/**
 * The slot whose DJ is drawn at $now, or null. Each slot is drawn while the previous one runs,
 * so "next" is always known one set ahead; the first slot is drawn one slot length plus break
 * before the workshop starts.
 */
function lotteryDrawSlot(array $event, DateTimeImmutable $now): ?string {
    $tz = appTimezone();
    $cycle = (int) $event['duration_minutes'] + (int) $event['break_minutes'];
    $drawFrom = null;
    foreach (slotStarts($event) as $slot) {
        $start = new DateTimeImmutable($slot, $tz);
        $drawFrom ??= $start->modify('-'.$cycle.' minutes');
        if ($now >= $drawFrom && $now < $start) return $slot;
        $drawFrom = $start;
    }
    return null;
}

/**
 * Until when a slot can still get a DJ from the pool: before it starts as usual, and while running only
 * during its first half (catch-up). Later, a latecomer would get a turn that is practically over.
 */
function lotteryCatchUpEnd(string $slot, array $event): DateTimeImmutable {
    $halfSeconds = intdiv((int) $event['duration_minutes'] * 60, 2);
    return (new DateTimeImmutable($slot, appTimezone()))->modify('+'.$halfSeconds.' seconds');
}

/**
 * Slots due for a draw at $now: a running slot without a DJ in its first half (catch-up, e.g. when no
 * page was loaded during its draw window) and the slot whose regular draw window is open.
 */
function lotteryDueSlots(array $event, DateTimeImmutable $now): array {
    $tz = appTimezone();
    $due = [];
    foreach (slotStarts($event) as $slot) {
        $start = new DateTimeImmutable($slot, $tz);
        if ($start <= $now && $now < lotteryCatchUpEnd($slot, $event)) $due[] = $slot;
    }
    $next = lotteryDrawSlot($event, $now);
    if ($next !== null) $due[] = $next;
    return $due;
}

/** Slots that can still get a DJ from the pool: nobody drawn for them and before their catch-up end. */
function lotteryOpenSlots(array $event, array $drawnSlots, DateTimeImmutable $now): int {
    $open = 0;
    foreach (slotStarts($event) as $slot) {
        if (!in_array($slot, $drawnSlots, true) && $now < lotteryCatchUpEnd($slot, $event)) $open++;
    }
    return $open;
}

/** Chance in percent for one DJ in a pool of $poolSize to get one of $openSlots; null without a pool. */
function lotteryChance(int $openSlots, int $poolSize): ?int {
    if ($poolSize < 1) return null;
    return (int) min(100, round(100 * $openSlots / $poolSize));
}

/** 'pool' (not drawn yet), 'next' (drawn, slot not started), 'playing' or 'played'. */
function lotteryStatus(?string $slotStart, array $event, DateTimeImmutable $now): string {
    if ($slotStart === null) return 'pool';
    if ($now < new DateTimeImmutable($slotStart, appTimezone())) return 'next';
    return $now < slotEnd($slotStart, $event) ? 'playing' : 'played';
}

/** Picks one id at random; $random is injectable for tests and defaults to the CSPRNG random_int(). */
function lotteryPick(array $ids, ?callable $random = null): ?int {
    if (!$ids) return null;
    $ids = array_values($ids);
    return (int) $ids[($random ?? 'random_int')(0, count($ids) - 1)];
}

/**
 * Draws DJs for the slots that are due (see lotteryDueSlots): the running slot first if it has nobody,
 * then the next one. Runs on ordinary page requests (the live view polls every 15 s), so no cron job is
 * needed. The workshop row lock keeps simultaneous requests from drawing twice.
 */
function runLotteryDraw(array $event, ?DateTimeImmutable $now = null, ?array $onlySlots = null): void {
    if (!isLottery($event)) return;
    $due = lotteryDueSlots($event, $now ?? currentTime());
    if ($onlySlots !== null) $due = array_values(array_intersect($due, $onlySlots));
    if (!$due) return;
    $p = db();
    // Cheap pre-check without a lock (this runs on every poll): nothing to do while the due slots are taken or the pool is empty.
    $slotStarts = $p->query('SELECT slot_start FROM bookings')->fetchAll(PDO::FETCH_COLUMN);
    $empty = array_values(array_diff($due, $slotStarts));
    if (!$empty || !in_array(null, $slotStarts, true)) return;
    $taken = $p->prepare('SELECT COUNT(*) FROM bookings WHERE slot_start=?');
    $p->beginTransaction();
    try {
        $p->query('SELECT id FROM workshop WHERE id=1 FOR UPDATE')->fetch();
        $draw = $p->prepare('UPDATE bookings SET slot_start=? WHERE id=? AND slot_start IS NULL');
        foreach ($empty as $slot) {
            $taken->execute([$slot]);
            if ((int) $taken->fetchColumn() > 0) continue;
            $id = lotteryPick($p->query('SELECT id FROM bookings WHERE slot_start IS NULL')->fetchAll(PDO::FETCH_COLUMN));
            if ($id === null) break;
            $draw->execute([$slot, $id]);
        }
        $p->commit();
    } catch (Throwable $e) {
        if ($p->inTransaction()) $p->rollBack();
        throw $e;
    }
}

/**
 * The automatic draw on ordinary page requests must never break the page (above all the live view at
 * the decks): a failed draw, e.g. a lock wait timeout, is logged and retried on the next request.
 */
function tryLotteryDraw(array $event, ?DateTimeImmutable $now = null): void {
    try {
        runLotteryDraw($event, $now);
    } catch (Throwable $e) {
        error_log('Lostopf: Ziehung fehlgeschlagen, wird beim nächsten Aufruf wiederholt: '.$e->getMessage());
    }
}

/**
 * Workshop row for a page request, after the automatic Lostopf draw. Pages use this instead of workshop()
 * so none of them shows the state from before a due draw. (Not inside workshop() itself: that is also
 * called inside the admin's own transactions.)
 */
function pageWorkshop(?DateTimeImmutable $now = null): array {
    $event = workshop();
    if (schemaIsCurrent()) tryLotteryDraw($event, $now);
    return $event;
}

/** All bookings as dj_name/slot_start rows, sorted by name; slot_start is null for Lostopf entries not drawn yet. */
function bookingRows(): array {
    return db()->query('SELECT dj_name,slot_start FROM bookings ORDER BY dj_name')->fetchAll();
}

/** Slot => DJ name for the bookings that have a slot (booked, or drawn from the Lostopf). */
function djBySlot(array $bookingRows): array {
    return array_column(array_filter($bookingRows, fn (array $b) => $b['slot_start'] !== null), 'dj_name', 'slot_start');
}

/** Names still in the Lostopf, i.e. not drawn yet. */
function lotteryPoolNames(array $bookingRows): array {
    return array_values(array_column(array_filter($bookingRows, fn (array $b) => $b['slot_start'] === null), 'dj_name'));
}

/** Lostopf: once a DJ has been drawn, the schedule (date, times, slots) is fixed. */
function lotteryScheduleFixed(array $event, array $bookingRows): bool {
    return isLottery($event) && djBySlot($bookingRows) !== [];
}

/**
 * Whether the participant may still change their booking themselves: a Lostopf entry can be withdrawn
 * until it is drawn; a booked slot can be moved or cancelled until it starts.
 */
function bookingChangeable(array $event, array $booking, ?DateTimeImmutable $now = null): bool {
    if (isLottery($event)) return $booking['slot_start'] === null;
    return $booking['slot_start'] !== null && ($now ?? currentTime()) < new DateTimeImmutable($booking['slot_start'], appTimezone());
}

/** Pool size, open slots and chance for the public page, the manage page and the admin panel. */
function lotterySummary(array $event, array $bookingRows, DateTimeImmutable $now): array {
    $drawn = array_keys(djBySlot($bookingRows));
    $pool = count($bookingRows) - count($drawn);
    $open = lotteryOpenSlots($event, $drawn, $now);
    return ['pool' => $pool, 'open' => $open, 'drawn' => count($drawn), 'chance' => lotteryChance($open, $pool), 'accepting' => $open > 0];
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
    $end = slotEnd($slot, $event);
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

    $subject = mailSubject($test ? tr('DJ Workshop - Testmail') : tr('Deine DJ-Workshop-Buchung'));
    if ($test) {
        $body = tr('Dies ist eine Testmail. Der E-Mail-Versand ist erreichbar.') . "\r\n\r\n" . $fromName;
    } else {
        $details = '';
        $intro = tr('Dein Platz ist reserviert.');
        if ($bookingInfo && !empty($bookingInfo['lottery'])) {
            $intro = tr('Du bist im Lostopf.');
            $details = tr('Workshop: %s', (string) ($bookingInfo['title'] ?? 'DJ Workshop')) . "\r\n";
            $details .= tr('Datum: %s', displayDate((string) $bookingInfo['date'])) . "\r\n";
            $details .= tr('Die Reihenfolge wird am Workshoptag zufällig gezogen. Über deinen Link siehst du, ob du als Nächstes dran bist.') . "\r\n\r\n";
        } elseif ($bookingInfo && isset($bookingInfo['slot'])) {
            $details = tr('Workshop: %s', (string) ($bookingInfo['title'] ?? 'DJ Workshop')) . "\r\n";
            $details .= tr('Datum: %s', displayDate(substr((string) $bookingInfo['slot'], 0, 10))) . "\r\n";
            $details .= tr('Slot: %s Uhr', formatSlot((string) $bookingInfo['slot'])) . "\r\n\r\n";
        }
        $body = tr('Hallo,') . "\r\n\r\n" . $intro . "\r\n" . $details;
        $body .= tr('Über diesen persönlichen Link kannst du deine Buchung ändern oder absagen:') . "\r\n\r\n";
        $body .= $url . "\r\n\r\n" . tr('Der Link ist bis sieben Tage nach Ende des Workshops gültig. Bitte behandle ihn wie einen Schlüssel.') . "\r\n\r\n" . $fromName;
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
