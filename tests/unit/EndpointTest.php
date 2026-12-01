<?php

declare(strict_types=1);

/**
 * Guarded request flow: failures become a JSON-RPC internal error, never an exception.
 * Run: php tests/unit/EndpointTest.php
 */

require __DIR__ . '/../bootstrap.php';

use HKweb\Plugin\System\PublicMcp\Http\Endpoint;
use HKweb\Plugin\System\PublicMcp\Http\HttpResponse;

$ok = static fn (): HttpResponse => new HttpResponse(200, [], 'served');

$r = (new Endpoint(static fn (): bool => true, $ok))->run();
check('allowed: serves', [$r->status, $r->body], [200, 'served']);

$r = (new Endpoint(static fn (): bool => false, $ok))->run();
check('over the limit: 429', $r->status, 429);
check('over the limit: Retry-After', $r->headers['Retry-After'] ?? null, '60');
check('over the limit: -32000', json_decode($r->body, true)['error']['code'], -32000);

$r = (new Endpoint(static function (): bool {
	throw new \UnexpectedValueException('redis secret host');
}, $ok))->run();
check('limiter throws: 500', $r->status, 500);
check('limiter throws: JSON content type', $r->headers['Content-Type'] ?? null, 'application/json');
check('limiter throws: -32603', json_decode($r->body, true)['error']['code'], -32603);
check('no exception text leaks', str_contains($r->body, 'redis'), false);

$r = (new Endpoint(static fn (): bool => true, static function (): HttpResponse {
	throw new \Error('boom');
}))->run();
check('serve throws (Error): 500 -32603', [$r->status, json_decode($r->body, true)['error']['code']], [500, -32603]);

$seen = [];
$r = (new Endpoint(static fn (): bool => true, static function (): HttpResponse {
	throw new \RuntimeException('db down at host x');
}, static function (\Throwable $e) use (&$seen): void {
	$seen[] = $e->getMessage();
}))->run();
check('serve throws: the failure reaches the error callback (M1)', [$r->status, $seen], [500, ['db down at host x']]);
$r = (new Endpoint(static fn (): bool => true, static function (): HttpResponse {
	throw new \RuntimeException('x');
}, static function (\Throwable $e): void {
	throw new \LogicException('logger broken');
}))->run();
check('a throwing error callback still gives the 500', $r->status, 500);

$served = false;
$r = (new Endpoint(static fn (): bool => true, static function () use (&$served): HttpResponse {
	$served = true;

	return new HttpResponse(200, [], 'content');
}, null, true))->run();
check('offline: 503 (M5)', $r->status, 503);
check('offline: Retry-After', $r->headers['Retry-After'] ?? null, '300');
check('offline: JSON-RPC error, no content served', [json_decode($r->body, true)['error']['code'] ?? null, $served, str_contains($r->body, 'content')], [-32000, false, false]);

finish('EndpointTest');
