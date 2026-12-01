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
	 * Counts a request (or $cost units of work) and tells whether it may pass. Refused work is not counted.
	 *
	 * @param   string  $ip    The client IP address.
	 * @param   int     $now   The current Unix time.
	 * @param   int     $cost  Units to charge, at least 1 (e.g. the extra tool calls of a batch).
	 *
	 * @return  boolean
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function allow(string $ip, int $now, int $cost = 1): bool
	{
		if ($this->perMinute <= 0) {
			return true;
		}

		$cost   = max(1, $cost);
		$key    = 'ip_' . hash('sha256', $this->bucketOf($ip));
		$window = intdiv($now, 60);

		// A broken cache must never lock visitors out: fail open.
		try {
			$stored = ($this->load)($key);
			$count  = 0;

			if (\is_array($stored) && ($stored['window'] ?? null) === $window && \is_int($stored['count'] ?? null)) {
				$count = $stored['count'];
			}

			if ($count + $cost > $this->perMinute) {
				return false;
			}

			($this->store)($key, ['window' => $window, 'count' => $count + $cost]);
		} catch (\Throwable) {
			return true;
		}

		return true;
	}

	/**
	 * Returns the string a client is counted under: the address for IPv4, the /64 prefix for IPv6.
	 *
	 * @param   string  $ip  The client IP address.
	 *
	 * @return  string
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private function bucketOf(string $ip): string
	{
		$packed = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? inet_pton($ip) : false;

		if ($packed === false || \strlen($packed) !== 16) {
			return $ip;
		}

		// An IPv4-mapped address (::ffff:a.b.c.d) counts as that IPv4 address.
		if (str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
			return (string) inet_ntop(substr($packed, 12));
		}

		return 'v6:' . bin2hex(substr($packed, 0, 8));
	}
}
