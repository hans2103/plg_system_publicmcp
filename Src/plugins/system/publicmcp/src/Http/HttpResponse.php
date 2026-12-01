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
 * An HTTP response as the transport decides it; the plugin sends it.
 *
 * @since  __DEPLOY_VERSION__
 */
final class HttpResponse
{
	/**
	 * @param   int                     $status   The HTTP status code.
	 * @param   array<string, string>   $headers  The response headers.
	 * @param   string                  $body     The body (may be empty).
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function __construct(
		public readonly int $status,
		public readonly array $headers,
		public readonly string $body
	) {
	}

	/**
	 * A copy with extra headers (existing ones of the same name are replaced).
	 *
	 * @param   array<string, string>  $headers  The headers to add.
	 *
	 * @return  self
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function withHeaders(array $headers): self
	{
		return $headers === [] ? $this : new self($this->status, array_merge($this->headers, $headers), $this->body);
	}

	/**
	 * A JSON-RPC error answer (no id) with JSON content type and no-store.
	 *
	 * @param   int                    $status   The HTTP status.
	 * @param   int                    $code     The JSON-RPC error code.
	 * @param   string                 $message  The error message.
	 * @param   array<string, string>  $headers  Extra headers.
	 *
	 * @return  self
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public static function error(int $status, int $code, string $message, array $headers = []): self
	{
		return new self(
			$status,
			['Content-Type' => 'application/json', 'Cache-Control' => 'no-store'] + $headers,
			JsonRpc::encode(JsonRpc::error(null, $code, $message))
		);
	}
}
