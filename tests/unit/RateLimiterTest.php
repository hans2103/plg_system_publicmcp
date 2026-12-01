<?php

declare(strict_types=1);

/**
 * Per-IP rate limiter (fixed one-minute window).
 * Run: php tests/unit/RateLimiterTest.php
 */

require __DIR__ . '/../bootstrap.php';

use HKweb\Plugin\System\PublicMcp\Http\RateLimiter;

$store = [];
$make  = static function (int $perMinute) use (&$store): RateLimiter {
	$store = [];

	return new RateLimiter(
		static function (string $key) use (&$store): ?array {
			return $store[$key] ?? null;
		},
		static function (string $key, array $value) use (&$store): void {
			$store[$key] = $value;
		},
		$perMinute
	);
};

$limiter = $make(2);
check('first call allowed', $limiter->allow('1.2.3.4', 1000), true);
check('second call allowed', $limiter->allow('1.2.3.4', 1000), true);
check('third call refused', $limiter->allow('1.2.3.4', 1000), false);
check('fourth call still refused', $limiter->allow('1.2.3.4', 1010), false);
check('another IP is counted separately', $limiter->allow('5.6.7.8', 1000), true);
check('allowed again 61 seconds later', $limiter->allow('1.2.3.4', 1061), true);

$limiter = $make(1);
check('limit 1: first', $limiter->allow('9.9.9.9', 5000), true);
check('limit 1: second refused', $limiter->allow('9.9.9.9', 5001), false);
check('the key does not contain the raw IP', array_filter(array_keys($store), static fn (string $k): bool => str_contains($k, '9.9.9.9')), []);

$limiter = new RateLimiter(static fn (string $key): ?array => ['junk' => true], static function (): void {
}, 3);
check('a corrupt stored value counts as empty', $limiter->allow('1.1.1.1', 100), true);

$limiter = $make(0);
check('limit 0 disables the limiter', $limiter->allow('1.1.1.1', 100), true);

$limiter = new RateLimiter(static function (string $key): ?array {
	throw new \RuntimeException('cache down');
}, static function (): void {
}, 1);
check('throwing load fails open', $limiter->allow('1.1.1.1', 100), true);
$limiter = new RateLimiter(static fn (string $key): ?array => null, static function (): void {
	throw new \RuntimeException('cache down');
}, 1);
check('throwing store fails open', $limiter->allow('1.1.1.1', 100), true);

$limiter = $make(1);
check('IPv6: first', $limiter->allow('2001:db8:1:2:aaaa::1', 3000), true);
check('IPv6: same /64 shares the bucket', $limiter->allow('2001:db8:1:2:bbbb::9', 3000), false);
check('IPv6: other /64 is separate', $limiter->allow('2001:db8:1:3::1', 3000), true);
$limiter = $make(1);
check('IPv4-mapped IPv6 counts as IPv4', [$limiter->allow('1.2.3.4', 10), $limiter->allow('::ffff:1.2.3.4', 10)], [true, false]);

$limiter = $make(5);
check('cost 3 of 5: allowed', $limiter->allow('7.7.7.7', 100, 3), true);
check('cost 3 more: refused (6 > 5)', $limiter->allow('7.7.7.7', 100, 3), false);
check('refused cost is not counted: 2 more fit', [$limiter->allow('7.7.7.7', 100, 2), $limiter->allow('7.7.7.7', 100)], [true, false]);
check('cost 0 counts as 1', $make(1)->allow('8.8.8.8', 100, 0), true);

finish('RateLimiterTest');
