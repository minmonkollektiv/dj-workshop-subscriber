<?php
declare(strict_types=1);

const DEFAULT_TIMEZONE = 'Europe/Berlin';

function validTimezone(string $timezone): bool
{
    return in_array($timezone, DateTimeZone::listIdentifiers(), true);
}

function validSchedule(
    string $date,
    string $time,
    int $count,
    int $duration,
    int $break,
    ?DateTimeImmutable $now = null
): bool {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)
        || !preg_match('/^([01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/', $time)
        || $count < 1 || $count > 100
        || $duration < 10 || $duration > 180
        || $break < 0 || $break > 60) {
        return false;
    }

    try {
        // The workshop timezone: from $now when given, otherwise the configured default timezone.
        $timezone = $now ? $now->getTimezone() : new DateTimeZone(date_default_timezone_get());
        $start = DateTimeImmutable::createFromFormat('!Y-m-d H:i', substr($date . ' ' . $time, 0, 16), $timezone);
        $errors = DateTimeImmutable::getLastErrors();
        if (!$start
            || ($errors && ($errors['warning_count'] || $errors['error_count']))
            || $start->format('Y-m-d H:i') !== substr($date . ' ' . $time, 0, 16)) {
            return false;
        }

        $now ??= new DateTimeImmutable('now', $timezone);
        $lastSlotEnd = $start->modify('+' . (($count - 1) * ($duration + $break) + $duration) . ' minutes');
        $nextDay = $start->setTime(0, 0)->modify('+1 day');
        return $start > $now && $lastSlotEnd < $nextDay;
    } catch (Throwable $e) {
        return false;
    }
}

function validSmtpHost(string $host): bool
{
    return strlen($host) <= 253 && preg_match('/^[A-Za-z0-9.-]+$/', $host) === 1;
}

function validHttpUrl(string $value): bool
{
    if ($value === '') {
        return true;
    }
    if (strlen($value) > 500 || filter_var($value, FILTER_VALIDATE_URL) === false) {
        return false;
    }
    $scheme = strtolower((string) parse_url($value, PHP_URL_SCHEME));
    return in_array($scheme, ['http', 'https'], true)
        && parse_url($value, PHP_URL_USER) === null
        && parse_url($value, PHP_URL_PASS) === null;
}
