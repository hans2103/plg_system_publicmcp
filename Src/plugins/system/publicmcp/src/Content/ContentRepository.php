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
use HKweb\Plugin\System\PublicMcp\Config\EventMapping;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\DatabaseQuery;
use Joomla\Database\ParameterType;

/**
 * Reads the articles of collections exactly as an anonymous guest may see them.
 *
 * Every query goes through visibility(): the article is published (state 1), inside its
 * publish_up/publish_down window, in a guest view level and in the site language or '*'; its
 * category is a published com_content category in a guest view level, and so is every ancestor
 * category (nested set: no row with lft <= c.lft and rgt >= c.rgt, other than the root, may be
 * unpublished or restricted); a category outside the nested set (lft <= 0 or rgt <= lft) fails
 * closed. Field values need a published, guest-accessible field and field group, assigned to the
 * item's category (or an ancestor, or all). All values are bound parameters; the search term is the only
 * quoted literal (LIKE pattern with %, _ and \ escaped).
 *
 * @since  26.49.1
 */
final class ContentRepository implements ContentSource
{
	/**
	 * Longest search term, in characters.
	 *
	 * @since  26.49.1
	 */
	public const MAX_QUERY_LENGTH = 200;

	/**
	 * Most words of a search term that are looked for.
	 *
	 * @since  __DEPLOY_VERSION__
	 */
	public const MAX_WORDS = 10;

	/** Most items findByAlias() returns. */
	private const MAX_SAME_ALIAS = 20;

	/**
	 * Hard upper bound on a page size; larger limits are clamped to it.
	 *
	 * @since  26.49.1
	 */
	public const MAX_LIMIT = 100;

	private const CONTEXT = 'com_content.article';

	/**
	 * A plain local date at the start of a field value (`YYYY-MM-DD`).
	 *
	 * @since  26.49.1
	 */
	private const DATE_REGEXP = '^[0-9]{4}-[0-9]{2}-[0-9]{2}$';

	/**
	 * A UTC field value (calendar field): a date, optionally with a time (first 19 characters).
	 *
	 * @since  26.49.1
	 */
	private const DATETIME_REGEXP = '^[0-9]{4}-[0-9]{2}-[0-9]{2}( [0-9]{2}:[0-9]{2}:[0-9]{2})?$';

	/**
	 * @var list<int>
	 * @since  26.49.1
	 */
	private readonly array $levels;

	private readonly string $nowUtc;

	/**
	 * @param   DatabaseInterface   $db               Joomla database.
	 * @param   list<int>           $guestViewLevels  View levels of the guest user (non-empty).
	 * @param   string              $siteLanguage     Site language code, e.g. 'nl-NL'.
	 * @param   \DateTimeZone       $siteTz           Site timezone; agenda dates are local dates in it.
	 * @param   \DateTimeImmutable  $now              The current moment.
	 *
	 * @since   26.49.1
	 */
	public function __construct(
		private readonly DatabaseInterface $db,
		array $guestViewLevels,
		private readonly string $siteLanguage,
		private readonly \DateTimeZone $siteTz,
		\DateTimeImmutable $now
	) {
		$levels = array_values(array_unique(array_filter(array_map('intval', $guestViewLevels), static fn (int $l): bool => $l > 0)));

		if ($levels === []) {
			throw new \InvalidArgumentException('At least one guest view level is required.');
		}

		$this->levels = $levels;
		$this->nowUtc = $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
	}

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
	public function latest(Collection $c, ?string $fromDate, ?string $toDate, int $limit, int $offset): Page
	{
		[$from, $toNext] = $this->window($fromDate, $toDate);
		$query           = $this->baseQuery([$c]);

		foreach ($this->publishedBetween($query, $from, $toNext) as $condition) {
			$query->where($condition);
		}

		$query->order($this->publicationDate() . ' DESC')->order($this->db->quoteName('a.id') . ' DESC');

		return $this->page($query, [$c], $limit, $offset);
	}

	/**
	 * Upcoming items of an events collection, by start ascending.
	 *
	 * An item is in the window when it starts on or after the local day $fromDate, or its end-date
	 * field holds a valid date on or after $fromDate (multi-day item still running, also on its last
	 * day), and it starts before the local day after $toDate. A blank, `0000-00-00` or unparseable end
	 * date counts as no end date. Field dates are read in their stored format (see FieldFormat): a
	 * calendar field holds UTC and is compared as a full datetime with the UTC moment of local
	 * midnight; any other field holds a local date and is compared as text.
	 *
	 * @param   Collection    $c           An events collection.
	 * @param   string        $fromDate    Local date YYYY-MM-DD (inclusive).
	 * @param   string|null   $toDate      Local date YYYY-MM-DD (inclusive), or null.
	 * @param   list<string>  $tagAliases  Child tags of the collection's tag groups; OR within a
	 *                                     group, AND between groups.
	 * @param   int           $limit       Page size, at least 1.
	 * @param   int           $offset      Rows to skip.
	 *
	 * @return  Page
	 *
	 * @throws  \InvalidArgumentException  Not an events collection, a bad date, or an unknown tag.
	 *
	 * @since   26.49.1
	 */
	public function upcoming(Collection $c, string $fromDate, ?string $toDate, array $tagAliases, int $limit, int $offset): Page
	{
		if ($c->type !== 'events' || $c->event === null) {
			throw new \InvalidArgumentException('Collection ' . $c->name . ' is not an events collection.');
		}

		[$from, $toNext] = $this->window($fromDate, $toDate);
		$tagGroups       = $this->resolveTagGroups($c, $tagAliases);
		$mapping         = $c->event;
		$query           = $this->baseQuery([$c]);
		$startExpr       = $this->startExpression($query, $mapping);

		if ($startExpr === null) {
			// The start field does not exist (or is not public): nothing can be dated.
			return new Page([], null);
		}

		$start = $startExpr[0];

		foreach ($this->runsBetween($query, $mapping, $startExpr, $from, $toNext) as $condition) {
			$query->where($condition);
		}

		foreach ($tagGroups as $tagIds) {
			$query->where(
				'EXISTS (SELECT 1 FROM ' . $this->db->quoteName('#__contentitem_tag_map', 'tf')
				. ' WHERE ' . $this->db->quoteName('tf.type_alias') . ' = ' . $this->param($query, self::CONTEXT)
				. ' AND ' . $this->db->quoteName('tf.content_item_id') . ' = ' . $this->db->quoteName('a.id')
				. ' AND ' . $this->db->quoteName('tf.tag_id') . ' IN (' . implode(',', $query->bindArray($tagIds)) . '))'
			);
		}

		$query->select($start() . ' AS ' . $this->db->quoteName('start_key'))
			->order($this->db->quoteName('start_key') . ' ASC')
			->order($this->db->quoteName('a.id') . ' ASC');

		return $this->page($query, [$c], $limit, $offset);
	}

