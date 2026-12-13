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
use HKweb\Plugin\System\PublicMcp\Content\FieldFormat;
use HKweb\Plugin\System\PublicMcp\Content\ItemRow;
use HKweb\Plugin\System\PublicMcp\Content\TextRenderer;

/**
 * Turns ItemRows into the output of the tools: list items, the full item and one-line Markdown.
 * Only exposed fields leave; event-mapped fields only through the EventDates keys.
 *
 * @since  26.49.1
 */
final class ItemPresenter
{
	/** @var  callable(ItemRow): string */
	private $url;

	/** @var  callable(string): string */
	private $translate;

	/**
	 * @param   TextRenderer               $renderer     Article text to Markdown.
	 * @param   callable                   $url          fn(ItemRow): string, the absolute SEF URL of the article.
	 * @param   string                     $siteRoot     Absolute site root (Uri::root()), for relative links in the text.
	 * @param   array<string, Collection>  $collections  The configured collections by name.
	 * @param   \DateTimeZone              $tz           Site timezone.
	 * @param   string                     $locale       ICU locale for the "when" line, e.g. nl_NL.
	 * @param   callable|null              $translate    fn(string): string for field labels and option texts
	 *                                                   (Joomla's Text::_); null leaves them as they are.
	 *
	 * @since   26.49.1
	 */
	public function __construct(
		private readonly TextRenderer $renderer,
		callable $url,
		private readonly string $siteRoot,
		private readonly array $collections,
		private readonly \DateTimeZone $tz,
		private readonly string $locale,
		?callable $translate = null
	) {
		$this->url       = $url;
		$this->translate = $translate ?? static fn (string $text): string => $text;
	}

