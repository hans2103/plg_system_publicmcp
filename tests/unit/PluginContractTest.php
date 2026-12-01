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
check('allowlist parsing', PublicMcp::parsePluginNames("emailcloak, Foo_bar\n../evil\nemailcloak  x y!"), ['emailcloak', 'foo_bar', 'x']);
check('allowlist empty', PublicMcp::parsePluginNames(''), []);
check('prepare event name', PublicMcp::PREPARE_EVENT, 'onPublicMcpPrepareArticleText');

$script = (string) file_get_contents(__DIR__ . '/../../package_script.php');
check('install script has no postflight (plugin is not auto-enabled)', str_contains($script, 'postflight'), false);
check('install script does not touch #__extensions', str_contains($script, '#__extensions'), false);

finish('PluginContractTest');
