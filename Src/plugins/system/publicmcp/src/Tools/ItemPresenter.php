<?php

/**
 * @package     Public MCP
 * @subpackage  plg_system_publicmcp
 *
 * @copyright   (C) 2026 Hans Kuijpers <https://hkweb.nl>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace HKweb\Plugin\System\PublicMcp\Tools;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use HKweb\Plugin\System\PublicMcp\Config\Collection;
use HKweb\Plugin\System\PublicMcp\Content\EventDates;
use HKweb\Plugin\System\PublicMcp\Content\ItemRow;
use HKweb\Plugin\System\PublicMcp\Content\TextRenderer;

/**
 * Turns ItemRows into the output of the tools: list items, the full item and one-line Markdown.
 * Only exposed fields leave; event-mapped fields only through the EventDates keys.
 *
 * @since  __DEPLOY_VERSION__
 */
final class ItemPresenter
{
	/** @var  callable(ItemRow): string */
	private $url;

	/**
	 * @param   TextRenderer               $renderer     Article text to Markdown.
	 * @param   callable                   $url          fn(ItemRow): string, the absolute SEF URL of the article.
	 * @param   string                     $siteRoot     Absolute site root (Uri::root()), for relative links in the text.
	 * @param   array<string, Collection>  $collections  The configured collections by name.
	 * @param   \DateTimeZone              $tz           Site timezone.
	 * @param   string                     $locale       ICU locale for the "when" line, e.g. nl_NL.
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function __construct(
		private readonly TextRenderer $renderer,
		callable $url,
		private readonly string $siteRoot,
		private readonly array $collections,
		private readonly \DateTimeZone $tz,
		private readonly string $locale
	) {
		$this->url = $url;
	}

	/**
	 * An item as it appears in a list.
	 *
	 * Keys: id, title, url, collection, date, summary, tags (aliases); for events also start_date,
	 * end_date, start_time, end_time, when and location. `date` is the local start date of an event
	 * (null when the event has no usable start) or the local publication date of an article.
	 *
	 * @param   ItemRow  $row  The item.
	 *
	 * @return  array<string, mixed>
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function listItem(ItemRow $row): array
	{
		$collection = $this->collectionOf($row);
		$summary    = $this->renderer->summary($row);

		$item = [
			'id'         => $row->id,
			'title'      => trim($row->title),
			'url'        => ($this->url)($row),
			'collection' => $collection?->name,
			'date'       => $this->localDate($row->publishUp ?? $row->created),
			'summary'    => $summary !== '' ? $summary : trim($row->metadesc),
			'tags'       => array_values(array_map(static fn (array $t): string => $t['alias'], $row->tags)),
		];

		if ($collection !== null && $collection->type === 'events' && $collection->event !== null) {
			$dates        = EventDates::from($row, $collection->event, $this->tz, $this->locale);
			$item['date'] = $dates['start_date'];
			$item        += $dates;
		}

		return $item;
	}

	/**
	 * The full item: the list item plus `text` (Markdown, relative links made absolute) and `fields`
	 * (the collection's exposed fields that have a value, keyed by field label; always an object).
	 *
	 * @param   ItemRow               $row     The item.
	 * @param   array<string, string>  $labels  Field name => label.
	 *
	 * @return  array<string, mixed>
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function detail(ItemRow $row, array $labels): array
	{
		$item       = $this->listItem($row);
		$collection = $this->collectionOf($row);
		$fields     = [];

		foreach ($collection?->exposedFields ?? [] as $name) {
			$value = $row->fieldValues[$name] ?? null;

			if (\is_array($value)) {
				$value = array_values(array_filter(array_map('trim', $value), static fn (string $v): bool => $v !== ''));
				$value = $value === [] ? null : $value;
			} elseif (\is_string($value)) {
				$value = trim($value) === '' ? null : trim($value);
			}

			if ($value === null) {
				continue;
			}

			$label = trim($labels[$name] ?? '');
			$label = $label !== '' ? $label : $name;

			if (isset($fields[$label])) {
				$label .= ' (' . $name . ')';
			}

			$fields[$label] = $value;
		}

		$item['text']   = self::absolutise($this->renderer->markdown($row), $this->siteRoot);
		// Always an object, also when empty or when labels look like list indexes.
		$item['fields'] = (object) $fields;

		return $item;
	}

	/**
	 * One Markdown list line: title, when (or date, left out when unknown), location, url.
	 *
	 * @param   array<string, mixed>  $item  From listItem().
	 *
	 * @return  string
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public static function line(array $item): string
	{
		$parts = ['**' . $item['title'] . '**'];
		$when  = (string) ($item['when'] ?? '');

		if ($when !== '') {
			$parts[] = $when;
		} elseif (\is_string($item['date'] ?? null) && $item['date'] !== '') {
			$parts[] = $item['date'];
		}

		if (\is_string($item['location'] ?? null) && $item['location'] !== '') {
			$parts[] = $item['location'];
		}

		$parts[] = $item['url'];

		return '- ' . implode(' — ', $parts) . ' (id ' . $item['id'] . ')';
	}

	/**
	 * Makes the relative link and image targets of Markdown absolute against the site root.
	 * Absolute (with a scheme), protocol-relative and fragment-only targets stay as they are.
	 *
	 * @param   string  $markdown  The Markdown.
	 * @param   string  $root      Absolute site root, e.g. https://example.org/sub/.
	 *
	 * @return  string
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public static function absolutise(string $markdown, string $root): string
	{
		$parts = parse_url($root);

		if (!\is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
			return $markdown;
		}

		$origin = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
		$base   = rtrim($root, '/') . '/';

		return preg_replace_callback(
			'/(\]\()(<?)([^\s)>]+)/u',
			static function (array $m) use ($origin, $base): string {
				$url = $m[3];

				if (
					$url[0] === '#'
					|| str_starts_with($url, '//')
					|| preg_match('/^[a-z][a-z0-9+.\-]*:/i', $url) === 1
				) {
					return $m[0];
				}

				return $m[1] . $m[2] . ($url[0] === '/' ? $origin . $url : $base . $url);
			},
			$markdown
		) ?? $markdown;
	}

	/**
	 * The configured collection an item belongs to (the first of its collections).
	 *
	 * @param   ItemRow  $row  The item.
	 *
	 * @return  Collection|null
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private function collectionOf(ItemRow $row): ?Collection
	{
		foreach ($row->collections as $name) {
			if (isset($this->collections[$name])) {
				return $this->collections[$name];
			}
		}

		return null;
	}

	/**
	 * A UTC database datetime as a local date.
	 *
	 * @param   string  $utc  'Y-m-d H:i:s' in UTC.
	 *
	 * @return  string|null
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private function localDate(string $utc): ?string
	{
		if (preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}( [0-9]{2}:[0-9]{2}:[0-9]{2})?$/', $utc) !== 1 || str_starts_with($utc, '0000')) {
			return null;
		}

		try {
			return (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->setTimezone($this->tz)->format('Y-m-d');
		} catch (\Throwable) {
			return null;
		}
	}
}
