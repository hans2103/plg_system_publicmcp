<?php

declare(strict_types=1);

/**
 * Log throttle: each distinct message once per period; a broken marker store never suppresses or breaks.
 * Run: php tests/unit/LogThrottleTest.php
 */

require __DIR__ . '/../bootstrap.php';

use HKweb\Plugin\System\PublicMcp\Cache\LogThrottle;

$markers  = [];
$throttle = new LogThrottle(
	static function (string $k) use (&$markers): bool {
		return isset($markers[$k]);
	},
	static function (string $k) use (&$markers): void {
		$markers[$k] = true;
	}
);

check('first message passes', $throttle->allow('Invalid collections configuration: x'), true);
check('the same message again is throttled', $throttle->allow('Invalid collections configuration: x'), false);
check('another message passes', $throttle->allow('Tool cache failed: y'), true);
$markers = [];
check('after the period (marker expired) it passes again', $throttle->allow('Invalid collections configuration: x'), true);

$broken = new LogThrottle(
	static function (string $k): bool {
		throw new RuntimeException('cache down');
	},
	static function (string $k): void {
		throw new RuntimeException('cache down');
	}
);
check('failing lookup: message is logged anyway', [$broken->allow('a'), $broken->allow('a')], [true, true]);

$noStore = new LogThrottle(static fn (string $k): bool => false, static function (string $k): void {
	throw new RuntimeException('read-only');
});
check('failing marker store does not throw', $noStore->allow('a'), true);

$markers = [];
$fail    = static fn (string $msg): \RuntimeException => new \RuntimeException($msg);
$a       = $fail('LIKE \'%term-one%\' failed');
$b       = $fail('LIKE \'%term-two%\' failed');
check('keyFor ignores the message (M12)', LogThrottle::keyFor('Tool failed', $a), LogThrottle::keyFor('Tool failed', $b));
check('keyFor holds what, class and file:line', LogThrottle::keyFor('Tool failed', $a), 'Tool failed|RuntimeException|' . __FILE__ . ':' . $a->getLine());
check('same failure site with another message is throttled', [$throttle->allow(LogThrottle::keyFor('Tool failed', $a)), $throttle->allow(LogThrottle::keyFor('Tool failed', $b))], [true, false]);
check('another "what" is a separate key', $throttle->allow(LogThrottle::keyFor('Tool cache failed', $a)), true);

finish('LogThrottleTest');
