<?php

declare(strict_types=1);

/**
 * MCP revision 2026-07-28 (stateless, per-request _meta) next to the legacy era, plus review fixes.
 * Run: php tests/unit/McpServerModernTest.php
 */

require __DIR__ . '/../bootstrap.php';

use HKweb\Plugin\System\PublicMcp\Protocol\McpServer;
use HKweb\Plugin\System\PublicMcp\Protocol\ToolException;
use HKweb\Plugin\System\PublicMcp\Protocol\ToolInterface;
use HKweb\Plugin\System\PublicMcp\Protocol\ToolResult;

/** Configurable tool for the tests. */
final class ModernFakeTool implements ToolInterface
{
	/** @param  \Closure(array):ToolResult  $handler */
	public function __construct(private readonly string $toolName, private readonly \Closure $handler)
	{
	}

	public function name(): string
	{
		return $this->toolName;
	}

	public function title(): string
	{
		return 'Fake';
	}

	public function outputSchema(): ?array
	{
		return null;
	}

	public function description(): string
	{
		return 'A fake tool';
	}

	public function inputSchema(): array
	{
		return ['type' => 'object', 'properties' => ['q' => ['type' => 'string']]];
	}

	public function call(array $arguments): ToolResult
	{
		return ($this->handler)($arguments);
	}
}

$echo   = new ModernFakeTool('echo', static fn (array $a): ToolResult => new ToolResult('hello ' . ($a['q'] ?? ''), ['q' => $a['q'] ?? null]));
$refuse = new ModernFakeTool('refuse', static function (array $a): ToolResult {
	throw new ToolException('Onbekende collectie');
});

$server = new McpServer('test-server', '1.2.3', 'Use the tools.', $echo, $refuse);

$meta = static fn (string $version = '2026-07-28'): array => [
	'io.modelcontextprotocol/protocolVersion'    => $version,
	'io.modelcontextprotocol/clientInfo'         => ['name' => 'c', 'version' => '1'],
	'io.modelcontextprotocol/clientCapabilities' => new \stdClass,
];

/** Sends one request and decodes the response. */
$send = static function (array $request) use ($server): ?array {
	$out = $server->handle(json_encode($request));

	return $out === null ? null : json_decode($out, true);
};

echo "constants\n";
check('supported versions', McpServer::SUPPORTED_VERSIONS, ['2026-07-28', '2025-11-25', '2025-06-18', '2025-03-26']);
check('modern versions', McpServer::MODERN_VERSIONS, ['2026-07-28']);

echo "server/discover\n";
$raw = (string) $server->handle(json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'server/discover', 'params' => ['_meta' => $meta()]]));
$r   = json_decode($raw, true);
check('supportedVersions', $r['result']['supportedVersions'], McpServer::SUPPORTED_VERSIONS);
check('capabilities.tools is an object', str_contains($raw, '"capabilities":{"tools":{}}'), true);
check('serverInfo name', $r['result']['_meta']['io.modelcontextprotocol/serverInfo']['name'], 'test-server');
check('serverInfo version', $r['result']['_meta']['io.modelcontextprotocol/serverInfo']['version'], '1.2.3');
check('instructions', $r['result']['instructions'], 'Use the tools.');
check('ttlMs', $r['result']['ttlMs'], 3600000);
check('cacheScope', $r['result']['cacheScope'], 'public');
check('resultType', $r['result']['resultType'], 'complete');
check('id echoed', $r['id'], 1);

