<?php

declare(strict_types=1);

/**
 * Collection settings: parsing of the subform params into value objects.
 * Run: php tests/unit/CollectionConfigTest.php
 */

require __DIR__ . '/../bootstrap.php';

use HKweb\Plugin\System\PublicMcp\Config\CollectionConfig;

$throws = static function (array $param): bool {
	try {
		CollectionConfig::fromParams($param);
	} catch (\InvalidArgumentException) {
		return true;
	}

	return false;
};

$articles = [
	'name'                  => 'nieuws',
	'title'                 => 'Nieuws',
	'description'           => 'Nieuwsberichten',
	'type'                  => 'articles',
	'categories'            => ['15', '16'],
	'include_subcategories' => '1',
	'exposed_fields'        => ' prijs , ,  uitverkocht ',
	'tag_groups'            => [],
];
$events = [
	'name'                  => 'agenda',
	'title'                 => 'Agenda',
	'description'           => 'Activiteiten',
	'type'                  => 'events',
	'categories'            => ['39'],
	'include_subcategories' => '0',
	'exposed_fields'        => 'uitverkocht,ticketsale-url',
	'tag_groups'            => ['101', '102'],
	'start_source'          => 'created',
	'start_field'           => '',
	'end_date_field'        => 'edate',
	'start_time_field'      => 'stime',
	'end_time_field'        => 'etime',
	'location_fields'       => 'location, locatie-naam,locatie-adres , locatie-plaats',
];

// Joomla keys the rows collections0, collections1, ...
$config = CollectionConfig::fromParams(['collections0' => $articles, 'collections1' => $events]);

check('keys are the names', array_keys($config), ['nieuws', 'agenda']);

$n = $config['nieuws'];
check('articles: title', $n->title, 'Nieuws');
check('articles: description', $n->description, 'Nieuwsberichten');
check('articles: type', $n->type, 'articles');
check('articles: category ids are ints', $n->categoryIds, [15, 16]);
check('articles: subcategories', $n->includeSubcategories, true);
check('articles: exposed fields trimmed, empties dropped', $n->exposedFields, ['prijs', 'uitverkocht']);
check('articles: no tag groups', $n->tagGroupParentIds, []);
check('articles: no event mapping', $n->event, null);

$a = $config['agenda'];
check('events: type', $a->type, 'events');
check('events: subcategories off', $a->includeSubcategories, false);
check('events: tag groups are ints', $a->tagGroupParentIds, [101, 102]);
check('events: start source', $a->event?->startSource, 'created');
check('events: end date field', $a->event?->endDateField, 'edate');
check('events: start time field', $a->event?->startTimeField, 'stime');
check('events: end time field', $a->event?->endTimeField, 'etime');
check('events: location fields', $a->event?->locationFields, ['location', 'locatie-naam', 'locatie-adres', 'locatie-plaats']);

// stdClass rows and params (Joomla Registry may give objects)
$objects = json_decode((string) json_encode(['collections0' => $events]));
check('stdClass input', array_keys(CollectionConfig::fromParams((array) $objects)), ['agenda']);
check('list input (no keys)', array_keys(CollectionConfig::fromParams([$articles])), ['nieuws']);

// Optional event fields empty -> null / []
$minimal = ['name' => 'a', 'type' => 'events', 'start_source' => 'publish_up', 'categories' => '7'];
$m       = CollectionConfig::fromParams([$minimal])['a'];
check('minimal: title falls back to name', $m->title, 'a');
check('minimal: scalar category', $m->categoryIds, [7]);
check('minimal: end date null', $m->event?->endDateField, null);
check('minimal: start time null', $m->event?->startTimeField, null);
check('minimal: locations empty', $m->event?->locationFields, []);
check('minimal: start source publish_up', $m->event?->startSource, 'publish_up');

// start_source=field uses start_field
$field = $events;
$field['start_source'] = 'field';
$field['start_field']  = ' datum ';
check('field start source', CollectionConfig::fromParams([$field])['agenda']->event?->startSource, 'field:datum');

// Articles ignore event settings
$withEvent = $articles + ['start_source' => 'created'];
check('articles ignore start source', CollectionConfig::fromParams([$withEvent])['nieuws']->event, null);

// A freshly added row (only defaults) is skipped, not an error
$fresh = ['name' => '', 'title' => '', 'description' => '', 'type' => 'articles', 'categories' => [], 'include_subcategories' => '0',
	'exposed_fields' => '', 'tag_groups' => [], 'start_source' => 'created', 'start_field' => '', 'end_date_field' => '',
	'start_time_field' => '', 'end_time_field' => '', 'location_fields' => ''];
check('valid row + empty row -> one collection', array_keys(CollectionConfig::fromParams(['collections0' => $articles, 'collections1' => $fresh])), ['nieuws']);
check('only empty row -> none', CollectionConfig::fromParams([$fresh]), []);
check('row with only a description is not blank', $throws([['description' => 'x'] + $fresh]), true);
check('fromRaw accepts stdClass', array_keys(CollectionConfig::fromRaw(json_decode((string) json_encode(['c0' => $articles])))), ['nieuws']);
check('fromRaw null -> none', CollectionConfig::fromRaw(null), []);

// Empty config
check('empty param', CollectionConfig::fromParams([]), []);

// Invalid cases
check('duplicate name throws', $throws([$articles, $articles]), true);
check('name with capital throws', $throws([['name' => 'Nieuws'] + $articles]), true);
check('name with dash throws', $throws([['name' => 'a-b'] + $articles]), true);
check('name starting with digit throws', $throws([['name' => '1a'] + $articles]), true);
check('empty name throws', $throws([['name' => ''] + $articles]), true);
check('33 char name throws', $throws([['name' => 'a' . str_repeat('b', 32)] + $articles]), true);
check('32 char name is fine', $throws([['name' => 'a' . str_repeat('b', 31)] + $articles]), false);
check('unknown type throws', $throws([['type' => 'pages'] + $articles]), true);
check('events without start source throws', $throws([['start_source' => ''] + $events]), true);
check('events with start source key missing throws', $throws([array_diff_key($events, ['start_source' => 1])]), true);
check('start source field without field name throws', $throws([['start_source' => 'field', 'start_field' => ' '] + $events]), true);
check('unknown start source throws', $throws([['start_source' => 'modified'] + $events]), true);
check('non-array row throws', $throws(['nonsense']), true);

finish('CollectionConfigTest');
