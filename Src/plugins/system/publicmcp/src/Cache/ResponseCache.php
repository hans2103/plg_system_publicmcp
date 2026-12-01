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
 * Short-lived cache of tool results (serialised strings). Storage is injected (Joomla cache group
 * plg_system_publicmcp in production) so this class has no Joomla dependency. Storage failures fail
 * open: the value is produced again and the error is reported.
 *
 * @since  __DEPLOY_VERSION__
 */
final class ResponseCache
{
	/** Joomla cache group of the tool results. */
	public const GROUP = 'plg_system_publicmcp';

	/** @var  callable(string): mixed */
	private $load;

	/** @var  callable(string, string): void */
	private $store;

	/** @var  callable(): void */
	private $clean;

	/** @var  callable(\Throwable): void|null */
	private $onError;

	/**
	 * @param   callable       $load     Receives a key, returns the stored string (anything else is a miss).
	 * @param   callable       $store    Receives a key and the string to store.
	 * @param   callable       $clean    Empties the whole cache group.
	 * @param   int            $minutes  Lifetime; 0 or less turns caching off.
	 * @param   callable|null  $onError  Told about a storage failure.
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function __construct(callable $load, callable $store, callable $clean, private readonly int $minutes, ?callable $onError = null)
	{
		$this->load    = $load;
		$this->store   = $store;
		$this->clean   = $clean;
		$this->onError = $onError;
	}

	/**
	 * The cache key of a call: sha1(method . json(arguments) . '|' . siteRoot . '|' . language).
	 *
	 * The site root and the language are part of the key because the output depends on them: URLs and
	 * absolutised links follow Uri::root(), which Joomla takes from the request Host header unless
	 * live_site is set, so a request with a foreign Host must never fill the cache for other clients.
	 *
	 * @param   string                $method     The method (tool name).
	 * @param   array<string, mixed>  $arguments  The call arguments (resolved, see CachedTool).
	 * @param   string                $siteRoot   Uri::root() of the request.
	 * @param   string                $language   Active language tag.
	 *
	 * @return  string
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public static function key(string $method, array $arguments, string $siteRoot, string $language): string
	{
		return sha1(
			$method . json_encode($arguments, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)
			. '|' . $siteRoot . '|' . $language
		);
	}

	/**
	 * Returns the cached string for a key, or produces, stores and returns it.
	 * An exception from $produce passes through and nothing is stored.
	 *
	 * @param   string    $key      The key.
	 * @param   callable  $produce  fn(): string.
	 *
	 * @return  string
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function remember(string $key, callable $produce): string
	{
		if ($this->minutes <= 0) {
			return (string) $produce();
		}

		try {
			$cached = ($this->load)($key);

			if (\is_string($cached)) {
				return $cached;
			}
		} catch (\Throwable $e) {
			$this->report($e);
		}

		$value = (string) $produce();

		try {
			($this->store)($key, $value);
		} catch (\Throwable $e) {
			$this->report($e);
		}

		return $value;
	}

	/**
	 * Empties the cache (after content or settings change).
	 *
	 * @return  void
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function clear(): void
	{
		try {
			($this->clean)();
		} catch (\Throwable $e) {
			$this->report($e);
		}
	}

	/**
	 * Passes a storage failure on, never throwing.
	 *
	 * @param   \Throwable  $e  The failure.
	 *
	 * @return  void
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private function report(\Throwable $e): void
	{
		if ($this->onError === null) {
			return;
		}

		try {
			($this->onError)($e);
		} catch (\Throwable) {
			// Reporting must never break a request.
		}
	}
}
