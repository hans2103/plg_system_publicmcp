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

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * How a custom field stores a date, and its values as local dates. Joomla-free.
 *
 * Each field's own stored format decides. Joomla's calendar field always saves through the USER_UTC
 * filter: a date entered as 14 February in Europe/Amsterdam is stored as `2026-02-13 23:00:00` (UTC),
 * and the site shows it converted back. A field whose fieldparams set the filter `user_utc` or
 * `server_utc` stores UTC as well. Any other field (a text field holding `2026-02-14`) is read as the
 * local date it says.
 *
 * @since  __DEPLOY_VERSION__
 */
final class FieldFormat
{
	/** A stored date, optionally with a time: `YYYY-MM-DD`, `YYYY-MM-DD HH:MM` or `YYYY-MM-DD HH:MM:SS`. */
	private const DATE_VALUE = '/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2})(?::(\d{2}))?)?/';

	/**
	 * Tells whether a field stores its dates in UTC.
	 *
	 * @param   string                $type         The field type (#__fields.type).
	 * @param   array<string, mixed>  $fieldparams  The decoded #__fields.fieldparams.
	 *
	 * @return  boolean
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public static function storesUtc(string $type, array $fieldparams): bool
	{
		if (strtolower($type) === 'calendar') {
			return true;
		}

		$filter = $fieldparams['filter'] ?? null;

		return \is_string($filter) && \in_array(strtolower($filter), ['user_utc', 'server_utc'], true);
	}

	/**
	 * The local date of a stored value: a UTC value is converted to the site timezone first (a bare
	 * `YYYY-MM-DD` counts as UTC midnight, as Joomla's HTMLHelper reads it); a local value gives its
	 * first ten characters. Null for an empty, `0000-00-00` or impossible date (2026-02-30).
	 *
	 * @param   string|null    $value  The stored value.
	 * @param   boolean        $utc    Whether the field stores UTC.
	 * @param   \DateTimeZone  $tz     The site timezone.
	 *
	 * @return  string|null  YYYY-MM-DD
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public static function localDate(?string $value, bool $utc, \DateTimeZone $tz): ?string
	{
		$moment = self::moment($value, $utc, $tz);

		return $moment?->format('Y-m-d');
	}

	/**
	 * The local date and time of a stored value: `YYYY-MM-DD HH:MM` when the value carries a time,
	 * otherwise `YYYY-MM-DD`. A UTC value is converted to the site timezone.
	 *
	 * @param   string|null    $value     The stored value.
	 * @param   boolean        $utc       Whether the field stores UTC.
	 * @param   \DateTimeZone  $tz        The site timezone.
	 * @param   boolean        $withTime  Whether to include the time (a calendar field with showtime).
	 *
	 * @return  string|null
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public static function localDateTime(?string $value, bool $utc, \DateTimeZone $tz, bool $withTime): ?string
	{
		$moment  = self::moment($value, $utc, $tz);
		$hasTime = $value !== null && preg_match('/^\S+[ T]\d{2}:\d{2}/', trim($value)) === 1;

		// A UTC value always has a time of day once converted; a local date without a time stays a date.
		return $moment?->format($withTime && ($utc || $hasTime) ? 'Y-m-d H:i' : 'Y-m-d');
	}

	/**
	 * The stored value as a moment in the site timezone, or null.
	 *
	 * @param   string|null    $value  The stored value.
	 * @param   boolean        $utc    Whether the field stores UTC.
	 * @param   \DateTimeZone  $tz     The site timezone.
	 *
	 * @return  \DateTimeImmutable|null
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private static function moment(?string $value, bool $utc, \DateTimeZone $tz): ?\DateTimeImmutable
	{
		if ($value === null || preg_match(self::DATE_VALUE, trim($value), $p) !== 1) {
			return null;
		}

		[$year, $month, $day] = [(int) $p[1], (int) $p[2], (int) $p[3]];
		$hour   = (int) ($p[4] ?? 0);
		$minute = (int) ($p[5] ?? 0);
		$second = (int) ($p[6] ?? 0);

		if ($year < 1 || !checkdate($month, $day, $year) || $hour > 23 || $minute > 59 || $second > 59) {
			return null;
		}

		$text = sprintf('%04d-%02d-%02d %02d:%02d:%02d', $year, $month, $day, $hour, $minute, $second);

		try {
			return $utc
				? (new \DateTimeImmutable($text, new \DateTimeZone('UTC')))->setTimezone($tz)
				: new \DateTimeImmutable($text, $tz);
		} catch (\Throwable) {
			return null;
		}
	}
}
