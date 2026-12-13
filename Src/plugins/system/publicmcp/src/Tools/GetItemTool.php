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

use HKweb\Plugin\System\PublicMcp\Content\ItemRow;
use HKweb\Plugin\System\PublicMcp\Protocol\ToolException;
use HKweb\Plugin\System\PublicMcp\Protocol\ToolResult;

/**
 * get_item: one item in full, with its text as Markdown and the exposed fields.
 *
 * @since  26.49.1
 */
final class GetItemTool extends AbstractTool
{
	/**
	 * @inheritDoc
	 *
	 * @since   26.49.1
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
	public function title(): string
	{
		return 'Get item';
	}

	/**
	 * @inheritDoc
	 *
	 * @since   26.49.1
	 */
	public function description(): string
	{
		return 'Returns one item in full, by its id (from search or list_items) or by the URL of its page on this '
			. 'site: title, URL, dates, image, tags, the text as Markdown and the published extra fields.';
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
				'id'  => ['type' => 'integer', 'minimum' => 1, 'description' => 'The item id. Give either id or url.'],
				'url' => [
					'type'        => 'string',
					'maxLength'   => ItemLocator::MAX_LENGTH,
					'description' => 'The URL of the item on this site, for example a link the user pasted.',
				],
			],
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
		return $this->itemSchema([
			'text'   => ['type' => 'string', 'description' => 'The full text as Markdown.'],
			'fields' => [
				'type'                 => 'object',
				'description'          => 'The published extra fields, label => value.',
				'additionalProperties' => ['type' => ['string', 'array'], 'items' => ['type' => 'string']],
			],
		]);
	}

	/**
	 * @inheritDoc
	 *
	 * @since   26.49.1
	 */
	protected function run(array $arguments): ToolResult
	{
		$row = $this->item($arguments['id'] ?? null, $arguments['url'] ?? null);

		if ($row === null) {
			throw new ToolException($this->ctx->t('ERROR_NOT_FOUND'));
		}

		$names = [];

		foreach ($row->collections as $name) {
			$names = array_merge($names, $this->ctx->collections[$name]->exposedFields ?? []);
		}

		$item = $this->ctx->presenter->detail($row, $this->ctx->source()->fieldLabels(array_values(array_unique($names))));
		$text = ItemPresenter::line($item);

		if ($item['modified'] !== null) {
			$text .= "\n- " . $this->ctx->t('LAST_MODIFIED', $item['modified']);
		}

		foreach ($item['fields'] as $label => $value) {
			$text .= "\n- " . $label . ': ' . (\is_array($value) ? implode(', ', $value) : $value);
		}

		if ($item['image'] !== null) {
			$text .= "\n\n" . '![' . strtr($item['image']['alt'], ['[' => '', ']' => '', '\\' => '']) . '](' . $item['image']['url'] . ')';
		}

		if ($item['text'] !== '') {
			$text .= "\n\n" . $item['text'];
		}

		return new ToolResult($text, $item);
	}

	/**
	 * The item an id or a URL points to; an empty url counts as absent.
	 *
	 * @param   mixed  $id   The id argument.
	 * @param   mixed  $url  The url argument.
	 *
	 * @return  ItemRow|null  Null when there is no such visible item.
	 *
	 * @throws  ToolException  Neither or both given, or not valid.
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private function item(mixed $id, mixed $url): ?ItemRow
	{
		$collections = array_values($this->ctx->collections);
		$url         = \is_string($url) ? trim($url) : $url;

		if ($url === null || $url === '') {
			$id = self::integer($id);

			if ($id === null || $id < 1) {
				throw new ToolException($this->ctx->t('ERROR_INVALID_ID'));
			}

			return $collections === [] ? null : $this->ctx->source()->find($collections, $id);
		}

		if ($id !== null) {
			throw new ToolException($this->ctx->t('ERROR_ID_AND_URL'));
		}

		if (!\is_string($url)) {
			throw new ToolException($this->ctx->t('ERROR_INVALID_URL'));
		}

		if ($collections === [] || $this->ctx->locator === null) {
			return null;
		}

		$source = $this->ctx->source();

		try {
			return $this->ctx->locator->find($url, $source, $collections, $this->ctx->presenter->url(...));
		} catch (\InvalidArgumentException) {
			throw new ToolException($this->ctx->t('ERROR_INVALID_URL'));
		}
	}
}
