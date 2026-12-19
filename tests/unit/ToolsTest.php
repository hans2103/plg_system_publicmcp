<?php

declare(strict_types=1);

/**
 * The four tools (list_collections, search, list_items, get_item) on a fake ContentSource, through McpServer.
 * Run: php tests/unit/ToolsTest.php
 */

require __DIR__ . '/../bootstrap.php';

use HKweb\Plugin\System\PublicMcp\Config\Collection;
use HKweb\Plugin\System\PublicMcp\Config\EventMapping;
use HKweb\Plugin\System\PublicMcp\Content\ContentSource;
use HKweb\Plugin\System\PublicMcp\Content\ItemRow;
use HKweb\Plugin\System\PublicMcp\Content\Page;
use HKweb\Plugin\System\PublicMcp\Content\TextRenderer;
use HKweb\Plugin\System\PublicMcp\Protocol\McpServer;
use HKweb\Plugin\System\PublicMcp\Tools\Cursor;
use HKweb\Plugin\System\PublicMcp\Tools\GetItemTool;
use HKweb\Plugin\System\PublicMcp\Tools\ItemLocator;
use HKweb\Plugin\System\PublicMcp\Tools\ItemPresenter;
use HKweb\Plugin\System\PublicMcp\Tools\ListCollectionsTool;
use HKweb\Plugin\System\PublicMcp\Tools\ListItemsTool;
use HKweb\Plugin\System\PublicMcp\Tools\SearchTool;
use HKweb\Plugin\System\PublicMcp\Tools\ToolContext;

/** Fake content source: fixed rows, records the arguments it got. */
final class FakeSource implements ContentSource
{
	/** @var list<array<string, mixed>> */
	public array $calls = [];

	public ?\Throwable $failWith = null;

	/** @param  array<string, list<ItemRow>>  $rows  collection name => rows */
	public function __construct(private readonly array $rows)
	{
	}

	public function latest(Collection $c, ?string $fromDate, ?string $toDate, int $limit, int $offset): Page
	{
		$this->calls[] = ['latest', $c->name, $fromDate, $toDate, $limit, $offset];

		return $this->page($this->rows[$c->name] ?? [], $limit, $offset);
	}

	public function upcoming(Collection $c, string $fromDate, ?string $toDate, array $tagAliases, int $limit, int $offset): Page
	{
		if ($this->failWith !== null) {
			throw $this->failWith;
		}

		$this->calls[] = ['upcoming', $c->name, $fromDate, $toDate, $tagAliases, $limit, $offset];

		return $this->page($this->rows[$c->name] ?? [], $limit, $offset);
	}

	public function search(array $collections, string $query, int $limit, int $offset, ?string $fromDate = null, ?string $toDate = null): Page
	{
		$names         = array_map(static fn (Collection $c): string => $c->name, $collections);
		$this->calls[] = ['search', $names, $query, $limit, $offset, ...($fromDate ?? $toDate) === null ? [] : [$fromDate, $toDate]];
		$rows          = [];

		foreach ($names as $n) {
			$rows = array_merge($rows, $this->rows[$n] ?? []);
		}

		return $this->page($rows, $limit, $offset);
	}

	public function find(array $collections, int $id): ?ItemRow
	{
		$this->calls[] = ['find', array_map(static fn (Collection $c): string => $c->name, $collections), $id];

		foreach ($this->rows as $rows) {
			foreach ($rows as $row) {
				if ($row->id === $id) {
					return $row;
				}
			}
		}

		return null;
	}

	public function findByAlias(array $collections, string $alias): array
	{
		return array_values(array_filter(array_merge(...array_values($this->rows)), static fn (ItemRow $row): bool => $row->alias === $alias));
	}

	public function tagGroups(Collection $c): array
	{
		return $c->name !== 'agenda' ? [] : [
			['alias' => 'doelgroep', 'title' => 'Doelgroep', 'tags' => [['alias' => 'jeugd', 'title' => 'Jeugd'], ['alias' => 'senioren', 'title' => 'Senioren']]],
			['alias' => 'toegankelijkheid', 'title' => 'Toegankelijkheid', 'tags' => [['alias' => 'rolstoel', 'title' => 'Rolstoeltoegankelijk']]],
		];
	}

	public function fieldLabels(array $names): array
	{
		return array_intersect_key(['bron' => 'Bron', 'prijs' => 'Prijs'], array_flip($names));
	}

	private function page(array $rows, int $limit, int $offset): Page
	{
		$slice = array_slice($rows, $offset, $limit);

		return new Page($slice, \count($rows) > $offset + $limit ? Cursor::encode($offset + $limit) : null);
	}
}

$tz  = new DateTimeZone('Europe/Amsterdam');
$now = new DateTimeImmutable('2026-12-01 23:30:00', new DateTimeZone('UTC')); // 00:30 on 2 Dec in Amsterdam

