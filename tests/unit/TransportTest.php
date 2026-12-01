<?php

declare(strict_types=1);

/**
 * HTTP transport (Streamable HTTP, MCP 2026-07-28 and legacy) and the /mcp path check.
 * Run: php tests/unit/TransportTest.php
 */

require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/../stubs/joomla.php';

use HKweb\Plugin\System\PublicMcp\Extension\PublicMcp;
use HKweb\Plugin\System\PublicMcp\Http\Transport;
use HKweb\Plugin\System\PublicMcp\Protocol\McpServer;

$server    = new McpServer('test-server', '1.2.3', 'Use the tools.');
$transport = new Transport($server, ['https://client.example'], 'https://site.example');

$json = static fn (array $message): string => (string) json_encode($message);
$meta = static fn (string $version = '2026-07-28'): array => [
	'io.modelcontextprotocol/protocolVersion'    => $version,
	'io.modelcontextprotocol/clientInfo'         => ['name' => 'c', 'version' => '1'],
	'io.modelcontextprotocol/clientCapabilities' => new \stdClass,
];
$modernBody = static fn (string $method, array $params = [], string $version = '2026-07-28'): string => $json([
	'jsonrpc' => '2.0',
	'id'      => 1,
	'method'  => $method,
	'params'  => ['_meta' => $meta($version)] + $params,
]);
$modernHeaders = static fn (string $method, string $version = '2026-07-28'): array => [
	'mcp-protocol-version' => $version,
	'mcp-method'           => $method,
];
$decode = static fn ($response): mixed => json_decode($response->body, true);

// Legacy requests.
$r = $transport->handle('POST', ['content-type' => 'application/json'], '{"jsonrpc":"2.0","id":1,"method":"ping"}');
check('legacy ping status', $r->status, 200);
check('content type', $r->headers['Content-Type'] ?? null, 'application/json');
check('ping result', $r->body, '{"jsonrpc":"2.0","id":1,"result":{}}');
check('no-store', $r->headers['Cache-Control'] ?? null, 'no-store');

$r = $transport->handle('POST', [], '{"jsonrpc":"2.0","method":"notifications/initialized"}');
check('notification gives 202', $r->status, 202);
check('notification body is empty', $r->body, '');

$r = $transport->handle('POST', [], '{"jsonrpc":"2.0","id":1,"method":"nope"}');
check('legacy JSON-RPC error keeps 200', $r->status, 200);
check('legacy error code', $decode($r)['error']['code'], -32601);

$r = $transport->handle('POST', [], '{broken');
check('broken JSON: 200', $r->status, 200);
check('broken JSON: -32700', $decode($r)['error']['code'], -32700);

$r = $transport->handle('POST', [], '[{"jsonrpc":"2.0","id":1,"method":"ping"},{"jsonrpc":"2.0","id":2,"method":"ping"}]');
check('batch: 200', $r->status, 200);
check('batch: two answers', \count($decode($r)), 2);

$r = $transport->handle('POST', [], '[{"jsonrpc":"2.0","method":"notifications/initialized"}]');
check('batch of notifications: 202', $r->status, 202);

// Modern era.
$r = $transport->handle('POST', $modernHeaders('tools/list'), $modernBody('tools/list'));
check('modern tools/list with headers: 200', $r->status, 200);
check('modern result type', $decode($r)['result']['resultType'], 'complete');

$r = $transport->handle('POST', ['mcp-method' => 'tools/list'], $modernBody('tools/list'));
check('modern without protocol header: 400', $r->status, 400);
check('modern without protocol header: -32020', $decode($r)['error']['code'], -32020);
check('mismatch error keeps the request id', $decode($r)['id'], 1);

$r = $transport->handle('POST', ['mcp-protocol-version' => '2026-07-28'], $modernBody('tools/list'));
check('modern without Mcp-Method: 400', $r->status, 400);

$r = $transport->handle('POST', ['mcp-protocol-version' => '2025-11-25', 'mcp-method' => 'tools/list'], $modernBody('tools/list'));
check('protocol header differs from _meta: 400', $r->status, 400);
check('protocol header differs from _meta: -32020', $decode($r)['error']['code'], -32020);

$r = $transport->handle('POST', ['mcp-protocol-version' => '2026-07-28', 'mcp-method' => 'ping'], $modernBody('tools/list'));
check('Mcp-Method differs from method: 400', $r->status, 400);
check('Mcp-Method differs from method: -32020', $decode($r)['error']['code'], -32020);

$r = $transport->handle('POST', ['mcp-protocol-version' => '2026-07-28', 'mcp-method' => "tools/list\r\nX: y"], $modernBody('tools/list'));
check('invalid characters in a header: 400', $r->status, 400);

$callBody = $modernBody('tools/call', ['name' => 'echo', 'arguments' => new \stdClass]);
$r        = $transport->handle('POST', $modernHeaders('tools/call'), $callBody);
check('tools/call without Mcp-Name: 400', $r->status, 400);
check('tools/call without Mcp-Name: -32020', $decode($r)['error']['code'], -32020);

$r = $transport->handle('POST', $modernHeaders('tools/call') + ['mcp-name' => 'other'], $callBody);
check('Mcp-Name mismatch: 400', $r->status, 400);

$r = $transport->handle('POST', $modernHeaders('tools/call') + ['mcp-name' => 'echo'], $callBody);
check('Mcp-Name matches: passes the header check (unknown tool is a JSON-RPC error)', $decode($r)['error']['code'], -32602);
check('Mcp-Name matches: not a header error', $r->status, 200);

