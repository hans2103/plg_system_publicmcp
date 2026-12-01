<?php

/**
 * @package     Public MCP
 * @subpackage  plg_system_publicmcp
 *
 * @copyright   (C) 2026 Hans Kuijpers <https://hkweb.nl>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace HKweb\Plugin\System\PublicMcp\Extension;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\Event\SubscriberInterface;

/**
 * Public MCP: a public, read-only MCP endpoint for Joomla content.
 *
 * @since  26.49.0
 */
final class PublicMcp extends CMSPlugin implements SubscriberInterface
{
	/**
	 * Returns the events this plugin listens to.
	 *
	 * @return  array<string, string>
	 *
	 * @since   26.49.0
	 */
	public static function getSubscribedEvents(): array
	{
		return [
			'onAfterInitialise' => 'onAfterInitialise',
		];
	}

	/**
	 * Entry point of the MCP endpoint; does nothing yet.
	 *
	 * @return  void
	 *
	 * @since   26.49.0
	 */
	public function onAfterInitialise(): void
	{
	}
}
