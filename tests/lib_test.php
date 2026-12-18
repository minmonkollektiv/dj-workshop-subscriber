<?php
declare(strict_types=1);

function check(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

$testDir = sys_get_temp_dir() . '/dj-workshop-tests-' . bin2hex(random_bytes(6));
mkdir($testDir, 0700, true);
copy(__DIR__ . '/../lib.php', $testDir . '/lib.php');
copy(__DIR__ . '/../validation.php', $testDir . '/validation.php');
copy(__DIR__ . '/../translations.php', $testDir . '/translations.php');
mkdir($testDir . '/translations', 0700, true);
copy(__DIR__ . '/../translations/de.php', $testDir . '/translations/de.php');
file_put_contents($testDir . '/config.php', '<?php return ' . var_export([
    'app_key' => str_repeat('k', 32),
    'timezone' => 'Europe/Berlin',
    'locale' => 'de',
    'base_url' => 'https://workshop.example.test/events/dj',
    // No database is reachable in tests: db() fails, which the draw wrapper test relies on.
    'db_host' => '127.0.0.1', 'db_name' => 'djws_test_unreachable', 'db_user' => 'nobody', 'db_pass' => '',
    'mail' => [],
], true) . ';');
require $testDir . '/lib.php';

$event = [
    'workshop_date' => '2027-01-03',
    'start_time' => '10:00:00',
    'slot_count' => 3,
    'duration_minutes' => 30,
    'break_minutes' => 10,
];
check(slotStarts($event) === [
    '2027-01-03 10:00:00',
    '2027-01-03 10:40:00',
    '2027-01-03 11:20:00',
], 'slots use the configured duration and break');
check(validSchedule('2027-01-03', '10:00', 3, 30, 10, new DateTimeImmutable('2026-12-10 09:00', new DateTimeZone('Europe/Berlin'))), 'valid future schedule is accepted');
check(!validSchedule('2026-12-10', '09:59', 1, 30, 0, new DateTimeImmutable('2026-12-10 10:00', new DateTimeZone('Europe/Berlin'))), 'past time on the current date is rejected');
check(validSchedule('2026-12-10', '10:01', 1, 30, 0, new DateTimeImmutable('2026-12-10 10:00', new DateTimeZone('Europe/Berlin'))), 'future time later today is accepted');
check(!validSchedule('2027-02-30', '10:00', 3, 30, 10), 'invalid calendar date is rejected');
check(!validSchedule('2027-01-03', '10:00', 100, 30, 10), 'schedule extending into the next day is rejected');
check(validDjName('side A-2'), 'ordinary DJ name is accepted');
check(validDjName('Björk'), 'Unicode DJ name is accepted');
check(!validDjName('x'), 'DJ name shorter than two characters is rejected');
check(!validDjName('<script>'), 'markup in DJ name is rejected');
check(tokenHash('secret-token') === hash('sha256', 'secret-token'), 'management token is hashed with SHA-256');
check(manageUrl('abc_DEF-123') === 'https://workshop.example.test/events/dj/manage.php#manage=abc_DEF-123', 'management URL points to the dedicated view and keeps token in the fragment');
check(displayDate('2027-01-03') === '03. Januar 2027', 'date uses the configured German display format');
check(tr('Zeitzone gespeichert: %s', 'Europe/Berlin') === 'Zeitzone gespeichert: Europe/Berlin', 'catalog phrases interpolate dynamic values');
check(th('Fortfahren?') === 'Fortfahren?', 'HTML catalog lookup returns the current German copy');
check(th('<script>') === '&lt;script&gt;', 'translated output stays escaped in HTML contexts');
check(thHtml('<b>%s</b>', '<a href="privacy.php">Link</a>') === '&lt;b&gt;<a href="privacy.php">Link</a>&lt;/b&gt;', 'thHtml escapes the phrase but inserts prepared markup unchanged');
check(thHtml('%s %%', '12') === '12 %', 'thHtml formats a literal percent sign once');
check(adminStatsStartDate(new DateTimeImmutable('2026-12-10 12:00', new DateTimeZone('Europe/Berlin'))) === '2026-11-11', 'admin statistics keep exactly the current day and 29 preceding calendar days');
check(validHttpUrl('https://maps.example.test/place'), 'HTTP(S) venue URL is accepted');
check(!validHttpUrl('javascript:alert(1)'), 'non-HTTP venue URL is rejected');
check(!validHttpUrl('https://user:pass@example.test/'), 'venue URL with embedded credentials is rejected');

// db() must stay a plain connection helper: no per-request schema inspection or DDL.
$dbFunction = new ReflectionFunction('db');
$dbSource = implode('', array_slice(file($dbFunction->getFileName()), $dbFunction->getStartLine() - 1, $dbFunction->getEndLine() - $dbFunction->getStartLine() + 1));
check(stripos($dbSource, 'ALTER') === false, 'db() does not run ALTER TABLE on every request');
check(stripos($dbSource, 'SHOW COLUMNS') === false, 'db() does not inspect columns on every request');

$currentColumns = ['id', 'title', 'claim', 'description', 'venue', 'venue_url', 'venue_site_url', 'workshop_date', 'booking_mode'];
check(schemaMigrations($currentColumns) === [], 'current schema needs no migration');
$legacyMigrations = schemaMigrations(['id', 'title', 'description', 'venue', 'venue_url', 'workshop_date', 'booking_mode']);
check(count($legacyMigrations) === 2, 'legacy schema gets both missing columns');
check(str_contains($legacyMigrations[0], 'ADD COLUMN claim') && str_contains($legacyMigrations[1], 'ADD COLUMN venue_site_url'), 'migrations add claim and venue_site_url');
check(count(schemaMigrations(['id', 'title', 'claim', 'venue_url', 'booking_mode'])) === 1, 'only missing columns are migrated');
check(schemaMigrations(array_diff($currentColumns, ['booking_mode'])) === ["ALTER TABLE workshop ADD COLUMN booking_mode VARCHAR(10) NOT NULL DEFAULT 'slots' AFTER break_minutes"], 'version 3 adds the booking mode with slots as default');
check(schemaMigrations($currentColumns, false) === ['ALTER TABLE bookings MODIFY slot_start DATETIME NULL'], 'version 3 lets lottery entries wait without a slot');
check(SCHEMA_VERSION === 3, 'schema version 3 adds the Lostopf columns');
$setupSource = (string) file_get_contents(__DIR__ . '/../setup.php');
check(str_contains($setupSource, 'slot_start DATETIME NULL') && str_contains($setupSource, "booking_mode VARCHAR(10) NOT NULL DEFAULT 'slots'"), 'fresh installs get the lottery-ready schema');

check(!schemaIsCurrent(), 'install without stored schema version is treated as outdated');
$GLOBALS['config']['schema_version'] = SCHEMA_VERSION;
check(schemaIsCurrent(), 'install with current schema version needs no upgrade');
check(str_contains($setupSource, "'schema_version'=>" . SCHEMA_VERSION . ','), 'setup records the current schema version');

$legacyWorkshop = withWorkshopDefaults(['title' => 'Old']);
check($legacyWorkshop['claim'] === 'Just Vinyl.' && $legacyWorkshop['venue_site_url'] === '', 'legacy workshop row gets defaults for new columns');
check(withWorkshopDefaults(['claim' => 'Mine', 'venue_site_url' => 'https://x.test'])['claim'] === 'Mine', 'stored workshop values win over defaults');

$bookingRows = [
    ['dj_name' => 'Side A', 'slot_start' => '2099-01-03 10:00:00'],
    ['dj_name' => 'Side B', 'slot_start' => '2099-01-03 10:40:00'],
];
$futureEvent = ['workshop_date' => '2099-01-03', 'start_time' => '10:00:00', 'slot_count' => 3, 'duration_minutes' => 30, 'break_minutes' => 10];
$pastEvent = ['workshop_date' => '2000-01-03'] + $futureEvent;
check(publicDjNames($futureEvent, $bookingRows) === ['Side A', 'Side B'], 'DJ names are listed before the purge date');
check(publicDjNames($pastEvent, $bookingRows) === [], 'DJ names are hidden once the event is past its purge date');

// Live board: slots 10:00-10:30, 10:40-11:10, 11:20-11:50, 12:00-12:30 on 2027-01-03.
$liveEvent = ['workshop_date' => '2027-01-03', 'start_time' => '10:00:00', 'slot_count' => 4, 'duration_minutes' => 30, 'break_minutes' => 10];
$liveDjs = ['2027-01-03 10:00:00' => 'Side A', '2027-01-03 10:40:00' => 'Side B', '2027-01-03 12:00:00' => 'Side D'];
$at = fn (string $time) => new DateTimeImmutable('2027-01-03 ' . $time, new DateTimeZone('Europe/Berlin'));

$board = slotBoard($liveEvent, $liveDjs, $at('09:00:00'));
check($board['state'] === 'before' && $board['current'] === null, 'board before the workshop has no current slot');
check($board['next']['dj'] === 'Side A' && $board['countdown_to'] == $at('10:00:00'), 'board before the workshop counts down to the first slot');
check(array_column($board['later'], 'dj') === ['Side B', null, 'Side D'], 'later slots follow the next one, open slots have no DJ');

$board = slotBoard($liveEvent, $liveDjs, $at('10:15:00'));
check($board['state'] === 'running' && $board['current']['dj'] === 'Side A', 'board shows the running slot');
check($board['next']['dj'] === 'Side B' && $board['countdown_to'] == $at('10:30:00'), 'running slot counts down to its end');

$board = slotBoard($liveEvent, $liveDjs, $at('10:40:00'));
check($board['current']['dj'] === 'Side B', 'slot is current from its exact start time');

$board = slotBoard($liveEvent, $liveDjs, $at('10:30:00'));
check($board['state'] === 'break' && $board['current'] === null, 'slot ends at its exact end time and the break begins');
check($board['next']['dj'] === 'Side B' && $board['countdown_to'] == $at('10:40:00'), 'break counts down to the next slot');

$board = slotBoard($liveEvent, $liveDjs, $at('11:30:00'));
check($board['current']['start'] == $at('11:20:00') && $board['current']['dj'] === null, 'unbooked running slot is shown as open');

$board = slotBoard($liveEvent, $liveDjs, $at('12:10:00'));
check($board['current']['dj'] === 'Side D' && $board['next'] === null && $board['later'] === [], 'last slot has no next slot');

$board = slotBoard($liveEvent, $liveDjs, $at('12:30:00'));
check($board['state'] === 'after' && $board['current'] === null && $board['next'] === null, 'board has no current or next slot once the workshop has ended');
check(array_column($board['later'], 'dj') === ['Side A', 'Side B', 'Side D'], 'after the workshop the board lists the booked line-up');
check(slotBoard($liveEvent, [], $at('12:30:00'))['later'] === [], 'without visible names the line-up is empty');

$board = slotBoard($liveEvent, $liveDjs, new DateTimeImmutable('2027-01-03 09:15:00', new DateTimeZone('UTC')));
check($board['current']['dj'] === 'Side A', 'server time in another timezone is converted to the workshop timezone');

check(djNamesVisible(['workshop_date' => '2099-01-03'] + $liveEvent) && !djNamesVisible(['workshop_date' => '2000-01-03'] + $liveEvent), 'DJ names stay visible until the purge date');
check(validTimezone('Europe/Berlin') && validTimezone('America/New_York') && !validTimezone('Mars/Olympus') && !validTimezone(''), 'only known timezone identifiers are accepted');
check(appTimezone()->getName() === 'Europe/Berlin', 'app timezone comes from the configuration');
$newYork = new DateTimeZone('America/New_York');
check(validSchedule('2026-12-10', '09:30', 1, 30, 0, new DateTimeImmutable('2026-12-10 09:00', $newYork)), 'schedule is checked in the timezone of the given time');
date_default_timezone_set('America/New_York'); // as lib.php does for a configured timezone
check(slotBoard($liveEvent, $liveDjs, new DateTimeImmutable('2027-01-03 10:15', $newYork))['current']['dj'] === 'Side A', 'slots follow the configured timezone');
check(slotBoard($liveEvent, $liveDjs, new DateTimeImmutable('2027-01-03 10:15', new DateTimeZone('Europe/Berlin')))['state'] === 'before', 'Berlin morning is before the New York workshop');
date_default_timezone_set('Europe/Berlin');
check(eventEnd($liveEvent) == $at('12:30:00'), 'event ends when the last slot ends');
check(isPastPurgeDate(['workshop_date' => '2000-01-03'] + $liveEvent) && !isPastPurgeDate(['workshop_date' => '2099-01-03'] + $liveEvent), 'purge date is seven days after the event end');
check(count(slotBoard($liveEvent, $liveDjs, $at('09:00:00'), 1)['later']) === 1, 'later list respects the limit');
check(formatRemaining(754) === '12:34' && formatRemaining(3723) === '1:02:03' && formatRemaining(-5) === '00:00', 'remaining time is formatted as MM:SS or H:MM:SS');

check(liveVisualSettings([]) === ['enabled' => true, 'style' => 'nebula', 'rotate' => false, 'mic' => true, 'mic_gain' => 100], 'live visuals default to on, Nebel without rotation, with microphone at 100 %');
check(liveVisualSettings(['live_visuals' => ['style' => 'grooves']])['style'] === 'grooves' && liveVisualSettings(['live_visuals' => ['style' => '<script>']])['style'] === 'nebula', 'only known visual styles are used');
check(array_keys(LIVE_VISUAL_STYLES) === ['nebula', 'waves', 'particles', 'grooves', 'bars', 'orbits', 'grid', 'aurora', 'lissajous', 'pulse'], 'visual styles match the scenes in live-visuals.mjs');
check(liveVisualSettings(['live_visuals' => ['enabled' => false, 'style' => 'waves', 'rotate' => true, 'mic' => false, 'mic_gain' => 250]]) === ['enabled' => false, 'style' => 'waves', 'rotate' => true, 'mic' => false, 'mic_gain' => 250], 'stored live visual settings are used');
check(liveVisualSettings(['live_visuals' => ['mic_gain' => 9999]])['mic_gain'] === 400 && liveVisualSettings(['live_visuals' => ['mic_gain' => 0]])['mic_gain'] === 10, 'mic gain is kept between 10 and 400 %');

// Admin settings lock while the workshop runs.
check(!workshopRunning($liveEvent, $at('09:59:59')), 'the workshop is not running before the first slot');
check(workshopRunning($liveEvent, $at('10:00:00')) && workshopRunning($liveEvent, $at('12:29:59')), 'the workshop runs from the first slot until the last slot ends');
check(!workshopRunning($liveEvent, $at('12:30:00')), 'the workshop is over when the last slot ends');

// Signup stays open during the workshop while later slots remain.
check(signupOpen($liveEvent, $at('09:00:00')), 'signup is open before the workshop');
check(signupOpen($liveEvent, $at('10:15:00')), 'signup stays open after the first slot started while later slots remain');
check(signupOpen($liveEvent, $at('11:59:00')), 'signup is open until the last slot starts');
check(!signupOpen($liveEvent, $at('12:00:00')), 'signup closes when the last slot starts');
check(!signupOpen($liveEvent, $at('12:45:00')), 'signup is closed after the workshop');

// Lottery mode ("Lostopf"). Slots of $liveEvent: 10:00, 10:40, 11:20, 12:00 (30 min + 10 min break).
check(!isLottery(withWorkshopDefaults([])) && isLottery(['booking_mode' => 'lottery']), 'booking mode defaults to picking a slot');
check(array_keys(BOOKING_MODES) === ['slots', 'lottery'], 'two booking modes, slots first');
check(lotteryDrawSlot($liveEvent, $at('09:19:00')) === null, 'nothing is drawn earlier than one cycle before the start');
check(lotteryDrawSlot($liveEvent, $at('09:20:00')) === '2027-01-03 10:00:00', 'the first slot is drawn one slot length plus break before the start');
check(lotteryDrawSlot($liveEvent, $at('09:59:59')) === '2027-01-03 10:00:00', 'the first slot can be drawn until it starts');
check(lotteryDrawSlot($liveEvent, $at('10:00:00')) === '2027-01-03 10:40:00', 'when a slot starts, the next one is drawn');
check(lotteryDrawSlot($liveEvent, $at('11:59:00')) === '2027-01-03 12:00:00', 'the last slot is drawn while the one before runs');
check(lotteryDrawSlot($liveEvent, $at('12:00:00')) === null, 'nothing is drawn once the last slot started');
check(lotteryOpenSlots($liveEvent, ['2027-01-03 10:00:00'], $at('09:30:00')) === 3, 'drawn slots are not open any more');
check(lotteryOpenSlots($liveEvent, ['2027-01-03 10:00:00', '2027-01-03 10:40:00'], $at('10:05:00')) === 2, 'during the workshop only slots still to be drawn count');
check(lotteryOpenSlots($liveEvent, [], $at('11:30:00')) === 2, 'a running slot without a DJ is still open for the catch-up draw');
check(lotteryOpenSlots($liveEvent, [], $at('11:55:00')) === 1, 'a slot that is over is not open any more');
check(lotteryOpenSlots($liveEvent, [], $at('11:35:00')) === 1, 'a running slot is only open during its first half');
check(lotteryCatchUpEnd('2027-01-03 11:20:00', $liveEvent) == $at('11:35:00'), 'the catch-up ends halfway through the slot');
check(lotteryDueSlots($liveEvent, $at('09:30:00')) === ['2027-01-03 10:00:00'], 'before the start only the first slot is due');
check(lotteryDueSlots($liveEvent, $at('10:05:00')) === ['2027-01-03 10:00:00', '2027-01-03 10:40:00'], 'a running slot is due for catch-up before the next one');
check(lotteryDueSlots($liveEvent, $at('10:35:00')) === ['2027-01-03 10:40:00'], 'during a break only the next slot is due');
check(lotteryDueSlots($liveEvent, $at('10:14:59')) === ['2027-01-03 10:00:00', '2027-01-03 10:40:00'] && lotteryDueSlots($liveEvent, $at('10:15:00')) === ['2027-01-03 10:40:00'], 'a running slot is no longer caught up after its first half');
check(lotteryDueSlots($liveEvent, $at('12:10:00')) === ['2027-01-03 12:00:00'] && lotteryDueSlots($liveEvent, $at('12:20:00')) === [], 'nothing is due after the last catch-up');
$logFile = $testDir . '/error.log';
$previousLog = ini_set('error_log', $logFile);
$threw = false;
try { tryLotteryDraw(['booking_mode' => 'lottery'] + $liveEvent, $at('09:30:00')); } catch (Throwable $e) { $threw = true; }
ini_set('error_log', (string) $previousLog);
check(!$threw && str_contains((string) @file_get_contents($logFile), 'Lostopf: Ziehung fehlgeschlagen'), 'a failed draw is logged instead of breaking the page');
check(lotteryChance(8, 12) === 67 && lotteryChance(3, 12) === 25, 'chance is open slots divided by the pool, rounded');
check(lotteryChance(8, 4) === 100 && lotteryChance(0, 5) === 0, 'chance is capped at 100 % and reaches 0 % when all slots are drawn');
check(lotteryChance(3, 0) === null, 'no chance without a pool');
check(lotteryStatus(null, $liveEvent, $at('10:30:00')) === 'pool', 'entries without a slot are in the pool');
check(lotteryStatus('2027-01-03 10:40:00', $liveEvent, $at('10:30:00')) === 'next', 'a drawn DJ is next until the slot starts');
check(lotteryStatus('2027-01-03 10:40:00', $liveEvent, $at('10:45:00')) === 'playing', 'a drawn DJ is playing during the slot');
check(lotteryStatus('2027-01-03 10:40:00', $liveEvent, $at('11:10:00')) === 'played', 'a drawn DJ has played after the slot');
check(lotteryPick([]) === null, 'an empty pool picks nobody');
check(lotteryPick([4, 9, 15], fn (int $min, int $max) => $max) === 15 && lotteryPick(['4', '9'], fn (int $min, int $max) => $min) === 4, 'the pick uses the random index over the whole pool');
$picks = [];
for ($i = 0; $i < 200; $i++) $picks[lotteryPick([1, 2, 3])] = true;
check(count($picks) === 3, 'the default random pick reaches every entry');
$rows = [['dj_name' => 'Alpha', 'slot_start' => '2027-01-03 10:00:00'], ['dj_name' => 'Bravo', 'slot_start' => null], ['dj_name' => 'Charlie', 'slot_start' => null], ['dj_name' => 'Delta', 'slot_start' => null]];
check(djBySlot($rows) === ['2027-01-03 10:00:00' => 'Alpha'] && lotteryPoolNames($rows) === ['Bravo', 'Charlie', 'Delta'], 'rows split into drawn slots and the pool');
$lotteryEvent = ['booking_mode' => 'lottery'] + $liveEvent;
check(lotteryScheduleFixed($lotteryEvent, $rows) && !lotteryScheduleFixed($lotteryEvent, array_slice($rows, 1)) && !lotteryScheduleFixed($liveEvent, $rows), 'the schedule is fixed only in Lostopf mode after the first draw');
check(bookingChangeable($lotteryEvent, $rows[1]) && !bookingChangeable($lotteryEvent, $rows[0]), 'a Lostopf entry can be withdrawn only until it is drawn');
check(bookingChangeable($liveEvent, $rows[0], $at('09:59:59')) && !bookingChangeable($liveEvent, $rows[0], $at('10:00:00')) && !bookingChangeable($liveEvent, $rows[1]), 'a booked slot can be changed until it starts');
check(slotEnd('2027-01-03 10:00:00', $liveEvent) == $at('10:30:00'), 'a slot ends after its duration');
$summary = lotterySummary($liveEvent, $rows, $at('09:30:00'));
check($summary === ['pool' => 3, 'open' => 3, 'drawn' => 1, 'chance' => 100, 'accepting' => true], 'summary counts pool, open slots and chance');
$closedSummary = lotterySummary($liveEvent, [['dj_name' => 'Echo', 'slot_start' => '2027-01-03 12:00:00'], ['dj_name' => 'Fox', 'slot_start' => null]], $at('11:55:00'));
check(!$closedSummary['accepting'] && $closedSummary['chance'] === 0, 'applications close once the last slot is drawn');

// Calendar file for a booked slot.
check(icsText("a;b,c\\d\ne") === 'a\;b\,c\\\\d\ne', 'calendar text escapes semicolons, commas, backslashes and line breaks');
$folded = icsFold('DESCRIPTION:'.str_repeat('ä', 60));
check(max(array_map('strlen', explode("\r\n", $folded))) <= 75 && str_replace("\r\n ", '', $folded) === 'DESCRIPTION:'.str_repeat('ä', 60), 'long calendar lines are folded at 75 octets without splitting characters');
check(icsFold('SHORT:line') === 'SHORT:line', 'short calendar lines stay unchanged');
$calEvent = ['title' => 'Open Decks', 'venue' => 'Club, Hinterhof; 2. Stock'] + $liveEvent;
$ics = slotCalendar($calEvent, '2027-01-03 10:40:00', 'https://workshop.example.test/events/dj/index.php', new DateTimeImmutable('2026-12-11 12:00', new DateTimeZone('Europe/Berlin')));
check(str_starts_with($ics, "BEGIN:VCALENDAR\r\nVERSION:2.0\r\n") && str_ends_with($ics, "END:VCALENDAR\r\n"), 'calendar file is a VCALENDAR with CRLF line endings');
check(str_contains($ics, "\r\nDTSTART:20270103T094000Z\r\n") && str_contains($ics, "\r\nDTEND:20270103T101000Z\r\n"), 'slot times are written in UTC from the configured timezone');
check(str_contains($ics, "\r\nDTSTAMP:20261211T110000Z\r\n"), 'calendar stamp is in UTC');
check(str_contains($ics, "\r\nLOCATION:Club\\, Hinterhof\\; 2. Stock\r\n"), 'venue is escaped in the location');
check(str_contains($ics, "\r\nTRIGGER:-PT2H\r\n"), 'calendar entry carries a reminder two hours before');
check(!str_contains($ics, 'manage') && !str_contains($ics, 'Side A'), 'calendar file holds no management link and no DJ name');
check(slotCalendar($calEvent, '2027-01-03 10:40:00', 'https://a.test/index.php', new DateTimeImmutable('2026-01-01')) !== slotCalendar($calEvent, '2027-01-03 11:20:00', 'https://a.test/index.php', new DateTimeImmutable('2026-01-01')), 'each slot gets its own calendar entry');
preg_match('/\r\nUID:([^\r]+)/', $ics, $uid);
check(($uid[1] ?? '') !== '' && str_contains($ics, 'UID:'.$uid[1]) && str_ends_with($uid[1], '@workshop.example.test'), 'calendar UID is stable and uses the app host');
check(!str_contains(slotCalendar(['venue' => ''] + $calEvent, '2027-01-03 10:40:00', 'https://a.test/', new DateTimeImmutable()), 'LOCATION:'), 'no location line without a venue');
check(calendarUrl('2027-01-03 10:40:00') === 'calendar.php?slot=2027-01-03%2010%3A40%3A00', 'calendar link encodes the slot');
$_SESSION = [];
flash('ok', 'Gebucht', ['calendar' => '2027-01-03 10:40:00']);
check(takeFlash() === ['kind' => 'ok', 'message' => 'Gebucht', 'calendar' => '2027-01-03 10:40:00'], 'flash messages can carry the booked slot for the calendar link');

fwrite(STDOUT, "PHP helper tests passed.\n");
