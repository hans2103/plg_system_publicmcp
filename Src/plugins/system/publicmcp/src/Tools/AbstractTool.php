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
use HKweb\Plugin\System\PublicMcp\Content\Page;
use HKweb\Plugin\System\PublicMcp\Protocol\ToolException;
use HKweb\Plugin\System\PublicMcp\Protocol\ToolInterface;
use HKweb\Plugin\System\PublicMcp\Protocol\ToolResult;

/**
 * Shared argument checks and failure handling. A ToolException is a message for the user; any
 * other failure is logged and becomes a generic message, so no exception text or path leaks.
 *
 * @since  26.49.1
 */
abstract class AbstractTool implements ToolInterface
{
	/**
	 * @param   ToolContext  $ctx  Shared context.
	 *
	 * @since   26.49.1
	 */
	public function __construct(protected readonly ToolContext $ctx)
	{
	}

	/**
	 * Runs the tool with argument checks and failure containment.
	 *
	 * @param   array<string, mixed>  $arguments  The call arguments.
	 *
	 * @return  ToolResult
	 *
	 * @throws  ToolException  For an error the user should see.
	 *
	 * @since   26.49.1
	 */
	final public function call(array $arguments): ToolResult
	{
		try {
			$allowed = array_keys((array) ($this->inputSchema()['properties'] ?? []));

			foreach (array_keys($arguments) as $name) {
				if (!\in_array($name, $allowed, true)) {
					throw new ToolException($this->ctx->t(
						'ERROR_UNKNOWN_ARGUMENT',
						self::clip((string) $name),
						$allowed === [] ? '-' : implode(', ', $allowed)
					));
				}
			}

			return $this->run($arguments);
		} catch (ToolException $e) {
			throw $e;
		} catch (\Throwable $e) {
			$this->ctx->log($e);

			throw new ToolException($this->ctx->t('ERROR_INTERNAL'));
		}
	}

	/**
	 * The tool's own work, with arguments whose names are known.
	 *
	 * @param   array<string, mixed>  $arguments  The call arguments.
	 *
	 * @return  ToolResult
	 *
	 * @throws  ToolException  For an error the user should see.
	 *
	 * @since   26.49.1
	 */
	abstract protected function run(array $arguments): ToolResult;

	/**
	 * Schema of the limit argument (1..max_results).
	 *
	 * @return  array<string, mixed>
	 *
	 * @since   26.49.1
	 */
	protected function limitSchema(): array
	{
		return [
			'type'        => 'integer',
			'minimum'     => 1,
			'maximum'     => $this->ctx->maxResults,
			'description' => 'Number of results, at most ' . $this->ctx->maxResults . ' (also the default).',
		];
	}

	/**
	 * Schema of a collection argument; lists the names as an enum when there are any.
	 *
	 * @param   string  $description  The description.
	 *
	 * @return  array<string, mixed>
	 *
	 * @since   26.49.1
	 */
	protected function collectionSchema(string $description): array
	{
		$schema = ['type' => 'string', 'description' => $description];
		$names  = array_keys($this->ctx->collections);

		if ($names !== []) {
			$schema['enum'] = $names;
		}

		return $schema;
	}

	/**
	 * Schema of the cursor argument.
	 *
	 * @return  array<string, mixed>
	 *
	 * @since   26.49.1
	 */
	protected function cursorSchema(): array
	{
		return ['type' => 'string', 'description' => 'next_cursor of the previous page, to get the next page.'];
	}

	/**
	 * Output schema of one item (ItemPresenter::listItem()); the event keys are only there for events.
	 *
	 * @param   array<string, array<string, mixed>>  $extra  Properties that are always present on top of it.
	 *
	 * @return  array<string, mixed>
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	protected function itemSchema(array $extra = []): array
	{
		$nullable = ['type' => ['string', 'null']];
		$always   = [
			'id'         => ['type' => 'integer', 'description' => 'The id to pass to get_item.'],
			'title'      => ['type' => 'string'],
			'url'        => ['type' => 'string', 'description' => 'The canonical page, to cite or link to.'],
			'collection' => $nullable,
			'date'       => $nullable + ['description' => 'Local date YYYY-MM-DD: the start of an event, else the publication date.'],
			'modified'   => $nullable + ['description' => 'Local date YYYY-MM-DD of the last change on the site; an old item may be out of date.'],
			'summary'    => ['type' => 'string'],
			'image'      => [
				'type'        => ['object', 'null'],
				'description' => 'The image of the item, when it has one.',
				'properties'  => ['url' => ['type' => 'string'], 'alt' => ['type' => 'string', 'description' => 'Alternative text; can be empty.']],
				'required'    => ['url', 'alt'],
			],
			'tags'       => ['type' => 'array', 'items' => ['type' => 'string']],
		] + $extra;

		return [
			'type'       => 'object',
			'properties' => $always + [
				'start_date' => $nullable,
				'end_date'   => $nullable,
				'start_time' => $nullable + ['description' => 'Free text as entered on the site.'],
				'end_time'   => $nullable + ['description' => 'Free text as entered on the site.'],
				'when'       => ['type' => 'string', 'description' => 'Date and time in words.'],
				'location'   => $nullable,
			],
			'required'   => array_keys($always),
		];
	}

	/**
	 * Output schema of a list result (listResult()).
	 *
	 * @return  array<string, mixed>
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	protected function listSchema(): array
	{
		return [
			'type'       => 'object',
			'properties' => [
				'items'       => ['type' => 'array', 'items' => $this->itemSchema()],
				'next_cursor' => ['type' => ['string', 'null'], 'description' => 'Pass as cursor for the next page; null on the last page.'],
			],
			'required'   => ['items', 'next_cursor'],
		];
	}

	/**
	 * The collection argument.
	 *
	 * @param   mixed  $value  The argument.
	 *
	 * @return  Collection
	 *
	 * @throws  ToolException  Unknown collection (the message lists the valid names).
	 *
	 * @since   26.49.1
	 */
	protected function collection(mixed $value): Collection
	{
		if (\is_string($value) && isset($this->ctx->collections[$value])) {
			return $this->ctx->collections[$value];
		}

		$names = array_keys($this->ctx->collections);

		throw new ToolException($this->ctx->t(
			'ERROR_UNKNOWN_COLLECTION',
			self::clip(\is_scalar($value) ? (string) $value : ''),
			$names === [] ? '-' : implode(', ', $names)
		));
	}

