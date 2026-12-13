<?php

declare(strict_types=1);

/**
 * What ConnectionCheck concludes from the answers on the public URLs.
 * Run: php tests/unit/ConnectionCheckTest.php
 */

require __DIR__ . '/../bootstrap.php';

use HKweb\Plugin\System\PublicMcp\Http\ConnectionCheck;
use HKweb\Plugin\System\PublicMcp\Http\HttpResponse;

const ROOT     = 'https://example.org/';
const ENDPOINT = 'https://example.org/mcp';
const CARD     = 'https://example.org/.well-known/mcp/server-card.json';

$goodMcp  = new HttpResponse(200, [], '{"jsonrpc":"2.0","id":1,"result":{"protocolVersion":"2025-11-25","capabilities":{},"serverInfo":{"name":"x","version":"1"}}}');
$goodCard = new HttpResponse(200, [], '{"remotes":[{"type":"streamable-http","url":"https://example.org/mcp"}]}');

/** Runs the check with fixed answers; an answer that is a Throwable is thrown. */
$run = static function (HttpResponse|\Throwable $mcp, HttpResponse|\Throwable $card, string $root = ROOT, bool $live = true, int $collections = 1): array {
	return (new ConnectionCheck(static function (string $method, string $url) use ($mcp, $card): HttpResponse {
		$answer = $method === 'POST' ? $mcp : $card;

		return $answer instanceof \Throwable ? throw $answer : $answer;
	}))->run($root, $live, $collections);
};
$short = static fn (array $results): array => array_map(static fn (array $r): string => $r['status'] . ' ' . $r['key'], $results);

$seen = [];
(new ConnectionCheck(static function (string $method, string $url, array $headers, ?string $body) use (&$seen, $goodMcp): HttpResponse {
	$seen[] = [$method, $url, json_decode((string) $body, true)['method'] ?? null];

	return $goodMcp;
}))->run(ROOT, true, 1);
check('asks only the two URLs of the site', $seen, [['POST', ENDPOINT, 'initialize'], ['GET', CARD, null]]);

check('all fine', $short($run($goodMcp, $goodCard)), ['ok CHECK_ENDPOINT_OK', 'ok CHECK_CARD_OK']);
check('settings that need attention', $short($run($goodMcp, $goodCard, 'http://example.org/', false, 0)), ['warning CHECK_NO_HTTPS', 'warning CHECK_NO_LIVE_SITE', 'warning CHECK_NO_COLLECTIONS', 'ok CHECK_ENDPOINT_OK', 'warning CHECK_CARD_OTHER_URL']);

foreach ([
	'redirect'                => [new HttpResponse(301, ['location' => 'https://www.example.org/mcp'], ''), 'error CHECK_REDIRECT', [ENDPOINT, 'https://www.example.org/mcp']],
	'password'                => [new HttpResponse(401, [], ''), 'error CHECK_PASSWORD', [ENDPOINT]],
	'Cloudflare (server)'     => [new HttpResponse(403, ['server' => 'cloudflare'], '<html>'), 'error CHECK_CLOUDFLARE', [ENDPOINT]],
	'Cloudflare (challenge)'  => [new HttpResponse(403, ['cf-mitigated' => 'challenge'], '<html>'), 'error CHECK_CLOUDFLARE', [ENDPOINT]],
	'another firewall'        => [new HttpResponse(406, ['server' => 'nginx'], ''), 'error CHECK_FORBIDDEN', [ENDPOINT, '406']],
	'not found'               => [new HttpResponse(404, [], '<html>'), 'error CHECK_NOT_FOUND', [ENDPOINT]],
	'server error'            => [new HttpResponse(500, [], '{"error":{"code":-32603}}'), 'error CHECK_SERVER_ERROR', [ENDPOINT, '500']],
	'a page instead of JSON'  => [new HttpResponse(200, [], '<html>'), 'error CHECK_NOT_MCP', [ENDPOINT, '200']],
	'JSON of something else'  => [new HttpResponse(200, [], '"hello"'), 'error CHECK_NOT_MCP', [ENDPOINT, '200']],
	'our rate limit'          => [new HttpResponse(429, [], '{"error":{"code":-32000}}'), 'warning CHECK_RATE_LIMITED', [ENDPOINT]],
	'our offline answer'      => [new HttpResponse(503, [], '{"error":{"code":-32000}}'), 'warning CHECK_OFFLINE', [ENDPOINT]],
	'a 503 of the webserver'  => [new HttpResponse(503, [], '<html>'), 'error CHECK_SERVER_ERROR', [ENDPOINT, '503']],
	'no answer'               => [new \RuntimeException('timed out'), 'error CHECK_UNREACHABLE', [ENDPOINT, 'timed out']],
] as $label => [$answer, $expected, $args]) {
	$result = $run($answer, $goodCard)[0];
	check($label, [$result['status'] . ' ' . $result['key'], $result['args']], [$expected, $args]);
}

check('card 404 names the webserver rule', $short($run($goodMcp, new HttpResponse(404, [], '')))[1], 'warning CHECK_CARD_NOT_FOUND');
check('a card problem is a warning', $short($run($goodMcp, new HttpResponse(403, ['server' => 'cloudflare'], '')))[1], 'warning CHECK_CLOUDFLARE');
check('a page instead of the card', $short($run($goodMcp, new HttpResponse(200, [], '<html>')))[1], 'warning CHECK_CARD_INVALID');
check('foreign text is clipped', mb_strlen($run(new \RuntimeException(str_repeat('x', 999)), $goodCard)[0]['args'][1]), 200);

finish('ConnectionCheckTest');
