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

	public function search(array $collections, string $query, int $limit, int $offset): Page
	{
		$names         = array_map(static fn (Collection $c): string => $c->name, $collections);
		$this->calls[] = ['search', $names, $query, $limit, $offset];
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
	'agenda' => new Collection('agenda', 'Agenda', 'Activiteiten in Oeteldonk', 'events', [39], false, ['prijs'], [5, 6],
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
	}
);

$server = new McpServer(
	'Test',
	'1.0',
	ListCollectionsTool::instructions('Openbare inhoud van Oeteldonk.', $collections),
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
check('list_collections properties encode as {}', str_contains($list['raw'], '"name":"list_collections","description":'), true);
preg_match('/"name":"list_collections".*?"inputSchema":(\{.*?\}),"annotations"/', $list['raw'], $m);
check('list_collections inputSchema JSON', $m[1] ?? null, '{"type":"object","properties":{},"additionalProperties":false}');
check('limit maximum is max_results', $tools['search']['inputSchema']['properties']['limit']['maximum'], 5);
check('list_items limit maximum is max_results', $tools['list_items']['inputSchema']['properties']['limit']['maximum'], 5);
check('collection enum lists the names', $tools['list_items']['inputSchema']['properties']['collection']['enum'], ['agenda', 'nieuws', 'feest']);
check('every schema forbids extra properties', array_values(array_unique(array_map(static fn (array $tool): bool => $tool['inputSchema']['additionalProperties'], $tools))), [false]);
check('required arguments', [$tools['search']['inputSchema']['required'], $tools['list_items']['inputSchema']['required'], $tools['get_item']['inputSchema']['required']], [['query'], ['collection'], ['id']]);
check('tools are read-only (modern annotation)', $tools['get_item']['annotations'], ['readOnlyHint' => true]);

// Instructions in both eras.
$instructions = ListCollectionsTool::instructions('Openbare inhoud van Oeteldonk.', $collections);
check('instructions start with server_description', str_starts_with($instructions, "Openbare inhoud van Oeteldonk.\n\nCollections:\n"), true);
check('instructions have a line per collection', substr_count($instructions, '- Collection "'), 3);
check('instructions line for events', str_contains($instructions, '- Collection "agenda" (events): Agenda. Activiteiten in Oeteldonk. Upcoming events: list_items with collection "agenda"'), true);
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
	'description' => 'Activiteiten in Oeteldonk',
	'type'        => 'events',
	'tag_groups'  => [
		['alias' => 'doelgroep', 'title' => 'Doelgroep', 'tags' => [['alias' => 'jeugd', 'title' => 'Jeugd'], ['alias' => 'senioren', 'title' => 'Senioren']]],
		['alias' => 'toegankelijkheid', 'title' => 'Toegankelijkheid', 'tags' => [['alias' => 'rolstoel', 'title' => 'Rolstoeltoegankelijk']]],
	],
]);
check('articles have no tag groups', $r['structured']['collections'][1]['tag_groups'], []);
check('list_collections text', str_contains($r['text'], "- **Agenda** (`agenda`, events): Activiteiten in Oeteldonk\n  - Doelgroep: jeugd, senioren"), true);
check('list_collections rejects an argument', $call('list_collections', ['x' => 1])['text'], 'ERROR_UNKNOWN_ARGUMENT[x|-]');

// list_items on events.
$source->calls = [];
$r             = $call('list_items', ['collection' => 'agenda']);
check('events default from = today (local)', $source->calls[0], ['upcoming', 'agenda', '2026-12-02', null, [], 5, 0]);
$first = $r['structured']['items'][0];
check('event item keys', array_keys($first), ['id', 'title', 'url', 'collection', 'date', 'summary', 'tags', 'start_date', 'end_date', 'start_time', 'end_time', 'when', 'location']);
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
check('article item keys', array_keys($r['structured']['items'][0]), ['id', 'title', 'url', 'collection', 'date', 'summary', 'tags']);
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
check('get_item keys', array_keys($r['structured']), ['id', 'title', 'url', 'collection', 'date', 'summary', 'tags', 'text', 'fields']);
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
check('get_item text part has line, field and body', str_starts_with($r['text'], "- **Nieuwe Prins** — 2026-12-01 — https://www.example.org/item/10-alias-10 (id 10)\n- Bron: Brabants Dagblad\n\nZie [agenda]"), true);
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

finish('ToolsTest');
