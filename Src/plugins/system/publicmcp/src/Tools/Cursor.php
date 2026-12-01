<?php

/**
 * @package     Public MCP
 * @subpackage  plg_system_publicmcp
 *
 * @copyright   (C) 2026 Hans Kuijpers <https://hkweb.nl>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace HKweb\Plugin\System\PublicMcp\Tools;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * The opaque paging cursor: base64 of the offset of the next page (as ContentRepository makes it).
 *
 * @since  __DEPLOY_VERSION__
 */
final class Cursor
{
	/** Highest offset a cursor may carry (keeps the SQL offset sane). */
	public const MAX_OFFSET = 100000;

	/**
	 * Encodes an offset.
	 *
	 * @param   int  $offset  Rows to skip, at least 0.
	 *
	 * @return  string
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public static function encode(int $offset): string
	{
		return base64_encode((string) max(0, $offset));
	}

	/**
	 * Decodes a cursor; null or an absent cursor is the first page.
	 *
	 * @param   mixed  $cursor  The cursor argument.
	 *
	 * @return  int  The offset.
	 *
	 * @throws  \InvalidArgumentException  Not a cursor this server made.
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public static function decode(mixed $cursor): int
	{
		if ($cursor === null) {
			return 0;
		}

		if (!\is_string($cursor) || $cursor === '' || \strlen($cursor) > 16) {
			throw new \InvalidArgumentException('Invalid cursor.');
		}

		$decoded = base64_decode($cursor, true);

		if (
			$decoded === false
			|| base64_encode($decoded) !== $cursor
			|| preg_match('/^(?:0|[1-9][0-9]{0,8})$/', $decoded) !== 1
			|| (int) $decoded > self::MAX_OFFSET
		) {
			throw new \InvalidArgumentException('Invalid cursor.');
		}

		return (int) $decoded;
	}
}