	/**
	 * Items of one or more collections in which every word of $query occurs (title, text or meta
	 * description, see searchWords()). Title matches first, then newest first.
	 *
	 * With a first day, events come before articles within the same rank, the soonest event first.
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
	 * @throws  \InvalidArgumentException  Empty or too long search term, or a bad date.
	 *
	 * @since   26.49.1
	 */
	public function search(array $collections, string $query, int $limit, int $offset, ?string $fromDate = null, ?string $toDate = null): Page
	{
		$term   = trim($query);
		$length = mb_strlen($term, 'UTF-8');

		if ($length === 0 || $length > self::MAX_QUERY_LENGTH) {
			throw new \InvalidArgumentException('The search term must be 1 to ' . self::MAX_QUERY_LENGTH . ' characters.');
		}

		[$from, $toNext] = $this->window($fromDate, $toDate);

		if ($collections === []) {
			return new Page([], null);
		}

		/*
		 * LIKE pattern: escape(…, true) escapes quotes for the literal and % and _ for LIKE. A
		 * backslash is doubled first, so it stays a literal backslash in the pattern instead of
		 * escaping the next character (e.g. "\" would otherwise turn the trailing % literal).
		 */
		$pattern = fn (string $text): string => $this->db->quote('%' . $this->db->escape(str_replace('\\', '\\\\', $text), true) . '%', false);
		$title   = $this->db->quoteName('a.title');
		$words   = self::searchWords($term);
		$sql     = $this->baseQuery($collections);

		// Every word must occur, each in any of the columns (so title and text can share the work).
		foreach ($words as $word) {
			$like  = $pattern($word);
			$terms = array_map(
				fn (string $col): string => $this->db->quoteName($col) . ' LIKE ' . $like,
				['a.title', 'a.introtext', 'a.fulltext', 'a.metadesc']
			);

			// Intro text stored as block JSON escapes non-ASCII (\u00e9), quotes and slashes: also look for
			// the word in those escaped forms. Harmless on plain HTML, where they never match by accident.
			foreach (self::jsonForms($word) as $escaped) {
				$terms[] = $this->db->quoteName('a.introtext') . ' LIKE ' . $pattern($escaped);
			}

			$sql->where('(' . implode(' OR ', $terms) . ')');
		}

		// The words as one phrase in the title first, then all words in the title, then the rest.
		$inTitle = array_map(static fn (string $word): string => $title . ' LIKE ' . $pattern($word), $words);
		$sql->order(
			'CASE WHEN ' . $title . ' LIKE ' . $pattern(implode(' ', $words)) . ' THEN 0'
			. ' WHEN ' . implode(' AND ', $inTitle) . ' THEN 1 ELSE 2 END ASC'
		);

		if ($from !== null || $toNext !== null) {
			$sql->where($this->inWindow($sql, $collections, $from, $toNext));
		}

		if ($from !== null) {
			$sql->select($this->eventStart($sql, $collections) . ' AS ' . $this->db->quoteName('start_key'))
				->order($this->db->quoteName('start_key') . ' ASC');
		}

		$sql->order($this->publicationDate() . ' DESC')->order($this->db->quoteName('a.id') . ' DESC');

		return $this->page($sql, $collections, $limit, $offset);
	}

	/**
	 * Splits a search term into the words that must all occur. Text between double quotes stays one
	 * phrase; punctuation around a loose word is dropped ("intocht," finds "intocht") unless nothing
	 * else is left. Duplicates count once; words after the first MAX_WORDS are ignored.
	 *
	 * @param   string  $term  The search term (not blank).
	 *
	 * @return  non-empty-list<string>
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public static function searchWords(string $term): array
	{
		$term  = str_replace(['“', '”', '„'], '"', trim($term));
		$words = [];

		if (preg_match_all('/"([^"]+)"|\S+/u', $term, $matches, PREG_SET_ORDER) > 0) {
			foreach ($matches as $match) {
				$word = trim($match[1] ?? '');
				$word = $word !== '' ? $word : trim($match[0], '.,;:!?()[]"\'');
				$word = $word !== '' ? $word : $match[0];

				$words[mb_strtolower($word, 'UTF-8')] ??= $word;
			}
		}

		// Nothing to split (or invalid UTF-8): look for the term as it is.
		return $words === [] ? [$term] : \array_slice(array_values($words), 0, self::MAX_WORDS);
	}

	/**
	 * The forms a term takes inside a JSON string (what json_encode writes, with and without escaped
	 * Unicode), leaving out the ones equal to the term itself.
	 *
	 * @param   string  $term  The search term.
	 *
	 * @return  list<string>
	 *
	 * @since   26.49.1
	 */
	public static function jsonForms(string $term): array
	{
		$forms = [];

		foreach ([0, JSON_UNESCAPED_UNICODE] as $flags) {
			$encoded = json_encode($term, $flags);

			if (\is_string($encoded)) {
				$form = substr($encoded, 1, -1);

				if ($form !== $term && !\in_array($form, $forms, true)) {
					$forms[] = $form;
				}
			}
		}

		return $forms;
	}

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
	public function find(array $collections, int $id): ?ItemRow
	{
		if ($collections === [] || $id < 1) {
			return null;
		}

		$query = $this->baseQuery($collections);
		$query->where($this->db->quoteName('a.id') . ' = ' . $this->param($query, $id, ParameterType::INTEGER));
		$items = $this->page($query, $collections, 1, 0)->items;

		return $items[0] ?? null;
	}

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
	public function findByAlias(array $collections, string $alias): array
	{
		if ($collections === [] || $alias === '') {
			return [];
		}

		$query = $this->baseQuery($collections);
		$query->where($this->db->quoteName('a.alias') . ' = ' . $this->param($query, $alias))
			->order($this->db->quoteName('a.id') . ' DESC');

		return $this->page($query, $collections, self::MAX_SAME_ALIAS, 0)->items;
	}

