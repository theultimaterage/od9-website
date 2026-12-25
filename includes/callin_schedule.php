<?php
// output-filter: library (functions only; it prints nothing)
/**
 * The call-in page's own calendar, for the minutes or days when the bot's state is not fresh
 * (TIER2 L586 item 5, 2026-12-25).
 *
 * callin/index.php trusts the bot's state.json while it is fresh. When the bot is silent the page used to
 * build its "Next show" line and its open window from Wed/Fri/Sun at 4 PM, whatever had been set: a show
 * moved to another hour (Christmas 2026, 2 PM), a dark day and a show added on another weekday were all
 * wrong on the page for as long as the bot stayed down. The values it meant to read from the state
 * (show_days, show_hour_ct) were read only from a FRESH state and used only when there was none, so they
 * never applied.
 *
 * Now the page keeps the LAST state the bot published, however old, and reads its schedule from it:
 *   "upcoming": [ {"date": "2026-12-25", "start": "14:00", "source": "built-in list"}, ... ]
 * which the bot writes for the day it was generated and the 21 days after (cogs/callin_door.py): every show
 * day that is not dark, each with its own start, a show added on another weekday included. Inside that span
 * the list is the whole truth: a date it leaves out has no show. Past the span, or with a state that carries
 * no list (the bot before this change), the page falls back to the state's show_days and show_hour_ct, and
 * with no state at all to Wed/Fri/Sun at the usual hour.
 *
 * Limit: a start set in Discord after the last state was written cannot be known here, and neither can a
 * date in the bot's built-in list once the span has run out. A fresh state never comes through this file.
 *
 * Prover: tests/test_callin_schedule.php.
 */
declare(strict_types=1);

const OD9_CALLIN_TZ = 'America/Chicago';
const OD9_CALLIN_USUAL_DAYS = [2, 4, 6];     // Wed, Fri, Sun, counted as the bot counts (Monday = 0)
const OD9_CALLIN_USUAL_HOUR = 16;            // the usual start, Central; a date's own start comes from the list
const OD9_CALLIN_LOOKAHEAD_DAYS = 21;        // the span the bot lists (cogs/callin_door.py LOOKAHEAD_DAYS)
const OD9_CALLIN_OPENS_BEFORE_MIN = 15;      // with a silent bot the door opens this long before a show
const OD9_CALLIN_OPEN_HOURS = 3;             // and stays open this long after its start

/**
 * What the last published state says about the coming days.
 *
 * @param array<string,mixed>|null $lastState the decoded state.json, fresh or not; null when there is none
 * @return array{first: ?string, last: ?string, starts: array<string,string>, days: list<int>, hour: int}
 *         first/last: the Central dates the list covers (null when the state carries no list);
 *         starts: date => "HH:MM" for each listed show day; days and hour: the rule for every other date
 */
