<?php

/**
 * @package     Public MCP
 * @subpackage  plg_system_publicmcp
 *
 * @copyright   (C) 2026 Hans Kuijpers <https://hkweb.nl>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace HKweb\Plugin\System\PublicMcp\Cache;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Lets each distinct log message through once per period: a failure that repeats on every request
 * (an invalid configuration, a broken cache) must not flood the log. The marker storage is injected
 * (a Joomla cache group whose lifetime is the period); when it fails the message is logged anyway.
 *
 * @since  __DEPLOY_VERSION__
 */
final class LogThrottle
{
	/** @var  callable(string): bool */
	private $seen;

	/** @var  callable(string): void */
	private $mark;

	/**
	 * @param   callable  $seen  fn(string $key): bool, whether a marker for the key exists.
	 * @param   callable  $mark  fn(string $key): void, stores a marker that expires after the period.
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function __construct(callable $seen, callable $mark)
	{
		$this->seen = $seen;
		$this->mark = $mark;
	}

	/**
	 * Tells whether a message may be logged now, and remembers that it was.
	 *
	 * @param   string  $message  The message.
	 *
	 * @return  boolean
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function allow(string $message): bool
	{
		$key = sha1($message);

		try {
			if (($this->seen)($key)) {
				return false;
			}
		} catch (\Throwable) {
			return true;
		}

		try {
			($this->mark)($key);
		} catch (\Throwable) {
			// A marker that cannot be stored only means the next request logs again.
		}

		return true;
	}
}
