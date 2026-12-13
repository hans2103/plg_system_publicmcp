<?php

declare(strict_types=1);

/**
 * ContentRepository::upcoming(): the local-day window for events (UTC `created` vs local dates,
 * multi-day items via the end-date field, blank/invalid end dates), a custom start field, and the
 * tag filter (OR within a tag group, AND between groups).
 * Run: bash tests/integration/run.sh UpcomingTest
 */

require __DIR__ . '/bootstrap.php';

use HKweb\Plugin\System\PublicMcp\Config\Collection;
use HKweb\Plugin\System\PublicMcp\Config\EventMapping;
use HKweb\Plugin\System\PublicMcp\Content\ContentRepository;
use HKweb\Plugin\System\PublicMcp\Content\EventDates;
use HKweb\Plugin\System\PublicMcp\Content\ItemRow;

$utc    = new \DateTimeZone('UTC');
$now    = new \DateTimeImmutable('now', $utc);
$local  = $now->setTimezone($siteTz)->setTime(0, 0);
$day    = static fn (int $offset): string => $local->modify("$offset days")->format('Y-m-d');
// A local wall-clock moment, stored as UTC like Joomla stores `created`.
$at     = static fn (int $offset, string $time): string => (new \DateTimeImmutable($local->modify("$offset days")->format('Y-m-d') . ' ' . $time, $siteTz))
	->setTimezone($utc)->format('Y-m-d H:i:s');
$ids    = static fn (array $items): array => array_map(static fn (ItemRow $r): int => $r->id, $items);
$sorted = static function (array $list): array {
	sort($list);

	return $list;
};

$fx = new Fixture($testDb);

