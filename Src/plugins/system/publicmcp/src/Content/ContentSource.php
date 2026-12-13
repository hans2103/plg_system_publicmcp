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

use HKweb\Plugin\System\PublicMcp\Config\Collection;

/**
 * Guest-visible content as the tools read it. ContentRepository is the Joomla implementation;
 * tests use a fake.
 *
 * @since  26.49.1
 */
interface ContentSource
{
	/**
	 * Newest items of a collection, by publish_up (created when empty) descending.
	 *
	 * @param   Collection   $c         The collection.
	 * @param   string|null  $fromDate  Local date YYYY-MM-DD (inclusive), or null.
	 * @param   string|null  $toDate    Local date YYYY-MM-DD (inclusive), or null.
	 * @param   int          $limit     Page size, at least 1.
	 * @param   int          $offset    Rows to skip.
	 *
	 * @return  Page
	 *
	 * @since   26.49.1
	 */
	public function latest(Collection $c, ?string $fromDate, ?string $toDate, int $limit, int $offset): Page;

	/**
	 * Upcoming items of an events collection, by start ascending.
	 *
	 * @param   Collection    $c           An events collection.
	 * @param   string        $fromDate    Local date YYYY-MM-DD (inclusive).
	 * @param   string|null   $toDate      Local date YYYY-MM-DD (inclusive), or null.
	 * @param   list<string>  $tagAliases  Child tags of the collection's tag groups.
	 * @param   int           $limit       Page size, at least 1.
	 * @param   int           $offset      Rows to skip.
	 *
	 * @return  Page
	 *
	 * @since   26.49.1
	 */
	public function upcoming(Collection $c, string $fromDate, ?string $toDate, array $tagAliases, int $limit, int $offset): Page;

	/**
	 * Items of one or more collections in which every word of the search term occurs, title matches first. With a first
	 * day, events come before articles and the soonest event first.
	 *
	 * @param   list<Collection>  $collections  Collections to search.
	 * @param   string            $query        Search term, 1-200 characters after trimming.
	 * @param   int               $limit        Page size, at least 1.
	 * @param   int               $offset       Rows to skip.
	 * @param   string|null       $fromDate     Local date YYYY-MM-DD (inclusive), or null: events that start or
	 *                                          still run on or after it, articles published on or after it.
	 * @param   string|null       $toDate       Local date YYYY-MM-DD (inclusive), or null.
	 *
	 * @return  Page
	 *
	 * @since   26.49.1
	 */
	public function search(array $collections, string $query, int $limit, int $offset, ?string $fromDate = null, ?string $toDate = null): Page;

	/**
	 * One item, only when it is in one of the collections and visible to a guest.
	 *
	 * @param   list<Collection>  $collections  Collections the item must belong to.
	 * @param   int               $id           Article id.
	 *
	 * @return  ItemRow|null
	 *
	 * @since   26.49.1
	 */
	public function find(array $collections, int $id): ?ItemRow;

	/**
	 * Items with this alias (an alias is only unique within a category), same rules as find().
	 *
	 * @param   list<Collection>  $collections  Collections the items must belong to.
	 * @param   string            $alias        Article alias.
	 *
	 * @return  list<ItemRow>
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function findByAlias(array $collections, string $alias): array;

	/**
	 * The tag groups of a collection with their published, guest-accessible child tags.
	 *
	 * @param   Collection  $c  The collection.
	 *
	 * @return  list<array{alias: string, title: string, tags: list<array{alias: string, title: string}>}>
	 *
	 * @since   26.49.1
	 */
	public function tagGroups(Collection $c): array;

	/**
	 * Labels of published, guest-accessible article fields.
	 *
	 * @param   list<string>  $names  Field names.
	 *
	 * @return  array<string, string>  name => label
	 *
	 * @since   26.49.1
	 */
	public function fieldLabels(array $names): array;
}