$collections = [
	'agenda' => new Collection('agenda', 'Agenda', 'Activiteiten in Voorbeeldstad', 'events', [39], false, ['prijs'], [5, 6],
		new EventMapping('created', 'edate', 'stime', 'etime', ['locatie'])),
	'nieuws' => new Collection('nieuws', 'Nieuws', '', 'articles', [15], false, ['bron'], [], null),
	'feest'  => new Collection('feest', 'Feesten', '', 'events', [40], false, [], [],
		new EventMapping('field:datum', null, null, null, [])),
];

$row = static fn (int $id, string $title, array $collections, string $created, ?string $publishUp = null, array $fields = [], array $tags = [], string $intro = '', string $meta = ''): ItemRow
	=> new ItemRow($id, $title, 'alias-' . $id, 15, '*', $intro, '', $created, $publishUp, $created, $meta, $fields, $tags, $collections);

$tagJeugd = ['id' => 7, 'alias' => 'jeugd', 'title' => 'Jeugd', 'parent_id' => 5];
$rows     = [
	'agenda' => [
		$row(1, 'Optocht', ['agenda'], '2026-12-05 19:00:00', null, ['stime' => '20:00', 'etime' => '23:00', 'locatie' => 'De Muze', 'prijs' => '5 euro', 'edate' => ''], [$tagJeugd], '<p>Grote optocht door de stad.</p>'),
		$row(2, 'Receptie', ['agenda'], '2026-12-06 10:00:00'),
		$row(4, 'Bal', ['agenda'], '2026-12-07 10:00:00'),
	],
	'nieuws' => [
		$row(10, 'Nieuwe Prins', ['nieuws'], '2026-11-01 10:00:00', '2026-11-30 23:30:00', ['bron' => 'Brabants Dagblad', 'geheim' => 'niet tonen'], [],
			'<p>Zie <a href="/agenda">agenda</a>, <a href="nieuws/x">x</a>, <a href="//cdn.example/a.js">cdn</a>, <a href="https://ext.example/p">ext</a>, <a href="#top">top</a> en <a href="mailto:a@b.nl">mail</a>.</p><p><img src="/images/prins.jpg" alt="Prins"></p>'),
		$row(11, 'Zonder velden', ['nieuws'], '2026-10-01 10:00:00', null, [], [], '', 'Alleen een metabeschrijving.'),
	],
	'feest'  => [
		$row(3, 'Feest', ['feest'], '2026-01-05 10:00:00', null, ['datum' => 'ooit']),
	],
];

$source  = new FakeSource($rows);
$logged  = [];
$t       = static fn (string $key, string ...$args): string => $key . '[' . implode('|', $args) . ']';
$render  = new TextRenderer(static fn (ItemRow $r): ?string => null, static fn (string $h, ItemRow $r): string => $h, false);
$url     = static fn (ItemRow $r): string => 'https://www.example.org/item/' . $r->id . '-' . $r->alias;
$present = new ItemPresenter($render, $url, 'https://www.example.org/', $collections, $tz, 'nl_NL');
$factory = 0;
$ctx     = new ToolContext(
	static function () use ($source, &$factory): ContentSource {
		$factory++;

		return $source;
	},
	$collections,
	$present,
	5,
	$tz,
	$now,
	$t,
	static function (Throwable $e) use (&$logged): void {
		$logged[] = $e->getMessage();
	},
	new ItemLocator('https://www.example.org/', static fn (string $route): ?int => ['prins' => 10, 'contact' => 0, '' => 0][$route] ?? null)
);

$server = new McpServer(
	'Test',
	'1.0',
	ListCollectionsTool::instructions('Openbare inhoud van Voorbeeldstad.', $collections),
	new ListCollectionsTool($ctx),
	new SearchTool($ctx),
	new ListItemsTool($ctx),
	new GetItemTool($ctx)
);

$meta = ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientInfo' => ['name' => 't', 'version' => '1'], 'io.modelcontextprotocol/clientCapabilities' => new stdClass()];
$rpc  = static function (string $method, array $params = [], bool $modern = true) use ($server, $meta): array {
	if ($modern) {
		$params['_meta'] = $meta;
	}

	$raw = (string) $server->handle(json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params]));

	return ['raw' => $raw, 'json' => json_decode($raw, true)];
};
$call = static function (string $name, array $args = []) use ($rpc): array {
	$r      = $rpc('tools/call', ['name' => $name, 'arguments' => (object) $args]);
	$result = $r['json']['result'] ?? [];

	return [
		'error'      => $result['isError'] ?? null,
		'text'       => $result['content'][0]['text'] ?? null,
		'structured' => $result['structuredContent'] ?? null,
		'raw'        => $r['raw'],
	];
};

