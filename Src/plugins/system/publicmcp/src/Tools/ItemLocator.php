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

use HKweb\Plugin\System\PublicMcp\Config\Collection;
use HKweb\Plugin\System\PublicMcp\Content\ContentSource;
use HKweb\Plugin\System\PublicMcp\Content\ItemRow;

/**
 * Finds the item behind a URL of this site. The URL is only taken apart, never requested, and it does
 * not go through Joomla's router: routing can redirect and changes the state of the application.
 * Every item still comes from the ContentSource, so the same visibility rules apply as for an id.
 *
 * @since  __DEPLOY_VERSION__
 */
final class ItemLocator
{
	/** Longest URL that is looked at. */
	public const MAX_LENGTH = 2000;

	/** @var  callable(string): ?int */
	private $menuArticle;

	/**
	 * @param   string    $siteRoot     Absolute site root (Uri::root()).
	 * @param   callable  $menuArticle  fn(string $route): ?int, what the menu item with this route shows:
	 *                                  an article id, 0 for anything else, null without such a menu item.
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function __construct(private readonly string $siteRoot, callable $menuArticle)
	{
		$this->menuArticle = $menuArticle;
	}

	/**
	 * The item a URL leads to.
	 *
	 * @param   string            $url          Absolute URL, or a path that starts with a slash.
	 * @param   ContentSource     $source       The content.
	 * @param   list<Collection>  $collections  Collections the item must belong to.
	 * @param   callable          $urlOf        fn(ItemRow): string, the canonical URL of an item.
	 *
	 * @return  ItemRow|null  Null when no visible item belongs to it.
	 *
	 * @throws  \InvalidArgumentException  Not a URL of this site.
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function find(string $url, ContentSource $source, array $collections, callable $urlOf): ?ItemRow
	{
		[$route, $query] = $this->split($url);

		// index.php?option=com_content&view=article&id=12:alias
		if (($query['option'] ?? null) === 'com_content' && ($query['view'] ?? null) === 'article') {
			$id = \is_string($query['id'] ?? null) ? (int) $query['id'] : 0;

			return $id > 0 ? $source->find($collections, $id) : null;
		}

		// The page of a menu item: its own article, or no article at all.
		$article = ($this->menuArticle)($route);

		if ($article !== null) {
			return $article > 0 ? $source->find($collections, $article) : null;
		}

		$slug  = basename($route);
		$found = $slug === '' ? [] : $source->findByAlias($collections, $slug);

		if ($found === [] && preg_match('/^([0-9]{1,9})-(.+)$/D', $slug, $m) === 1) {
			// The URL form with ids. The alias has to match too: "11-11-2020-feest" is an alias, not article 11.
			$row   = $source->find($collections, (int) $m[1]);
			$found = $row !== null && $row->alias === $m[2] ? [$row] : [];
		}

		// An alias is only unique within a category: then the whole path decides.
		foreach (\count($found) > 1 ? $found : [] as $row) {
			if ($this->split($urlOf($row))[0] === $route) {
				return $row;
			}
		}

		return \count($found) === 1 ? $found[0] : null;
	}

	/**
	 * Splits a URL of this site into its route (the decoded path below the site root, without
	 * index.php, .html and slashes around it) and its query.
	 *
	 * @param   string  $url  The URL.
	 *
	 * @return  array{0: string, 1: array<string, mixed>}
	 *
	 * @throws  \InvalidArgumentException  Not a URL of this site.
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private function split(string $url): array
	{
		$root  = parse_url($this->siteRoot);
		$parts = \strlen($url) <= self::MAX_LENGTH ? parse_url($url) : false;

		if (!\is_array($parts) || !\is_array($root)) {
			throw new \InvalidArgumentException('Not a URL.');
		}

		if (isset($parts['host'])) {
			$host = static fn (array $p): string => preg_replace('/^www\./', '', strtolower($p['host'] ?? '')) . ':' . ($p['port'] ?? '');

			if (!\in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || $host($parts) !== $host($root)) {
				throw new \InvalidArgumentException('Another site.');
			}
		} elseif (isset($parts['scheme']) || !str_starts_with($url, '/')) {
			throw new \InvalidArgumentException('Not an absolute URL or path.');
		}

		$path = $parts['path'] ?? '/';
		$base = rtrim($root['path'] ?? '', '/') . '/';

		if (!str_starts_with($path, $base)) {
			if ($path . '/' !== $base) {
				throw new \InvalidArgumentException('Outside this site.');
			}

			$path = $base;
		}

		$route = rawurldecode(substr($path, \strlen($base)));

		if (preg_match('//u', $route) !== 1) {
			throw new \InvalidArgumentException('Not UTF-8.');
		}

		parse_str($parts['query'] ?? '', $query);

		return [trim(preg_replace(['#^index\.php(/|$)#', '#\.html?$#'], '', $route) ?? '', '/'), $query];
	}
}
