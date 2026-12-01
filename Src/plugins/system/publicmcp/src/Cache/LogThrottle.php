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
 * Lets each distinct failure through once per period: a failure that repeats on every request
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
	 * The throttle key of a failure: what failed, the exception class and where it was thrown. The
	 * message is left out on purpose: one that echoes client input (a database error quoting the
	 * search term) would otherwise mint a new key, and a log line, per request.
	 *
	 * @param   string      $what  What failed.
	 * @param   \Throwable  $e     The failure.
	 *
	 * @return  string
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public static function keyFor(string $what, \Throwable $e): string
	{
		return $what . '|' . $e::class . '|' . $e->getFile() . ':' . $e->getLine();
	}

	/**
	 * Tells whether a failure may be logged now, and remembers that it was.
	 *
	 * @param   string  $key  The throttle key (see keyFor()).
	 *
	 * @return  boolean
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function allow(string $key): bool
	{
		$key = sha1($key);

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