	/**
	 * The tag groups of a collection with their published, guest-accessible child tags, in taxonomy order.
	 * A group parent that is unpublished, not guest-accessible or in another language than the site
	 * (or '*') is left out with its children; so is such a child.
	 *
	 * @param   Collection  $c  The collection.
	 *
	 * @return  list<array{alias: string, title: string, tags: list<array{alias: string, title: string}>}>
	 *
	 * @since   26.49.1
	 */
	public function tagGroups(Collection $c): array
	{
		$parents = array_values(array_unique(array_map('intval', $c->tagGroupParentIds)));

		if ($parents === []) {
			return [];
		}

		$db    = $this->db;
		$query = $db->getQuery(true)
			->select($db->quoteName(['t.id', 't.alias', 't.title', 't.parent_id']))
			->from($db->quoteName('#__tags', 't'));
		$ids   = implode(',', $query->bindArray($parents));
		$query->where('(' . $db->quoteName('t.id') . ' IN (' . $ids . ') OR ' . $db->quoteName('t.parent_id') . ' IN (' . $ids . '))')
			->where($db->quoteName('t.published') . ' = 1')
			->whereIn($db->quoteName('t.access'), $this->levels)
			->whereIn($db->quoteName('t.language'), [$this->siteLanguage, '*'], ParameterType::STRING)
			->order($db->quoteName(['t.lft', 't.id']));

		$groups   = [];
		$children = [];

		foreach ($db->setQuery($query)->loadObjectList() as $r) {
			if (\in_array((int) $r->id, $parents, true)) {
				$groups[(int) $r->id] = ['alias' => (string) $r->alias, 'title' => (string) $r->title, 'tags' => []];
			} else {
				$children[(int) $r->parent_id][] = ['alias' => (string) $r->alias, 'title' => (string) $r->title];
			}
		}

		foreach ($groups as $id => $group) {
			$groups[$id]['tags'] = $children[$id] ?? [];
		}

		return array_values($groups);
	}

	/**
	 * Labels of published, guest-accessible com_content.article fields (same rules as the field values).
	 *
	 * @param   list<string>  $names  Field names.
	 *
	 * @return  array<string, string>  name => label
	 *
	 * @since   26.49.1
	 */
	public function fieldLabels(array $names): array
	{
		$names = array_values(array_unique(array_filter($names, static fn ($n): bool => \is_string($n) && $n !== '')));

		if ($names === []) {
			return [];
		}

		$query  = $this->fieldQuery($names)->select($this->db->quoteName(['f.name', 'f.label']));
		$labels = [];

		foreach ($this->db->setQuery($query)->loadObjectList() as $r) {
			$labels[(string) $r->name] = (string) $r->label;
		}

		return $labels;
	}

	/**
	 * The article query with the item columns, guest visibility and collection membership.
	 *
	 * @param   list<Collection>  $collections  Non-empty.
	 *
	 * @return  DatabaseQuery
	 *
	 * @since   26.49.1
	 */
	private function baseQuery(array $collections): DatabaseQuery
	{
		$db    = $this->db;
		$query = $db->getQuery(true)
			->select($db->quoteName(['a.id', 'a.title', 'a.alias', 'a.catid', 'a.language', 'a.introtext', 'a.fulltext']))
			->select($db->quoteName(['a.created', 'a.publish_up', 'a.modified', 'a.metadesc', 'a.images']))
			->select($db->quoteName(['c.lft', 'c.rgt'], ['cat_lft', 'cat_rgt']))
			->from($db->quoteName('#__content', 'a'))
			->join('INNER', $db->quoteName('#__categories', 'c'), $db->quoteName('c.id') . ' = ' . $db->quoteName('a.catid'));

		$this->visibility($query);
		$query->where($this->membership($query, $collections));

		return $query;
	}

	/**
	 * Adds the guest visibility rules (see the class docblock).
	 *
	 * @param   DatabaseQuery  $query  Query with `a` (#__content) and `c` (its category).
	 *
	 * @return  void
	 *
	 * @since   26.49.1
	 */
	private function visibility(DatabaseQuery $query): void
	{
		$db  = $this->db;
		$now = $this->param($query, $this->nowUtc);

		$query->where($db->quoteName('a.state') . ' = 1')
			->where('(' . $db->quoteName('a.publish_up') . ' IS NULL OR ' . $db->quoteName('a.publish_up') . ' <= ' . $now . ')')
			->where(
				'(' . $db->quoteName('a.publish_down') . ' IS NULL OR ' . $db->quoteName('a.publish_down') . ' > '
				. $this->param($query, $this->nowUtc) . ')'
			)
			->whereIn($db->quoteName('a.access'), $this->levels)
			->whereIn($db->quoteName('a.language'), [$this->siteLanguage, '*'], ParameterType::STRING)
			->where($db->quoteName('c.extension') . ' = ' . $this->param($query, 'com_content'))
			->where($db->quoteName('c.published') . ' = 1')
			// A category outside the nested set (lft/rgt not filled) cannot prove its ancestors: hide it.
			->where($db->quoteName('c.lft') . ' > 0')
			->where($db->quoteName('c.rgt') . ' > ' . $db->quoteName('c.lft'))
			->whereIn($db->quoteName('c.access'), $this->levels)
			->where(
				'NOT EXISTS (SELECT 1 FROM ' . $db->quoteName('#__categories', 'anc')
				. ' WHERE ' . $db->quoteName('anc.lft') . ' <= ' . $db->quoteName('c.lft')
				. ' AND ' . $db->quoteName('anc.rgt') . ' >= ' . $db->quoteName('c.rgt')
				. ' AND ' . $db->quoteName('anc.parent_id') . ' > 0'
				. ' AND (' . $db->quoteName('anc.published') . ' <> 1'
				. ' OR ' . $db->quoteName('anc.access') . ' NOT IN (' . implode(',', $query->bindArray($this->levels)) . ')))'
			);
	}