// tools/list and the schemas.
$list = $rpc('tools/list');
check('tools/list does not build the repository', $factory, 0);
$tools = array_column($list['json']['result']['tools'], null, 'name');
check('four tools', array_keys($tools), ['list_collections', 'search', 'list_items', 'get_item']);
check('list_collections properties encode as {}', str_contains($list['raw'], '"properties":{},"additionalProperties":false'), true);
preg_match('/"name":"list_collections".*?"inputSchema":(\{.*?\}),"outputSchema"/', $list['raw'], $m);
check('list_collections inputSchema JSON', $m[1] ?? null, '{"type":"object","properties":{},"additionalProperties":false}');
check('limit maximum is max_results', $tools['search']['inputSchema']['properties']['limit']['maximum'], 5);
check('list_items limit maximum is max_results', $tools['list_items']['inputSchema']['properties']['limit']['maximum'], 5);
check('collection enum lists the names', $tools['list_items']['inputSchema']['properties']['collection']['enum'], ['agenda', 'nieuws', 'feest']);
check('every schema forbids extra properties', array_values(array_unique(array_map(static fn (array $tool): bool => $tool['inputSchema']['additionalProperties'], $tools))), [false]);
check('required arguments', [$tools['search']['inputSchema']['required'], $tools['list_items']['inputSchema']['required'], $tools['get_item']['inputSchema']['required'] ?? null], [['query'], ['collection'], null]);
check('tools are read-only', $tools['get_item']['annotations'], ['title' => 'Get item', 'readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false]);
check('legacy clients get the same tools', $rpc('tools/list', [], false)['json']['result']['tools'], $list['json']['result']['tools']);

/** What in $value breaks $schema (the few keywords the tools use); [] when it matches. */
$violations = static function (mixed $value, array $schema, string $at = '$') use (&$violations): array {
	$type = match (true) {
		$value === null               => 'null',
		\is_int($value)               => 'integer',
		\is_string($value)            => 'string',
		$value instanceof \stdClass   => 'object',
		default                       => get_debug_type($value),
	};

	if (!\in_array($type, (array) $schema['type'], true)) {
		return ["$at is $type"];
	}

	$wrong = isset($schema['enum']) && !\in_array($value, $schema['enum'], true) ? ["$at not in enum"] : [];

	if ($type === 'array') {
		foreach ($value as $i => $one) {
			$wrong = array_merge($wrong, $violations($one, $schema['items'], $at . "[$i]"));
		}
	} elseif ($type === 'object') {
		foreach ($schema['required'] ?? [] as $key) {
			$wrong = array_merge($wrong, property_exists($value, $key) ? [] : ["$at.$key missing"]);
		}

		foreach (get_object_vars($value) as $key => $one) {
			$sub   = $schema['properties'][$key] ?? $schema['additionalProperties'] ?? null;
			$wrong = array_merge($wrong, \is_array($sub) ? $violations($one, $sub, "$at.$key") : ["$at.$key not described"]);
		}
	}

	return $wrong;
};

foreach ([['list_collections', []], ['list_items', ['collection' => 'agenda']], ['list_items', ['collection' => 'feest']], ['list_items', ['collection' => 'nieuws']], ['search', ['query' => 'prins', 'limit' => 1]], ['get_item', ['id' => 1]], ['get_item', ['id' => 10]], ['get_item', ['id' => 11]]] as [$name, $args]) {
	$structured = json_decode($call($name, $args)['raw'])->result->structuredContent ?? null;
	check("$name " . json_encode($args) . ' matches its outputSchema', $violations($structured, $tools[$name]['outputSchema']), []);
}

// Instructions in both eras.
$instructions = ListCollectionsTool::instructions('Openbare inhoud van Voorbeeldstad.', $collections);
check('instructions start with server_description', str_starts_with($instructions, "Openbare inhoud van Voorbeeldstad.\n\nCollections:\n"), true);
check('instructions have a line per collection', substr_count($instructions, '- Collection "'), 3);
check('instructions line for events', str_contains($instructions, '- Collection "agenda" (events): Agenda. Activiteiten in Voorbeeldstad. Upcoming events: list_items with collection "agenda"'), true);
check('legacy initialize carries the instructions', $rpc('initialize', ['protocolVersion' => '2025-06-18'], false)['json']['result']['instructions'], $instructions);
check('modern server/discover carries the instructions', $rpc('server/discover')['json']['result']['instructions'], $instructions);
check('instructions without collections are just the description', ListCollectionsTool::instructions(' Alleen tekst. ', []), 'Alleen tekst.');
check('instructions without description', str_starts_with(ListCollectionsTool::instructions('', $collections), 'Collections:'), true);

// list_collections.
$r = $call('list_collections');
check('list_collections ok', $r['error'], false);
check('list_collections shape', $r['structured']['collections'][0], [
	'name'        => 'agenda',
	'title'       => 'Agenda',
	'description' => 'Activiteiten in Voorbeeldstad',
	'type'        => 'events',
	'tag_groups'  => [
		['alias' => 'doelgroep', 'title' => 'Doelgroep', 'tags' => [['alias' => 'jeugd', 'title' => 'Jeugd'], ['alias' => 'senioren', 'title' => 'Senioren']]],
		['alias' => 'toegankelijkheid', 'title' => 'Toegankelijkheid', 'tags' => [['alias' => 'rolstoel', 'title' => 'Rolstoeltoegankelijk']]],
	],
]);
check('articles have no tag groups', $r['structured']['collections'][1]['tag_groups'], []);
check('list_collections text', str_contains($r['text'], "- **Agenda** (`agenda`, events): Activiteiten in Voorbeeldstad\n  - Doelgroep: jeugd, senioren"), true);
check('list_collections rejects an argument', $call('list_collections', ['x' => 1])['text'], 'ERROR_UNKNOWN_ARGUMENT[x|-]');

// list_items on events.
$source->calls = [];
$r             = $call('list_items', ['collection' => 'agenda']);
check('events default from = today (local)', $source->calls[0], ['upcoming', 'agenda', '2026-12-02', null, [], 5, 0]);
$first = $r['structured']['items'][0];
check('event item keys', array_keys($first), ['id', 'title', 'url', 'collection', 'date', 'modified', 'summary', 'image', 'tags', 'start_date', 'end_date', 'start_time', 'end_time', 'when', 'location']);
check('event item values', [$first['id'], $first['title'], $first['url'], $first['collection'], $first['date'], $first['summary'], $first['tags']], [1, 'Optocht', 'https://www.example.org/item/1-alias-1', 'agenda', '2026-12-05', 'Grote optocht door de stad.', ['jeugd']]);
check('event dates', [$first['start_date'], $first['end_date'], $first['start_time'], $first['end_time'], $first['location']], ['2026-12-05', null, '20:00', '23:00', 'De Muze']);
check('event item has no exposed fields in a list', isset($first['fields']) || isset($first['prijs']), false);
check('text line: title, when, location, url', explode("\n", $r['text'])[0], '- **Optocht** — ' . $first['when'] . ' — De Muze — https://www.example.org/item/1-alias-1 (id 1)');
check('when line is readable', str_contains($first['when'], '5 december 2026') && str_contains($first['when'], '20:00'), true);
check('no next cursor when all fit', $r['structured']['next_cursor'], null);

// Paging: limit capped, cursor of page 1 gives page 2.
$source->calls = [];
$p1            = $call('list_items', ['collection' => 'agenda', 'limit' => 2]);
check('page 1 has two items', array_column($p1['structured']['items'], 'id'), [1, 2]);
check('page 1 has a cursor', $p1['structured']['next_cursor'], base64_encode('2'));
check('page 1 text mentions the cursor', str_contains($p1['text'], 'MORE_RESULTS[' . base64_encode('2') . ']'), true);
$p2 = $call('list_items', ['collection' => 'agenda', 'limit' => 2, 'cursor' => $p1['structured']['next_cursor']]);
check('cursor from page 1 gives page 2', array_column($p2['structured']['items'], 'id'), [4]);
check('page 2 offset', $source->calls[1][6], 2);
$source->calls = [];
$call('list_items', ['collection' => 'agenda', 'limit' => 50]);
check('limit above max_results is capped', $source->calls[0][5], 5);
$call('list_items', ['collection' => 'agenda', 'limit' => '3']);
check('limit as digit string', $source->calls[1][5], 3);
check('limit 0 is an error', $call('list_items', ['collection' => 'agenda', 'limit' => 0])['text'], 'ERROR_INVALID_LIMIT[5]');
check('limit as text is an error', $call('list_items', ['collection' => 'agenda', 'limit' => 'veel'])['error'], true);
check('invalid cursor is an error', $call('list_items', ['collection' => 'agenda', 'cursor' => 'nonsense!'])['text'], 'ERROR_INVALID_CURSOR[]');
check('cursor with non-digits is an error', $call('list_items', ['collection' => 'agenda', 'cursor' => base64_encode('-1')])['text'], 'ERROR_INVALID_CURSOR[]');

// Dates and tags.
$source->calls = [];
$call('list_items', ['collection' => 'agenda', 'from' => '2026-12-10', 'to' => '2026-12-24', 'tags' => ['jeugd', 'rolstoel']]);
check('from/to/tags passed on', $source->calls[0], ['upcoming', 'agenda', '2026-12-10', '2026-12-24', ['jeugd', 'rolstoel'], 5, 0]);
check('invalid date', $call('list_items', ['collection' => 'agenda', 'from' => '10-12-2026'])['text'], 'ERROR_INVALID_DATE[from|10-12-2026]');
check('impossible date', $call('list_items', ['collection' => 'agenda', 'to' => '2026-02-30'])['text'], 'ERROR_INVALID_DATE[to|2026-02-30]');
check('from after to', $call('list_items', ['collection' => 'agenda', 'from' => '2026-12-20', 'to' => '2026-12-10'])['text'], 'ERROR_FROM_AFTER_TO[2026-12-20|2026-12-10]');
check('to before today (events default from)', $call('list_items', ['collection' => 'agenda', 'to' => '2026-11-01'])['text'], 'ERROR_FROM_AFTER_TO[2026-12-02|2026-11-01]');
$r = $call('list_items', ['collection' => 'agenda', 'tags' => ['jeugd', 'vip']]);
check('unknown tag: isError', $r['error'], true);
check('unknown tag lists the valid aliases', $r['text'], 'ERROR_UNKNOWN_TAG[vip|jeugd, senioren, rolstoel]');
check('tags must be strings', $call('list_items', ['collection' => 'agenda', 'tags' => [1]])['text'], 'ERROR_INVALID_TAGS[20]');
check('tags must be a list', $call('list_items', ['collection' => 'agenda', 'tags' => 'jeugd'])['text'], 'ERROR_INVALID_TAGS[20]');
check('tags on articles', $call('list_items', ['collection' => 'nieuws', 'tags' => ['jeugd']])['text'], 'ERROR_TAGS_EVENTS_ONLY[nieuws]');

// Empty strings for optional arguments count as absent (M7).
$source->calls = [];
check('empty from/to/cursor: no error', $call('list_items', ['collection' => 'agenda', 'from' => '', 'to' => '', 'cursor' => ''])['error'], false);
check('empty from on events falls back to today, empty to is null, empty cursor is offset 0', $source->calls[0], ['upcoming', 'agenda', '2026-12-02', null, [], 5, 0]);
$call('list_items', ['collection' => 'nieuws', 'from' => '', 'to' => '']);
check('empty from/to on articles: no filter', $source->calls[1], ['latest', 'nieuws', null, null, 5, 0]);
$call('search', ['query' => 'prins', 'collection' => '', 'cursor' => '']);
check('search with empty collection searches all', $source->calls[2], ['search', ['agenda', 'nieuws', 'feest'], 'prins', 5, 0]);

// Unknown collection.
$r = $call('list_items', ['collection' => 'sport']);
check('unknown collection: isError', $r['error'], true);
check('unknown collection lists the valid names', $r['text'], 'ERROR_UNKNOWN_COLLECTION[sport|agenda, nieuws, feest]');
check('missing collection', $call('list_items')['text'], 'ERROR_UNKNOWN_COLLECTION[|agenda, nieuws, feest]');
check('unknown argument', $call('list_items', ['collection' => 'agenda', 'datum' => 'x'])['text'], 'ERROR_UNKNOWN_ARGUMENT[datum|collection, from, to, tags, limit, cursor]');

// list_items on articles.
$source->calls = [];
$r             = $call('list_items', ['collection' => 'nieuws', 'from' => '2026-11-01']);
check('articles use latest with from/to on the publication date', $source->calls[0], ['latest', 'nieuws', '2026-11-01', null, 5, 0]);
check('article item keys', array_keys($r['structured']['items'][0]), ['id', 'title', 'url', 'collection', 'date', 'modified', 'summary', 'image', 'tags']);
check('article date is the local publish date', $r['structured']['items'][0]['date'], '2026-12-01');
check('article without publish_up uses created', $r['structured']['items'][1]['date'], '2026-10-01');
check('empty text falls back to metadesc', $r['structured']['items'][1]['summary'], 'Alleen een metabeschrijving.');
$source->calls = [];
$call('list_items', ['collection' => 'nieuws']);
check('articles have no default from', $source->calls[0][2], null);

// Event without a usable start (Ruling 6): no crash, no invented date, no date in the text line.
$r = $call('list_items', ['collection' => 'feest']);
check('null start: no error', $r['error'], false);
check('null start: date and start_date null, when empty', [$r['structured']['items'][0]['date'], $r['structured']['items'][0]['start_date'], $r['structured']['items'][0]['when']], [null, null, '']);
check('null start: text line without a date', $r['text'], '- **Feest** — https://www.example.org/item/3-alias-3 (id 3)');
check('null start: encodes as JSON null', str_contains($r['raw'], '"date":null'), true);

// Empty result.
$empty = new McpServer('T', '1', '', new ListItemsTool(new ToolContext(static fn (): ContentSource => new FakeSource([]), $collections, $present, 5, $tz, $now, $t)));
$out   = json_decode((string) $empty->handle(json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'list_items', 'arguments' => ['collection' => 'agenda']]])), true);
check('empty list text', $out['result']['content'][0]['text'], 'NO_RESULTS[]');
check('empty list structured', $out['result']['structuredContent'], ['items' => [], 'next_cursor' => null]);

