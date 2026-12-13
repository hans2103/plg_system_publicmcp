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
 * @since  26.49.1
 */
final class ListCollectionsTool extends AbstractTool
{
	/**
	 * @inheritDoc
	 *
	 * @since   26.49.1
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
	public function title(): string
	{
		return 'List collections';
	}

	/**
	 * @inheritDoc
	 *
	 * @since   26.49.1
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
	 * @since   26.49.1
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
	public function outputSchema(): ?array
	{
		return [
			'type'       => 'object',
			'properties' => [
				'collections' => [
					'type'  => 'array',
					'items' => [
						'type'       => 'object',
						'properties' => [
							'name'        => ['type' => 'string', 'description' => 'The name to pass as collection.'],
							'title'       => ['type' => 'string'],
							'description' => ['type' => 'string'],
							'type'        => ['type' => 'string', 'enum' => ['articles', 'events']],
							'tag_groups'  => [
								'type'        => 'array',
								'description' => 'Tag groups that filter an events collection.',
								'items'       => [
									'type'       => 'object',
									'properties' => [
										'alias' => ['type' => 'string'],
										'title' => ['type' => 'string'],
										'tags'  => [
											'type'  => 'array',
											'items' => [
												'type'       => 'object',
												'properties' => [
													'alias' => ['type' => 'string', 'description' => 'The alias to pass in tags.'],
													'title' => ['type' => 'string'],
												],
												'required'   => ['alias', 'title'],
											],
										],
									],
									'required'   => ['alias', 'title', 'tags'],
								],
							],
						],
						'required'   => ['name', 'title', 'description', 'type', 'tag_groups'],
					],
				],
			],
			'required'   => ['collections'],
		];
	}

	/**
	 * @inheritDoc
	 *
	 * @since   26.49.1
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
	 * @since   26.49.1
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
