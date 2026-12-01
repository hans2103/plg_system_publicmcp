<?php

declare(strict_types=1);

/**
 * Test fixture for the integration tests. Inserts only its own rows (aliases and field names
 * start with publicmcp-fixture-) and deletes exactly those again in cleanup(); callers run
 * cleanup() in a finally block. Never updates or deletes a row it did not insert.
 *
 * Categories and tags are nested sets. Inserting through Joomla's Table would shift lft/rgt of
 * existing rows, so the fixture places its own subtree in a range above the current maximum
 * rgt (parent_id still points at the real root). The existing tree is untouched and the
 * fixture's subtree is a consistent nested set on its own.
 */
final class Fixture
{
	public const PREFIX = 'publicmcp-fixture-';

	/** @var array<string, list<int>> */
	private array $ids = ['content' => [], 'categories' => [], 'tags' => [], 'fields' => [], 'groups' => []];

	private int $nextCategoryLft;

	private int $nextTagLft;

	private int $articleTypeId;

	public function __construct(private readonly \Joomla\Database\DatabaseInterface $db)
	{
		$this->purgeLeftovers();
		$this->nextCategoryLft = $this->maxRgt('#__categories') + 1000;
		$this->nextTagLft      = $this->maxRgt('#__tags') + 1000;
		$this->articleTypeId   = (int) $db->setQuery(
			$db->getQuery(true)
				->select($db->quoteName('type_id'))
				->from($db->quoteName('#__content_types'))
				->where($db->quoteName('type_alias') . ' = ' . $db->quote('com_content.article'))
		)->loadResult();
	}

	/**
	 * Inserts a com_content category. $span is the number of descendants it will get, so the
	 * nested-set range can be reserved up front; children are placed by passing $parent.
	 *
	 * @param   array{id: int, lft: int, rgt: int, level: int}|null  $parent
	 *
	 * @return  array{id: int, lft: int, rgt: int, level: int, next: int}
	 */
	public function category(string $slug, ?array &$parent = null, int $published = 1, int $access = 1, int $span = 0): array
	{
		if ($parent === null) {
			$lft                    = $this->nextCategoryLft;
			$this->nextCategoryLft += 2 * ($span + 1) + 10;
			$parentId               = 1;
			$level                  = 1;
		} else {
			$lft              = $parent['next'];
			$parent['next']  += 2 * ($span + 1);
			$parentId         = $parent['id'];
			$level            = $parent['level'] + 1;

			if ($parent['next'] > $parent['rgt']) {
				throw new \LogicException('Fixture category span too small for ' . $slug);
			}
		}

		$rgt = $lft + 2 * $span + 1;
		$now = gmdate('Y-m-d H:i:s');
		$row = (object) [
			'parent_id'     => $parentId,
			'lft'           => $lft,
			'rgt'           => $rgt,
			'level'         => $level,
			'path'          => self::PREFIX . $slug,
			'extension'     => 'com_content',
			'title'         => 'PublicMCP fixture ' . $slug,
			'alias'         => self::PREFIX . $slug,
			'description'   => '',
			'published'     => $published,
			'access'        => $access,
			'params'        => '{}',
			'metadata'      => '{}',
			'created_time'  => $now,
			'modified_time' => $now,
			'language'      => '*',
		];
		$this->db->insertObject('#__categories', $row, 'id');
		$this->ids['categories'][] = (int) $row->id;

		return ['id' => (int) $row->id, 'lft' => $lft, 'rgt' => $rgt, 'level' => $level, 'next' => $lft + 1];
	}

	/**
	 * Inserts an article; $overrides replace the visible defaults (state 1, access 1, language '*').
	 */
	public function article(string $slug, int $catid, array $overrides = []): int
	{
		$now = gmdate('Y-m-d H:i:s');
		$row = (object) array_merge([
			'title'        => 'PublicMCP fixture ' . $slug,
			'alias'        => self::PREFIX . $slug,
			'introtext'    => '<p>Fixture ' . $slug . '</p>',
			'fulltext'     => '',
			'state'        => 1,
			'catid'        => $catid,
			'created'      => $now,
			'modified'     => $now,
			'publish_up'   => null,
			'publish_down' => null,
			'images'       => '{}',
			'urls'         => '{}',
			'attribs'      => '{}',
			'metadesc'     => '',
			'metadata'     => '{}',
			'access'       => 1,
			'language'     => '*',
		], $overrides);
		$this->db->insertObject('#__content', $row, 'id');
		$this->ids['content'][] = (int) $row->id;

		return (int) $row->id;
	}

