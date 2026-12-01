<?php

/**
 * @package     Public MCP
 * @subpackage  plg_system_publicmcp
 *
 * @copyright   (C) 2026 Hans Kuijpers <https://hkweb.nl>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace HKweb\Plugin\System\PublicMcp\Protocol;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * MCP-specific JSON-RPC error codes (revision 2026-07-28).
 *
 * @since  __DEPLOY_VERSION__
 */
final class McpError
{
	/** The MCP-Protocol-Version, Mcp-Method or Mcp-Name header is missing or does not match the body. */
	public const HEADER_MISMATCH = -32020;

	/** The requested protocol version is not supported. */
	public const UNSUPPORTED_VERSION = -32022;
}
