<?php

/**
 * @package     Public MCP
 * @subpackage  plg_system_publicmcp
 *
 * @copyright   (C) 2026 Hans Kuijpers <https://hkweb.nl>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace HKweb\Plugin\System\PublicMcp\Http;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Fixed-window rate limiter per IP address. Storage is injected so it stays free of Joomla.
 *
 * @since  __DEPLOY_VERSION__
 */
final class RateLimiter
{
	/** @var  callable(string): ?array */
	private $load;

	/** @var  callable(string, array): void */
	private $store;

	/**
	 * @param   callable  $load       Receives a key, returns the stored array or null.
	 * @param   callable  $store      Receives a key and an array to store.
	 * @param   int       $perMinute  Allowed requests per IP per minute; 0 or less disables the limit.
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function __construct(callable $load, callable $store, private readonly int $perMinute)
	{
		$this->load  = $load;
		$this->store = $store;
	}

	/**
	 * Counts a request and tells whether it may pass.
	 *
	 * @param   string  $ip   The client IP address.
	 * @param   int     $now  The current Unix time.
	 *
	 * @return  boolean
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function allow(string $ip, int $now): bool
	{
		if ($this->perMinute <= 0) {
			return true;
		}

		$key    = 'ip_' . hash('sha256', $ip);
		$window = intdiv($now, 60);
		$stored = ($this->load)($key);
		$count  = 0;

		if (\is_array($stored) && ($stored['window'] ?? null) === $window && \is_int($stored['count'] ?? null)) {
			$count = $stored['count'];
		}

		if ($count >= $this->perMinute) {
			return false;
		}

		($this->store)($key, ['window' => $window, 'count' => $count + 1]);

		return true;
	}
}
