<?php

declare(strict_types=1);

/**
 * Field date formats: which fields store UTC and how their values become local dates.
 * Run: php tests/unit/FieldFormatTest.php
 */

require __DIR__ . '/../bootstrap.php';

use HKweb\Plugin\System\PublicMcp\Content\FieldFormat;

$ams = new DateTimeZone('Europe/Amsterdam');
$utc = new DateTimeZone('UTC');

check('calendar stores UTC', FieldFormat::storesUtc('calendar', []), true);
check('calendar with showtime stores UTC', FieldFormat::storesUtc('calendar', ['showtime' => 1]), true);
check('text does not', FieldFormat::storesUtc('text', []), false);
check('text with filter raw does not', FieldFormat::storesUtc('text', ['filter' => 'raw']), false);
check('filter user_utc does', FieldFormat::storesUtc('text', ['filter' => 'user_utc']), true);
check('filter SERVER_UTC does', FieldFormat::storesUtc('text', ['filter' => 'SERVER_UTC']), true);

check('UTC 23:00 winter -> next local day', FieldFormat::localDate('2026-02-13 23:00:00', true, $ams), '2026-02-14');
check('UTC 22:00 summer -> next local day', FieldFormat::localDate('2026-07-03 22:00:00', true, $ams), '2026-07-04');
check('UTC 21:59 summer -> same day', FieldFormat::localDate('2026-07-03 21:59:00', true, $ams), '2026-07-03');
check('UTC bare date -> same day in Amsterdam', FieldFormat::localDate('2026-02-14', true, $ams), '2026-02-14');
check('UTC site in UTC: no shift', FieldFormat::localDate('2026-02-13 23:00:00', true, $utc), '2026-02-13');
check('local value: first 10 chars', FieldFormat::localDate('2026-02-13 23:00:00', false, $ams), '2026-02-13');
check('0000-00-00 -> null', FieldFormat::localDate('0000-00-00 00:00:00', true, $ams), null);
check('2026-02-30 -> null', FieldFormat::localDate('2026-02-30', false, $ams), null);
check('garbage -> null', FieldFormat::localDate('binnenkort', true, $ams), null);
check('null -> null', FieldFormat::localDate(null, true, $ams), null);
check('ISO T separator', FieldFormat::localDate('2026-02-13T23:00:00', true, $ams), '2026-02-14');

check('date and time, showtime: local time', FieldFormat::localDateTime('2026-01-30 16:02:06', true, $ams, true), '2026-01-30 17:02');
check('date only (showtime off): local date', FieldFormat::localDateTime('2023-01-25 23:00:00', true, $ams, false), '2023-01-26');
check('local date without time stays a date', FieldFormat::localDateTime('2026-02-14', false, $ams, true), '2026-02-14');
check('local date with time keeps it', FieldFormat::localDateTime('2026-02-14 20:00', false, $ams, true), '2026-02-14 20:00');

finish('FieldFormatTest');
