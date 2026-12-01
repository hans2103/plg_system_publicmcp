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
 * get_item: one item in full, with its text as Markdown and the exposed fields.
 *
 * @since  __DEPLOY_VERSION__
 */
final class GetItemTool extends AbstractTool
{
	/**
	 * @inheritDoc
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function name(): string
	{
		return 'get_item';
	}

	/**
	 * @inheritDoc
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function description(): string
	{
		return 'Returns one item in full by its id (from search or list_items): title, URL, dates, tags, '
			. 'the text as Markdown and the published extra fields.';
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
				'id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'The item id.'],
			],
			'required'             => ['id'],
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
		$id = self::integer($arguments['id'] ?? null);

		if ($id === null || $id < 1) {
			throw new ToolException($this->ctx->t('ERROR_INVALID_ID'));
		}

		$collections = array_values($this->ctx->collections);
		$row         = $collections === [] ? null : $this->ctx->source()->find($collections, $id);

		if ($row === null) {
			throw new ToolException($this->ctx->t('ERROR_NOT_FOUND'));
		}

		$names = [];

		foreach ($row->collections as $name) {
			$names = array_merge($names, $this->ctx->collections[$name]->exposedFields ?? []);
		}

		$item = $this->ctx->presenter->detail($row, $this->ctx->source()->fieldLabels(array_values(array_unique($names))));
		$text = ItemPresenter::line($item);

		foreach ($item['fields'] as $label => $value) {
			$text .= "\n- " . $label . ': ' . (\is_array($value) ? implode(', ', $value) : $value);
		}

		if ($item['text'] !== '') {
			$text .= "\n\n" . $item['text'];
		}

		return new ToolResult($text, $item);
	}
}