	/**
	 * SQL condition: the article's category belongs to one of the collections.
	 *
	 * @param   DatabaseQuery     $query        The query (for the bindings).
	 * @param   list<Collection>  $collections  The collections.
	 *
	 * @return  string
	 *
	 * @since   26.49.1
	 */
	private function membership(DatabaseQuery $query, array $collections): string
	{
		[$exact, $withSub] = $this->categoryIds($collections);
		$parts             = [];

		if ($exact !== []) {
			$parts[] = $this->db->quoteName('a.catid') . ' IN (' . implode(',', $query->bindArray($exact)) . ')';
		}

		if ($withSub !== []) {
			$parts[] = 'EXISTS (SELECT 1 FROM ' . $this->db->quoteName('#__categories', 'cr')
				. ' WHERE ' . $this->db->quoteName('cr.id') . ' IN (' . implode(',', $query->bindArray($withSub)) . ')'
				. ' AND ' . $this->db->quoteName('cr.lft') . ' <= ' . $this->db->quoteName('c.lft')
				. ' AND ' . $this->db->quoteName('cr.rgt') . ' >= ' . $this->db->quoteName('c.rgt') . ')';
		}

		return $parts === [] ? '1 = 0' : '(' . implode(' OR ', $parts) . ')';
	}

	/**
	 * Category ids of the collections, split by whether subcategories count.
	 *
	 * @param   list<Collection>  $collections  The collections.
	 *
	 * @return  array{0: list<int>, 1: list<int>}  [exact ids, ids including subcategories]
	 *
	 * @since   26.49.1
	 */
	private function categoryIds(array $collections): array
	{
		$exact   = [];
		$withSub = [];

		foreach ($collections as $c) {
			foreach ($c->categoryIds as $id) {
				if ($c->includeSubcategories) {
					$withSub[] = (int) $id;
				} else {
					$exact[] = (int) $id;
				}
			}
		}

		return [array_values(array_unique($exact)), array_values(array_unique($withSub))];
	}

	/**
	 * SQL for the publication date of an article (UTC): publish_up, or created when that is empty.
	 *
	 * @return  string
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private function publicationDate(): string
	{
		return 'COALESCE(' . $this->db->quoteName('a.publish_up') . ', ' . $this->db->quoteName('a.created') . ')';
	}

	/**
	 * SQL conditions: published within the window.
	 *
	 * @param   DatabaseQuery            $query   The query (for the bindings).
	 * @param   \DateTimeImmutable|null  $from    Local midnight of the first day, or null.
	 * @param   \DateTimeImmutable|null  $toNext  Local midnight of the day after the last day, or null.
	 *
	 * @return  list<string>
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private function publishedBetween(DatabaseQuery $query, ?\DateTimeImmutable $from, ?\DateTimeImmutable $toNext): array
	{
		$conditions = [];

		if ($from !== null) {
			$conditions[] = $this->publicationDate() . ' >= ' . $this->param($query, $this->utc($from));
		}

		if ($toNext !== null) {
			$conditions[] = $this->publicationDate() . ' < ' . $this->param($query, $this->utc($toNext));
		}

		return $conditions;
	}

	/**
	 * SQL conditions: the event has a valid start, starts or still runs on or after $from, and starts
	 * before $toNext. An item without a (valid) start never qualifies, even when its end date does.
	 *
	 * @param   DatabaseQuery                        $query    The query (for the bindings).
	 * @param   EventMapping                         $mapping  The mapping.
	 * @param   array{0: \Closure(): string, 1: bool}  $start    From startExpression().
	 * @param   \DateTimeImmutable|null              $from     Local midnight of the first day, or null.
	 * @param   \DateTimeImmutable|null              $toNext   Local midnight of the day after the last day, or null.
	 *
	 * @return  list<string>
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private function runsBetween(DatabaseQuery $query, EventMapping $mapping, array $start, ?\DateTimeImmutable $from, ?\DateTimeImmutable $toNext): array
	{
		// A UTC start (created, publish_up, calendar field) compares with the UTC moment of local
		// midnight; a local-date field with the local date.
		[$expression, $utc] = $start;
		$bound              = fn (\DateTimeImmutable $d): string => $this->param($query, $utc ? $this->utc($d) : $d->format('Y-m-d'));
		$conditions         = [$expression() . ' IS NOT NULL'];

		if ($from !== null) {
			$startOn = $expression() . ' >= ' . $bound($from);
			$endIds  = $mapping->endDateField !== null ? $this->fieldKinds([$mapping->endDateField]) : [];

			$conditions[] = $endIds === []
				? $startOn
				: '(' . $startOn . ' OR ' . $this->endDateOnOrAfter($query, $endIds, $from) . ')';
		}

		if ($toNext !== null) {
			$conditions[] = $expression() . ' < ' . $bound($toNext);
		}

		return $conditions;
	}

	/**
	 * SQL condition: the item is in the window of at least one of the collections it belongs to; events
	 * by their own dates, articles by their publication date.
	 *
	 * @param   DatabaseQuery            $query        The query (for the bindings).
	 * @param   list<Collection>         $collections  Non-empty.
	 * @param   \DateTimeImmutable|null  $from         Local midnight of the first day, or null.
	 * @param   \DateTimeImmutable|null  $toNext       Local midnight of the day after the last day, or null.
	 *
	 * @return  string
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private function inWindow(DatabaseQuery $query, array $collections, ?\DateTimeImmutable $from, ?\DateTimeImmutable $toNext): string
	{
		$parts = [];

		foreach ($collections as $c) {
			if ($c->event === null) {
				$conditions = $this->publishedBetween($query, $from, $toNext);
			} else {
				$start = $this->startExpression($query, $c->event);

				// Without a usable start field nothing in this collection can be dated.
				if ($start === null) {
					continue;
				}

				$conditions = $this->runsBetween($query, $c->event, $start, $from, $toNext);
			}

			$parts[] = '(' . implode(' AND ', [$this->membership($query, [$c]), ...$conditions]) . ')';
		}

		return $parts === [] ? '1 = 0' : '(' . implode(' OR ', $parts) . ')';
	}

	/**
	 * SQL for a sort key: the start of an event as text, and a value after every date for an article.
	 *
	 * @param   DatabaseQuery     $query        The query (for the bindings).
	 * @param   list<Collection>  $collections  The collections.
	 *
	 * @return  string
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private function eventStart(DatabaseQuery $query, array $collections): string
	{
		$cases = '';

		foreach ($collections as $c) {
			$start = $c->event !== null ? $this->startExpression($query, $c->event) : null;

			if ($start !== null) {
				$cases .= ' WHEN ' . $this->membership($query, [$c]) . ' THEN ' . $query->castAs('CHAR', $start[0]());
			}
		}

		return $cases === '' ? "'9999'" : 'COALESCE(CASE' . $cases . " END, '9999')";
	}

	/**
	 * A factory for the start expression of an events collection, and whether it yields UTC. Called once
	 * per use, so every occurrence in the query gets its own bound parameters. Null when a start field
	 * is missing.
	 *
	 * @param   DatabaseQuery  $query    The query (for the bindings).
	 * @param   EventMapping   $mapping  The mapping.
	 *
	 * @return  array{0: \Closure(): string, 1: bool}|null
	 *
	 * @since   26.49.1
	 */
	private function startExpression(DatabaseQuery $query, EventMapping $mapping): ?array
	{
		if ($mapping->startSource === 'created' || $mapping->startSource === 'publish_up') {
			$column = $this->db->quoteName('a.' . $mapping->startSource);

			return [static fn (): string => $column, true];
		}

		if (!str_starts_with($mapping->startSource, 'field:')) {
			throw new \InvalidArgumentException('Unknown start source ' . $mapping->startSource . '.');
		}

		$kinds = $this->fieldKinds([substr($mapping->startSource, 6)]);

		if ($kinds === []) {
			return null;
		}

		// One name is one field in a context; should it ever be several, UTC wins only when all are UTC.
		$utc = !\in_array(false, $kinds, true);
		$ids = array_keys($kinds);

		// Local field: the first ten characters, a local date compared as text. UTC field: the value as a
		// full UTC datetime. A '0000-00-00' (or other non-date) start yields NULL, so the item is never listed.
		return [fn (): string => '(SELECT MIN(' . $this->dateValue($query, 'fs.value', $utc) . ') FROM ' . $this->db->quoteName('#__fields_values', 'fs')
			. ' WHERE ' . $this->db->quoteName('fs.item_id') . ' = ' . $query->castAs('CHAR', $this->db->quoteName('a.id'))
			. ' AND ' . $this->db->quoteName('fs.field_id') . ' IN (' . implode(',', $query->bindArray($ids)) . ')'
			. ' AND ' . $this->fieldAssigned($this->db->quoteName('fs.field_id'), 'c')
			. ' AND ' . $this->validDate($query, 'fs.value', $utc) . ')', $utc];
	}

