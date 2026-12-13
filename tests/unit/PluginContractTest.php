<?php

declare(strict_types=1);

/**
 * Contract between the manifest, the plugin class and the package.
 * Run: php tests/unit/PluginContractTest.php
 */

require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/../stubs/joomla.php';

use HKweb\Plugin\System\PublicMcp\Extension\PublicMcp;

$manifest = simplexml_load_file(PLUGIN_DIR . '/publicmcp.xml');
$package  = simplexml_load_file(__DIR__ . '/../../package.xml');

check('manifest parses', $manifest !== false, true);
check('manifest group', (string) $manifest['group'], 'system');
check('namespace', (string) $manifest->namespace, 'HKweb\\Plugin\\System\\PublicMcp');
check('plugin version equals package version', (string) $manifest->version, (string) $package->version);
check('package ships the plugin zip', (string) $package->files->file, 'plg_system_publicmcp.zip');
check('package has no download key (public)', isset($package->dlid), false);
check('package has no update server yet', isset($package->updateservers), false);
check('subscribes onAfterInitialise', array_key_exists('onAfterInitialise', PublicMcp::getSubscribedEvents()), true);

$names = array_map(static fn ($f): string => (string) $f['name'], $manifest->xpath('//fields[@name="params"]//field') ?: []);
check('manifest has allowed_content_plugins', \in_array('allowed_content_plugins', $names, true), true);
check('allowlist default is empty', (string) ($manifest->xpath('//field[@name="allowed_content_plugins"]')[0]['default'] ?? 'x'), '');
foreach (['nl-NL', 'en-GB'] as $lang) {
	$ini = (string) file_get_contents(PLUGIN_DIR . "/language/$lang/plg_system_publicmcp.ini");
	check("$lang has allowlist strings", str_contains($ini, 'FIELD_ALLOWED_CONTENT_PLUGINS_LABEL=') && str_contains($ini, 'FIELD_ALLOWED_CONTENT_PLUGINS_DESC='), true);
}
check('manifest has server_registry_name, empty default', [\in_array('server_registry_name', $names, true), (string) ($manifest->xpath('//field[@name="server_registry_name"]')[0]['default'] ?? 'x')], [true, '']);
foreach (['nl-NL', 'en-GB'] as $lang) {
	$ini = (string) file_get_contents(PLUGIN_DIR . "/language/$lang/plg_system_publicmcp.ini");
	check("$lang has registry name strings", str_contains($ini, 'FIELD_SERVER_REGISTRY_NAME_LABEL=') && str_contains($ini, 'FIELD_SERVER_REGISTRY_NAME_DESC='), true);
}
check('allowlist parsing', PublicMcp::parsePluginNames("emailcloak, Foo_bar\n../evil\nemailcloak  x y!"), ['emailcloak', 'foo_bar', 'x']);
check('allowlist empty', PublicMcp::parsePluginNames(''), []);
check('prepare event name', PublicMcp::PREPARE_EVENT, 'onPublicMcpPrepareArticleText');

$script = (string) file_get_contents(__DIR__ . '/../../package_script.php');
check('install script has no postflight (plugin is not auto-enabled)', str_contains($script, 'postflight'), false);
check('install script does not touch #__extensions', str_contains($script, '#__extensions'), false);

foreach (['onContentAfterSave', 'onContentChangeState', 'onContentAfterDelete', 'onCategoryChangeState', 'onExtensionAfterSave'] as $event) {
	check("clears the cache on $event", array_key_exists($event, PublicMcp::getSubscribedEvents()), true);
}

// Every message key a tool uses exists in both languages.
$keys = [];

foreach (glob(PLUGIN_DIR . '/src/Tools/*.php') ?: [] as $file) {
	preg_match_all("/->t\\(\\s*'([A-Z_]+)'/", (string) file_get_contents($file), $m);
	$keys = array_merge($keys, $m[1]);
}

$keys = array_values(array_unique($keys));
check('tools use message keys', count($keys) >= 10, true);