try {
	$events = $fx->category('events');
	$byFld  = $fx->category('events-by-field');
	$tagged = $fx->category('events-tagged');

	$edate  = $fx->field('edate');
	$stime  = $fx->field('stime');
	$start  = $fx->field('start');
	$secret = $fx->field('secret');

	$lateToday     = $fx->article('late-today', $events['id'], ['created' => $at(0, '22:30:00')]);
	$earlyTomorrow = $fx->article('early-tomorrow', $events['id'], ['created' => $at(1, '00:30:00')]);
	$multiDay      = $fx->article('multi-day', $events['id'], ['created' => $at(-3, '20:00:00')]);
	$blankEnd      = $fx->article('blank-edate', $events['id'], ['created' => $at(-1, '20:00:00')]);
	$garbageEnd    = $fx->article('garbage-edate', $events['id'], ['created' => $at(-1, '20:00:00')]);
	$endBeforeStart = $fx->article('edate-before-start', $events['id'], ['created' => $at(-1, '20:00:00')]);
	$past          = $fx->article('past', $events['id'], ['created' => $at(-10, '20:00:00')]);
	$far           = $fx->article('far', $events['id'], ['created' => $at(10, '20:00:00')]);
	$unpublished   = $fx->article('unpublished-event', $events['id'], ['created' => $at(0, '20:00:00'), 'state' => 0]);

	$fx->fieldValue($edate, $multiDay, $day(1) . ' 00:00:00');
	$fx->fieldValue($edate, $blankEnd, '0000-00-00 00:00:00');
	$fx->fieldValue($edate, $garbageEnd, 'binnenkort');
	$fx->fieldValue($edate, $endBeforeStart, $day(-3));
	$fx->fieldValue($stime, $lateToday, '22:30');
	$fx->fieldValue($secret, $lateToday, 'niet naar buiten');

	$mapping = new EventMapping('created', $edate, $stime, null, []);
	$agenda  = new Collection('fixture_agenda', 'Agenda', '', 'events', [$events['id']], false, [], [], $mapping);
	$repo    = new ContentRepository($testDb, $guestViewLevels, $siteLanguage, $siteTz, $now);

	echo "Local-day window (created is UTC)\n";
	$all = $repo->upcoming($agenda, $day(0), null, [], 20, 0);
	check('from today: today, tomorrow, multi-day, far', $sorted($ids($all->items)), $sorted([$lateToday, $earlyTomorrow, $multiDay, $far]));
	check('ordered by start ascending', $ids($all->items), [$multiDay, $lateToday, $earlyTomorrow, $far]);
	check('today only: 22:30 today and the running multi-day item', $sorted($ids($repo->upcoming($agenda, $day(0), $day(0), [], 20, 0)->items)), $sorted([$lateToday, $multiDay]));
	check('tomorrow only: 00:30 tomorrow (UTC: still today) and multi-day', $sorted($ids($repo->upcoming($agenda, $day(1), $day(1), [], 20, 0)->items)), $sorted([$earlyTomorrow, $multiDay]));
	check('day after tomorrow: multi-day is over', $ids($repo->upcoming($agenda, $day(2), $day(2), [], 20, 0)->items), []);
	check('blank (0000-00-00) end date, started yesterday: not upcoming', \in_array($blankEnd, $ids($all->items), true), false);
	check('unparseable end date: not upcoming', \in_array($garbageEnd, $ids($all->items), true), false);
	check('end date before start: not upcoming', \in_array($endBeforeStart, $ids($all->items), true), false);
	check('past item: not upcoming', \in_array($past, $ids($all->items), true), false);
	check('unpublished item: not upcoming', \in_array($unpublished, $ids($all->items), true), false);
	check('from yesterday includes the blank-end item', \in_array($blankEnd, $ids($repo->upcoming($agenda, $day(-1), null, [], 20, 0)->items), true), true);

	$p1 = $repo->upcoming($agenda, $day(0), null, [], 3, 0);
	check('page of 3 has a cursor', $p1->nextCursor, base64_encode('3'));
	check('page 2 holds the last one', $ids($repo->upcoming($agenda, $day(0), null, [], 3, 3)->items), [$far]);

	$late = null;

	foreach ($all->items as $item) {
		if ($item->id === $lateToday) {
			$late = $item;
		}
	}

	check('event field stime is loaded (not in exposedFields)', $late?->fieldValues[$stime] ?? null, '22:30');
	check('field that is neither exposed nor mapped stays out', \array_key_exists($secret, $late?->fieldValues ?? []), false);
	check('multi-day end date loaded raw', $repo->find([$agenda], $multiDay)?->fieldValues[$edate] ?? null, $day(1) . ' 00:00:00');
	check('invalid from date throws', thrownBy(static fn () => $repo->upcoming($agenda, '2026-13-01', null, [], 20, 0)), \InvalidArgumentException::class);
	check('to before from throws', thrownBy(static fn () => $repo->upcoming($agenda, $day(1), $day(0), [], 20, 0)), \InvalidArgumentException::class);
	check(
		'upcoming() on an articles collection throws',
		thrownBy(static fn () => $repo->upcoming(new Collection('x', 'x', '', 'articles', [$events['id']], false, [], [], null), $day(0), null, [], 20, 0)),
		\InvalidArgumentException::class
	);

	echo "\nsearch() with dates\n";
	$newsCat  = $fx->category('events-news');
	$news     = new Collection('fixture_news', 'Nieuws', '', 'articles', [$newsCat['id']], false, [], [], null);
	$newsNow  = $fx->article('news-today', $newsCat['id'], ['created' => $at(-40, '12:00:00'), 'publish_up' => $at(0, '00:00:00')]);
	$newsOld  = $fx->article('news-old', $newsCat['id'], ['created' => $at(-5, '12:00:00')]);
	$found    = static fn (array $in, ?string $from, ?string $to, int $limit = 20, int $offset = 0): array => $ids($repo->search($in, 'fixture', $limit, $offset, $from, $to)->items);
	check('from today: the same events as upcoming(), soonest first', $found([$agenda], $day(0), null), [$multiDay, $lateToday, $earlyTomorrow, $far]);
	check('from/to: one day', $found([$agenda], $day(1), $day(1)), [$multiDay, $earlyTomorrow]);
	check('only to: past events', $sorted($found([$agenda], null, $day(-2))), $sorted([$multiDay, $past]));
	check('without dates: everything', \count($found([$agenda], null, null)), 8);
	check('events and articles: events first, each by its own date', $found([$news, $agenda], $day(0), $day(1)), [$multiDay, $lateToday, $earlyTomorrow, $newsNow]);
	check('articles by publication date', [$found([$news], $day(-6), $day(-1)), $found([$news], $day(-6), null)], [[$newsOld], [$newsNow, $newsOld]]);
	check('paging keeps the order', array_merge($found([$news, $agenda], $day(0), null, 2), $found([$news, $agenda], $day(0), null, 2, 2)), [$multiDay, $lateToday, $earlyTomorrow, $far]);
	check('search: invalid date throws', thrownBy(static fn () => $repo->search([$agenda], 'fixture', 5, 0, '2026-02-30')), \InvalidArgumentException::class);

	echo "\nStart date from a custom field (local date text)\n";
	$fToday    = $fx->article('field-today', $byFld['id'], ['created' => $at(-60, '12:00:00')]);
	$fTomorrow = $fx->article('field-tomorrow', $byFld['id'], ['created' => $at(-60, '12:00:00')]);
	$fGarbage  = $fx->article('field-garbage', $byFld['id'], ['created' => $at(0, '12:00:00')]);
	$fNone     = $fx->article('field-none', $byFld['id'], ['created' => $at(0, '12:00:00')]);
	$fx->fieldValue($start, $fToday, $day(0) . ' 00:00:00');
	$fx->fieldValue($start, $fTomorrow, $day(1));
	$fx->fieldValue($start, $fGarbage, 'ooit');

	$byField = new Collection('fixture_byfield', 'F', '', 'events', [$byFld['id']], false, [], [], new EventMapping('field:' . $start, null, null, null, []));
	check('field start: today only', $ids($repo->upcoming($byField, $day(0), $day(0), [], 20, 0)->items), [$fToday]);
	check('field start: from today', $ids($repo->upcoming($byField, $day(0), null, [], 20, 0)->items), [$fToday, $fTomorrow]);
	check('search from today, start in a field', $found([$byField], $day(0), null), [$fToday, $fTomorrow]);
	check('search from tomorrow over two kinds of start', $sorted($found([$byField, $agenda], $day(1), $day(1))), $sorted([$fTomorrow, $earlyTomorrow, $multiDay]));
	check('field start: invalid or missing value never upcoming', array_intersect([$fGarbage, $fNone], $ids($repo->upcoming($byField, '2000-01-01', null, [], 20, 0)->items)), []);
	$fNoStart = $fx->article('field-no-start-with-end', $byFld['id'], ['created' => $at(-3, '12:00:00')]);
	$fx->fieldValue($edate, $fNoStart, $day(1));
	$byFieldEnd = new Collection('fixture_byfield_end', 'F', '', 'events', [$byFld['id']], false, [], [], new EventMapping('field:' . $start, $edate, null, null, []));
	check('field start: no start value but a valid end date is not listed', $ids($repo->upcoming($byFieldEnd, $day(0), null, [], 20, 0)->items), [$fToday, $fTomorrow]);
	$fZero = $fx->article('field-zero-start-with-end', $byFld['id'], ['created' => $at(-3, '12:00:00')]);
	$fx->fieldValue($start, $fZero, '0000-00-00 00:00:00');
	$fx->fieldValue($edate, $fZero, $day(5));
	$fBad = $fx->article('field-feb30-start', $byFld['id'], ['created' => $at(-3, '12:00:00')]);
	$fx->fieldValue($start, $fBad, 'ooit');
	$fx->fieldValue($edate, $fBad, $day(5));
	check('field start 0000-00-00 or garbage with a future end date is not listed', array_intersect([$fZero, $fBad], $ids($repo->upcoming($byFieldEnd, $day(0), null, [], 20, 0)->items)), []);
	check('field start value is in fieldValues', $repo->find([$byField], $fToday)?->fieldValues[$start] ?? null, $day(0) . ' 00:00:00');


	echo "\nCalendar fields store UTC (C2): end and start dates in the field's own format\n";
	$calCat   = $fx->category('events-calendar');
	$calEnd   = $fx->field('edate-calendar', type: 'calendar', fieldparams: '{"showtime":0}');
	$textEnd  = $fx->field('edate-text');
	$calStart = $fx->field('start-calendar', type: 'calendar');
	// 14 February entered in the site timezone, saved by Joomla's USER_UTC filter.
	$feb14Utc = (new \DateTimeImmutable('2026-02-14 00:00:00', $siteTz))->setTimezone($utc)->format('Y-m-d H:i:s');

	if ($siteTz->getName() === 'Europe/Amsterdam') {
		check('14 Feb in Amsterdam is stored as 2026-02-13 23:00:00', $feb14Utc, '2026-02-13 23:00:00');
	}

	$calMulti = $fx->article('calendar-multi-day', $calCat['id'], ['created' => '2026-02-12 19:00:00']);
	$fx->fieldValue($calEnd, $calMulti, $feb14Utc);
	$txtMulti = $fx->article('text-end-multi-day', $calCat['id'], ['created' => '2026-02-12 19:00:00']);
	$fx->fieldValue($textEnd, $txtMulti, '2026-02-13');
	$calColl  = new Collection('fixture_cal', 'C', '', 'events', [$calCat['id']], false, [], [], new EventMapping('created', $calEnd, null, null, []));
	$txtColl  = new Collection('fixture_txt', 'T', '', 'events', [$calCat['id']], false, [], [], new EventMapping('created', $textEnd, null, null, []));
	check('calendar end 14 Feb: still listed on its last day (14 Feb)', \in_array($calMulti, $ids($repo->upcoming($calColl, '2026-02-14', '2026-02-14', [], 20, 0)->items), true), true);
	check('calendar end 14 Feb: over on 15 Feb', \in_array($calMulti, $ids($repo->upcoming($calColl, '2026-02-15', '2026-02-15', [], 20, 0)->items), true), false);
	check('text end 2026-02-13 (local): over on 14 Feb', \in_array($txtMulti, $ids($repo->upcoming($txtColl, '2026-02-14', '2026-02-14', [], 20, 0)->items), true), false);
	check('text end 2026-02-13 (local): listed on 13 Feb', \in_array($txtMulti, $ids($repo->upcoming($txtColl, '2026-02-13', '2026-02-13', [], 20, 0)->items), true), true);
	$found = $repo->find([$calColl], $calMulti);
	check('field meta of the calendar end field is loaded', $found?->fieldMeta[$calEnd]['type'] ?? null, 'calendar');
	check('EventDates: end_date is 14 February', $found !== null ? EventDates::from($found, $calColl->event, $siteTz, 'nl_NL')['end_date'] : null, '2026-02-14');

	$calCat2   = $fx->category('events-calendar-start');
	$calStart1 = $fx->article('calendar-start-14', $calCat2['id'], ['created' => '2026-01-01 10:00:00']);
	$fx->fieldValue($calStart, $calStart1, $feb14Utc);
	$calStart2 = $fx->article('calendar-start-bare', $calCat2['id'], ['created' => '2026-01-01 10:00:00']);
	$fx->fieldValue($calStart, $calStart2, '2026-02-15');
	$calStartColl = new Collection('fixture_calstart', 'S', '', 'events', [$calCat2['id']], false, [], [], new EventMapping('field:' . $calStart, null, null, null, []));
	check('calendar start 14 Feb: listed on 14 Feb only', $ids($repo->upcoming($calStartColl, '2026-02-14', '2026-02-14', [], 20, 0)->items), [$calStart1]);
	check('calendar start 14 Feb: not on 13 Feb', $ids($repo->upcoming($calStartColl, '2026-02-13', '2026-02-13', [], 20, 0)->items), []);
	check('calendar bare date 2026-02-15 (UTC midnight): listed on 15 Feb', $ids($repo->upcoming($calStartColl, '2026-02-15', '2026-02-15', [], 20, 0)->items), [$calStart2]);
	check('calendar starts ordered by UTC moment', $ids($repo->upcoming($calStartColl, '2026-02-01', null, [], 20, 0)->items), [$calStart1, $calStart2]);
	$f1 = $repo->find([$calStartColl], $calStart1);
	check('EventDates: calendar start_date 14 February', $f1 !== null ? EventDates::from($f1, $calStartColl->event, $siteTz, 'nl_NL')['start_date'] : null, '2026-02-14');

	echo "\nEnd-date field must be public and assigned\n";
	$hiddenCat  = $fx->category('events-hidden-end');
	$endOffGrp  = $fx->field('edate-unpublished-group', 1, 1, $fx->fieldGroup('event-group-off', 0));
	$endRegGrp  = $fx->field('edate-restricted-group', 1, 1, $fx->fieldGroup('event-group-restricted', 1, max($guestViewLevels) + 1000));
	$endElse    = $fx->field('edate-assigned-elsewhere');
	$fx->fieldCategory($endElse, $byFld['id']);

	foreach (['unpublished group' => $endOffGrp, 'restricted group' => $endRegGrp, 'assigned to another category' => $endElse] as $why => $field) {
		$item = $fx->article('end-' . $why, $hiddenCat['id'], ['alias' => Fixture::PREFIX . 'end-' . md5($why), 'created' => $at(-3, '20:00:00')]);
		$fx->fieldValue($field, $item, $day(1));
		$coll = new Collection('fixture_hidden_end', 'H', '', 'events', [$hiddenCat['id']], false, [], [], new EventMapping('created', $field, null, null, []));
		check("end date in a field in a $why does not keep the item upcoming", $ids($repo->upcoming($coll, $day(0), null, [], 20, 0)->items), []);
		check("and its value is not in fieldValues ($why)", \array_key_exists($field, $repo->find([$coll], $item)?->fieldValues ?? []), false);
	}

	echo "\nTag filter: OR within a group, AND between groups\n";
	$g1 = $fx->tag('g1', span: 3);
	$a1 = $fx->tag('a1', $g1);
	$a2 = $fx->tag('a2', $g1);
	$aOff = $fx->tag('a-unpublished', $g1, 0);
	$g2 = $fx->tag('g2', span: 2);
	$b1 = $fx->tag('b1', $g2);
	$b2 = $fx->tag('b2', $g2);
	$g3 = $fx->tag('g3', span: 1);
	$c1 = $fx->tag('c1', $g3);

	$x = $fx->article('tag-x', $tagged['id'], ['created' => $at(1, '20:00:00')]);
	$y = $fx->article('tag-y', $tagged['id'], ['created' => $at(2, '20:00:00')]);
	$z = $fx->article('tag-z', $tagged['id'], ['created' => $at(3, '20:00:00')]);
	$w = $fx->article('tag-w', $tagged['id'], ['created' => $at(4, '20:00:00')]);

	foreach ([[$x, $a1], [$x, $b1], [$y, $a2], [$z, $b2], [$w, $a1], [$w, $b2], [$z, $c1], [$y, $aOff]] as [$item, $tag]) {
		$fx->tagArticle($item, $tag['id']);
	}

	$tagAgenda = new Collection('fixture_tagged', 'T', '', 'events', [$tagged['id']], false, [], [$g1['id'], $g2['id']], $mapping);
	$alias     = static fn (array ...$tags): array => array_map(static fn (array $t): string => Fixture::PREFIX . ['a1', 'a2', 'b1', 'b2', 'c1', 'a-unpublished'][array_search($t['id'], [$a1['id'], $a2['id'], $b1['id'], $b2['id'], $c1['id'], $aOff['id']], true)], $tags);

	check('no tags: all four', $ids($repo->upcoming($tagAgenda, $day(0), null, [], 20, 0)->items), [$x, $y, $z, $w]);
	check('(a1 OR a2) AND b2 -> w', $ids($repo->upcoming($tagAgenda, $day(0), null, $alias($a1, $a2, $b2), 20, 0)->items), [$w]);
	check('a1 OR a2 -> x, y, w', $ids($repo->upcoming($tagAgenda, $day(0), null, $alias($a1, $a2), 20, 0)->items), [$x, $y, $w]);
	check('b1 -> x', $ids($repo->upcoming($tagAgenda, $day(0), null, $alias($b1), 20, 0)->items), [$x]);
	check('a1 AND (b1 OR b2) -> x, w', $ids($repo->upcoming($tagAgenda, $day(0), null, $alias($a1, $b1, $b2), 20, 0)->items), [$x, $w]);
	check('unknown alias throws', thrownBy(static fn () => $repo->upcoming($tagAgenda, $day(0), null, [Fixture::PREFIX . 'nope'], 20, 0)), \InvalidArgumentException::class);
	check('tag outside the configured groups throws', thrownBy(static fn () => $repo->upcoming($tagAgenda, $day(0), null, $alias($c1), 20, 0)), \InvalidArgumentException::class);
	check('unpublished tag throws', thrownBy(static fn () => $repo->upcoming($tagAgenda, $day(0), null, $alias($aOff), 20, 0)), \InvalidArgumentException::class);
	check('y lists only its published tag', array_column($repo->find([$tagAgenda], $y)?->tags ?? [], 'alias'), [Fixture::PREFIX . 'a2']);

	echo "\nTag groups for list_collections: published, guest-accessible, site language or '*'\n";
	$other = $siteLanguage === 'en-GB' ? 'nl-NL' : 'en-GB';
	$g4    = $fx->tag('g4', span: 4);
	$dAll  = $fx->tag('d-all', $g4);
	$dSite = $fx->tag('d-site', $g4, language: $siteLanguage);
	$dFor  = $fx->tag('d-foreign', $g4, language: $other);
	$dOff  = $fx->tag('d-unpublished', $g4, 0);
	$g5    = $fx->tag('g5-foreign', span: 1, language: $other);
	$e1    = $fx->tag('e1', $g5);
	$groupColl = new Collection('fixture_groups', 'G', '', 'events', [$tagged['id']], false, [], [$g4['id'], $g5['id']], $mapping);
	$groups    = $repo->tagGroups($groupColl);
	check('only the group in a valid language is listed', array_column($groups, 'alias'), [Fixture::PREFIX . 'g4']);
	check('children: published, site language or *', array_column($groups[0]['tags'] ?? [], 'alias'), [Fixture::PREFIX . 'd-all', Fixture::PREFIX . 'd-site']);
	check('foreign-language tag is not a valid filter', thrownBy(static fn () => $repo->upcoming($groupColl, $day(0), null, [Fixture::PREFIX . 'd-foreign'], 20, 0)), \InvalidArgumentException::class);
	check('site-language tag is a valid filter', thrownBy(static fn () => $repo->upcoming($groupColl, $day(0), null, [Fixture::PREFIX . 'd-site'], 20, 0)), null);
	check('no tag groups: empty', $repo->tagGroups($tagAgenda) !== [] && $repo->tagGroups(new Collection('n', 'N', '', 'events', [1], false, [], [], $mapping)) === [], true);
} finally {
	$fx->cleanup();
}

finish('UpcomingTest');
