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
 * search: a keyword in the title, text or meta description, in one or all collections.
 *
 * @since  __DEPLOY_VERSION__
 */
final class SearchTool extends AbstractTool
{
	/**
	 * @inheritDoc
	 *
	 * @since   __DEPLOY_VERSION__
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
	public function description(): string
	{
		return 'Searches the public content of this site for a word or phrase (title, text and description), '
			. 'newest first. Returns title, date, short summary and URL per item. Past events are included. '
			. 'Use get_item with the id for the full text.';
	}

	/**
	 * @inheritDoc
	 *
	 * @since   __DEPLOY_VERSION__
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
					'description' => 'Word or phrase to look for.',
				],
				'collection' => $this->collectionSchema('Only this collection (see list_collections). Default: all.'),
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
		$limit       = $this->limit($arguments['limit'] ?? null);
		$offset      = $this->offset($arguments['cursor'] ?? null);

		$page = $collections === []
			? new Page([], null)
			: $this->ctx->source()->search($collections, $query, $limit, $offset);

		return $this->listResult($page);
	}
}