// search.
$source->calls = [];
$r             = $call('search', ['query' => '  prins  ']);
check('search all collections, trimmed term', $source->calls[0], ['search', ['agenda', 'nieuws', 'feest'], 'prins', 5, 0]);
check('search result shape', array_keys($r['structured']), ['items', 'next_cursor']);
check('search item collection per item', array_column($r['structured']['items'], 'collection'), ['agenda', 'agenda', 'agenda', 'nieuws', 'nieuws']);
$call('search', ['query' => 'prins', 'collection' => 'nieuws', 'limit' => 99]);
check('search one collection, capped limit', $source->calls[1], ['search', ['nieuws'], 'prins', 5, 0]);
check('search empty term', $call('search', ['query' => '   '])['text'], 'ERROR_INVALID_QUERY[200]');
check('search 201 characters', $call('search', ['query' => str_repeat('a', 201)])['text'], 'ERROR_INVALID_QUERY[200]');
check('search 200 multibyte characters is fine', $call('search', ['query' => str_repeat('é', 200)])['error'], false);
check('search missing term', $call('search')['text'], 'ERROR_INVALID_QUERY[200]');
check('search unknown collection', $call('search', ['query' => 'x', 'collection' => 'sport'])['text'], 'ERROR_UNKNOWN_COLLECTION[sport|agenda, nieuws, feest]');

