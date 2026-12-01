<?php

declare(strict_types=1);

/**
 * Tool-result cache: key, remember (spy on produce), clear, minutes 0, storage failures, CachedTool.
 * Run: php tests/unit/ResponseCacheTest.php
 */

require __DIR__ . '/../bootstrap.php';

use HKweb\Plugin\System\PublicMcp\Cache\ResponseCache;
use HKweb\Plugin\System\PublicMcp\Protocol\ToolException;
use HKweb\Plugin\System\PublicMcp\Protocol\ToolInterface;
use HKweb\Plugin\System\PublicMcp\Protocol\ToolResult;
use HKweb\Plugin\System\PublicMcp\Tools\CachedTool;

/** In-memory storage. */
$store = [];
$make  = static function (int $minutes, ?callable $onError = null) use (&$store): ResponseCache {
	return new ResponseCache(
		static function (string $k) use (&$store) {
			return $store[$k] ?? false;
		},
		static function (string $k, string $v) use (&$store): void {
			$store[$k] = $v;
		},
		static function () use (&$store): void {
			$store = [];
		},
		$minutes,
		$onError
	);
};

check('key is sha1(method . json(arguments))', ResponseCache::key('search', ['query' => 'optocht']), sha1('search{"query":"optocht"}'));
check('key differs per argument', ResponseCache::key('search', ['query' => 'a']) !== ResponseCache::key('search', ['query' => 'b']), true);
check('key differs per method', ResponseCache::key('search', []) !== ResponseCache::key('get_item', []), true);
check('group name', ResponseCache::GROUP, 'plg_system_publicmcp');

$calls   = 0;
$produce = static function () use (&$calls): string {
	$calls++;

	return 'v' . $calls;
};

$cache = $make(5);
check('first call produces', $cache->remember('k', $produce), 'v1');
check('second identical call comes from the cache', $cache->remember('k', $produce), 'v1');
check('produce ran once', $calls, 1);
check('other key produces', $cache->remember('k2', $produce), 'v2');
$cache->clear();
check('after clear() it produces again', $cache->remember('k', $produce), 'v3');
check('produce ran three times', $calls, 3);

$calls = 0;
$off   = $make(0);
$off->remember('x', $produce);
$off->remember('x', $produce);
check('minutes 0: never cached', $calls, 2);
check('minutes 0: nothing stored', isset($store['x']), false);

// A failing produce stores nothing and passes the exception on.
$store  = [];
$thrown = null;

try {
	$make(5)->remember('err', static function (): string {
		throw new ToolException('kapot');
	});
} catch (ToolException $e) {
	$thrown = $e->getMessage();
}

check('exception of produce passes through', $thrown, 'kapot');
check('failed produce is not cached', isset($store['err']), false);

// Storage failures fail open and are reported.
$errors = [];
$broken = new ResponseCache(
	static function (string $k) {
		throw new RuntimeException('load');
	},
	static function (string $k, string $v): void {
		throw new RuntimeException('store');
	},
	static function (): void {
		throw new RuntimeException('clean');
	},
	5,
	static function (Throwable $e) use (&$errors): void {
		$errors[] = $e->getMessage();
	}
);
check('broken storage still produces', $broken->remember('k', static fn (): string => 'ok'), 'ok');
$broken->clear();
check('storage failures are reported', $errors, ['load', 'store', 'clean']);

// CachedTool: caches the ToolResult, keeps {} and never caches errors.
$runs = 0;
$tool = new class ($runs) implements ToolInterface {
	public function __construct(private int &$runs)
	{
	}

	public function name(): string
	{
		return 'demo';
	}

	public function description(): string
	{
		return 'Demo';
	}

	public function inputSchema(): array
	{
		return ['type' => 'object', 'properties' => new stdClass(), 'additionalProperties' => false];
	}

	public function call(array $arguments): ToolResult
	{
		$this->runs++;

		if (($arguments['fail'] ?? false) === true) {
			throw new ToolException('fout');
		}

		return new ToolResult('tekst ' . $this->runs, ['item' => ['fields' => new stdClass(), 'tags' => []], 'n' => $this->runs]);
	}
};

$store  = [];
$cached = new CachedTool($tool, $make(5));
$first  = $cached->call(['a' => 1]);
$second = $cached->call(['a' => 1]);
check('CachedTool: inner ran once for identical calls', $runs, 1);
check('CachedTool: same text', $second->text, $first->text);
check('CachedTool: structured survives, {} stays {}', json_encode($second->structured), '{"item":{"fields":{},"tags":[]},"n":1}');
check('CachedTool: stored under the documented key', isset($store[ResponseCache::key('demo', ['a' => 1])]), true);
check('CachedTool: passes name/description/schema', [$cached->name(), $cached->description(), json_encode($cached->inputSchema())], ['demo', 'Demo', '{"type":"object","properties":{},"additionalProperties":false}']);

$errorsSeen = 0;

foreach ([1, 2] as $i) {
	try {
		$cached->call(['fail' => true]);
	} catch (ToolException) {
		$errorsSeen++;
	}
}

check('CachedTool: errors are not cached (inner ran each time)', [$errorsSeen, $runs], [2, 3]);
check('decode rejects garbage', CachedTool::decode('nope'), null);
check('empty structured round-trips to [] (McpServer sends {})', json_encode(CachedTool::decode(CachedTool::encode(new ToolResult('t', [])))->structured), '[]');

finish('ResponseCacheTest');
