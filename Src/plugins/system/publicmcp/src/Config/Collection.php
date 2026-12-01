<?php

/**
 * @package     Public MCP
 * @subpackage  plg_system_publicmcp
 *
 * @copyright   (C) 2026 Hans Kuijpers <https://hkweb.nl>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace HKweb\Plugin\System\PublicMcp\Config;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * One collection: a named set of categories that the endpoint exposes.
 *
 * @since  __DEPLOY_VERSION__
 */
final class Collection
{
	/**
	 * @param   string             $name                  Machine name, ^[a-z][a-z0-9_]{0,31}$.
	 * @param   string             $title                 Human title.
	 * @param   string             $description           Text that the AI client reads.
	 * @param   string             $type                  'articles' or 'events'.
	 * @param   list<int>          $categoryIds           Category ids.
	 * @param   bool               $includeSubcategories  Whether subcategories belong to it.
	 * @param   list<string>       $exposedFields         Names of custom fields that may leave the site.
	 * @param   list<int>          $tagGroupParentIds     Parent tag ids; their children are the filter values.
	 * @param   EventMapping|null  $event                 Agenda mapping, only for 'events'.
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function __construct(
		public readonly string $name,
		public readonly string $title,
		public readonly string $description,
		public readonly string $type,
		public readonly array $categoryIds,
		public readonly bool $includeSubcategories,
		public readonly array $exposedFields,
		public readonly array $tagGroupParentIds,
		public readonly ?EventMapping $event
	) {
	}
}
