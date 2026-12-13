<?php

declare(strict_types=1);

/**
 * JSON-RPC / MCP core: protocol handling without Joomla.
 * Run: php tests/unit/McpServerTest.php
 */

require __DIR__ . '/../bootstrap.php';

use HKweb\Plugin\System\PublicMcp\Protocol\McpServer;
use HKweb\Plugin\System\PublicMcp\Protocol\ToolException;
use HKweb\Plugin\System\PublicMcp\Protocol\ToolInterface;
use HKweb\Plugin\System\PublicMcp\Protocol\ToolResult;

/** Configurable tool for the tests. */
final class FakeTool implements ToolInterface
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

$server = new McpServer(
	'test-server',
	'1.2.3',
	'Use the tools.',
	new FakeTool('echo', static fn (array $a): ToolResult => new ToolResult('hello ' . ($a['q'] ?? ''), ['q' => $a['q'] ?? null])),
	new FakeTool('refuse', static function (array $a): ToolResult {
		throw new ToolException('Onbekende collectie');
	}),
	new FakeTool('boom', static function (array $a): ToolResult {
		throw new \RuntimeException('secret database detail');
	})
);

/** Sends one request and decodes the response. */
$send = static function (array $request) use ($server): ?array {
	$out = $server->handle(json_encode($request));

	return $out === null ? null : json_decode($out, true);
};

echo "initialize\n";
$r = $send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18']]);
check('echoes supported client version', $r['result']['protocolVersion'], '2025-06-18');
check('capabilities', $r['result']['capabilities'], ['tools' => ['listChanged' => false]]);
check('serverInfo name', $r['result']['serverInfo']['name'], 'test-server');
check('serverInfo version', $r['result']['serverInfo']['version'], '1.2.3');
check('instructions', $r['result']['instructions'], 'Use the tools.');
check('id is echoed', $r['id'], 1);
check('jsonrpc version', $r['jsonrpc'], '2.0');

$r = $send(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'initialize', 'params' => ['protocolVersion' => '1999-01-01']]);
check('unknown client version falls back to newest', $r['result']['protocolVersion'], '2025-11-25');
check('supported versions list', McpServer::SUPPORTED_VERSIONS, ['2026-07-28', '2025-11-25', '2025-06-18', '2025-03-26']);

echo "notifications and ping\n";
check('notification returns null', $server->handle('{"jsonrpc":"2.0","method":"notifications/initialized"}'), null);
$r = $send(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'ping']);
check('ping result is empty', $r['result'], []);
check('ping result encodes as {}', str_contains((string) $server->handle('{"jsonrpc":"2.0","id":3,"method":"ping"}'), '"result":{}'), true);

echo "tools/list\n";
$r = $send(['jsonrpc' => '2.0', 'id' => 4, 'method' => 'tools/list']);
check('lists all tools', count($r['result']['tools']), 3);
check('tool name', $r['result']['tools'][0]['name'], 'echo');
check('tool description', $r['result']['tools'][0]['description'], 'A fake tool');
check('tool inputSchema', $r['result']['tools'][0]['inputSchema']['type'], 'object');

echo "tools/call\n";
$r = $send(['jsonrpc' => '2.0', 'id' => 5, 'method' => 'tools/call', 'params' => ['name' => 'echo', 'arguments' => ['q' => 'wereld']]]);
check('content text', $r['result']['content'][0]['text'], 'hello wereld');
check('content type', $r['result']['content'][0]['type'], 'text');
check('structuredContent', $r['result']['structuredContent'], ['q' => 'wereld']);
check('no isError on success', isset($r['result']['isError']), false);

$r = $send(['jsonrpc' => '2.0', 'id' => 6, 'method' => 'tools/call', 'params' => ['name' => 'refuse']]);
check('ToolException gives isError', $r['result']['isError'], true);
check('ToolException message', $r['result']['content'][0]['text'], 'Onbekende collectie');
check('ToolException is no JSON-RPC error', isset($r['error']), false);

