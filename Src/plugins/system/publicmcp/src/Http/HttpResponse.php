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
}