$r = $transport->handle('POST', $modernHeaders('tools/call') + ['mcp-name' => '=?base64?' . base64_encode('echo') . '?='], $callBody);
check('Mcp-Name as base64 matches: not a header error', $r->status, 200);

$r = $transport->handle('POST', $modernHeaders('tools/call') + ['mcp-name' => '=?base64?' . base64_encode('other') . '?='], $callBody);
check('Mcp-Name as base64 mismatch: 400', $r->status, 400);

$r = $transport->handle('POST', $modernHeaders('tools/call') + ['mcp-name' => '=?base64?!!!?='], $callBody);
check('Mcp-Name with broken base64: 400', $r->status, 400);

$r = $transport->handle('POST', $modernHeaders('tools/list', '1900-01-01'), $modernBody('tools/list', [], '1900-01-01'));
check('unsupported version: 400', $r->status, 400);
check('unsupported version: -32022', $decode($r)['error']['code'], -32022);
check('unsupported version lists supported', $decode($r)['error']['data']['supported'], ['2026-07-28']);

$r = $transport->handle('POST', $modernHeaders('nope'), $modernBody('nope'));
check('modern unknown method: 404', $r->status, 404);
check('modern unknown method: -32601', $decode($r)['error']['code'], -32601);

$r = $transport->handle('POST', $modernHeaders('initialize'), $modernBody('initialize'));
check('modern initialize: 404', $r->status, 404);

$r = $transport->handle(
	'POST',
	$modernHeaders('ping') + ['mcp-session-id' => 'abc', 'last-event-id' => '5'],
	$modernBody('ping')
);
check('Mcp-Session-Id is ignored: 200', $r->status, 200);
check('no Mcp-Session-Id in the response', array_change_key_case($r->headers, CASE_LOWER)['mcp-session-id'] ?? null, null);

$r = $transport->handle('POST', $modernHeaders('ping'), '[' . $modernBody('ping') . ']');
check('modern batch element: 200 with -32600', $decode($r)[0]['error']['code'], -32600);

$r = $transport->handle(
	'POST',
	$modernHeaders('notifications/initialized'),
	$json(['jsonrpc' => '2.0', 'method' => 'notifications/initialized', 'params' => ['_meta' => $meta()]])
);
check('modern notification: 202', $r->status, 202);

// Review Focus 5: probes.
$r = $transport->handle('GET', ['accept' => 'text/event-stream'], '');
check('GET: 405', $r->status, 405);
check('GET: Allow POST', $r->headers['Allow'] ?? null, 'POST');
check('GET: JSON-RPC style body is valid JSON', json_decode($r->body, true) !== null, true);
$r = $transport->handle('DELETE', [], '');
check('DELETE: 405', $r->status, 405);
check('DELETE: Allow POST', $r->headers['Allow'] ?? null, 'POST');
$r = $transport->handle('OPTIONS', [], '');
check('OPTIONS: 204', $r->status, 204);
check('OPTIONS: Allow', $r->headers['Allow'] ?? null, 'POST, OPTIONS');
check('OPTIONS: empty body', $r->body, '');
$r = $transport->handle('PUT', [], '{}');
check('PUT: 405', $r->status, 405);

// Origin.
$ping = '{"jsonrpc":"2.0","id":1,"method":"ping"}';
check('no Origin: allowed', $transport->handle('POST', [], $ping)->status, 200);
check('site origin: allowed', $transport->handle('POST', ['origin' => 'https://site.example'], $ping)->status, 200);
check('allowed origin: allowed', $transport->handle('POST', ['origin' => 'https://client.example'], $ping)->status, 200);
$r = $transport->handle('POST', ['origin' => 'https://evil.example'], $ping);
check('foreign origin: 403', $r->status, 403);
check('foreign origin: JSON-RPC error without id', $decode($r)['id'], null);
check('foreign origin on GET: 403', $transport->handle('GET', ['origin' => 'https://evil.example'], '')->status, 403);
check('Origin null string: 403', $transport->handle('POST', ['origin' => 'null'], $ping)->status, 403);

// Size limit.
$r = $transport->handle('POST', [], str_repeat(' ', 65537));
check('body over 64 KiB: 413', $r->status, 413);
$r = $transport->handle('POST', [], str_pad($ping, 65536, ' '));
check('body of exactly 64 KiB: allowed', $r->status, 200);

// Empty body.
$r = $transport->handle('POST', [], '');
check('empty body: -32700 with 200', $decode($r)['error']['code'], -32700);

// Path check.
check('isMcpPath /mcp', PublicMcp::isMcpPath('/mcp', ''), true);
check('isMcpPath /mcp/', PublicMcp::isMcpPath('/mcp/', ''), true);
check('isMcpPath with base', PublicMcp::isMcpPath('/sub/mcp', '/sub'), true);
check('isMcpPath /mcpx', PublicMcp::isMcpPath('/mcpx', ''), false);
check('isMcpPath /mcp/tools', PublicMcp::isMcpPath('/mcp/tools', ''), false);
check('isMcpPath /mcpfoo', PublicMcp::isMcpPath('/mcpfoo', ''), false);
check('isMcpPath root', PublicMcp::isMcpPath('/', ''), false);
check('isMcpPath /mcp with a base that is not in the path', PublicMcp::isMcpPath('/mcp', '/sub'), false);
check('isMcpPath /index.php/mcp', PublicMcp::isMcpPath('/index.php/mcp', ''), true);

finish('TransportTest');