echo "tools/list (no initialize)\n";
$r = $send(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list', 'params' => ['_meta' => $meta()]]);
check('lists tools', count($r['result']['tools']), 2);
check('tool name', $r['result']['tools'][0]['name'], 'echo');
check('annotations', $r['result']['tools'][0]['annotations'], ['title' => 'Fake', 'readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false]);
check('serverInfo on tools/list', $r['result']['_meta']['io.modelcontextprotocol/serverInfo']['name'], 'test-server');
check('resultType', $r['result']['resultType'], 'complete');
check('ttlMs', $r['result']['ttlMs'], 300000);
check('cacheScope', $r['result']['cacheScope'], 'public');

echo "tools/call\n";
$r = $send(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => ['_meta' => $meta(), 'name' => 'echo', 'arguments' => ['q' => 'wereld']]]);
check('resultType', $r['result']['resultType'], 'complete');
check('content text', $r['result']['content'][0]['text'], 'hello wereld');
check('structuredContent', $r['result']['structuredContent'], ['q' => 'wereld']);
check('isError false', $r['result']['isError'], false);
check('serverInfo on tools/call', $r['result']['_meta']['io.modelcontextprotocol/serverInfo']['version'], '1.2.3');

$r = $send(['jsonrpc' => '2.0', 'id' => 4, 'method' => 'tools/call', 'params' => ['_meta' => $meta(), 'name' => 'refuse']]);
check('ToolException isError', $r['result']['isError'], true);
check('ToolException resultType', $r['result']['resultType'], 'complete');
check('ToolException message', $r['result']['content'][0]['text'], 'Onbekende collectie');

$r = $send(['jsonrpc' => '2.0', 'id' => 5, 'method' => 'tools/call', 'params' => ['_meta' => $meta(), 'name' => 'nope']]);
check('unknown tool is -32602', $r['error']['code'], -32602);

echo "unsupported version\n";

foreach (['2025-11-25', '1900-01-01'] as $v) {
	$r = $send(['jsonrpc' => '2.0', 'id' => 6, 'method' => 'tools/list', 'params' => ['_meta' => $meta($v)]]);
	check("$v code", $r['error']['code'], -32022);
	check("$v supported", $r['error']['data']['supported'], ['2026-07-28']);
	check("$v requested", $r['error']['data']['requested'], $v);
	check("$v id echoed", $r['id'], 6);
}

echo "initialize and unknown methods in the modern era\n";
$r = $send(['jsonrpc' => '2.0', 'id' => 7, 'method' => 'initialize', 'params' => ['_meta' => $meta(), 'protocolVersion' => '2025-11-25']]);
check('initialize is -32601', $r['error']['code'], -32601);
check('message names 2026-07-28', str_contains($r['error']['message'], '2026-07-28'), true);
$r = $send(['jsonrpc' => '2.0', 'id' => 8, 'method' => 'nope', 'params' => ['_meta' => $meta()]]);
check('unknown method is -32601', $r['error']['code'], -32601);
$r = $send(['jsonrpc' => '2.0', 'id' => 8, 'method' => 'ping', 'params' => ['_meta' => $meta()]]);
check('ping was removed in 2026-07-28: -32601', $r['error']['code'], -32601);
check('modern notification returns null', $server->handle(json_encode(['jsonrpc' => '2.0', 'method' => 'notifications/x', 'params' => ['_meta' => $meta()]])), null);

echo "legacy output\n";
$hints = '"annotations":{"title":"Fake","readOnlyHint":true,"destructiveHint":false,"idempotentHint":true,"openWorldHint":false}';
check(
	'legacy tools/list: the same definitions, no 2026-07-28 keys',
	$server->handle('{"jsonrpc":"2.0","id":1,"method":"tools/list"}'),
	'{"jsonrpc":"2.0","id":1,"result":{"tools":[{"name":"echo","title":"Fake","description":"A fake tool","inputSchema":{"type":"object","properties":{"q":{"type":"string"}}},' . $hints . '},{"name":"refuse","title":"Fake","description":"A fake tool","inputSchema":{"type":"object","properties":{"q":{"type":"string"}}},' . $hints . '}]}}'
);
$r = $send(['jsonrpc' => '2.0', 'id' => 9, 'method' => 'initialize', 'params' => ['protocolVersion' => '2026-07-28']]);
check('initialize asking 2026-07-28 gets 2025-11-25', $r['result']['protocolVersion'], '2025-11-25');
$r = $send(['jsonrpc' => '2.0', 'id' => 10, 'method' => 'server/discover']);
check('discover without _meta is -32601 (legacy)', $r['error']['code'], -32601);

echo "batch with a modern element\n";
$batch = json_decode((string) $server->handle(json_encode([
	['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'],
	['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list', 'params' => ['_meta' => $meta()]],
])), true);
check('legacy element answered', $batch[0]['id'], 1);
check('modern element is -32600', [$batch[1]['id'], $batch[1]['error']['code']], [2, -32600]);

echo "eraOf / modernVersionOf / handleMessage\n";
$obj = static fn (array $a): \stdClass => json_decode(json_encode($a));
check('eraOf modern', $server->eraOf($obj(['method' => 'tools/list', 'params' => ['_meta' => $meta()]])), 'modern');
check('eraOf legacy without params', $server->eraOf($obj(['method' => 'initialize'])), 'legacy');
check('eraOf legacy with other _meta', $server->eraOf($obj(['method' => 'x', 'params' => ['_meta' => ['progressToken' => 1]]])), 'legacy');
check('modernVersionOf', $server->modernVersionOf($obj(['method' => 'x', 'params' => ['_meta' => $meta('1900-01-01')]])), '1900-01-01');
check('modernVersionOf legacy is null', $server->modernVersionOf($obj(['method' => 'x'])), null);
$r = $server->handleMessage($obj(['jsonrpc' => '2.0', 'id' => 11, 'method' => 'tools/list', 'params' => ['_meta' => $meta()]]));
check('handleMessage returns array', $r['result']['resultType'], 'complete');
check('handleMessage notification is null', $server->handleMessage($obj(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'])), null);

echo "review fix (a): invalid id\n";

foreach ([1.5, true, [], ['a' => 1], null] as $badId) {
	$r = $send(['jsonrpc' => '2.0', 'id' => $badId, 'method' => 'ping']);
	check('invalid id ' . json_encode($badId) . ' is -32600', [$r['error']['code'], $r['id']], [-32600, null]);
}

$r = $send(['jsonrpc' => '2.0', 'id' => 0, 'method' => 'ping']);
check('id 0 is valid', $r['id'], 0);
$r = $send(['jsonrpc' => '2.0', 'id' => '', 'method' => 'ping']);
check('empty string id is valid', $r['id'], '');

echo "review fix (b): duplicate tool names\n";

try {
	new McpServer('s', '1', 'i', $echo, new ModernFakeTool('echo', static fn (array $a): ToolResult => new ToolResult('x', [])));
	check('duplicate tool name throws', 'no exception', 'InvalidArgumentException');
} catch (\InvalidArgumentException) {
	check('duplicate tool name throws', 'InvalidArgumentException', 'InvalidArgumentException');
}

$r = $server->handleMessage(json_decode('{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"echo","arguments":{}}}'));
check('empty arguments object works (no -32602)', isset($r['error']), false);
$r = $server->handleMessage(json_decode('{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"_meta":{"io.modelcontextprotocol/protocolVersion":true},"name":"echo"}}'));
check('non-string version: requested is null', $r['error']['data']['requested'], null);

finish('McpServerModernTest');