	/**
	 * SQL condition: the end-date field holds a valid date on or after local midnight of $from (for a
	 * UTC field: a UTC datetime on or after that moment; for a local field: a local date on or after it).
	 *
	 * @param   DatabaseQuery       $query  The query (for the bindings).
	 * @param   array<int, bool>    $kinds  Ids of the end-date field => whether it stores UTC.
	 * @param   \DateTimeImmutable  $from   Local midnight of the first day of the window.
	 *
	 * @return  string
	 *
	 * @since   26.49.1
	 */
	private function endDateOnOrAfter(DatabaseQuery $query, array $kinds, \DateTimeImmutable $from): string
	{
		$parts = [];

		foreach ([true, false] as $utc) {
			$ids = array_keys(array_filter($kinds, static fn (bool $k): bool => $k === $utc));

			if ($ids === []) {
				continue;
			}

			// '0000-00-00…' passes the pattern but is never >= a real date, so it counts as no end date.
			$parts[] = 'EXISTS (SELECT 1 FROM ' . $this->db->quoteName('#__fields_values', 'fe')
				. ' WHERE ' . $this->db->quoteName('fe.item_id') . ' = ' . $query->castAs('CHAR', $this->db->quoteName('a.id'))
				. ' AND ' . $this->db->quoteName('fe.field_id') . ' IN (' . implode(',', $query->bindArray($ids)) . ')'
				. ' AND ' . $this->fieldAssigned($this->db->quoteName('fe.field_id'), 'c')
				. ' AND ' . $this->validDate($query, 'fe.value', $utc)
				. ' AND ' . $this->dateValue($query, 'fe.value', $utc) . ' >= '
				. $this->param($query, $utc ? $this->utc($from) : $from->format('Y-m-d')) . ')';
		}

		return \count($parts) === 1 ? $parts[0] : '(' . implode(' OR ', $parts) . ')';
	}

	/**
	 * SQL for the comparable date of a field value: the first ten characters for a local date; for a
	 * UTC value the first 19 characters, a bare date padded with ` 00:00:00` (UTC midnight), so it
	 * compares correctly with a `Y-m-d H:i:s` bound.
	 *
	 * @param   DatabaseQuery  $query   The query (for the bindings).
	 * @param   string         $column  Column name.
	 * @param   boolean        $utc     Whether the field stores UTC.
	 *
	 * @return  string
	 *
	 * @since   26.49.1
	 */
	private function dateValue(DatabaseQuery $query, string $column, bool $utc): string
	{
		if (!$utc) {
			return $this->datePart($column);
		}

		$full = 'SUBSTRING(' . $this->db->quoteName($column) . ', 1, 19)';

		return '(CASE WHEN ' . $query->charLength($full) . ' = 10 THEN '
			. $query->concatenate([$this->datePart($column), $this->param($query, ' 00:00:00')])
			. ' ELSE ' . $full . ' END)';
	}