	/**
	 * Inserts a tag; children of a group are placed by passing $parent (reserve $span).
	 *
	 * @return  array{id: int, lft: int, rgt: int, level: int, next: int}
	 */
	public function tag(string $slug, ?array &$parent = null, int $published = 1, int $access = 1, int $span = 0, string $language = '*'): array
	{
		if ($parent === null) {
			$lft               = $this->nextTagLft;
			$this->nextTagLft += 2 * ($span + 1) + 10;
			$parentId          = 1;
			$level             = 1;
		} else {
			$lft             = $parent['next'];
			$parent['next'] += 2 * ($span + 1);
			$parentId        = $parent['id'];
			$level           = $parent['level'] + 1;
		}

		$rgt = $lft + 2 * $span + 1;
		$now = gmdate('Y-m-d H:i:s');
		$row = (object) [
			'parent_id'     => $parentId,
			'lft'           => $lft,
			'rgt'           => $rgt,
			'level'         => $level,
			'path'          => self::PREFIX . $slug,
			'title'         => 'PublicMCP fixture tag ' . $slug,
			'alias'         => self::PREFIX . $slug,
			'description'   => '',
			'published'     => $published,
			'access'        => $access,
			'params'        => '{}',
			'metadesc'      => '',
			'metadata'      => '{}',
			'created_time'  => $now,
			'modified_time' => $now,
			'images'        => '{}',
			'urls'          => '{}',
			'language'      => $language,
		];
		$this->db->insertObject('#__tags', $row, 'id');
		$this->ids['tags'][] = (int) $row->id;

		return ['id' => (int) $row->id, 'lft' => $lft, 'rgt' => $rgt, 'level' => $level, 'next' => $lft + 1];
	}

	public function tagArticle(int $articleId, int $tagId): void
	{
		$row = (object) [
			'type_alias'      => 'com_content.article',
			'core_content_id' => 0,
			'content_item_id' => $articleId,
			'tag_id'          => $tagId,
			'type_id'         => $this->articleTypeId,
		];
		$this->db->insertObject('#__contentitem_tag_map', $row);
	}

	/**
	 * Inserts a com_content.article custom field; returns its name (prefixed).
	 */
	public function field(string $slug, int $state = 1, int $access = 1, int $groupId = 0, string $type = 'text', string $fieldparams = '{}'): string
	{
		$now = gmdate('Y-m-d H:i:s');
		$row = (object) [
			'context'       => 'com_content.article',
			'group_id'      => $groupId,
			'title'         => 'PublicMCP fixture ' . $slug,
			'name'          => self::PREFIX . $slug,
			'label'         => 'PublicMCP fixture ' . $slug,
			'type'          => $type,
			'description'   => '',
			'state'         => $state,
			'params'        => '{}',
			'fieldparams'   => $fieldparams,
			'language'      => '*',
			'created_time'  => $now,
			'modified_time' => $now,
			'access'        => $access,
		];
		$this->db->insertObject('#__fields', $row, 'id');
		$this->ids['fields'][] = (int) $row->id;

		return self::PREFIX . $slug;
	}

	/**
	 * Inserts a com_content.article field group (title prefixed); returns its id.
	 */
	public function fieldGroup(string $slug, int $state = 1, int $access = 1): int
	{
		$now = gmdate('Y-m-d H:i:s');
		$row = (object) [
			'context'     => 'com_content.article',
			'title'       => self::PREFIX . $slug,
			'description' => '',
			'state'       => $state,
			'params'      => '{}',
			'language'    => '*',
			'created'     => $now,
			'modified'    => $now,
			'access'      => $access,
		];
		$this->db->insertObject('#__fields_groups', $row, 'id');
		$this->ids['groups'][] = (int) $row->id;

		return (int) $row->id;
	}

	/**
	 * Assigns one of the fixture's fields to a category (0 = all categories).
	 */
	public function fieldCategory(string $fieldName, int $categoryId): void
	{
		$row = (object) ['field_id' => $this->fieldId($fieldName), 'category_id' => $categoryId];
		$this->db->insertObject('#__fields_categories', $row);
	}

	/**
	 * Inserts a published, public com_content category outside the nested set (lft = rgt = 0).
	 */
	public function brokenCategory(string $slug): int
	{
		$category = $this->category($slug);
		$this->exec('UPDATE #__categories SET lft = 0, rgt = 0 WHERE id = ' . (int) $category['id']);

		return $category['id'];
	}