foreach (['nl-NL', 'en-GB'] as $lang) {
	$ini     = (string) file_get_contents(PLUGIN_DIR . "/language/$lang/plg_system_publicmcp.ini");
	$missing = array_values(array_filter($keys, static fn (string $k): bool => !str_contains($ini, "PLG_SYSTEM_PUBLICMCP_$k=")));
	check("$lang has every tool message", $missing, []);
}

check('nl-NL not-found message', str_contains((string) file_get_contents(PLUGIN_DIR . '/language/nl-NL/plg_system_publicmcp.ini'), 'PLG_SYSTEM_PUBLICMCP_ERROR_NOT_FOUND="Niet gevonden."'), true);

$plugin = (string) file_get_contents(PLUGIN_DIR . '/src/Extension/PublicMcp.php');
check('plugin loads the bundled vendor autoloader (Joomla does not)', str_contains($plugin, "require_once \\dirname(__DIR__, 2) . '/vendor/autoload.php';"), true);
check('plugin registers a log file for its category', str_contains($plugin, "Log::addLogger(['text_file' => 'plg_system_publicmcp.php']"), true);

// Cache key arguments (M1): list_items without from is keyed on the local today it will use.
check('list_items without from gets today', PublicMcp::cacheArguments('list_items', ['collection' => 'agenda'], '2026-12-02'), ['collection' => 'agenda', 'from' => '2026-12-02']);
check('list_items with empty from gets today', PublicMcp::cacheArguments('list_items', ['collection' => 'agenda', 'from' => ''], '2026-12-02')['from'], '2026-12-02');
check('list_items with from keeps it', PublicMcp::cacheArguments('list_items', ['collection' => 'agenda', 'from' => '2027-01-01'], '2026-12-02')['from'], '2027-01-01');
check('other tools unchanged', PublicMcp::cacheArguments('search', ['query' => 'x'], '2026-12-02'), ['query' => 'x']);
check('after midnight the key differs', PublicMcp::cacheArguments('list_items', ['collection' => 'agenda'], '2026-12-02') !== PublicMcp::cacheArguments('list_items', ['collection' => 'agenda'], '2026-12-03'), true);

// Opt-in: tools of other extensions are public, so they are off until the site allows them.
check('extension tools are off by default', (string) ($manifest->xpath('//field[@name="allow_extension_tools"]')[0]['default'] ?? 'x'), '0');
check('tools event name', PublicMcp::TOOLS_EVENT, 'onPublicMcpRegisterTools');
check('subscribes to the com_ajax event', array_key_exists('onAjaxPublicmcp', PublicMcp::getSubscribedEvents()), true);
check('the check is guarded', preg_match("/function onAjaxPublicmcp.*?isClient\\('administrator'\\).*?Session::checkToken\\(\\).*?authorise\\('core\\.manage', 'com_plugins'\\).*?403/s", $plugin), 1);

// The connection check has every message, with as many placeholders as arguments, in both languages.
preg_match_all("/'(CHECK_[A-Z_]+)'/", (string) file_get_contents(PLUGIN_DIR . '/src/Http/ConnectionCheck.php'), $m);
$checkKeys = array_values(array_unique($m[1]));
$inis      = [];

foreach (['nl-NL', 'en-GB'] as $lang) {
	$inis[$lang] = parse_ini_file(PLUGIN_DIR . "/language/$lang/plg_system_publicmcp.ini", false, INI_SCANNER_RAW);
	check("$lang has every check message", array_values(array_filter($checkKeys, static fn (string $k): bool => !isset($inis[$lang]["PLG_SYSTEM_PUBLICMCP_$k"]))), []);
}

$placeholders = static fn (string $text): int => preg_match_all('/%(\d\$)?s/', $text);
check('both languages have the same keys', array_keys($inis['nl-NL']), array_keys($inis['en-GB']));
check('both languages have the same placeholders', array_keys(array_filter($inis['nl-NL'], static fn (string $text, string $k): bool => $placeholders($text) !== $placeholders($inis['en-GB'][$k]), ARRAY_FILTER_USE_BOTH)), []);

finish('PluginContractTest');
