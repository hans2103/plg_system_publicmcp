<?php

/**
 * @package     Public MCP
 * @subpackage  plg_system_publicmcp
 *
 * @copyright   (C) 2026 Hans Kuijpers <https://hkweb.nl>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace HKweb\Plugin\System\PublicMcp\Content;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use League\HTMLToMarkdown\Converter\ImageConverter;
use League\HTMLToMarkdown\ElementInterface;

/**
 * Image converter whose alt text shows &, ", < and > as characters instead of entities.
 *
 * The library writes alt="R &amp; B" as ![R &amp; B](...). Brackets, backslashes, backticks, * and _
 * keep their numeric entities: those would end the alt text or start emphasis. The title (between
 * double quotes) is left as the library writes it.
 *
 * @since  __DEPLOY_VERSION__
 */
final class PlainImageConverter extends ImageConverter
{
	/**
	 * @param   ElementInterface  $element  The img element.
	 *
	 * @return  string
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function convert(ElementInterface $element): string
	{
		$markdown = parent::convert($element);

		// The alt text holds no literal ] (the library writes &#93;), so the first ] ends it.
		return preg_replace_callback(
			'/^!\[([^\]]*)\]/',
			static fn (array $m): string => '![' . PlainTextConverter::decode($m[1]) . ']',
			$markdown
		) ?? $markdown;
	}
}
