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
use HKweb\Plugin\System\PublicMcp\Protocol\ToolResult;

/**
 * list_collections: the collections with description, type and (for events) the tag groups.
 *
 * @since  __DEPLOY_VERSION__
 */
final class ListCollectionsTool extends AbstractTool
{
	/**
	 * @inheritDoc
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function name(): string
	{
		return 'list_collections';
	}

	/**
	 * @inheritDoc
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function description(): string
	{
		return 'Lists the content collections of this site (for example an agenda of events or news), '
			. 'with their type and, for events, the tag groups and tag aliases you can filter list_items on. '
			. 'Call this first when you do not know the collection names.';
	}

	/**
	 * @inheritDoc
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function inputSchema(): array
	{
		return ['type' => 'object', 'properties' => new \stdClass(), 'additionalProperties' => false];
	}

	/**
	 * @inheritDoc
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	protected function run(array $arguments): ToolResult
	{
		$list  = [];
		$lines = [];

		foreach ($this->ctx->collections as $c) {
			$groups = $c->type === 'events' ? $this->ctx->source()->tagGroups($c) : [];
			$list[] = [
				'name'        => $c->name,
				'title'       => $c->title,
				'description' => $c->description,
				'type'        => $c->type,
				'tag_groups'  => $groups,
			];

			$lines[] = '- **' . $c->title . '** (`' . $c->name . '`, ' . $c->type . ')'
				. ($c->description !== '' ? ': ' . $c->description : '');

			foreach ($groups as $group) {
				$aliases = array_map(static fn (array $t): string => $t['alias'], $group['tags']);
				$lines[] = '  - ' . $group['title'] . ': ' . ($aliases === [] ? '-' : implode(', ', $aliases));
			}
		}

		if ($lines === []) {
			$lines[] = $this->ctx->t('NO_COLLECTIONS');
		}

		return new ToolResult(implode("\n", $lines), ['collections' => $list]);
	}

	/**
	 * The server instructions: the configured description plus one generated line per collection.
	 *
	 * @param   string                     $description  The server_description param.
	 * @param   array<string, Collection>  $collections  The collections.
	 *
	 * @return  string
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public static function instructions(string $description, array $collections): string
	{
		$lines = [];

		foreach ($collections as $c) {
			$line = '- Collection "' . $c->name . '" (' . $c->type . '): ' . $c->title . '.';

			if ($c->description !== '') {
				$line .= ' ' . rtrim($c->description, '.') . '.';
			}

			$line .= $c->type === 'events'
				? ' Upcoming events: list_items with collection "' . $c->name . '" and optional from/to dates and tags.'
				: ' Newest items: list_items with collection "' . $c->name . '".';

			$lines[] = $line;
		}

		$parts = array_values(array_filter([
			trim($description),
			$lines === [] ? '' : "Collections:\n" . implode("\n", $lines) . "\nUse search for a keyword and get_item for the full text of an item.",
		], static fn (string $p): bool => $p !== ''));

		return implode("\n\n", $parts);
	}
}
