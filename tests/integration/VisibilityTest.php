<?php

declare(strict_types=1);

/**
 * Guest visibility of ContentRepository (latest, search, find) and search escaping
 * (Review Focus 2), against the database of a local Joomla site with its own fixture rows.
 * Run: bash tests/integration/run.sh VisibilityTest
 */

require __DIR__ . '/bootstrap.php';

use HKweb\Plugin\System\PublicMcp\Config\Collection;
use HKweb\Plugin\System\PublicMcp\Content\ContentRepository;
use HKweb\Plugin\System\PublicMcp\Content\ItemRow;

$utc     = new \DateTimeZone('UTC');
$now     = new \DateTimeImmutable('now', $utc);
$sql     = static fn (\DateTimeImmutable $d): string => $d->setTimezone($utc)->format('Y-m-d H:i:s');
$ids     = static fn (array $items): array => array_map(static fn (ItemRow $r): int => $r->id, $items);
$sorted  = static function (array $list): array {
	sort($list);

	return $list;
};
$restricted = max($guestViewLevels) + 1000; // a view level the guest certainly lacks

$fx = new Fixture($testDb);

try {
	// Categories: root R (published) with
	//   U  unpublished           -> G published child of U (ancestor unpublished)
	//   RA published, restricted access
	//   S  published, accessible (only with includeSubcategories)
	// and O, a separate published root outside the collection.
	$r  = $fx->category('root', span: 5);
	$u  = $fx->category('unpublished', $r, 0, 1, 1);
	$g  = $fx->category('child-of-unpublished', $u, 1, 1);
	$ra = $fx->category('restricted', $r, 1, $restricted);
	$s  = $fx->category('sub', $r, 1, 1);
	$o  = $fx->category('outside');

	$exposed = $fx->field('exposed');
	$hidden  = $fx->field('hidden');
	$offline = $fx->field('unpublished-field', 0);
	// Field groups and category assignment (core FieldsModel rules).
	$inGroupOff = $fx->field('in-unpublished-group', 1, 1, $fx->fieldGroup('group-off', 0));
	$inGroupReg = $fx->field('in-restricted-group', 1, 1, $fx->fieldGroup('group-restricted', 1, $restricted));
	$inGroupOk  = $fx->field('in-public-group', 1, 1, $fx->fieldGroup('group-ok'));
	$elsewhere  = $fx->field('assigned-elsewhere');
	$toRoot     = $fx->field('assigned-to-root');
	$toAll      = $fx->field('assigned-all');
	$fx->fieldCategory($elsewhere, $o['id']);
	$fx->fieldCategory($toRoot, $r['id']);
	$fx->fieldCategory($toAll, 0);
	$fx->fieldCategory($toAll, $o['id']);

	$visible = $fx->article('visible', $r['id'], [
		'title'     => 'PublicMCP fixture visible publicmcptoken',
		'introtext' => '<p>Dit is 100% zeker, zei de carnaval\'s vorst.</p>',
		'metadesc'  => 'Omschrijving',
	]);
	$visible2 = $fx->article('visible-site-language', $r['id'], [
		'title'        => 'PublicMCP fixture second publicmcptoken',
		'introtext'    => '<p>Al 1000 jaar feest.</p>',
		'language'     => $siteLanguage,
		'publish_up'   => $sql($now->modify('-2 days')),
		'publish_down' => $sql($now->modify('+2 days')),
	]);
	$hiddenIds = [
		'state=0'                         => $fx->article('state-0', $r['id'], ['state' => 0, 'title' => 'publicmcptoken a']),
		'publish_up tomorrow'             => $fx->article('publish-up-tomorrow', $r['id'], ['publish_up' => $sql($now->modify('+1 day')), 'title' => 'publicmcptoken b']),
		'publish_down yesterday'          => $fx->article('publish-down-yesterday', $r['id'], ['publish_down' => $sql($now->modify('-1 day')), 'title' => 'publicmcptoken c']),
		'access restricted'               => $fx->article('access-2', $r['id'], ['access' => $restricted, 'title' => 'publicmcptoken d']),
		'unpublished category'            => $fx->article('in-unpublished-category', $u['id'], ['title' => 'publicmcptoken e']),
		'published child of unpublished'  => $fx->article('in-child-of-unpublished', $g['id'], ['title' => 'publicmcptoken f']),
		'restricted category'             => $fx->article('in-restricted-category', $ra['id'], ['title' => 'publicmcptoken g']),
		'other language'                  => $fx->article('en-gb', $r['id'], ['language' => $siteLanguage === 'en-GB' ? 'de-DE' : 'en-GB', 'title' => 'publicmcptoken h']),
		'trashed'                         => $fx->article('trashed', $r['id'], ['state' => -2, 'title' => 'publicmcptoken i']),
	];
	$inSub     = $fx->article('in-sub', $s['id'], ['title' => 'publicmcptoken sub', 'metadesc' => 'Korting 50%', 'created' => $sql($now->modify('-30 days'))]);
	$outside   = $fx->article('outside', $o['id'], ['title' => 'publicmcptoken outside']);

	$fx->fieldValue($exposed, $visible, 'open waarde');
	$fx->fieldValue($hidden, $visible, 'geheime waarde');
	$fx->fieldValue($offline, $visible, 'uit waarde');
	$fx->fieldValue($inGroupOff, $visible, 'groep uit');
	$fx->fieldValue($inGroupReg, $visible, 'groep beperkt');
	$fx->fieldValue($inGroupOk, $visible, 'groep open');
	$fx->fieldValue($elsewhere, $visible, 'andere categorie');
	$fx->fieldValue($toAll, $visible, 'overal');
	$fx->fieldValue($toRoot, $inSub, 'bovenliggende categorie');

	$broken        = $fx->brokenCategory('broken-nested-set');
	$inBroken      = $fx->article('in-broken-category', $broken, ['title' => 'publicmcptoken broken']);

	$tagGroup = $fx->tag('group', span: 2);
	$tagOk    = $fx->tag('ok', $tagGroup);
	$tagOff   = $fx->tag('unpublished', $tagGroup, 0);
	$fx->tagArticle($visible, $tagOk['id']);
	$fx->tagArticle($visible, $tagOff['id']);

	$collection = static fn (string $name, array $cats, bool $sub, array $fields = []): Collection => new Collection(
		$name,
		$name,
		'',
		'articles',
		$cats,
		$sub,
		$fields,
		[],
		null
	);
	$withSub    = $collection('fixture', [$r['id']], true, [$exposed, $offline, $inGroupOff, $inGroupReg, $inGroupOk, $elsewhere, $toRoot, $toAll]);
	$brokenColl = $collection('fixture_broken', [$broken], false);
	$withoutSub = $collection('fixture_flat', [$r['id']], false);
	$other      = $collection('fixture_other', [$o['id']], false);

	$repo = new ContentRepository($testDb, $guestViewLevels, $siteLanguage, $siteTz, $now);

	echo "latest()\n";
	$page = $repo->latest($withSub, null, null, 20, 0);
	check('only visible articles (+ visible subcategory)', $sorted($ids($page->items)), $sorted([$visible, $visible2, $inSub]));
	check('ordered by publish_up/created DESC', $ids($page->items)[2], $inSub);
	check('no next page', $page->nextCursor, null);
	check('without subcategories: only R', $sorted($ids($repo->latest($withoutSub, null, null, 20, 0)->items)), $sorted([$visible, $visible2]));

	foreach ($hiddenIds as $why => $id) {
		check("latest() hides $why", \in_array($id, $ids($page->items), true), false);
	}

	$p1 = $repo->latest($withSub, null, null, 2, 0);
	check('page 1 has 2 items', \count($p1->items), 2);
	check('page 1 cursor = base64(2)', $p1->nextCursor, base64_encode('2'));
	$p2 = $repo->latest($withSub, null, null, 2, 2);
	check('page 2 has the rest', $ids($p2->items), [$inSub]);
	check('page 2 has no cursor', $p2->nextCursor, null);

	$today = $now->setTimezone($siteTz)->format('Y-m-d');
	check(
		'latest() from today drops the 30-day-old one',
		$sorted($ids($repo->latest($withSub, $today, null, 20, 0)->items)),
		$sorted([$visible])
	);
	check(
		'latest() to 3 days ago keeps the 30-day-old one only',
		$ids($repo->latest($withSub, null, $now->modify('-3 days')->setTimezone($siteTz)->format('Y-m-d'), 20, 0)->items),
		[$inSub]
	);

	echo "\nItemRow\n";
	$row = $repo->find([$withSub], $visible);
	check('find() returns the visible article', $row?->id, $visible);
	check('title', $row?->title, 'PublicMCP fixture visible publicmcptoken');
	check('catid', $row?->catid, $r['id']);
	check('metadesc', $row?->metadesc, 'Omschrijving');
	check('exposed field present', $row?->fieldValues[$exposed] ?? null, 'open waarde');
	check('field not in exposedFields absent', \array_key_exists($hidden, $row?->fieldValues ?? []), false);
	check('unpublished field absent even when exposed', \array_key_exists($offline, $row?->fieldValues ?? []), false);
	check('field in an unpublished group absent', \array_key_exists($inGroupOff, $row?->fieldValues ?? []), false);
	check('field in a restricted-access group absent', \array_key_exists($inGroupReg, $row?->fieldValues ?? []), false);
	check('field in a published public group present', $row?->fieldValues[$inGroupOk] ?? null, 'groep open');
	check('field assigned to another category absent', \array_key_exists($elsewhere, $row?->fieldValues ?? []), false);
	check('field assigned to category 0 (all) present', $row?->fieldValues[$toAll] ?? null, 'overal');
	check('field assigned to an ancestor category present', $repo->find([$withSub], $inSub)?->fieldValues[$toRoot] ?? null, 'bovenliggende categorie');
	check('category outside the nested set fails closed', $repo->find([$brokenColl], $inBroken), null);
	check('limit above MAX_LIMIT is clamped, not an error', thrownBy(static fn () => $repo->latest($withSub, null, null, 100000, 0)), null);
	check('MAX_LIMIT is 100', ContentRepository::MAX_LIMIT, 100);
	check('only the published tag', array_column($row?->tags ?? [], 'alias'), [Fixture::PREFIX . 'ok']);
	check('tag carries parent_id', $row?->tags[0]['parent_id'] ?? null, $tagGroup['id']);
	check('collections the item is in', $row?->collections, ['fixture']);

	echo "\nfind()\n";

	foreach ($hiddenIds as $why => $id) {
		check("find() hides $why", $repo->find([$withSub], $id), null);
	}

	check('find() outside the collections -> null', $repo->find([$withSub], $outside), null);
	check('find() in the other collection', $repo->find([$withSub, $other], $outside)?->id, $outside);
	check('find() subcategory without includeSubcategories -> null', $repo->find([$withoutSub], $inSub), null);
	check('find() with no collections -> null', $repo->find([], $visible), null);
	check('find() unknown id -> null', $repo->find([$withSub], 2147483000), null);

	echo "\nsearch()\n";
	$found = $repo->search([$withSub], 'publicmcptoken', 20, 0);
	check('search() only visible', $sorted($ids($found->items)), $sorted([$visible, $visible2, $inSub]));
	check('search() over two collections', \count($repo->search([$withSub, $other], 'publicmcptoken', 20, 0)->items), 4);
	check("search('100%') matches only text with '100%'", $ids($repo->search([$withSub], '100%', 20, 0)->items), [$visible]);
	check("search('%') matches only fixtures with '%'", $ids($repo->search([$withSub], '%', 20, 0)->items), [$visible, $inSub]);
	check("search('_') matches nothing", $ids($repo->search([$withSub], '_', 20, 0)->items), []);
	check("search(\"carnaval's\") finds it, no SQL error", $ids($repo->search([$withSub], "carnaval's", 20, 0)->items), [$visible]);
	check("search('\\\\') is a literal backslash (no text ending in % matches)", $ids($repo->search([$withSub], '\\', 20, 0)->items), []);
	check('search() empty term throws', thrownBy(static fn () => $repo->search([$withSub], '   ', 20, 0)), \InvalidArgumentException::class);
	check('search() 201 chars throws', thrownBy(static fn () => $repo->search([$withSub], str_repeat('a', 201), 20, 0)), \InvalidArgumentException::class);
	check('search() 200 chars is fine', thrownBy(static fn () => $repo->search([$withSub], str_repeat('é', 200), 20, 0)), null);
	check('search() no collections -> empty', $repo->search([], 'publicmcptoken', 20, 0)->items, []);

	echo "\nsearch() with several words\n";
	$old      = static fn (int $days): string => $sql($now->modify("-$days days"));
	$inText   = $fx->article('words-text', $r['id'], ['title' => 'PublicMCP fixture verslag', 'introtext' => '<p>De zqjeugdprins kwam aan bij de zqintocht.</p>', 'publish_up' => $old(1)]);
	$split    = $fx->article('words-split', $r['id'], ['title' => 'PublicMCP zqjeugdprins', 'introtext' => '<p>Over de ZQINTOCHT.</p>', 'publish_up' => $old(2)]);
	$reversed = $fx->article('words-title', $r['id'], ['title' => 'PublicMCP zqintocht van de zqjeugdprins', 'introtext' => '<p>x</p>', 'publish_up' => $old(3)]);
	$phrase   = $fx->article('words-phrase', $r['id'], ['title' => 'PublicMCP zqjeugdprins zqintocht', 'introtext' => '<p>x</p>', 'publish_up' => $old(4)]);
	$fx->article('words-one', $r['id'], ['title' => 'PublicMCP zqjeugdprins solo', 'introtext' => '<p>x</p>', 'publish_up' => $old(1)]);
	$fx->article('words-hidden', $r['id'], ['title' => 'PublicMCP zqjeugdprins zqintocht concept', 'introtext' => '<p>x</p>', 'state' => 0]);
	$words    = static fn (string $q, int $limit = 20, int $offset = 0): array => $ids($repo->search([$withSub], $q, $limit, $offset)->items);
	check('every word, any column, any order; title matches first', $words('zqjeugdprins zqintocht'), [$phrase, $reversed, $inText, $split]);
	check('a quoted phrase', $words('"zqjeugdprins zqintocht"'), [$phrase]);
	check('a word that is nowhere gives nothing', $words('zqjeugdprins zqnergens'), []);
	check('paging keeps the ranking', array_merge($words('zqjeugdprins zqintocht', 2), $words('zqjeugdprins zqintocht', 2, 2)), [$phrase, $reversed, $inText, $split]);
	check("quotes and wildcards in words: no SQL error", $words("zq' OR 1=1 -- % _"), []);

	echo "\nfindByAlias(), images and modified\n";
	$aliasA = $fx->article('same-alias', $r['id'], ['images' => '{"image_intro":"images/x.jpg"}', 'modified' => '2026-01-02 03:04:05']);
	$fx->article('hidden-alias', $r['id'], ['state' => 0]);
	$byAlias = $repo->findByAlias([$withSub], Fixture::PREFIX . 'same-alias');
	check('finds the alias', $ids($byAlias), [$aliasA]);
	check('images and modified are read', [$byAlias[0]->images, $byAlias[0]->modified], ['{"image_intro":"images/x.jpg"}', '2026-01-02 03:04:05']);
	check('an unpublished item stays hidden', $repo->findByAlias([$withSub], Fixture::PREFIX . 'hidden-alias'), []);
	check('not in this collection, or no collection', [$repo->findByAlias([], Fixture::PREFIX . 'same-alias'), $repo->findByAlias([$withSub], "x' OR '1'='1")], [[], []]);

	echo "\nsearch() in block-JSON intro text (I3)\n";
	$blockIntro = (string) json_encode(['articletext0' => ['text' => '<p>Eén keer per jaar: café-avond, één tafel, en/of "pubquiz" — ideeën welkom.</p>']]);
	check('fixture intro text really is escaped JSON', str_contains($blockIntro, '\u00e9') && str_contains($blockIntro, '\/') && !str_contains($blockIntro, 'café'), true);
	$blockItem = $fx->article('block-json', $r['id'], ['title' => 'PublicMCP fixture block', 'introtext' => $blockIntro]);
	$plainItem = $fx->article('plain-cafe', $r['id'], ['title' => 'PublicMCP fixture plain', 'introtext' => '<p>Het café is open.</p>']);
	$hits      = static fn (string $q): array => $ids($repo->search([$withSub], $q, 20, 0)->items);
	check("search('café') finds the block-JSON body and the plain one", $sorted($hits('café')), $sorted([$blockItem, $plainItem]));
	check("search('één') finds the block-JSON body", $hits('één'), [$blockItem]);
	check("search('ideeën') finds the block-JSON body", $hits('ideeën'), [$blockItem]);
	check("search('en/of') finds the escaped slash", $hits('en/of'), [$blockItem]);
	check("search('\"pubquiz\"') finds the escaped quotes", $hits('"pubquiz"'), [$blockItem]);
	check("search('% \\u00e9') stays literal (no wildcard)", $hits('%\\u00e9'), []);
	check('jsonForms of plain ASCII is empty', ContentRepository::jsonForms('carnaval'), []);
	check('jsonForms of café', ContentRepository::jsonForms('café'), ['caf\\u00e9']);
} finally {
	$fx->cleanup();
}

$left = (int) $testDb->setQuery(
	'SELECT COUNT(*) FROM ' . $testDb->quoteName('#__content') . ' WHERE ' . $testDb->quoteName('alias')
	. ' LIKE ' . $testDb->quote(Fixture::PREFIX . '%')
)->loadResult();
echo "\ncleanup\n";
check('no fixture articles left', $left, 0);

finish('VisibilityTest');