// get_item.
$source->calls = [];
$r             = $call('get_item', ['id' => 10]);
check('get_item looks in all collections', $source->calls[0], ['find', ['agenda', 'nieuws', 'feest'], 10]);
check('get_item keys', array_keys($r['structured']), ['id', 'title', 'url', 'collection', 'date', 'modified', 'summary', 'image', 'tags', 'text', 'fields']);
check('get_item fields: only exposed, keyed by label', $r['structured']['fields'], ['Bron' => 'Brabants Dagblad']);
check('get_item never shows a field that is not exposed', str_contains($r['raw'], 'niet tonen'), false);
$text = $r['structured']['text'];
check('root-relative link made absolute', str_contains($text, '[agenda](https://www.example.org/agenda)'), true);
check('relative link made absolute', str_contains($text, '[x](https://www.example.org/nieuws/x)'), true);
check('protocol-relative link unchanged', str_contains($text, '[cdn](//cdn.example/a.js)'), true);
check('absolute link unchanged', str_contains($text, '[ext](https://ext.example/p)'), true);
check('fragment link unchanged', str_contains($text, '[top](#top)'), true);
check('mailto unchanged', str_contains($text, '(mailto:a@b.nl)'), true);
check('image made absolute', str_contains($text, '![Prins](https://www.example.org/images/prins.jpg)'), true);
check('get_item text part has line, field and body', str_starts_with($r['text'], "- **Nieuwe Prins** — 2026-12-01 — https://www.example.org/item/10-alias-10 (id 10)\n- LAST_MODIFIED[2026-11-01]\n- Bron: Brabants Dagblad\n\nZie [agenda]"), true);
$r = $call('get_item', ['id' => 11]);
check('get_item without fields encodes fields as {}', str_contains($r['raw'], '"fields":{}'), true);
$r = $call('get_item', ['id' => 1]);
check('event get_item: exposed field, not the mapped ones', $r['structured']['fields'], ['Prijs' => '5 euro']);
check('event get_item keeps the event keys', $r['structured']['when'] !== '' && $r['structured']['location'] === 'De Muze', true);
$r = $call('get_item', ['id' => 999]);
check('get_item unknown id: isError', $r['error'], true);
check('get_item unknown id: Niet gevonden', $r['text'], 'ERROR_NOT_FOUND[]');
check('get_item id as text', $call('get_item', ['id' => 'tien'])['text'], 'ERROR_INVALID_ID[]');
check('get_item id 0', $call('get_item', ['id' => 0])['text'], 'ERROR_INVALID_ID[]');
check('get_item id "10"', $call('get_item', ['id' => '10'])['structured']['id'], 10);

