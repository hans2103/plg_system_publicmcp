<?php

declare(strict_types=1);

/**
 * Agenda dates: local dates, raw time text, readable "when" line and location.
 * Run: php tests/unit/EventDatesTest.php
 */

require __DIR__ . '/../bootstrap.php';

use HKweb\Plugin\System\PublicMcp\Config\EventMapping;
use HKweb\Plugin\System\PublicMcp\Content\EventDates;
use HKweb\Plugin\System\PublicMcp\Content\ItemRow;

$tz = new DateTimeZone('Europe/Amsterdam');

$row = static fn (string $created = '2026-02-14 12:00:00', ?string $publishUp = null, array $fields = []): ItemRow => new ItemRow(
	1, 'Titel', 'titel', 2, '*', '', '', $created, $publishUp, $created, '', $fields, []
);
$map = static fn (string $start = 'created', ?string $edate = 'edate', ?string $stime = 'stime', ?string $etime = 'etime', array $loc = []): EventMapping
	=> new EventMapping($start, $edate, $stime, $etime, $loc);
$run = static fn (ItemRow $r, EventMapping $m, string $locale = 'nl_NL'): array => EventDates::from($r, $m, $tz, $locale);

// Start date: UTC to site-local date.
check('created 23:30 UTC (winter) is next local day', $run($row('2026-02-14 23:30:00'), $map())['start_date'], '2026-02-15');
check('created 22:30 UTC (summer) is next local day', $run($row('2026-07-01 22:30:00'), $map())['start_date'], '2026-07-02');
check('created 21:59 UTC (summer) is same day', $run($row('2026-07-01 21:59:00'), $map())['start_date'], '2026-07-01');
check('publish_up is used', $run($row('2026-01-01 10:00:00', '2026-03-10 23:30:00'), $map('publish_up'))['start_date'], '2026-03-11');
check('publish_up null falls back to created', $run($row('2026-01-01 10:00:00', null), $map('publish_up'))['start_date'], '2026-01-01');
check('field start: first 10 chars, no timezone shift', $run($row('2026-01-01 10:00:00', null, ['datum' => '2026-02-14 23:30:00']), $map('field:datum'))['start_date'], '2026-02-14');
check('field start as list uses first value', $run($row('2026-01-01 10:00:00', null, ['datum' => ['2026-05-01', '2026-06-01']]), $map('field:datum'))['start_date'], '2026-05-01');

foreach (['0000-00-00' => '0000-00-00', 'garbage' => 'kapot', '2026-02-30' => '2026-02-30', 'blank' => ''] as $why => $v) {
	$r = $run($row('2026-01-05 10:00:00', null, ['datum' => $v, 'edate' => '2026-09-01']), $map('field:datum'));
	check("field start $why: no invented date", [$r['start_date'], $r['end_date'], $r['when']], [null, null, '']);
}
check('field start missing: null, no created fallback', $run($row('2026-01-05 10:00:00'), $map('field:datum'))['start_date'], null);
$thrown = false;

try {
	$run($row(), $map('bogus'));
} catch (\InvalidArgumentException) {
	$thrown = true;
}

check('unknown start source throws', $thrown, true);

// End date (Review Focus 3).
$end = static fn (mixed $v) => $run($row('2026-02-14 12:00:00', null, $v === null ? [] : ['edate' => $v]), $map())['end_date'];
check('edate empty -> null', $end(''), null);
check('edate 0000-00-00 00:00:00 -> null', $end('0000-00-00 00:00:00'), null);
check('edate garbage -> null', $end('kapot'), null);
check('edate 2026-02-30 -> null', $end('2026-02-30'), null);
check('edate before start -> null', $end('2026-02-13 00:00:00'), null);
check('edate missing -> null', $end(null), null);
check('edate array of empty -> null', $end(['']), null);
check('edate valid datetime -> date part', $end('2026-02-16 00:00:00'), '2026-02-16');
check('edate same day kept', $end('2026-02-14'), '2026-02-14');
check('no endDateField configured -> null', $run($row(), $map('created', null))['end_date'], null);

// Times and when line.
$r = $run($row('2026-02-14 12:00:00', null, ['stime' => 'vanaf 20.00 uur']), $map());
check('start_time raw', $r['start_time'], 'vanaf 20.00 uur');
check('end_time null', $r['end_time'], null);
check('when with raw start time', $r['when'], 'za 14 februari 2026, vanaf 20.00 uur');
$r = $run($row('2026-02-14 12:00:00', null, ['stime' => '20:00', 'etime' => '23:00']), $map());
check('when with both times', $r['when'], 'za 14 februari 2026, 20:00–23:00');
check('empty time text -> null', $run($row('2026-02-14 12:00:00', null, ['stime' => '  ']), $map())['start_time'], null);
check('when without times', $run($row(), $map())['when'], 'za 14 februari 2026');

// Multi-day.
$multi = static fn (string $start, string $edate, array $extra = []): string => $run($row('2026-01-01 00:00:00', null, ['datum' => $start, 'edate' => $edate] + $extra), $map('field:datum'))['when'];
check('multi-day same month', $multi('2026-02-13', '2026-02-15'), 'vr 13 – zo 15 februari 2026');
check('multi-day other month', $multi('2026-01-30', '2026-02-01'), 'vr 30 januari – zo 1 februari 2026');
check('multi-day other year', $multi('2025-12-31', '2026-01-02'), 'wo 31 december 2025 – vr 2 januari 2026');
check('multi-day with times', $multi('2026-02-13', '2026-02-15', ['stime' => '20:00', 'etime' => '02:00']), 'vr 13 – zo 15 februari 2026, 20:00–02:00');
check('same-day end collapses', $multi('2026-02-14', '2026-02-14'), 'za 14 februari 2026');

// Locale without Dutch: English via the same code path.
check('English locale', $run($row(), $map(), 'en_GB')['when'], 'Sat 14 February 2026');

// Location.
$loc = static fn (array $fields, array $names): ?string => $run($row('2026-02-14 12:00:00', null, $fields), $map('created', null, null, null, $names))['location'];
check('location merged, deduped, empties dropped', $loc(['a' => 'De Bossche Zaal', 'b' => '', 'c' => 'Den Bosch', 'd' => 'Den Bosch'], ['a', 'b', 'c', 'd']), 'De Bossche Zaal, Den Bosch');
check('location none -> null', $loc(['a' => ' '], ['a', 'x']), null);
check('location no fields -> null', $loc([], []), null);
check('location list value', $loc(['a' => ['Zaal', 'Bosch']], ['a']), 'Zaal, Bosch');

finish('EventDates');
