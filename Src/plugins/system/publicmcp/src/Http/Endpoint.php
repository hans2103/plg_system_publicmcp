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

use HKweb\Plugin\System\PublicMcp\Protocol\JsonRpc;

/**
 * Guarded request flow: offline check, rate limit, then serve. Any failure becomes a JSON-RPC internal
 * error (HTTP 500, no exception text), never an HTML error page; the failure itself goes to the
 * error callback (the log). No Joomla dependency.
 *
 * @since  __DEPLOY_VERSION__
 */
final class Endpoint
{
	/** @var  callable(): bool */
	private $allow;

	/** @var  callable(): HttpResponse */
	private $serve;

	/** @var  callable(\Throwable): void|null */
	private $onError;

	/**
	 * @param   callable       $allow    Returns false when the client is over the rate limit.
	 * @param   callable       $serve    Returns the HttpResponse for the request.
	 * @param   callable|null  $onError  fn(\Throwable): void, told about a failure that became a 500.
	 * @param   boolean        $offline  Whether the site is offline: then nothing is served (503).
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function __construct(callable $allow, callable $serve, ?callable $onError = null, private readonly bool $offline = false)
	{
		$this->allow   = $allow;
		$this->serve   = $serve;
		$this->onError = $onError;
	}

	/**
	 * Runs the flow.
	 *
	 * @return  HttpResponse
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function run(): HttpResponse
	{
		if ($this->offline) {
			return HttpResponse::error(503, -32000, 'The site is offline for maintenance; retry later', ['Retry-After' => '300']);
		}

		try {
			if (!($this->allow)()) {
				return HttpResponse::error(429, -32000, 'Rate limit exceeded; retry in 60 seconds', ['Retry-After' => '60']);
			}

			return ($this->serve)();
		} catch (\Throwable $e) {
			if ($this->onError !== null) {
				try {
					($this->onError)($e);
				} catch (\Throwable) {
					// Reporting must never break the answer.
				}
			}

			return HttpResponse::error(500, JsonRpc::INTERNAL_ERROR, 'Internal error');
		}
	}
}
