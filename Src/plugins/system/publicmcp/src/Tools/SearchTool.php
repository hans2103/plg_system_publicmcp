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

use HKweb\Plugin\System\PublicMcp\Content\ContentRepository;
use HKweb\Plugin\System\PublicMcp\Content\Page;
use HKweb\Plugin\System\PublicMcp\Protocol\ToolException;
use HKweb\Plugin\System\PublicMcp\Protocol\ToolResult;

/**
 * search: one or more words in the title, text or meta description, in one or all collections.
 *
 * @since  26.49.1
 */
final class SearchTool extends AbstractTool
{
	/**
	 * @inheritDoc
	 *
	 * @since   26.49.1
	 */
	public function name(): string
	{
		return 'search';
	}

	/**
	 * @inheritDoc
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function title(): string
	{
		return 'Search content';
	}

	/**
	 * @inheritDoc
	 *
	 * @since   26.49.1
	 */
	public function description(): string
	{
		return 'Searches the public content of this site (title, text and description). Every word must occur; put '
			. 'a phrase between double quotes. Use a few distinctive words, not a sentence. Title matches come first, '
			. 'then the newest. Returns title, date, short summary and URL per item. Past events are included unless '
			. '"from" is given: pass today as "from" for events that are still to come, soonest first. '
			. 'Use get_item with the id for the full text.';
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
				'query'      => [
					'type'        => 'string',
					'minLength'   => 1,
					'maxLength'   => ContentRepository::MAX_QUERY_LENGTH,
					'description' => 'Words to look for, or a "phrase" between double quotes.',
				],
				'collection' => $this->collectionSchema('Only this collection (see list_collections). Default: all.'),
				'from'       => ['type' => 'string', 'format' => 'date', 'description' => 'First day, YYYY-MM-DD: the date of an event, or the publication date of an article.'],
				'to'         => ['type' => 'string', 'format' => 'date', 'description' => 'Last day, YYYY-MM-DD.'],
				'limit'      => $this->limitSchema(),
				'cursor'     => $this->cursorSchema(),
			],
			'required'             => ['query'],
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
		$query = $arguments['query'] ?? null;
		$query = \is_string($query) ? trim($query) : '';

		if ($query === '' || mb_strlen($query) > ContentRepository::MAX_QUERY_LENGTH) {
			throw new ToolException($this->ctx->t('ERROR_INVALID_QUERY', (string) ContentRepository::MAX_QUERY_LENGTH));
		}

		$collections = ($arguments['collection'] ?? '') !== ''
			? [$this->collection($arguments['collection'])]
			: array_values($this->ctx->collections);
		$from        = $this->date('from', $arguments['from'] ?? null);
		$to          = $this->date('to', $arguments['to'] ?? null);
		$limit       = $this->limit($arguments['limit'] ?? null);
		$offset      = $this->offset($arguments['cursor'] ?? null);

		$this->checkOrder($from, $to);

		$page = $collections === []
			? new Page([], null)
			: $this->ctx->source()->search($collections, $query, $limit, $offset, $from, $to);

		// Only for several words, on the first page: fewer words may still find something.
		$several = $offset === 0 && \count(ContentRepository::searchWords($query)) > 1;

		return $this->listResult($page, $several ? 'NO_RESULTS_ALL_WORDS' : 'NO_RESULTS');
	}
}
