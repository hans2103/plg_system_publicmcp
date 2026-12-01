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

use League\HTMLToMarkdown\Converter\TextConverter;
use League\HTMLToMarkdown\ElementInterface;

/**
 * Text node converter that writes &, < and > as the characters a visitor sees.
 *
 * league/html-to-markdown escapes every text node with htmlspecialchars(), so "Bouwen & bouwhal"
 * came out as "Bouwen &amp; bouwhal". A Markdown renderer shows that correctly, but a model reads
 * the raw text. Here &amp; becomes &, and &lt; / &gt; become < / > wherever they cannot start
 * markup. A < before a letter, /, ! or ? could open a tag, comment or autolink, so it keeps its
 * entity (a backslash escape is not safe: the paragraph converter adds its own before "<!--", and
 * text directly inside a div gets no backslash escaping at all). A > that starts the text would open
 * a blockquote: it gets a backslash, or keeps its entity directly inside a div. Code spans and
 * blocks have their own converter and are not touched.
 *
 * @since  __DEPLOY_VERSION__
 */
final class PlainTextConverter extends TextConverter
{
	/**
	 * @param   ElementInterface  $element  The text node.
	 *
	 * @return  string
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function convert(ElementInterface $element): string
	{
		$markdown  = parent::convert($element);
		$isEscaped = ($parent = $element->getParent()) !== null && $parent->getTagName() !== 'div';

		// A > at the start would open a blockquote; every other > is plain text.
		$lead = '';

		if (preg_match('/^\s*&gt;/', $markdown, $m) === 1) {
			$lead     = $isEscaped ? substr($m[0], 0, -4) . '\\>' : $m[0];
			$markdown = substr($markdown, \strlen($m[0]));
		}

		return $lead . self::decode($markdown);
	}

	/**
	 * Decodes the entities the library writes for &, <, > and " in one pass, so "&amp;lt;" (visible
	 * text "&lt;") stays "&lt;". A < before a letter, /, ! or ? keeps its entity (see the class).
	 *
	 * @param   string  $text  Text as escaped by the library.
	 *
	 * @return  string
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public static function decode(string $text): string
	{
		return preg_replace_callback(
			'/&(amp|quot|gt|lt);(?![a-zA-Z\/!?])|&(amp|quot|gt);/',
			static fn (array $m): string => ['amp' => '&', 'quot' => '"', 'gt' => '>', 'lt' => '<'][$m[1] !== '' ? $m[1] : $m[2]],
			$text
		) ?? $text;
	}
}