	/**
	 * SQL condition: the field value starts with a real-looking date (UTC: optionally with a full time)
	 * after 0000-00-00.
	 *
	 * @param   DatabaseQuery  $query   The query (for the bindings).
	 * @param   string         $column  Column name.
	 * @param   boolean        $utc     Whether the field stores UTC.
	 *
	 * @return  string
	 *
	 * @since   26.49.1
	 */
	private function validDate(DatabaseQuery $query, string $column, bool $utc): string
	{
		$shape = $utc
			? 'SUBSTRING(' . $this->db->quoteName($column) . ', 1, 19)' . $query->regexp($this->param($query, self::DATETIME_REGEXP))
			: $this->datePart($column) . $query->regexp($this->param($query, self::DATE_REGEXP));

		return $shape . ' AND ' . $this->datePart($column) . ' > ' . $this->param($query, '0000-00-00');
	}

	/**
	 * SQL for the first ten characters of a column.
	 *
	 * @param   string  $column  Column name.
	 *
	 * @return  string
	 *
	 * @since   26.49.1
	 */
	private function datePart(string $column): string
	{
		return 'SUBSTRING(' . $this->db->quoteName($column) . ', 1, 10)';
	}

	/**
	 * SQL condition: the field applies to the item's category, as core com_fields decides it. A field
	 * without #__fields_categories rows, or with a row for category 0, applies everywhere; otherwise
	 * one of its categories must be the item's category or an ancestor of it.
	 *
	 * @param   string  $fieldId   SQL expression of the field id.
	 * @param   string  $catAlias  Alias of the item's #__categories row in the outer query.
	 *
	 * @return  string
	 *
	 * @since   26.49.1
	 */
	private function fieldAssigned(string $fieldId, string $catAlias): string
	{
		$db = $this->db;

		return '(NOT EXISTS (SELECT 1 FROM ' . $db->quoteName('#__fields_categories', 'fca')
			. ' WHERE ' . $db->quoteName('fca.field_id') . ' = ' . $fieldId . ')'
			. ' OR EXISTS (SELECT 1 FROM ' . $db->quoteName('#__fields_categories', 'fcb')
			. ' LEFT JOIN ' . $db->quoteName('#__categories', 'fcc') . ' ON ' . $db->quoteName('fcc.id') . ' = ' . $db->quoteName('fcb.category_id')
			. ' WHERE ' . $db->quoteName('fcb.field_id') . ' = ' . $fieldId
			. ' AND (' . $db->quoteName('fcb.category_id') . ' = 0'
			. ' OR (' . $db->quoteName('fcc.lft') . ' <= ' . $db->quoteName($catAlias . '.lft')
			. ' AND ' . $db->quoteName('fcc.rgt') . ' >= ' . $db->quoteName($catAlias . '.rgt') . '))))';
	}

	/**
	 * Ids of published, guest-accessible com_content.article fields with these names, each with whether
	 * it stores its dates in UTC (FieldFormat::storesUtc()).
	 *
	 * @param   list<string>  $names  Field names.
	 *
	 * @return  array<int, bool>  id => stores UTC
	 *
	 * @since   26.49.1
	 */
	private function fieldKinds(array $names): array
	{
		$names = array_values(array_unique(array_filter($names, static fn (string $n): bool => $n !== '')));

		if ($names === []) {
			return [];
		}

		$query = $this->fieldQuery($names)->select($this->db->quoteName(['f.id', 'f.type', 'f.fieldparams']));
		$kinds = [];

		foreach ($this->db->setQuery($query)->loadObjectList() as $r) {
			$kinds[(int) $r->id] = FieldFormat::storesUtc((string) $r->type, self::params($r->fieldparams));
		}

		return $kinds;
	}

	/**
	 * Decodes a fieldparams column into an array (anything else gives []).
	 *
	 * @param   mixed  $json  The column value.
	 *
	 * @return  array<string, mixed>
	 *
	 * @since   26.49.1
	 */
	private static function params(mixed $json): array
	{
		$decoded = \is_string($json) && $json !== '' ? json_decode($json, true) : null;

		return \is_array($decoded) ? $decoded : [];
	}

	/**
	 * Base query on #__fields (alias f, group g): published, guest-accessible article fields with these
	 * names whose field group (if any) is published and guest-accessible too.
	 *
	 * @param   list<string>  $names  Field names (non-empty).
	 *
	 * @return  DatabaseQuery
	 *
	 * @since   26.49.1
	 */
	private function fieldQuery(array $names): DatabaseQuery
	{
		$db    = $this->db;
		$query = $db->getQuery(true)
			->from($db->quoteName('#__fields', 'f'))
			->join('LEFT', $db->quoteName('#__fields_groups', 'g'), $db->quoteName('g.id') . ' = ' . $db->quoteName('f.group_id'));
		$query->where($db->quoteName('f.context') . ' = ' . $this->param($query, self::CONTEXT))
			->where($db->quoteName('f.state') . ' = 1')
			->whereIn($db->quoteName('f.access'), $this->levels)
			->whereIn($db->quoteName('f.name'), $names, ParameterType::STRING)
			// As core FieldsModel: a field in a group needs that group published and guest-accessible
			// (a group_id without a group row fails closed: g.state is NULL).
			->where('(' . $db->quoteName('f.group_id') . ' = 0 OR ' . $db->quoteName('g.state') . ' = 1)')
			->where(
				'(' . $db->quoteName('f.group_id') . ' = 0 OR ' . $db->quoteName('g.access')
				. ' IN (' . implode(',', $query->bindArray($this->levels)) . '))'
			);

		return $query;
	}

	/**
	 * Resolves tag aliases to their ids, grouped by tag group (parent tag).
	 *
	 * @param   Collection    $c        The events collection.
	 * @param   list<string>  $aliases  Requested aliases.
	 *
	 * @return  array<int, list<int>>  parent id => tag ids
	 *
	 * @throws  \InvalidArgumentException  An alias that is not a published, accessible child of one of the groups.
	 *
	 * @since   26.49.1
	 */
	private function resolveTagGroups(Collection $c, array $aliases): array
	{
		$aliases = array_values(array_unique(array_map(static fn ($a): string => (string) $a, $aliases)));

		if ($aliases === []) {
			return [];
		}

		$rows = [];

		if ($c->tagGroupParentIds !== []) {
			$db    = $this->db;
			$query = $db->getQuery(true)
				->select($db->quoteName(['t.id', 't.alias', 't.parent_id']))
				->from($db->quoteName('#__tags', 't'))
				->whereIn($db->quoteName('t.alias'), $aliases, ParameterType::STRING)
				->whereIn($db->quoteName('t.parent_id'), array_map('intval', $c->tagGroupParentIds))
				->where($db->quoteName('t.published') . ' = 1')
				->whereIn($db->quoteName('t.access'), $this->levels)
				->whereIn($db->quoteName('t.language'), [$this->siteLanguage, '*'], ParameterType::STRING);
			$rows = $db->setQuery($query)->loadObjectList();
		}

		$groups = [];
		$found  = [];

		foreach ($rows as $row) {
			$groups[(int) $row->parent_id][] = (int) $row->id;
			$found[(string) $row->alias]     = true;
		}

		$unknown = array_values(array_filter($aliases, static fn (string $a): bool => !isset($found[$a])));

		if ($unknown !== []) {
			throw new \InvalidArgumentException('Unknown tag: ' . implode(', ', $unknown) . '.');
		}

		return $groups;
	}