	/**
	 * The limit argument: absent gives max_results, above it is capped.
	 *
	 * @param   mixed  $value  The argument.
	 *
	 * @return  int
	 *
	 * @throws  ToolException  Not a positive integer.
	 *
	 * @since   26.49.1
	 */
	protected function limit(mixed $value): int
	{
		if ($value === null) {
			return $this->ctx->maxResults;
		}

		$int = self::integer($value);

		if ($int === null || $int < 1) {
			throw new ToolException($this->ctx->t('ERROR_INVALID_LIMIT', (string) $this->ctx->maxResults));
		}

		return min($int, $this->ctx->maxResults);
	}

	/**
	 * The cursor argument as an offset; absent or an empty string is the first page.
	 *
	 * @param   mixed  $value  The argument.
	 *
	 * @return  int
	 *
	 * @throws  ToolException  Not a cursor of this server.
	 *
	 * @since   26.49.1
	 */
	protected function offset(mixed $value): int
	{
		if ($value === '') {
			return 0;
		}

		try {
			return Cursor::decode($value);
		} catch (\InvalidArgumentException) {
			throw new ToolException($this->ctx->t('ERROR_INVALID_CURSOR'));
		}
	}

	/**
	 * An optional date argument (YYYY-MM-DD, a real date); an empty string counts as absent.
	 *
	 * @param   string  $name   Argument name (for the message).
	 * @param   mixed   $value  The argument.
	 *
	 * @return  string|null
	 *
	 * @throws  ToolException  Not a valid date.
	 *
	 * @since   26.49.1
	 */
	protected function date(string $name, mixed $value): ?string
	{
		if ($value === null || $value === '') {
			return null;
		}

		if (
			!\is_string($value)
			|| preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/', $value, $m) !== 1
			|| !checkdate((int) $m[2], (int) $m[3], (int) $m[1])
		) {
			throw new ToolException($this->ctx->t('ERROR_INVALID_DATE', $name, self::clip(\is_scalar($value) ? (string) $value : '')));
		}

		return $value;
	}

	/**
	 * Refuses a first day after the last day.
	 *
	 * @param   string|null  $from  First day, from date().
	 * @param   string|null  $to    Last day, from date().
	 *
	 * @return  void
	 *
	 * @throws  ToolException  from is after to.
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	protected function checkOrder(?string $from, ?string $to): void
	{
		if ($from !== null && $to !== null && $from > $to) {
			throw new ToolException($this->ctx->t('ERROR_FROM_AFTER_TO', $from, $to));
		}
	}

	/**
	 * A list result: structured {items, next_cursor} and a Markdown list as text.
	 *
	 * @param   Page    $page      The page.
	 * @param   string  $emptyKey  Message key for a page without items.
	 *
	 * @return  ToolResult
	 *
	 * @since   26.49.1
	 */
	protected function listResult(Page $page, string $emptyKey = 'NO_RESULTS'): ToolResult
	{
		$items = array_map(fn ($row): array => $this->ctx->presenter->listItem($row), $page->items);
		$lines = array_map([ItemPresenter::class, 'line'], $items);

		if ($lines === []) {
			$lines[] = $this->ctx->t($emptyKey);
		}

		if ($page->nextCursor !== null) {
			$lines[] = '';
			$lines[] = $this->ctx->t('MORE_RESULTS', $page->nextCursor);
		}

		return new ToolResult(implode("\n", $lines), ['items' => $items, 'next_cursor' => $page->nextCursor]);
	}

	/**
	 * An integer argument (an int, or a string of digits).
	 *
	 * @param   mixed  $value  The argument.
	 *
	 * @return  int|null  Null when it is not an integer.
	 *
	 * @since   26.49.1
	 */
	protected static function integer(mixed $value): ?int
	{
		if (\is_int($value)) {
			return $value;
		}

		if (\is_float($value) && floor($value) === $value && abs($value) < PHP_INT_MAX) {
			return (int) $value;
		}

		if (\is_string($value) && preg_match('/^[0-9]{1,9}$/', $value) === 1) {
			return (int) $value;
		}

		return null;
	}

	/**
	 * Shortens a value echoed in a message.
	 *
	 * @param   string  $value  The value.
	 *
	 * @return  string
	 *
	 * @since   26.49.1
	 */
	protected static function clip(string $value): string
	{
		$value = preg_replace('/[\x00-\x1F\x7F]/u', '', $value) ?? '';

		return mb_strlen($value) > 40 ? mb_substr($value, 0, 40) . '…' : $value;
	}
}
