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

use HKweb\Plugin\System\PublicMcp\Protocol\ToolException;
use HKweb\Plugin\System\PublicMcp\Protocol\ToolResult;

/**
 * list_items: upcoming events (from/to, tags) or the newest articles (from/to on the publication date).
 *
 * @since  26.49.1
 */
final class ListItemsTool extends AbstractTool
{
	/** Most tags one call may filter on. */
	private const MAX_TAGS = 20;

	/**
	 * @inheritDoc
	 *
	 * @since   26.49.1
	 */
	public function name(): string
	{
		return 'list_items';
	}

	/**
	 * @inheritDoc
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function title(): string
	{
		return 'List items';
	}

	/**
	 * @inheritDoc
	 *
	 * @since   26.49.1
	 */
	public function description(): string
	{
		return 'Lists the items of one collection. For an events collection: upcoming events in date order, '
			. 'from today unless "from" is given, optionally up to "to" and filtered on tag aliases '
			. '(any tag within a group, all groups combined). For an articles collection: newest first; '
			. '"from"/"to" filter on the publication date. Dates are local dates (YYYY-MM-DD).';
	}

	/**
	 * @inheritDoc
	 *
	 * @since   26.49.1
	 */
	public function inputSchema(): array
	{
		return [
			'type'                 => 'object',
			'properties'           => [
				'collection' => $this->collectionSchema('The collection (see list_collections).'),
				'from'       => ['type' => 'string', 'format' => 'date', 'description' => 'First day, YYYY-MM-DD (events: default today).'],
				'to'         => ['type' => 'string', 'format' => 'date', 'description' => 'Last day, YYYY-MM-DD.'],
				'tags'       => [
					'type'        => 'array',
					'items'       => ['type' => 'string'],
					'maxItems'    => self::MAX_TAGS,
					'description' => 'Events only: tag aliases from list_collections.',
				],
				'limit'      => $this->limitSchema(),
				'cursor'     => $this->cursorSchema(),
			],
			'required'             => ['collection'],
			'additionalProperties' => false,
		];
	}

	/**
	 * @inheritDoc
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function outputSchema(): ?array
	{
		return $this->listSchema();
	}

	/**
	 * @inheritDoc
	 *
	 * @since   26.49.1
	 */
	protected function run(array $arguments): ToolResult
	{
		$c      = $this->collection($arguments['collection'] ?? null);
		$from   = $this->date('from', $arguments['from'] ?? null);
		$to     = $this->date('to', $arguments['to'] ?? null);
		$tags   = $this->tags($arguments['tags'] ?? null);
		$limit  = $this->limit($arguments['limit'] ?? null);
		$offset = $this->offset($arguments['cursor'] ?? null);

		if ($c->type === 'events') {
			$from ??= $this->ctx->today();
		} elseif ($tags !== []) {
			throw new ToolException($this->ctx->t('ERROR_TAGS_EVENTS_ONLY', $c->name));
		}

		$this->checkOrder($from, $to);

		if ($tags !== []) {
			$valid   = [];

			foreach ($this->ctx->source()->tagGroups($c) as $group) {
				foreach ($group['tags'] as $tag) {
					$valid[] = $tag['alias'];
				}
			}

			$unknown = array_values(array_diff($tags, $valid));

			if ($unknown !== []) {
				throw new ToolException($this->ctx->t(
					'ERROR_UNKNOWN_TAG',
					implode(', ', array_map([self::class, 'clip'], $unknown)),
					$valid === [] ? '-' : implode(', ', $valid)
				));
			}
		}

		$page = $c->type === 'events'
			? $this->ctx->source()->upcoming($c, (string) $from, $to, $tags, $limit, $offset)
			: $this->ctx->source()->latest($c, $from, $to, $limit, $offset);

		return $this->listResult($page);
	}

	/**
	 * The tags argument: a list of strings.
	 *
	 * @param   mixed  $value  The argument.
	 *
	 * @return  list<string>
	 *
	 * @throws  ToolException  Not a list of strings, or too many.
	 *
	 * @since   26.49.1
	 */
	private function tags(mixed $value): array
	{
		if ($value === null) {
			return [];
		}

		if (!\is_array($value) || !array_is_list($value) || \count($value) > self::MAX_TAGS) {
			throw new ToolException($this->ctx->t('ERROR_INVALID_TAGS', (string) self::MAX_TAGS));
		}

		foreach ($value as $tag) {
			if (!\is_string($tag) || trim($tag) === '') {
				throw new ToolException($this->ctx->t('ERROR_INVALID_TAGS', (string) self::MAX_TAGS));
			}
		}

		return array_values(array_unique(array_map('trim', $value)));
	}
}
