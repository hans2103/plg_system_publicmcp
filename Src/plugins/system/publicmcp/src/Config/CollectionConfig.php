<?php

/**
 * @package     Public MCP
 * @subpackage  plg_system_publicmcp
 *
 * @copyright   (C) 2026 Hans Kuijpers <https://hkweb.nl>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace HKweb\Plugin\System\PublicMcp\Config;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Parses the `collections` subform parameter into Collection objects.
 *
 * @since  __DEPLOY_VERSION__
 */
final class CollectionConfig
{
	/**
	 * Builds the collections from the plugin parameter. Rows that are still empty (a just added row) are skipped.
	 *
	 * Joomla stores a multiple subform as an array or object keyed collections0, collections1, ...;
	 * rows may be arrays or stdClass objects.
	 *
	 * @param   array<array-key, mixed>  $collectionsParam  The raw `collections` parameter.
	 *
	 * @return  array<string, Collection>  Keyed by collection name.
	 *
	 * @throws  \InvalidArgumentException  On a duplicate or invalid name, an unknown type or an events collection without start source.
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public static function fromParams(array $collectionsParam): array
	{
		$collections = [];

		foreach ($collectionsParam as $row) {
			$row = self::toArray($row);

			if ($row === null) {
				throw new \InvalidArgumentException('A collection row is not an object.');
			}

			if (self::isBlank($row)) {
				continue;
			}

			$collection = self::parseRow($row);

			if (isset($collections[$collection->name])) {
				throw new \InvalidArgumentException('Duplicate collection name: ' . $collection->name);
			}

			$collections[$collection->name] = $collection;
		}

		return $collections;
	}

	/**
	 * Builds the collections from a raw parameter value of any shape (Registry array or object, JSON round trip).
	 *
	 * @param   mixed  $param  The raw `collections` value.
	 *
	 * @return  array<string, Collection>
	 *
	 * @throws  \InvalidArgumentException  See fromParams().
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public static function fromRaw(mixed $param): array
	{
		$array = json_decode((string) json_encode($param), true);

		return self::fromParams(\is_array($array) ? $array : []);
	}

	/**
	 * Tells whether a row is a freshly added one: every value is empty, apart from the fields that have a default.
	 *
	 * @param   array<array-key, mixed>  $row  The row values.
	 *
	 * @return  bool
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private static function isBlank(array $row): bool
	{
		foreach ($row as $key => $value) {
			if (\in_array($key, ['type', 'include_subcategories', 'start_source'], true)) {
				continue;
			}

			if (\is_array($value) || \is_object($value)) {
				if ((array) $value !== []) {
					return false;
				}
			} elseif ($value !== null && trim((string) $value) !== '') {
				return false;
			}
		}

		return true;
	}

	/**
	 * Parses one row.
	 *
	 * @param   array<array-key, mixed>  $row  The row values.
	 *
	 * @return  Collection
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private static function parseRow(array $row): Collection
	{
		$name = self::text($row, 'name');

		if (preg_match('/^[a-z][a-z0-9_]{0,31}$/', $name) !== 1) {
			throw new \InvalidArgumentException('Invalid collection name: ' . $name);
		}

		$type = self::text($row, 'type');

		if ($type !== 'articles' && $type !== 'events') {
			throw new \InvalidArgumentException('Unknown type for collection ' . $name . ': ' . $type);
		}

		$title = self::text($row, 'title');

		return new Collection(
			$name,
			$title !== '' ? $title : $name,
			self::text($row, 'description'),
			$type,
			self::ints($row['categories'] ?? []),
			self::flag($row['include_subcategories'] ?? false),
			self::csv($row['exposed_fields'] ?? ''),
			self::ints($row['tag_groups'] ?? []),
			$type === 'events' ? self::eventMapping($name, $row) : null
		);
	}

	/**
	 * Parses the agenda settings of an events collection.
	 *
	 * @param   string                   $name  Collection name, for messages.
	 * @param   array<array-key, mixed>  $row   The row values.
	 *
	 * @return  EventMapping
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private static function eventMapping(string $name, array $row): EventMapping
	{
		$source = self::text($row, 'start_source');

		if ($source === 'field') {
			$field = self::text($row, 'start_field');

			if ($field === '') {
				throw new \InvalidArgumentException('Collection ' . $name . ' has start source "field" without a field name.');
			}

			$source = 'field:' . $field;
		} elseif ($source !== 'created' && $source !== 'publish_up') {
			throw new \InvalidArgumentException('Collection ' . $name . ' needs a valid start source, got "' . $source . '".');
		}

		return new EventMapping(
			$source,
			self::optional($row, 'end_date_field'),
			self::optional($row, 'start_time_field'),
			self::optional($row, 'end_time_field'),
			self::csv($row['location_fields'] ?? '')
		);
	}

	/**
	 * Converts a row (array or stdClass) to an array.
	 *
	 * @param   mixed  $row  The row.
	 *
	 * @return  array<array-key, mixed>|null
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private static function toArray(mixed $row): ?array
	{
		if (\is_object($row)) {
			return get_object_vars($row);
		}

		return \is_array($row) ? $row : null;
	}

	/**
	 * Returns a trimmed string value.
	 *
	 * @param   array<array-key, mixed>  $row  The row.
	 * @param   string                   $key  The key.
	 *
	 * @return  string
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private static function text(array $row, string $key): string
	{
		$value = $row[$key] ?? '';

		return \is_scalar($value) ? trim((string) $value) : '';
	}

	/**
	 * Returns a trimmed string value, or null when empty.
	 *
	 * @param   array<array-key, mixed>  $row  The row.
	 * @param   string                   $key  The key.
	 *
	 * @return  string|null
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private static function optional(array $row, string $key): ?string
	{
		$value = self::text($row, $key);

		return $value === '' ? null : $value;
	}

	/**
	 * Splits a comma separated list: trims items and drops empty ones.
	 *
	 * @param   mixed  $value  The raw value.
	 *
	 * @return  list<string>
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private static function csv(mixed $value): array
	{
		if (!\is_string($value)) {
			return [];
		}

		return array_values(array_filter(array_map('trim', explode(',', $value)), static fn (string $s): bool => $s !== ''));
	}

	/**
	 * Normalises a value (array or single id) to a list of positive ints.
	 *
	 * @param   mixed  $value  The raw value.
	 *
	 * @return  list<int>
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private static function ints(mixed $value): array
	{
		if (\is_object($value)) {
			$value = get_object_vars($value);
		}

		$items = \is_array($value) ? $value : [$value];
		$ids   = [];

		foreach ($items as $item) {
			if (\is_scalar($item) && preg_match('/^\s*\d+\s*$/', (string) $item) === 1 && (int) $item > 0) {
				$ids[] = (int) $item;
			}
		}

		return array_values(array_unique($ids));
	}

	/**
	 * Reads a switcher value ('1', 1, true) as bool.
	 *
	 * @param   mixed  $value  The raw value.
	 *
	 * @return  bool
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private static function flag(mixed $value): bool
	{
		return $value === true || $value === 1 || $value === '1';
	}
}
