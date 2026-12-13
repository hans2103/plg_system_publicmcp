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
 * A read-only MCP tool.
 *
 * @since  26.49.1
 */
interface ToolInterface
{
	/**
	 * Unique tool name.
	 *
	 * @return  string
	 *
	 * @since   26.49.1
	 */
	public function name(): string;

	/**
	 * Human-readable title shown to the user.
	 *
	 * @return  string
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function title(): string;

	/**
	 * Description shown to the client.
	 *
	 * @return  string
	 *
	 * @since   26.49.1
	 */
	public function description(): string;

	/**
	 * JSON Schema of the arguments.
	 *
	 * @return  array<string, mixed>
	 *
	 * @since   26.49.1
	 */
	public function inputSchema(): array;

	/**
	 * JSON Schema (type object) of ToolResult::$structured, or null when it is not described. Every
	 * result must match it: clients may validate against it.
	 *
	 * @return  array<string, mixed>|null
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function outputSchema(): ?array;

	/**
	 * Runs the tool.
	 *
	 * @param   array<string, mixed>  $arguments  The call arguments.
	 *
	 * @return  ToolResult
	 *
	 * @throws  ToolException  For an error the user should see.
	 *
	 * @since   26.49.1
	 */
	public function call(array $arguments): ToolResult;
}