	/**
	 * Runs the query for one page and turns the rows into ItemRows.
	 *
	 * @param   DatabaseQuery     $query        The query.
	 * @param   list<Collection>  $collections  The collections asked for.
	 * @param   int               $limit        Page size, at least 1 (clamped to MAX_LIMIT).
	 * @param   int               $offset       Rows to skip, at least 0.
	 *
	 * @return  Page
	 *
	 * @since   26.49.1
	 */
	private function page(DatabaseQuery $query, array $collections, int $limit, int $offset): Page
	{
		if ($limit < 1 || $offset < 0) {
			throw new \InvalidArgumentException('Invalid limit or offset.');
		}

		$limit = min($limit, self::MAX_LIMIT);

		$query->setLimit($limit + 1, $offset);
		$rows    = $this->db->setQuery($query)->loadObjectList();
		$hasMore = \count($rows) > $limit;
		$rows    = \array_slice($rows, 0, $limit);

		return new Page(
			$this->hydrate($rows, $collections),
			$hasMore ? base64_encode((string) ($offset + $limit)) : null
		);
	}

	/**
	 * Builds ItemRows with their fields and tags.
	 *
	 * @param   list<object>      $rows         Database rows.
	 * @param   list<Collection>  $collections  The collections asked for.
	 *
	 * @return  list<ItemRow>
	 *
	 * @since   26.49.1
	 */
	private function hydrate(array $rows, array $collections): array
	{
		if ($rows === []) {
			return [];
		}

		$ids        = array_map(static fn (object $r): int => (int) $r->id, $rows);
		$roots      = $this->categoryRanges($collections);
		$membership = [];
		$allNames   = [];

		foreach ($rows as $row) {
			$membership[(int) $row->id] = $this->collectionsOf($row, $collections, $roots);

			foreach ($membership[(int) $row->id] as $c) {
				$allNames = array_merge($allNames, $this->fieldNames($c));
			}
		}

		[$values, $meta] = $this->fieldValues($ids, array_values(array_unique($allNames)));
		$tags   = $this->tags($ids);
		$items  = [];

		foreach ($rows as $row) {
			$id      = (int) $row->id;
			$allowed = [];

			foreach ($membership[$id] as $c) {
				$allowed = array_merge($allowed, $this->fieldNames($c));
			}

			$fields = array_intersect_key($values[$id] ?? [], array_flip($allowed));

			$items[] = new ItemRow(
				$id,
				(string) $row->title,
				(string) $row->alias,
				(int) $row->catid,
				(string) $row->language,
				(string) $row->introtext,
				(string) $row->fulltext,
				(string) $row->created,
				$row->publish_up === null ? null : (string) $row->publish_up,
				(string) $row->modified,
				(string) $row->metadesc,
				$fields,
				$tags[$id] ?? [],
				array_map(static fn (Collection $c): string => $c->name, $membership[$id]),
				array_intersect_key($meta, $fields),
				(string) $row->images
			);
		}

		return $items;
	}

	/**
	 * Nested-set ranges of the collections' categories that include subcategories.
	 *
	 * @param   list<Collection>  $collections  The collections.
	 *
	 * @return  array<int, array{0: int, 1: int}>  category id => [lft, rgt]
	 *
	 * @since   26.49.1
	 */
	private function categoryRanges(array $collections): array
	{
		$withSub = $this->categoryIds($collections)[1];

		if ($withSub === []) {
			return [];
		}

		$query = $this->db->getQuery(true)
			->select($this->db->quoteName(['id', 'lft', 'rgt']))
			->from($this->db->quoteName('#__categories'))
			->whereIn($this->db->quoteName('id'), $withSub);
		$ranges = [];

		foreach ($this->db->setQuery($query)->loadObjectList() as $r) {
			$ranges[(int) $r->id] = [(int) $r->lft, (int) $r->rgt];
		}

		return $ranges;
	}

	/**
	 * The requested collections an item's category belongs to.
	 *
	 * @param   object                             $row          Row with catid, cat_lft, cat_rgt.
	 * @param   list<Collection>                   $collections  The collections.
	 * @param   array<int, array{0: int, 1: int}>  $ranges       From categoryRanges().
	 *
	 * @return  list<Collection>
	 *
	 * @since   26.49.1
	 */
	private function collectionsOf(object $row, array $collections, array $ranges): array
	{
		$catid = (int) $row->catid;
		$lft   = (int) $row->cat_lft;
		$rgt   = (int) $row->cat_rgt;
		$in    = [];

		foreach ($collections as $c) {
			foreach ($c->categoryIds as $id) {
				$id = (int) $id;

				if ($id === $catid || ($c->includeSubcategories && isset($ranges[$id]) && $ranges[$id][0] <= $lft && $ranges[$id][1] >= $rgt)) {
					$in[] = $c;

					continue 2;
				}
			}
		}

		return $in;
	}

	/**
	 * Field names a collection lets out: the exposed fields plus the event-mapped fields.
	 *
	 * @param   Collection  $c  The collection.
	 *
	 * @return  list<string>
	 *
	 * @since   26.49.1
	 */
	private function fieldNames(Collection $c): array
	{
		$names = $c->exposedFields;
		$event = $c->event;

		if ($event !== null) {
			$names = array_merge($names, [$event->endDateField, $event->startTimeField, $event->endTimeField], $event->locationFields);

			if (str_starts_with($event->startSource, 'field:')) {
				$names[] = substr($event->startSource, 6);
			}
		}

		return array_values(array_unique(array_filter($names, static fn ($n): bool => \is_string($n) && $n !== '')));
	}

