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
 * How an events collection maps article data to agenda data.
 *
 * @since  __DEPLOY_VERSION__
 */
final class EventMapping
{
	/**
	 * @param   string        $startSource     'created', 'publish_up' or 'field:<name>'.
	 * @param   string|null   $endDateField    Custom field with the end date, or null.
	 * @param   string|null   $startTimeField  Custom field with the start time (text), or null.
	 * @param   string|null   $endTimeField    Custom field with the end time (text), or null.
	 * @param   list<string>  $locationFields  Custom fields that hold the location.
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function __construct(
		public readonly string $startSource,
		public readonly ?string $endDateField,
		public readonly ?string $startTimeField,
		public readonly ?string $endTimeField,
		public readonly array $locationFields
	) {
	}
}