// Unexpected failures are logged and never leak.
$source->failWith = new RuntimeException('SQLSTATE secret /var/www/html/x.php');
$r                = $call('list_items', ['collection' => 'agenda']);
check('unexpected failure: isError', $r['error'], true);
check('unexpected failure: generic message', $r['text'], 'ERROR_INTERNAL[]');
check('unexpected failure: no leak', str_contains($r['raw'], 'SQLSTATE') || str_contains($r['raw'], '/var/www'), false);
check('unexpected failure: logged', $logged, ['SQLSTATE secret /var/www/html/x.php']);
$source->failWith = null;
check('repository built once for all calls', $factory, 1);

// absolutise on a site in a subfolder.
check('subfolder root: root-relative uses the origin', ItemPresenter::absolutise('[a](/x)', 'https://h.example:8443/sub/'), '[a](https://h.example:8443/x)');
check('subfolder root: relative uses the root', ItemPresenter::absolutise('[a](x/y.html "t")', 'https://h.example/sub'), '[a](https://h.example/sub/x/y.html "t")');
check('angle-bracket target', ItemPresenter::absolutise('[a](</x y>)', 'https://h.example/'), '[a](<https://h.example/x y>)');
check('bad root leaves the text', ItemPresenter::absolutise('[a](/x)', 'nope'), '[a](/x)');