	/**
	 * Raw values of the named (published, guest-accessible, assigned to the item's category) fields.
	 *
	 * @param   list<int>     $ids    Item ids.
	 * @param   list<string>  $names  Field names.
	 *
	 * @return  array{0: array<int, array<string, string|list<string>>>, 1: array<string, array{type: string, params: array<string, mixed>}>}
	 *          [item id => name => value(s), name => type and fieldparams]
	 *
	 * @since   26.49.1
	 */
	private function fieldValues(array $ids, array $names): array
	{
		if ($ids === [] || $names === []) {
			return [[], []];
		}

		$db    = $this->db;
		$query = $this->fieldQuery($names)
			->select($db->quoteName(['v.item_id', 'f.name', 'v.value', 'f.type', 'f.fieldparams']))
			->join('INNER', $db->quoteName('#__fields_values', 'v'), $db->quoteName('v.field_id') . ' = ' . $db->quoteName('f.id'))
			->join('INNER', $db->quoteName('#__content', 'vi'), $db->quoteName('vi.id') . ' = ' . $db->quoteName('v.item_id'))
			->join('INNER', $db->quoteName('#__categories', 'vc'), $db->quoteName('vc.id') . ' = ' . $db->quoteName('vi.catid'));
		$query->where($this->fieldAssigned($db->quoteName('f.id'), 'vc'))
			->whereIn($db->quoteName('v.item_id'), array_map('strval', $ids), ParameterType::STRING)
			->order($db->quoteName(['v.item_id', 'f.name']));

		$values = [];
		$meta   = [];

		foreach ($db->setQuery($query)->loadObjectList() as $r) {
			$item  = (int) $r->item_id;
			$name  = (string) $r->name;
			$value = (string) $r->value;

			$meta[$name] ??= ['type' => (string) $r->type, 'params' => self::params($r->fieldparams)];

			if (!isset($values[$item][$name])) {
				$values[$item][$name] = $value;
			} elseif (\is_array($values[$item][$name])) {
				$values[$item][$name][] = $value;
			} else {
				$values[$item][$name] = [$values[$item][$name], $value];
			}
		}

		return [$values, $meta];
	}

	/**
	 * Published, guest-accessible tags of these items, in taxonomy order.
	 *
	 * @param   list<int>  $ids  Item ids.
	 *
	 * @return  array<int, list<array{id: int, alias: string, title: string, parent_id: int}>>
	 *
	 * @since   26.49.1
	 */
	private function tags(array $ids): array
	{
		$db    = $this->db;
		$query = $db->getQuery(true)
			->select($db->quoteName(['m.content_item_id', 't.id', 't.alias', 't.title', 't.parent_id']))
			->from($db->quoteName('#__contentitem_tag_map', 'm'))
			->join('INNER', $db->quoteName('#__tags', 't'), $db->quoteName('t.id') . ' = ' . $db->quoteName('m.tag_id'));
		$query->where($db->quoteName('m.type_alias') . ' = ' . $this->param($query, self::CONTEXT))
			->whereIn($db->quoteName('m.content_item_id'), $ids)
			->where($db->quoteName('t.published') . ' = 1')
			->whereIn($db->quoteName('t.access'), $this->levels)
			->order($db->quoteName(['t.lft', 't.id']));

		$tags = [];

		foreach ($db->setQuery($query)->loadObjectList() as $r) {
			$tags[(int) $r->content_item_id][] = [
				'id'        => (int) $r->id,
				'alias'     => (string) $r->alias,
				'title'     => (string) $r->title,
				'parent_id' => (int) $r->parent_id,
			];
		}

		return $tags;
	}

	/**
	 * Validates the local dates and returns local midnight of $from and of the day after $to.
	 *
	 * @param   string|null  $fromDate  YYYY-MM-DD or null.
	 * @param   string|null  $toDate    YYYY-MM-DD or null.
	 *
	 * @return  array{0: \DateTimeImmutable|null, 1: \DateTimeImmutable|null}
	 *
	 * @throws  \InvalidArgumentException  Invalid date, or $toDate before $fromDate.
	 *
	 * @since   26.49.1
	 */
	private function window(?string $fromDate, ?string $toDate): array
	{
		$from   = $fromDate === null ? null : $this->localMidnight($fromDate);
		$to     = $toDate === null ? null : $this->localMidnight($toDate);

		if ($from !== null && $to !== null && $to < $from) {
			throw new \InvalidArgumentException('The end date lies before the start date.');
		}

		return [$from, $to?->modify('+1 day')];
	}

	/**
	 * Local midnight of a YYYY-MM-DD date in the site timezone.
	 *
	 * @param   string  $date  The date.
	 *
	 * @return  \DateTimeImmutable
	 *
	 * @throws  \InvalidArgumentException  Not a valid date.
	 *
	 * @since   26.49.1
	 */
	private function localMidnight(string $date): \DateTimeImmutable
	{
		if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
			throw new \InvalidArgumentException('Invalid date ' . $date . ', expected YYYY-MM-DD.');
		}

		return new \DateTimeImmutable($date . ' 00:00:00', $this->siteTz);
	}

	/**
	 * A moment as a UTC database datetime.
	 *
	 * @param   \DateTimeImmutable  $moment  The moment.
	 *
	 * @return  string
	 *
	 * @since   26.49.1
	 */
	private function utc(\DateTimeImmutable $moment): string
	{
		return $moment->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
	}

	/**
	 * Binds one value and returns its placeholder.
	 *
	 * @param   DatabaseQuery  $query  The query.
	 * @param   mixed          $value  The value.
	 * @param   string         $type   A ParameterType constant.
	 *
	 * @return  string
	 *
	 * @since   26.49.1
	 */
	private function param(DatabaseQuery $query, mixed $value, string $type = ParameterType::STRING): string
	{
		return $query->bindArray([$value], $type)[0];
	}
}