	/**
	 * An item as it appears in a list.
	 *
	 * Keys: id, title, url, collection, date, modified, summary, image, tags (aliases); for events also start_date,
	 * end_date, start_time, end_time, when and location. `date` is the local start date of an event
	 * (null when the event has no usable start) or the local publication date of an article.
	 *
	 * @param   ItemRow  $row  The item.
	 *
	 * @return  array<string, mixed>
	 *
	 * @since   26.49.1
	 */
	public function listItem(ItemRow $row): array
	{
		$collection = $this->collectionOf($row);
		$summary    = $this->renderer->summary($row);

		$item = [
			'id'         => $row->id,
			'title'      => trim($row->title),
			'url'        => $this->url($row),
			'collection' => $collection?->name,
			'date'       => $this->localDate($row->publishUp ?? $row->created),
			'modified'   => $this->localDate($row->modified),
			'summary'    => $summary !== '' ? $summary : trim($row->metadesc),
			'image'      => $this->image($row),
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
	 * The absolute SEF URL of an item.
	 *
	 * @param   ItemRow  $row  The item.
	 *
	 * @return  string
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function url(ItemRow $row): string
	{
		return ($this->url)($row);
	}

	/**
	 * The intro image of an item, else its full-text image, with the alt text.
	 *
	 * @param   ItemRow  $row  The item.
	 *
	 * @return  array{url: string, alt: string}|null  Null without a usable image.
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private function image(ItemRow $row): ?array
	{
		$images = json_decode($row->images, true);

		foreach (\is_array($images) ? ['image_intro', 'image_fulltext'] : [] as $key) {
			$path = \is_string($images[$key] ?? null) ? self::mediaPath($images[$key]) : '';
			$url  = $this->imageUrl(str_replace(' ', '%20', $path));

			if ($url !== null) {
				$alt = $images[$key . '_alt'] ?? '';

				return ['url' => $url, 'alt' => \is_string($alt) ? trim(preg_replace('/\s+/u', ' ', $alt) ?? '') : ''];
			}
		}

		return null;
	}

	/**
	 * The full item: the list item plus `text` (Markdown, relative links made absolute) and `fields`
	 * (the collection's exposed fields that have a value, keyed by their translated label; always an
	 * object). Field values are made readable by type, see fieldValue().
	 *
	 * @param   ItemRow               $row     The item.
	 * @param   array<string, string>  $labels  Field name => label (may be a language constant).
	 *
	 * @return  array<string, mixed>
	 *
	 * @since   26.49.1
	 */
	public function detail(ItemRow $row, array $labels): array
	{
		$item       = $this->listItem($row);
		$collection = $this->collectionOf($row);
		$fields     = [];

		foreach ($collection?->exposedFields ?? [] as $name) {
			$value = $this->fieldValue($row->fieldValues[$name] ?? null, $row->fieldMeta[$name] ?? null);

			if ($value === null) {
				continue;
			}

			$label = trim($labels[$name] ?? '');
			$label = $label !== '' ? trim(($this->translate)($label)) : '';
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
	 * A stored field value as readable text, by field type:
	 * - calendar: local date (or local date and time with showtime), converted from UTC;
	 * - list, radio, checkboxes: the option text instead of the stored value;
	 * - editor: Markdown through the article-text pipeline, links made absolute;
	 * - media, imagelist: the absolute URL of the image (omitted when not http(s) or relative);
	 * - user, usergrouplist, subform, repeatable: omitted (ids or structures, not text);
	 * - anything else: the trimmed text, but never a raw JSON object or array.
	 * Null when nothing readable is left.
	 *
	 * @param   string|list<string>|null                                $raw   The stored value(s).
	 * @param   array{type: string, params: array<string, mixed>}|null  $meta  Field type and fieldparams.
	 *
	 * @return  string|list<string>|null
	 *
	 * @since   26.49.1
	 */
	public function fieldValue(string|array|null $raw, ?array $meta): string|array|null
	{
		$type   = strtolower($meta['type'] ?? 'text');
		$params = $meta['params'] ?? [];

		if (\in_array($type, ['user', 'usergrouplist', 'subform', 'repeatable'], true)) {
			return null;
		}

		$values = [];

		foreach (\is_array($raw) ? $raw : [$raw] as $one) {
			$one = $one === null ? '' : trim((string) $one);

			if ($one === '') {
				continue;
			}

			$text = match ($type) {
				'calendar'                       => FieldFormat::localDateTime($one, true, $this->tz, !empty($params['showtime'])),
				'list', 'radio', 'checkboxes'    => $this->optionText($one, $params),
				'editor'                         => self::absolutise($this->renderer->htmlToMarkdown($one), $this->siteRoot),
				'media'                          => $this->imageUrl(self::mediaPath($one)),
				'imagelist'                      => $one === '-1' ? null : $this->imageUrl(
					'images/' . trim((string) ($params['directory'] ?? ''), '/') . '/' . $one
				),
				default                          => self::isJsonStructure($one) ? null : $one,
			};

			if ($text !== null && trim($text) !== '') {
				$values[] = trim($text);
			}
		}

		if ($values === []) {
			return null;
		}

		return \is_array($raw) ? $values : $values[0];
	}

	/**
	 * The (translated) option text of a stored list/radio/checkboxes value; the value itself when no
	 * option has it.
	 *
	 * @param   string                $value   The stored value.
	 * @param   array<string, mixed>  $params  The fieldparams.
	 *
	 * @return  string
	 *
	 * @since   26.49.1
	 */
	private function optionText(string $value, array $params): string
	{
		foreach ((array) ($params['options'] ?? []) as $option) {
			if (\is_array($option) && (string) ($option['value'] ?? '') === $value && trim((string) ($option['name'] ?? '')) !== '') {
				return ($this->translate)(trim((string) $option['name']));
			}
		}

		return $value;
	}

	/**
	 * The image path of a media field value: Joomla 4+ stores {"imagefile": "images/x.jpg#joomlaImage://...", ...},
	 * older values are a plain path. The #joomlaImage suffix is dropped.
	 *
	 * @param   string  $value  The stored value.
	 *
	 * @return  string
	 *
	 * @since   26.49.1
	 */
	private static function mediaPath(string $value): string
	{
		$decoded = str_starts_with($value, '{') ? json_decode($value, true) : null;
		$path    = \is_array($decoded) ? (string) ($decoded['imagefile'] ?? '') : $value;
		$hash    = strpos($path, '#');

		return trim($hash === false ? $path : substr($path, 0, $hash));
	}

	/**
	 * The absolute URL of an image path: relative paths against the site root, http(s) URLs as they
	 * are; anything else (another scheme, JSON) is null.
	 *
	 * @param   string  $path  The path or URL.
	 *
	 * @return  string|null
	 *
	 * @since   26.49.1
	 */
	private function imageUrl(string $path): ?string
	{
		if ($path === '' || str_starts_with($path, '{') || str_starts_with($path, '[') || preg_match('/[\s<>"]/', $path) === 1) {
			return null;
		}

		if (preg_match('/^([a-z][a-z0-9+.\-]*):/i', $path, $m) === 1) {
			return \in_array(strtolower($m[1]), ['http', 'https'], true) ? $path : null;
		}

		if (str_starts_with($path, '//')) {
			return null;
		}

		$absolute = self::absolutise('[x](' . $path . ')', $this->siteRoot);

		return preg_match('/^\[x\]\((.+)\)$/', $absolute, $m) === 1 && $m[1] !== $path ? $m[1] : null;
	}

	/**
	 * Tells whether a text is a JSON object or array (a structure stored by a field type we do not know).
	 *
	 * @param   string  $text  The text.
	 *
	 * @return  boolean
	 *
	 * @since   26.49.1
	 */
	private static function isJsonStructure(string $text): bool
	{
		if (!str_starts_with($text, '{') && !str_starts_with($text, '[')) {
			return false;
		}

		json_decode($text);

		return json_last_error() === JSON_ERROR_NONE;
	}

	/**
	 * One Markdown list line: title, when (or date, left out when unknown), location, url.
	 *
	 * @param   array<string, mixed>  $item  From listItem().
	 *
	 * @return  string
	 *
	 * @since   26.49.1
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
	 * @since   26.49.1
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
	 * @since   26.49.1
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
	 * @since   26.49.1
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
