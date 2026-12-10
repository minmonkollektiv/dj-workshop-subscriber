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
file_put_contents($testDir . '/config.php', '<?php return ' . var_export([
    'app_key' => str_repeat('k', 32),
    'timezone' => 'Europe/Berlin',
    'base_url' => 'https://workshop.example.test/events/dj',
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
check(adminStatsStartDate(new DateTimeImmutable('2026-12-10 12:00', new DateTimeZone('Europe/Berlin'))) === '2026-11-11', 'admin statistics keep exactly the current day and 29 preceding calendar days');
check(validHttpUrl('https://maps.example.test/place'), 'HTTP(S) venue URL is accepted');
check(!validHttpUrl('javascript:alert(1)'), 'non-HTTP venue URL is rejected');
check(!validHttpUrl('https://user:pass@example.test/'), 'venue URL with embedded credentials is rejected');

fwrite(STDOUT, "PHP helper tests passed.\n");
