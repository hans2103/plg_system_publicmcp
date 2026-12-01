<?php

/**
 * @package     Public MCP
 * @subpackage  plg_system_publicmcp
 *
 * @copyright   (C) 2026 Hans Kuijpers <https://hkweb.nl>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace HKweb\Plugin\System\PublicMcp\Content;

use HKweb\Plugin\System\PublicMcp\Config\EventMapping;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Turns a stored agenda item into local dates, raw time text, a readable "when" line and a location.
 *
 * Joomla-free. Dates are local dates (`YYYY-MM-DD`) in the site timezone. Times are never parsed:
 * the raw field text is passed on and inserted literally into the "when" line.
 *
 * @since  __DEPLOY_VERSION__
 */
final class EventDates
{
	/**
	 * Builds the agenda data of one item.
	 *
	 * Start date, like ContentRepository: `created` / `publish_up` are UTC and become the local date. A
	 * `field:<name>` value and the end-date value are read in the field's own stored format (see
	 * FieldFormat): a calendar field holds UTC and is converted to the site timezone, any other field
	 * holds a local date (first 10 characters). A field
	 * start that is missing, blank, `0000-00-00` or not a real date gives `start_date` null and an empty
	 * `when` (no invented date); `upcoming()` leaves such an item out as well. An unknown start source
	 * throws InvalidArgumentException.
	 *
	 * End date: only a real date on or after the start; anything else (empty, `0000-00-00`, garbage,
	 * before the start) is null.
	 *
	 * @param   ItemRow        $row     The item.
	 * @param   EventMapping   $m       The event mapping of its collection.
	 * @param   \DateTimeZone  $tz      Site timezone.
	 * @param   string         $locale  Locale for the date names, e.g. `nl_NL`.
	 *
	 * @return  array{start_date: ?string, end_date: ?string, start_time: ?string, end_time: ?string, when: string, location: ?string}
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public static function from(ItemRow $row, EventMapping $m, \DateTimeZone $tz, string $locale): array
	{
		$start = self::startDate($row, $m, $tz);
		$end   = $start !== null ? self::endDate($row, $m, $start, $tz) : null;
		$sTime = self::text($row, $m->startTimeField);
		$eTime = self::text($row, $m->endTimeField);

		return [
			'start_date' => $start,
			'end_date'   => $end,
			'start_time' => $sTime,
			'end_time'   => $eTime,
			'when'       => $start === null ? '' : self::when($start, $end, $sTime, $eTime, $tz, $locale),
			'location'   => self::location($row, $m),
		];
	}

	/**
	 * @param   ItemRow        $row  The item.
	 * @param   EventMapping   $m    The mapping.
	 * @param   \DateTimeZone  $tz   Site timezone.
	 *
	 * @return  string|null  Local date; null for an unusable field start.
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private static function startDate(ItemRow $row, EventMapping $m, \DateTimeZone $tz): ?string
	{
		if (str_starts_with($m->startSource, 'field:')) {
			return self::fieldDate($row, substr($m->startSource, 6), $tz);
		}

		if ($m->startSource !== 'created' && $m->startSource !== 'publish_up') {
			throw new \InvalidArgumentException('Unknown start source ' . $m->startSource . '.');
		}

		$utc = $m->startSource === 'publish_up' && $row->publishUp !== null && $row->publishUp !== '' ? $row->publishUp : $row->created;

		return (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->setTimezone($tz)->format('Y-m-d');
	}

	/**
	 * @param   ItemRow       $row    The item.
	 * @param   EventMapping  $m      The mapping.
	 * @param   string         $start  Local start date.
	 * @param   \DateTimeZone  $tz     Site timezone.
	 *
	 * @return  string|null
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private static function endDate(ItemRow $row, EventMapping $m, string $start, \DateTimeZone $tz): ?string
	{
		if ($m->endDateField === null) {
			return null;
		}

		$end = self::fieldDate($row, $m->endDateField, $tz);

		return $end !== null && $end >= $start ? $end : null;
	}

	/**
	 * The local date in a field (rejects 0000-00-00, 2026-02-30): UTC-stored fields are converted.
	 *
	 * @param   ItemRow        $row   The item.
	 * @param   string         $name  Field name.
	 * @param   \DateTimeZone  $tz    Site timezone.
	 *
	 * @return  string|null
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private static function fieldDate(ItemRow $row, string $name, \DateTimeZone $tz): ?string
	{
		$meta = $row->fieldMeta[$name] ?? null;
		$utc  = $meta !== null && FieldFormat::storesUtc($meta['type'], $meta['params']);

		return FieldFormat::localDate(self::first($row->fieldValues[$name] ?? null), $utc, $tz);
	}

	/**
	 * @param   string|list<string>|null  $value  A field value.
	 *
	 * @return  string|null  The first value, or null.
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private static function first(string|array|null $value): ?string
	{
		return \is_array($value) ? ($value[0] ?? null) : $value;
	}

	/**
	 * Raw text of a field, trimmed; null when absent or blank.
	 *
	 * @param   ItemRow      $row    The item.
	 * @param   string|null  $field  Field name.
	 *
	 * @return  string|null
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private static function text(ItemRow $row, ?string $field): ?string
	{
		if ($field === null) {
			return null;
		}

		$text = trim((string) self::first($row->fieldValues[$field] ?? null));

		return $text === '' ? null : $text;
	}

	/**
	 * Non-empty location fields, joined with ', ', without duplicates.
	 *
	 * @param   ItemRow       $row  The item.
	 * @param   EventMapping  $m    The mapping.
	 *
	 * @return  string|null
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private static function location(ItemRow $row, EventMapping $m): ?string
	{
		$parts = [];

		foreach ($m->locationFields as $name) {
			$value = $row->fieldValues[$name] ?? null;

			foreach (\is_array($value) ? $value : [$value] as $part) {
				$part = trim((string) $part);

				if ($part !== '' && !\in_array($part, $parts, true)) {
					$parts[] = $part;
				}
			}
		}

		return $parts === [] ? null : implode(', ', $parts);
	}

	/**
	 * The readable line, e.g. `za 14 februari 2026, 20:00–23:00` or `vr 13 – zo 15 februari 2026`.
	 * Times are inserted literally; an end time without a start time is left out.
	 *
	 * @param   string         $start  Local start date.
	 * @param   string|null    $end    Local end date.
	 * @param   string|null    $sTime  Raw start time.
	 * @param   string|null    $eTime  Raw end time.
	 * @param   \DateTimeZone  $tz     Site timezone.
	 * @param   string         $locale Locale.
	 *
	 * @return  string
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private static function when(string $start, ?string $end, ?string $sTime, ?string $eTime, \DateTimeZone $tz, string $locale): string
	{
		$from = new \DateTimeImmutable($start . ' 00:00:00', $tz);
		$to   = $end !== null && $end !== $start ? new \DateTimeImmutable($end . ' 00:00:00', $tz) : null;

		if ($to === null) {
			$line = self::format($from, 'EEE d MMMM y', 'D j F Y', $tz, $locale);
		} elseif ($from->format('Y-m') === $to->format('Y-m')) {
			$line = self::format($from, 'EEE d', 'D j', $tz, $locale) . ' – ' . self::format($to, 'EEE d MMMM y', 'D j F Y', $tz, $locale);
		} elseif ($from->format('Y') === $to->format('Y')) {
			$line = self::format($from, 'EEE d MMMM', 'D j F', $tz, $locale) . ' – ' . self::format($to, 'EEE d MMMM y', 'D j F Y', $tz, $locale);
		} else {
			$line = self::format($from, 'EEE d MMMM y', 'D j F Y', $tz, $locale) . ' – ' . self::format($to, 'EEE d MMMM y', 'D j F Y', $tz, $locale);
		}

		if ($sTime !== null) {
			$line .= ', ' . $sTime . ($eTime !== null ? '–' . $eTime : '');
		}

		return $line;
	}

	/**
	 * One date part via intl (locale names), else English via DateTimeImmutable::format. A trailing
	 * dot on the abbreviated weekday (some ICU versions) is removed.
	 *
	 * @param   \DateTimeImmutable  $date     Date at local midnight.
	 * @param   string              $icu      ICU pattern.
	 * @param   string              $php      PHP date() pattern with the same parts.
	 * @param   \DateTimeZone       $tz       Site timezone.
	 * @param   string              $locale   Locale.
	 *
	 * @return  string
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private static function format(\DateTimeImmutable $date, string $icu, string $php, \DateTimeZone $tz, string $locale): string
	{
		if (class_exists(\IntlDateFormatter::class)) {
			$formatter = new \IntlDateFormatter($locale, \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, $tz, \IntlDateFormatter::GREGORIAN, $icu);
			$text      = $formatter->format($date);

			if (\is_string($text) && $text !== '') {
				return (string) preg_replace('/^(\p{L}+)\./u', '$1', $text);
			}
		}

		return $date->format($php);
	}
}
