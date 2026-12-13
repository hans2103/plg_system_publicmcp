<?php

/**
 * @package     Public MCP
 * @subpackage  plg_system_publicmcp
 *
 * @copyright   (C) 2026 Hans Kuijpers <https://hkweb.nl>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace HKweb\Plugin\System\PublicMcp\Content;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * One guest-visible article as read from the database (raw, nothing rendered).
 *
 * @since  26.49.1
 */
final class ItemRow
{
	/**
	 * @param   int                                    $id           Article id.
	 * @param   string                                 $title        Title.
	 * @param   string                                 $alias        Alias.
	 * @param   int                                    $catid        Category id.
	 * @param   string                                 $language     Language code or '*'.
	 * @param   string                                 $introtext    Raw intro text.
	 * @param   string                                 $fulltext     Raw full text.
	 * @param   string                                 $created      UTC, 'Y-m-d H:i:s'.
	 * @param   string|null                            $publishUp    UTC, or null.
	 * @param   string                                 $modified     UTC.
	 * @param   string                                 $metadesc     Meta description.
	 * @param   array<string, string|list<string>>     $fieldValues  Field name => raw value (a list when
	 *                                                               the field holds several values). Only
	 *                                                               the exposed and event-mapped fields of
	 *                                                               the collections the item belongs to.
	 * @param   list<array{id: int, alias: string, title: string, parent_id: int}>  $tags  Published, guest-accessible tags.
	 * @param   list<string>                           $collections  Names of the requested collections the item is in.
	 * @param   array<string, array{type: string, params: array<string, mixed>}>  $fieldMeta  Field name => its
	 *                                                               type and decoded fieldparams, for the
	 *                                                               fields in $fieldValues.
	 * @param   string                                 $images       The raw images column (JSON with image_intro etc.).
	 *
	 * @since   26.49.1
	 */
	public function __construct(
		public readonly int $id,
		public readonly string $title,
		public readonly string $alias,
		public readonly int $catid,
		public readonly string $language,
		public readonly string $introtext,
		public readonly string $fulltext,
		public readonly string $created,
		public readonly ?string $publishUp,
		public readonly string $modified,
		public readonly string $metadesc,
		public readonly array $fieldValues,
		public readonly array $tags,
		public readonly array $collections = [],
		public readonly array $fieldMeta = [],
		public readonly string $images = ''
	) {
	}
}