	public function fieldValue(string $fieldName, int $articleId, string $value): void
	{
		$fieldId = $this->fieldId($fieldName);
		$row     = (object) ['field_id' => $fieldId, 'item_id' => (string) $articleId, 'value' => $value];
		$this->db->insertObject('#__fields_values', $row);
	}

	/**
	 * Deletes every row this fixture inserted (and nothing else).
	 */
	public function cleanup(): void
	{
		$this->deleteRows($this->ids['content'], $this->ids['categories'], $this->ids['tags'], $this->ids['fields']);
		$this->deleteGroups($this->ids['groups']);
		$this->ids = ['content' => [], 'categories' => [], 'tags' => [], 'fields' => [], 'groups' => []];
	}

	/**
	 * Removes rows a crashed earlier run left behind; only rows with the fixture prefix.
	 */
	private function purgeLeftovers(): void
	{
		$like = $this->db->quote(self::PREFIX . '%');
		$ids  = fn (string $table, string $column, string $extra = ''): array => array_map(
			'intval',
			$this->db->setQuery(
				'SELECT ' . $this->db->quoteName('id') . ' FROM ' . $this->db->quoteName($table)
				. ' WHERE ' . $this->db->quoteName($column) . ' LIKE ' . $like . $extra
			)->loadColumn()
		);

		$this->deleteRows(
			$ids('#__content', 'alias'),
			$ids('#__categories', 'alias', ' AND ' . $this->db->quoteName('extension') . ' = ' . $this->db->quote('com_content')),
			$ids('#__tags', 'alias'),
			$ids('#__fields', 'name', ' AND ' . $this->db->quoteName('context') . ' = ' . $this->db->quote('com_content.article'))
		);
		$this->deleteGroups($ids('#__fields_groups', 'title'));
	}

	/**
	 * @param   list<int>  $content
	 * @param   list<int>  $categories
	 * @param   list<int>  $tags
	 * @param   list<int>  $fields
	 */
	private function deleteRows(array $content, array $categories, array $tags, array $fields): void
	{
		$in = static fn (array $ids): string => implode(',', array_map('intval', $ids));

		if ($fields !== []) {
			$this->exec('DELETE FROM #__fields_categories WHERE field_id IN (' . $in($fields) . ')');
			$this->exec('DELETE FROM #__fields_values WHERE field_id IN (' . $in($fields) . ')');
			$this->exec('DELETE FROM #__fields WHERE id IN (' . $in($fields) . ')');
		}

		if ($tags !== []) {
			$this->exec('DELETE FROM #__contentitem_tag_map WHERE tag_id IN (' . $in($tags) . ')');
			$this->exec('DELETE FROM #__tags WHERE id IN (' . $in($tags) . ')');
		}

		if ($content !== []) {
			$this->exec(
				'DELETE FROM #__contentitem_tag_map WHERE type_alias = ' . $this->db->quote('com_content.article')
				. ' AND content_item_id IN (' . $in($content) . ')'
			);
			$this->exec('DELETE FROM #__content WHERE id IN (' . $in($content) . ')');
		}

		if ($categories !== []) {
			$this->exec('DELETE FROM #__categories WHERE id IN (' . $in($categories) . ')');
		}
	}

	/**
	 * @param   list<int>  $groups  Fixture field-group ids (their fields are deleted first).
	 */
	private function deleteGroups(array $groups): void
	{
		if ($groups !== []) {
			$this->exec('DELETE FROM #__fields_groups WHERE id IN (' . implode(',', array_map('intval', $groups)) . ')');
		}
	}

	private function exec(string $sql): void
	{
		$this->db->setQuery($sql)->execute();
	}

	private function fieldId(string $name): int
	{
		return (int) $this->db->setQuery(
			$this->db->getQuery(true)
				->select($this->db->quoteName('id'))
				->from($this->db->quoteName('#__fields'))
				->where($this->db->quoteName('name') . ' = ' . $this->db->quote($name))
				->where($this->db->quoteName('id') . ' IN (' . implode(',', array_map('intval', $this->ids['fields'])) . ')')
		)->loadResult();
	}

	private function maxRgt(string $table): int
	{
		return (int) $this->db->setQuery('SELECT MAX(' . $this->db->quoteName('rgt') . ') FROM ' . $this->db->quoteName($table))->loadResult();
	}
}
