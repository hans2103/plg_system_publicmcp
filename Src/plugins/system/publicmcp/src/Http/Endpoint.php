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
 * Guarded request flow: rate limit, then serve. Any failure becomes a JSON-RPC internal error
 * (HTTP 500, no exception text), never an HTML error page. No Joomla dependency.
 *
 * @since  __DEPLOY_VERSION__
 */
final class Endpoint
{
	/** @var  callable(): bool */
	private $allow;

	/** @var  callable(): HttpResponse */
	private $serve;

	/**
	 * @param   callable  $allow  Returns false when the client is over the rate limit.
	 * @param   callable  $serve  Returns the HttpResponse for the request.
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function __construct(callable $allow, callable $serve)
	{
		$this->allow = $allow;
		$this->serve = $serve;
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
		try {
			if (!($this->allow)()) {
				return new HttpResponse(
					429,
					['Content-Type' => 'application/json', 'Cache-Control' => 'no-store', 'Retry-After' => '60'],
					JsonRpc::encode(JsonRpc::error(null, -32000, 'Rate limit exceeded; retry in 60 seconds'))
				);
			}

			return ($this->serve)();
		} catch (\Throwable) {
			return new HttpResponse(
				500,
				['Content-Type' => 'application/json', 'Cache-Control' => 'no-store'],
				JsonRpc::encode(JsonRpc::error(null, JsonRpc::INTERNAL_ERROR, 'Internal error'))
			);
		}
	}
}
