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

use League\HTMLToMarkdown\Converter\TableConverter;
use League\HTMLToMarkdown\HtmlConverter;

/**
 * Turns the raw text of an article into Markdown (and a plain-text summary) without Joomla.
 *
 * Order: a site listener may supply the HTML; otherwise introtext and fulltext are used. Plugin tags
 * such as {loadposition x} are removed. Only when allowed content plugins are configured does the
 * injected runner execute them. Then the HTML is sanitised (comments, unsafe link and image targets)
 * and converted. Script, style, iframe and form content never reaches the output.
 *
 * @since  __DEPLOY_VERSION__
 */
final class TextRenderer
{
	/** Plugin tags like {loadposition banner}, {field 12} or {gallery folder="a"}. */
	private const PLUGIN_TAG = '/\{[a-z][^{}\n]{0,200}\}/i';

	/** URL schemes that survive in links and images; a value without a scheme (relative) survives too. */
	private const SAFE_SCHEMES = ['http', 'https', 'mailto', 'tel'];

	/**
	 * @param   callable  $prepareEvent         fn(ItemRow): ?string. Dispatches the prepare event and returns the HTML a listener set, or null.
	 * @param   callable  $runContentPlugins    fn(string $html, ItemRow): string. Runs the allowlisted content plugins.
	 * @param   boolean   $hasAllowedPlugins    Whether any content plugin is allowed; when false the runner is never called.
	 * @param   callable|null  $onError         fn(\Throwable): void. Told about a listener or plugin that threw; the text falls back, the call goes on.
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function __construct(
		private readonly mixed $prepareEvent,
		private readonly mixed $runContentPlugins,
		private readonly bool $hasAllowedPlugins,
		private readonly mixed $onError = null
	) {
	}

	/**
	 * The article text as Markdown.
	 *
	 * @param   ItemRow  $row  The article.
	 *
	 * @return  string
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function markdown(ItemRow $row): string
	{
		try {
			$html = ($this->prepareEvent)($row);
		} catch (\Throwable $e) {
			$this->report($e);
			$html = null;
		}

		$html = \is_string($html) ? $html : $row->introtext . $row->fulltext;
		$html = $this->stripTags($html);

		if ($this->hasAllowedPlugins) {
			try {
				$html = (string) ($this->runContentPlugins)($html, $row);
			} catch (\Throwable $e) {
				// Keep the unprocessed HTML.
				$this->report($e);
			}
		}

		return $this->convert($html);
	}

	/**
	 * A piece of HTML outside the article text (an editor custom field) as Markdown: plugin tags
	 * removed, sanitised and converted like the article text. Content plugins never run here.
	 *
	 * @param   string  $html  The HTML.
	 *
	 * @return  string
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function htmlToMarkdown(string $html): string
	{
		return $this->convert($this->stripTags($html));
	}

	/**
	 * Sanitises and converts HTML whose plugin tags are already handled.
	 *
	 * @param   string  $html  The HTML.
	 *
	 * @return  string
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private function convert(string $html): string
	{
		$html = $this->sanitise($html);

		if (trim($html) === '') {
			return '';
		}

		return $this->tidy($this->converter()->convert($html));
	}

	/**
	 * Plain-text summary: the Markdown without its syntax, cut at a word boundary with an ellipsis.
	 *
	 * @param   ItemRow  $row       The article.
	 * @param   integer  $maxChars  Maximum length of the text before the ellipsis.
	 *
	 * @return  string
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function summary(ItemRow $row, int $maxChars = 300): string
	{
		$text = $this->markdown($row);
		$text = preg_replace('/!\[[^\]]*\]\([^)]*\)/u', '', $text) ?? '';
		$text = preg_replace('/\[([^\]]*)\]\([^)]*\)/u', '$1', $text) ?? '';
		$text = preg_replace('/^\s*(?:#{1,6}|[-*+]|\d+\.|>)\s+/mu', '', $text) ?? '';
		$text = preg_replace('/\\\\([\\\\`*_{}\[\]()#+.!<>|-])/u', '$1', $text) ?? '';
		$text = preg_replace('/[*`]+|(?<!\w)_+|_+(?!\w)/u', '', $text) ?? '';
		// Plain text: the entities that keep the Markdown inert (see PlainTextConverter) are characters here.
		$text = str_replace(['&lt;', '&gt;', '&#124;', '&#96;'], ['<', '>', '|', '`'], $text);
		$text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');

		if (mb_strlen($text) <= $maxChars) {
			return $text;
		}

		$cut = mb_substr($text, 0, $maxChars);

		if (!preg_match('/\s/u', mb_substr($text, $maxChars, 1))) {
			$space = mb_strrpos($cut, ' ');

			if ($space !== false && $space > 0) {
				$cut = mb_substr($cut, 0, $space);
			}
		}

		return rtrim($cut) . '…';
	}

	/**
	 * Removes plugin tags until none is left (removing one can join the pieces around it into a new one).
	 *
	 * @param   string  $html  The HTML.
	 *
	 * @return  string
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private function stripTags(string $html): string
	{
		for ($i = 0; $i < 5; $i++) {
			$next = preg_replace(self::PLUGIN_TAG, '', $html);

			if ($next === null || $next === $html) {
				break;
			}

			$html = $next;
		}

		return $html;
	}

	/**
	 * Passes a contained failure to the error callback, which must never break the request.
	 *
	 * @param   \Throwable  $e  The failure.
	 *
	 * @return  void
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private function report(\Throwable $e): void
	{
		if ($this->onError === null) {
			return;
		}

		try {
			($this->onError)($e);
		} catch (\Throwable) {
			// Reporting must never break a request.
		}
	}

	/**
	 * Removes HTML comments and any link or image target with an unsafe scheme (javascript:, data:, ...).
	 *
	 * The attribute is dropped, so the text stays and the link does not. Browsers ignore whitespace and
	 * control characters inside a scheme, so those are removed before the check.
	 *
	 * @param   string  $html  The HTML fragment.
	 *
	 * @return  string
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private function sanitise(string $html): string
	{
		if (trim($html) === '') {
			return '';
		}

		$previous = libxml_use_internal_errors(true);
		$doc      = new \DOMDocument();
		$doc->loadHTML('<?xml encoding="UTF-8"><body>' . $html . '</body>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
		libxml_clear_errors();
		libxml_use_internal_errors($previous);

		$xpath = new \DOMXPath($doc);

		foreach (iterator_to_array($xpath->query('//comment()') ?: []) as $comment) {
			$comment->parentNode?->removeChild($comment);
		}

		// The converter only emits a[href] and img[src] as URLs, so those are the only attributes to check.
		foreach ($xpath->query('//a[@href]') ?: [] as $element) {
			if (!$this->isSafeUrl($element->getAttribute('href'))) {
				$element->removeAttribute('href');
			}
		}

		foreach (iterator_to_array($xpath->query('//img[@src]') ?: []) as $element) {
			if (!$this->isSafeUrl($element->getAttribute('src'))) {
				// Drop the image, keep its alt text as plain text.
				$element->parentNode?->replaceChild($doc->createTextNode($element->getAttribute('alt')), $element);
			}
		}

		$body = $doc->getElementsByTagName('body')->item(0);
		$out  = '';

		foreach ($body !== null ? $body->childNodes : [] as $node) {
			$out .= $doc->saveHTML($node);
		}

		return $out;
	}

	/**
	 * Tells whether a URL is relative or uses an allowed scheme.
	 *
	 * @param   string  $url  The attribute value (entities already decoded by the parser).
	 *
	 * @return  boolean
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private function isSafeUrl(string $url): bool
	{
		// libxml does not decode HTML5 named entities (&colon;, &Tab;, &NewLine;), so decode until stable.
		for ($i = 0; $i < 5; $i++) {
			$decoded = html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8');

			if ($decoded === $url) {
				break;
			}

			$url = $decoded;
		}

		$url = preg_replace('/[\x00-\x20\x7f]+/u', '', $url);

		// A regex failure (invalid UTF-8) proves nothing about the scheme: fail closed.
		if ($url === null) {
			return false;
		}

		// Relative only when no colon comes before the first / ? or #.
		if (preg_match('/^[^\/?#:]*(?:[\/?#]|$)/', $url) === 1) {
			return true;
		}

		if (preg_match('/^([a-z][a-z0-9+.-]*):/i', $url, $m) !== 1) {
			return false;
		}

		return \in_array(strtolower($m[1]), self::SAFE_SCHEMES, true);
	}

	/**
	 * Cleans the converter output: normalised newlines, trailing spaces gone, runs of blank lines collapsed.
	 *
	 * @param   string  $markdown  The converter output.
	 *
	 * @return  string
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private function tidy(string $markdown): string
	{
		$lines = array_map(
			static fn (string $line): string => trim($line) === '' ? '' : (preg_match('/\S  $/', $line) === 1 ? $line : rtrim($line)),
			explode("\n", str_replace(["\r\n", "\r"], "\n", $markdown))
		);

		return trim(preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)) ?? '');
	}

	/**
	 * The configured converter (the options of agentready's MarkdownRenderer).
	 *
	 * @return  HtmlConverter
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private function converter(): HtmlConverter
	{
		$converter = new HtmlConverter([
			'header_style'            => 'atx',
			'strip_tags'              => true,
			'remove_nodes'            => 'script style iframe form',
			'strip_placeholder_links' => true,
			'hard_break'              => false,
			'list_item_style'         => '-',
			'suppress_errors'         => true,
		]);
		$converter->getEnvironment()->addConverter(new TableConverter());
		$converter->getEnvironment()->addConverter(new PlainTextConverter());
		$converter->getEnvironment()->addConverter(new PlainImageConverter());

		return $converter;
	}
}
