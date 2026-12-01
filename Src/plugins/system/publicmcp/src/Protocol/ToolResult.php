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
 * The outcome of a tool call: text for humans plus structured data for machines.
 *
 * @since  __DEPLOY_VERSION__
 */
final class ToolResult
{
	/**
	 * @param   string                $text        Human-readable text.
	 * @param   array<string, mixed>  $structured  Machine-readable data (structuredContent).
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function __construct(public readonly string $text, public readonly array $structured)
	{
	}
}