// Exposed field values made readable (I4).
$tr      = static fn (string $t): string => ['PLG_X_LABEL_SOLD' => 'Uitverkocht', 'JYES' => 'Ja'][$t] ?? $t;
$p4      = new ItemPresenter($render, $url, 'https://www.example.org/', $collections, $tz, 'nl_NL', $tr);
$radio   = ['type' => 'radio', 'params' => ['options' => ['options0' => ['name' => 'JYES', 'value' => 'ja'], 'options1' => ['name' => 'Nee', 'value' => 'nee']]]];
check('radio: option text, translated', $p4->fieldValue('ja', $radio), 'Ja');
check('radio: unknown value stays', $p4->fieldValue('misschien', $radio), 'misschien');
check('checkboxes: each option text', $p4->fieldValue(['ja', 'nee'], ['type' => 'checkboxes'] + ['params' => $radio['params']]), ['Ja', 'Nee']);
check('calendar without time: local date from UTC', $p4->fieldValue('2023-01-25 23:00:00', ['type' => 'calendar', 'params' => ['showtime' => 0]]), '2023-01-26');
check('calendar with showtime: local date and time', $p4->fieldValue('2026-01-30 16:02:06', ['type' => 'calendar', 'params' => ['showtime' => 1]]), '2026-01-30 17:02');
check('editor: Markdown with absolute links', $p4->fieldValue('<p>Zie <a href="/kaarten">kaarten</a> {loadposition x}</p>', ['type' => 'editor', 'params' => []]), 'Zie [kaarten](https://www.example.org/kaarten)');
check('media (J4 JSON): absolute image URL', $p4->fieldValue('{"imagefile":"images\/affiche.jpg#joomlaImage:\/\/local-images\/affiche.jpg?width=800&height=600","alt_text":"Affiche"}', ['type' => 'media', 'params' => []]), 'https://www.example.org/images/affiche.jpg');
check('media (plain path): absolute image URL', $p4->fieldValue('images/a.png', ['type' => 'media', 'params' => []]), 'https://www.example.org/images/a.png');
check('media with a javascript: URL is omitted', $p4->fieldValue('javascript:alert(1)', ['type' => 'media', 'params' => []]), null);
check('imagelist: URL in its directory', $p4->fieldValue('logo.png', ['type' => 'imagelist', 'params' => ['directory' => 'logos']]), 'https://www.example.org/images/logos/logo.png');
check('imagelist -1 (none): omitted', $p4->fieldValue('-1', ['type' => 'imagelist', 'params' => []]), null);
check('user field: omitted', $p4->fieldValue('42', ['type' => 'user', 'params' => []]), null);
check('subform: omitted', $p4->fieldValue('{"row0":{"field1":"x"}}', ['type' => 'subform', 'params' => []]), null);
check('unknown type with JSON: never raw JSON', $p4->fieldValue('{"a":1}', ['type' => 'sometype', 'params' => []]), null);
check('text: trimmed as is', $p4->fieldValue('  5 euro ', ['type' => 'text', 'params' => []]), '5 euro');
check('no meta: text', $p4->fieldValue('5 euro', null), '5 euro');
check('blank: null', $p4->fieldValue('  ', ['type' => 'text', 'params' => []]), null);
$soldRow = new ItemRow(30, 'Bal', 'bal', 15, '*', '', '', '2026-12-07 10:00:00', null, '2026-12-07 10:00:00', '', ['prijs' => 'ja'], [], ['agenda'], ['prijs' => $radio]);
check('detail: label translated, option text as value', (array) $p4->detail($soldRow, ['prijs' => 'PLG_X_LABEL_SOLD'])['fields'], ['Uitverkocht' => 'Ja']);

// Nothing found: with several words the answer says that all words must occur.
$bare  = new McpServer('T', '1', '', new SearchTool(new ToolContext(static fn (): ContentSource => new FakeSource([]), $collections, $present, 5, $tz, $now, $t)));
$query = static fn (array $args): string => json_decode((string) $bare->handle(json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'search', 'arguments' => $args]])), true)['result']['content'][0]['text'];
check('no results, one word', $query(['query' => 'intocht']), 'NO_RESULTS[]');
check('no results, several words', $query(['query' => 'intocht kaarten']), 'NO_RESULTS_ALL_WORDS[]');
check('no results, one phrase', $query(['query' => '"intocht kaarten"']), 'NO_RESULTS[]');
check('no results on a later page', $query(['query' => 'intocht kaarten', 'cursor' => base64_encode('5')]), 'NO_RESULTS[]');

// search with dates.
$source->calls = [];
$call('search', ['query' => 'optocht', 'from' => '2026-12-02', 'to' => '2026-12-31']);
check('search passes from/to on', $source->calls[0], ['search', ['agenda', 'nieuws', 'feest'], 'optocht', 5, 0, '2026-12-02', '2026-12-31']);
check('search: invalid date', $call('search', ['query' => 'x', 'from' => 'morgen'])['text'], 'ERROR_INVALID_DATE[from|morgen]');
check('search: from after to', $call('search', ['query' => 'x', 'from' => '2026-12-20', 'to' => '2026-12-10'])['text'], 'ERROR_FROM_AFTER_TO[2026-12-20|2026-12-10]');

