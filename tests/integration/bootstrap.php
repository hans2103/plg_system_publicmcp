<?php

declare(strict_types=1);

/**
 * Bootstrap for the integration tests in tests/integration/: boots Joomla's framework (no
 * application) inside a ddev web container and exposes the database, the guest view levels,
 * the site language and the site timezone. Run through tests/integration/run.sh, which stages
 * this folder and the plugin's src/ next to the Joomla root and runs each test with `ddev exec`.
 *
 * Joomla root: env PUBLICMCP_JOOMLA_ROOT, else $DDEV_APPROOT/$DDEV_DOCROOT (set by ddev).
 */

\define('_JEXEC', 1);

$joomlaRoot = getenv('PUBLICMCP_JOOMLA_ROOT') ?: rtrim((string) getenv('DDEV_APPROOT'), '/') . '/' . (string) getenv('DDEV_DOCROOT');

if (!is_file($joomlaRoot . '/includes/defines.php')) {
	fwrite(STDERR, "No Joomla root at '$joomlaRoot' (set PUBLICMCP_JOOMLA_ROOT).\n");
	exit(2);
}

\define('JPATH_BASE', $joomlaRoot);
require_once JPATH_BASE . '/includes/defines.php';
require_once JPATH_BASE . '/includes/framework.php';

// The staged plugin src/ wins over the copy Joomla's PSR-4 map knows (that one may be stale).
spl_autoload_register(static function (string $class): void {
	$prefix = 'HKweb\\Plugin\\System\\PublicMcp\\';

	if (str_starts_with($class, $prefix)) {
		$file = __DIR__ . '/../src/' . str_replace('\\', '/', substr($class, \strlen($prefix))) . '.php';

		if (is_file($file)) {
			require $file;
		}
	}
}, true, true);

require_once __DIR__ . '/Fixture.php';

use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;

/** @var DatabaseInterface $testDb */
$testDb = Factory::getContainer()->get(DatabaseInterface::class);

$componentParams = static fn (string $element): array => (array) json_decode(
	(string) $testDb->setQuery(
		$testDb->getQuery(true)
			->select($testDb->quoteName('params'))
			->from($testDb->quoteName('#__extensions'))
			->where($testDb->quoteName('element') . ' = ' . $testDb->quote($element))
			->where($testDb->quoteName('type') . ' = ' . $testDb->quote('component'))
	)->loadResult(),
	true
);

/*
 * Guest view levels, computed from the database the way Access::getAuthorisedViewLevels() does
 * (that method needs a running application): level 1 plus every level whose rules hold the
 * guest_usergroup of com_users or one of its ancestor groups. Never assumed.
 */
$guestGroup  = (int) ($componentParams('com_users')['guest_usergroup'] ?? 1);
$guestGroups = array_map('intval', $testDb->setQuery(
	'SELECT p.id FROM ' . $testDb->quoteName('#__usergroups', 'p') . ' JOIN ' . $testDb->quoteName('#__usergroups', 'g')
	. ' ON p.lft <= g.lft AND p.rgt >= g.rgt WHERE g.id = ' . $guestGroup
)->loadColumn());
$guestViewLevels = [1];

foreach ($testDb->setQuery('SELECT id, rules FROM ' . $testDb->quoteName('#__viewlevels'))->loadObjectList() as $level) {
	if (array_intersect(array_map('intval', (array) json_decode((string) $level->rules, true)), $guestGroups) !== []) {
		$guestViewLevels[] = (int) $level->id;
	}
}

$guestViewLevels = array_values(array_unique($guestViewLevels));
sort($guestViewLevels);

$siteLanguage = (string) ($componentParams('com_languages')['site'] ?? 'en-GB');
$siteTz       = new \DateTimeZone((string) ((new JConfig())->offset ?: 'UTC'));

echo "Joomla root: $joomlaRoot | prefix: " . $testDb->getPrefix() . " | guest levels: [" . implode(',', $guestViewLevels)
	. "] | site language: $siteLanguage | tz: " . $siteTz->getName() . "\n\n";

$failures = 0;

function check(string $label, mixed $actual, mixed $expected): void
{
	global $failures;

	if ($actual === $expected) {
		echo "  ok   $label\n";

		return;
	}

	$failures++;
	echo "  FAIL $label\n       expected: " . var_export($expected, true) . "\n       actual:   " . var_export($actual, true) . "\n";
}

function finish(string $name): never
{
	global $failures;

	echo $failures === 0 ? "\nAll $name assertions passed.\n" : "\n$failures FAILURE(S) in $name.\n";
	exit($failures === 0 ? 0 : 1);
}

/**
 * Runs $fn and returns the class of the exception it threw, or null.
 */
function thrownBy(callable $fn): ?string
{
	try {
		$fn();
	} catch (\Throwable $e) {
		return $e::class;
	}

	return null;
}
