<?php

/**
 * @package     Public MCP
 * @subpackage  pkg_publicmcp
 *
 * @copyright   (C) 2026 Hans Kuijpers <https://hkweb.nl>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

use Joomla\CMS\Cache\CacheControllerFactoryInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Installer\InstallerAdapter;
use Joomla\CMS\Language\Text;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Installation script for the Public MCP package.
 *
 * @since  __DEPLOY_VERSION__
 */
class Pkg_PublicmcpInstallerScript
{
	/**
	 * Minimum Joomla version required to install the package.
	 *
	 * @var    string
	 * @since  __DEPLOY_VERSION__
	 */
	protected $minimumJoomla = '5.3.3';

	/**
	 * Minimum PHP version required to install the package.
	 *
	 * @var    string
	 * @since  __DEPLOY_VERSION__
	 */
	protected $minimumPhp = '8.1.0';

	/**
	 * Checks the PHP and Joomla versions before an install or update.
	 *
	 * @param   string            $type    install, update, discover_install or uninstall
	 * @param   InstallerAdapter  $parent  The class calling this method
	 *
	 * @return  boolean  True to continue
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function preflight(string $type, InstallerAdapter $parent): bool
	{
		if ($type === 'uninstall')
		{
			return true;
		}

		if (version_compare(PHP_VERSION, $this->minimumPhp, '<'))
		{
			Factory::getApplication()->enqueueMessage(Text::sprintf('PKG_PUBLICMCP_MIN_PHP', $this->minimumPhp), 'error');

			return false;
		}

		if (version_compare(JVERSION, $this->minimumJoomla, '<'))
		{
			Factory::getApplication()->enqueueMessage(Text::sprintf('PKG_PUBLICMCP_MIN_JOOMLA', $this->minimumJoomla), 'error');

			return false;
		}

		return true;
	}

	/**
	 * Removes the plugin's cache groups (tool results, rate-limit counters, log markers) on uninstall.
	 * The log file administrator/logs/plg_system_publicmcp.php stays: it belongs to the operator.
	 *
	 * @param   InstallerAdapter  $parent  The class calling this method
	 *
	 * @return  void
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function uninstall(InstallerAdapter $parent): void
	{
		foreach (['plg_system_publicmcp', 'plg_system_publicmcp_rate', 'plg_system_publicmcp_log'] as $group)
		{
			try
			{
				Factory::getContainer()->get(CacheControllerFactoryInterface::class)
					->createCacheController('output', ['defaultgroup' => $group, 'caching' => true])
					->clean($group);
			}
			catch (\Throwable $e)
			{
				// A cache that cannot be cleaned must never block the uninstall.
			}
		}
	}
}
