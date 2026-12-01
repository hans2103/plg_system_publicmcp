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
 * One page of results.
 *
 * @since  __DEPLOY_VERSION__
 */
final class Page
{
	/**
	 * @param   list<ItemRow>  $items       The items on this page.
	 * @param   string|null    $nextCursor  base64 of the next offset, or null on the last page.
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function __construct(
		public readonly array $items,
		public readonly ?string $nextCursor
	) {
	}
}