$r = $send(['jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/call', 'params' => ['name' => 'nope']]);
check('unknown tool is -32602', $r['error']['code'], -32602);

$raw = (string) $server->handle('{"jsonrpc":"2.0","id":8,"method":"tools/call","params":{"name":"boom"}}');
$r   = json_decode($raw, true);
check('Throwable is -32603', $r['error']['code'], -32603);
check('exception text is not leaked', str_contains($raw, 'secret database detail'), false);

echo "errors\n";
$r = $send(['jsonrpc' => '2.0', 'id' => 9, 'method' => 'does/not/exist']);
check('unknown method is -32601', $r['error']['code'], -32601);

$r = json_decode((string) $server->handle('{kapot'), true);
check('broken JSON is -32700', $r['error']['code'], -32700);
check('broken JSON has null id', array_key_exists('id', $r) && $r['id'] === null, true);

$r = json_decode((string) $server->handle('"just a string"'), true);
check('non-object body is -32600', $r['error']['code'], -32600);

$r = $send(['jsonrpc' => '2.0', 'id' => 10, 'method' => 'tools/call', 'params' => 'nope']);
check('non-object params is -32602', $r['error']['code'], -32602);

echo "batch (Review Focus 1)\n";
$batch = json_decode((string) $server->handle(json_encode([
	['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'],
	['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
	['jsonrpc' => '2.0', 'id' => 2, 'method' => 'ping'],
])), true);
check('batch returns 2 responses', count($batch), 2);
check('batch is a list', array_is_list($batch), true);
check('batch response ids', [$batch[0]['id'], $batch[1]['id']], [1, 2]);

check('batch of only notifications returns null', $server->handle('[{"jsonrpc":"2.0","method":"notifications/initialized"}]'), null);

$r = json_decode((string) $server->handle('[]'), true);
check('empty batch is -32600', $r['error']['code'], -32600);

$batch = json_decode((string) $server->handle('[1, {"jsonrpc":"2.0","id":5,"method":"ping"}]'), true);
check('invalid batch element gives -32600 and others still answer', [$batch[0]['error']['code'], $batch[1]['id']], [-32600, 5]);

echo "batch cap (C1)\n";
$call = static fn (int $id): array => ['jsonrpc' => '2.0', 'id' => $id, 'method' => 'tools/call', 'params' => ['name' => 'echo', 'arguments' => ['q' => 'x' . $id]]];
$calls = 0;
$counting = new McpServer('t', '1', 'i', new FakeTool('echo', static function (array $a) use (&$calls): ToolResult {
	$calls++;

	return new ToolResult('ok', []);
}));
$ten = json_decode((string) $counting->handle(json_encode(array_map($call, range(1, McpServer::MAX_BATCH)))), true);
check('batch of MAX_BATCH (10) is served', [\count($ten), $calls], [10, 10]);
$calls = 0;
$eleven = json_decode((string) $counting->handle(json_encode(array_map($call, range(1, McpServer::MAX_BATCH + 1)))), true);
check('batch of 11: one -32600, no tool runs', [$eleven['error']['code'] ?? null, array_key_exists('id', $eleven) ? $eleven['id'] : 'x', $calls], [-32600, null, 0]);
$calls = 0;
$big = '[' . implode(',', array_map(static fn (int $i): string => (string) json_encode($call($i)), range(1, 640))) . ']';
check('a batch body just under 64 KiB', \strlen($big) > 60000 && \strlen($big) <= 65536, true);
$r = json_decode((string) $counting->handle($big), true);
check('640-call batch runs no tool at all', [$r['error']['code'] ?? null, $calls], [-32600, 0]);
check('toolCallsIn counts tools/call requests only', McpServer::toolCallsIn(json_decode(json_encode([
	$call(1),
	$call(2),
	['jsonrpc' => '2.0', 'id' => 3, 'method' => 'ping'],
	['jsonrpc' => '2.0', 'method' => 'tools/call'],
	5,
]))), 2);

finish('McpServerTest');