// Last change and image.
$images  = static fn (array $values): ItemRow => new ItemRow(40, 'Foto', 'foto', 15, '*', '', '', '2026-01-01 10:00:00', null, '2026-06-30 22:30:00', '', [], [], ['nieuws'], [], (string) json_encode($values));
$imageOf = static fn (array $values): ?array => $present->listItem($images($values))['image'];
check('modified is a local date', $present->listItem($images([]))['modified'], '2026-07-01');
check('intro image, Joomla suffix dropped', $imageOf(['image_intro' => 'images/a/prins.jpg#joomlaImage://local-images/a/prins.jpg?width=1&height=1', 'image_intro_alt' => " De\n prins ", 'image_fulltext' => 'images/b.jpg']), ['url' => 'https://www.example.org/images/a/prins.jpg', 'alt' => 'De prins']);
check('full image when there is no intro image', $imageOf(['image_intro' => '', 'image_fulltext' => 'images/b c(1).jpg']), ['url' => 'https://www.example.org/images/b%20c(1).jpg', 'alt' => '']);
check('external image', $imageOf(['image_intro' => 'https://cdn.example/x.jpg'])['url'], 'https://cdn.example/x.jpg');
check('no image', [$imageOf([]), $imageOf(['image_intro' => 'javascript:alert(1)']), $imageOf(['image_intro' => ['x']])], [null, null, null]);

$photo  = $images(['image_intro' => 'images/p.jpg', 'image_intro_alt' => 'De [prins]']);
$single = new GetItemTool(new ToolContext(static fn (): ContentSource => new FakeSource(['nieuws' => [$photo]]), $collections, $present, 5, $tz, $now, $t));
check('get_item text shows the last change and the image', $single->call(['id' => 40])->text, "- **Foto** — 2026-01-01 — https://www.example.org/item/40-foto (id 40)\n- LAST_MODIFIED[2026-07-01]\n\n![De prins](https://www.example.org/images/p.jpg)");
$shape = json_decode((string) json_encode($present->listItem($photo)));
check('an item with an image matches the outputSchema', $violations($shape, $tools['search']['outputSchema']['properties']['items']['items']), []);

// get_item by URL.
$idOf = static fn (string $link): mixed => $call('get_item', ['url' => $link])['structured']['id'] ?? $call('get_item', ['url' => $link])['text'];

foreach ([
	'the canonical URL (id and alias)'   => ['https://www.example.org/item/1-alias-1', 1],
	'without www, http, slash, fragment' => ['http://example.org/nieuws/alias-10/?utm_source=x#top', 10],
	'a path'                             => ['/nieuws/alias-10.html', 10],
	'index.php in the path'              => ['https://www.example.org/index.php/nieuws/alias-10', 10],
	'a non-SEF URL'                      => ['https://www.example.org/index.php?option=com_content&view=article&id=11:x&catid=3', 11],
	'the menu item of an article'        => ['https://www.example.org/prins', 10],
	'a menu item of something else'      => ['https://www.example.org/contact', 'ERROR_NOT_FOUND[]'],
	'the home page'                      => ['https://www.example.org', 'ERROR_NOT_FOUND[]'],
	'an unknown alias'                   => ['https://www.example.org/nieuws/bestaat-niet', 'ERROR_NOT_FOUND[]'],
	'a number that is no id'             => ['https://www.example.org/nieuws/11-11-2020-feest', 'ERROR_NOT_FOUND[]'],
	'another site'                       => ['https://example.com/nieuws/alias-10', 'ERROR_INVALID_URL[]'],
	'a lookalike host'                   => ['https://www.example.org.evil.test/alias-10', 'ERROR_INVALID_URL[]'],
	'another scheme'                     => ['ftp://www.example.org/alias-10', 'ERROR_INVALID_URL[]'],
	'no URL'                             => ['alias-10', 'ERROR_INVALID_URL[]'],
	'invalid UTF-8'                      => ['https://www.example.org/%E9', 'ERROR_INVALID_URL[]'],
] as $label => [$link, $expected]) {
	check("get_item url: $label", $idOf($link), $expected);
}

check('get_item: id and url', $call('get_item', ['id' => 1, 'url' => '/x'])['text'], 'ERROR_ID_AND_URL[]');
check('get_item: url of another type', $call('get_item', ['url' => ['x']])['text'], 'ERROR_INVALID_URL[]');
check('get_item: an empty url counts as absent', [$call('get_item', ['id' => 1, 'url' => ''])['structured']['id'], $call('get_item', ['url' => ''])['text']], [1, 'ERROR_INVALID_ID[]']);

// The same alias in two categories: the whole path decides; without a match there is no guess.
$same    = static fn (int $id): ItemRow => new ItemRow($id, 'Zelfde', 'zelfde', $id, '*', '', '', '2026-01-01 10:00:00', null, '2026-01-01 10:00:00', '', [], [], ['nieuws']);
$twice   = new FakeSource(['nieuws' => [$same(50), $same(51)]]);
$locator = new ItemLocator('https://example.org/sub/', static fn (string $route): ?int => null);
$byPath  = static fn (string $link): ?int => $locator->find($link, $twice, [$collections['nieuws']], static fn (ItemRow $r): string => "https://example.org/sub/cat{$r->id}/zelfde")?->id;
check('same alias twice', [$byPath('https://example.org/sub/cat51/zelfde'), $byPath('/sub/cat50/zelfde'), $byPath('/sub/elders/zelfde')], [51, 50, null]);

finish('ToolsTest');
