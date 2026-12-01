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

finish('EndpointTest');