function od9_callin_schedule(?array $lastState): array
{
    $days = OD9_CALLIN_USUAL_DAYS;
    $hour = OD9_CALLIN_USUAL_HOUR;
    $first = null;
    $last = null;
    $starts = [];
    if ($lastState === null) {
        return ['first' => null, 'last' => null, 'starts' => [], 'days' => $days, 'hour' => $hour];
    }
    if (isset($lastState['show_days']) && is_array($lastState['show_days'])) {
        $given = array_values(array_filter(
            $lastState['show_days'],
            static fn($d): bool => is_int($d) && $d >= 0 && $d <= 6
        ));
        if ($given !== []) {
            $days = $given;
        }
    }
    if (isset($lastState['show_hour_ct']) && is_int($lastState['show_hour_ct'])
        && $lastState['show_hour_ct'] >= 0 && $lastState['show_hour_ct'] <= 23) {
        $hour = $lastState['show_hour_ct'];
    }
    if (isset($lastState['upcoming']) && is_array($lastState['upcoming']) && !empty($lastState['generated_at'])) {
        $tz = new DateTimeZone(OD9_CALLIN_TZ);
        try {
            $generated = (new DateTimeImmutable((string)$lastState['generated_at']))->setTimezone($tz);
        } catch (\Throwable $e) {
            // Without the day it was written the list's span is unknown, so the list cannot say "no show".
            error_log('[callin] unreadable generated_at beside upcoming in state.json: ' . $e->getMessage());
            $generated = null;
        }
        if ($generated !== null) {
            $first = $generated->format('Y-m-d');
            $last = $generated->modify('+' . OD9_CALLIN_LOOKAHEAD_DAYS . ' day')->format('Y-m-d');
            foreach ($lastState['upcoming'] as $row) {
                if (!is_array($row) || !isset($row['date']) || !is_string($row['date'])) {
                    continue;
                }
                $day = DateTimeImmutable::createFromFormat('!Y-m-d', $row['date'], $tz);
                if ($day === false || $day->format('Y-m-d') !== $row['date']) {
                    continue;                          // not a date: nothing says which day it meant
                }
                // A listed date IS a show day. A start that cannot be read takes the usual hour, never "no show".
                $readable = isset($row['start']) && is_string($row['start'])
                    && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $row['start']) === 1;
                $starts[$row['date']] = $readable ? $row['start'] : sprintf('%02d:00', $hour);
            }
        }
    }
    return ['first' => $first, 'last' => $last, 'starts' => $starts, 'days' => $days, 'hour' => $hour];
}

/**
 * The start of the show on one Central date, or null when that date has none.
 *
 * @param array{first: ?string, last: ?string, starts: array<string,string>, days: list<int>, hour: int} $schedule
 */
function od9_callin_start_on(DateTimeImmutable $day, array $schedule): ?DateTimeImmutable
{
    $key = $day->format('Y-m-d');
    if ($schedule['first'] !== null && $key >= $schedule['first'] && $key <= $schedule['last']) {
        if (!isset($schedule['starts'][$key])) {
            return null;                               // the bot listed its show days, and this is not one
        }
        [$h, $m] = array_map('intval', explode(':', $schedule['starts'][$key]));
        return $day->setTime($h, $m);
    }
    $weekday = ((int)$day->format('N')) - 1;           // PHP N: Mon=1..Sun=7 -> Monday = 0
    return in_array($weekday, $schedule['days'], true) ? $day->setTime($schedule['hour'], 0) : null;
}

/**
 * The next show that has not started yet, by the last published schedule and then the usual calendar.
 * Null when the coming three weeks hold none.
 *
 * @param array<string,mixed>|null $lastState
 */
function od9_callin_next_show(DateTimeImmutable $now, ?array $lastState): ?DateTimeImmutable
{
    $now = $now->setTimezone(new DateTimeZone(OD9_CALLIN_TZ));
    $schedule = od9_callin_schedule($lastState);
    for ($d = 0; $d <= OD9_CALLIN_LOOKAHEAD_DAYS; $d++) {
        $start = od9_callin_start_on($now->modify('+' . $d . ' day')->setTime(0, 0), $schedule);
        if ($start !== null && $start > $now) {
            return $start;
        }
    }
    return null;
}

/**
 * With a silent bot, is the door open right now? From 15 minutes before a show's own start until 3 hours
 * after it. Yesterday's show counts too: a late start's three hours can cross midnight.
 *
 * @param array<string,mixed>|null $lastState
 */
function od9_callin_calendar_open(DateTimeImmutable $now, ?array $lastState): bool
{
    $now = $now->setTimezone(new DateTimeZone(OD9_CALLIN_TZ));
    $schedule = od9_callin_schedule($lastState);
    foreach ([0, -1] as $d) {
        $start = od9_callin_start_on($now->modify($d . ' day')->setTime(0, 0), $schedule);
        if ($start !== null
            && $now >= $start->modify('-' . OD9_CALLIN_OPENS_BEFORE_MIN . ' minutes')
            && $now <= $start->modify('+' . OD9_CALLIN_OPEN_HOURS . ' hours')) {
            return true;
        }
    }
    return false;
}
