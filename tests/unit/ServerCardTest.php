<?php

declare(strict_types=1);

/**
 * MCP server card (SEP-1649 / experimental-ext-server-card): content, path and HTTP behaviour.
 * Run: php tests/unit/ServerCardTest.php
 */

require __DIR__ . '/../bootstrap.php';

use HKweb\Plugin\System\PublicMcp\Http\ServerCard;
use HKweb\Plugin\System\PublicMcp\Protocol\McpServer;

$card = ServerCard::build('Oeteldonk', 'Agenda en nieuws van OC 1882', '26.49.0', 'https://www.oeteldonk.org/mcp');

check('card: schema', $card['$schema'], 'https://static.modelcontextprotocol.io/schemas/v1/server-card.schema.json');
check('card: registry name is reversed host + slash', $card['name'], 'org.oeteldonk.www/mcp');
check('card: name matches the schema pattern', preg_match('~^[a-zA-Z0-9.-]+/[a-zA-Z0-9._-]+$~', $card['name']), 1);
check('card: title', $card['title'], 'Oeteldonk');
check('card: description', $card['description'], 'Agenda en nieuws van OC 1882');
check('card: version', $card['version'], '26.49.0');
check('card: one remote', \count($card['remotes']), 1);
check('card: remote type', $card['remotes'][0]['type'], 'streamable-http');
check('card: absolute endpoint url', $card['remotes'][0]['url'], 'https://www.oeteldonk.org/mcp');
check('card: protocol versions', $card['remotes'][0]['supportedProtocolVersions'], McpServer::SUPPORTED_VERSIONS);

$card = ServerCard::build('X', '', '1.0.0', 'https://example.org:8443/sub/mcp');
check('card: empty description falls back to the name', $card['description'], 'X');
check('card: port and path do not break the name', $card['name'], 'org.example/mcp');
check('card: url keeps port and path', $card['remotes'][0]['url'], 'https://example.org:8443/sub/mcp');

$card = ServerCard::build('', 'd', '1', 'https://oeteldonk-cr.ddev.site/mcp');
check('card: empty name falls back', $card['title'], 'Public MCP');
check('card: ddev host', $card['name'], 'site.ddev.oeteldonk-cr/mcp');

// Configured registry name
check('name: valid configured one wins', ServerCard::build('X', 'd', '1', 'https://www.oeteldonk.org/mcp', 'org.oeteldonk/mcp')['name'], 'org.oeteldonk/mcp');
check('name: invalid configured one falls back to derived', ServerCard::build('X', 'd', '1', 'https://www.oeteldonk.org/mcp', 'no slash')['name'], 'org.oeteldonk.www/mcp');
check('name: empty configured one falls back to derived', ServerCard::build('X', 'd', '1', 'https://www.oeteldonk.org/mcp', '')['name'], 'org.oeteldonk.www/mcp');
foreach (['a/b' => true, 'org.x/mcp' => true, 'org.x/m_c.1-2' => true, 'a b/c' => false, 'x/y/z' => false, '/mcp' => false, 'org.x/' => false, 'ab' => false, str_repeat('a', 200) . '/b' => false] as $n => $ok) {
	check("isValidName '" . substr((string) $n, 0, 20) . "'", ServerCard::isValidName((string) $n), $ok);
}

// Unusable host: derived is null, the card gets a schema-valid fallback
check('derived: no host', ServerCard::derivedName('/mcp'), null);
check('derived: garbage host', ServerCard::derivedName('https:///mcp'), null);
check('derived: ok', ServerCard::derivedName('https://www.oeteldonk.org/mcp'), 'org.oeteldonk.www/mcp');
$card = ServerCard::build('X', 'd', '1', '/mcp');
check('no host: fallback name', $card['name'], ServerCard::FALLBACK_NAME);
check('no host: fallback is valid', ServerCard::isValidName($card['name']), true);

// Path
check('path: root', ServerCard::isCardPath('/.well-known/mcp/server-card.json', ''), true);
check('path: trailing slash is not the card', ServerCard::isCardPath('/.well-known/mcp/server-card.json/', ''), false);
check('path: subdir install', ServerCard::isCardPath('/sub/.well-known/mcp/server-card.json', '/sub'), true);
check('path: other', ServerCard::isCardPath('/.well-known/mcp/other.json', ''), false);
check('path: mcp is not the card', ServerCard::isCardPath('/mcp', ''), false);

// HTTP
$r = ServerCard::respond('GET', ['name' => 'a/b', 'é' => '/']);
check('GET: 200', $r->status, 200);
check('GET: content type', $r->headers['Content-Type'], 'application/json');
check('GET: cache control', $r->headers['Cache-Control'], 'public, max-age=3600');
check('GET: Vary Host', $r->headers['Vary'], 'Host');
check('GET: valid JSON, unescaped slashes', json_decode($r->body, true)['é'], '/');
check('GET: slashes unescaped in body', str_contains($r->body, '\\/'), false);

$r = ServerCard::respond('HEAD', ['a' => 1]);
check('HEAD: 200 empty body', [$r->status, $r->body], [200, '']);
check('HEAD: same headers', [$r->headers['Cache-Control'], $r->headers['Vary']], ['public, max-age=3600', 'Host']);

foreach (['POST', 'PUT', 'DELETE'] as $m) {
	$r = ServerCard::respond($m, ['a' => 1]);
	check("$m: 405", [$r->status, $r->headers['Allow']], [405, 'GET, HEAD']);
	check("$m: not cached", $r->headers['Cache-Control'], 'no-store');
}

$r = ServerCard::respond('OPTIONS', ['a' => 1]);
check('OPTIONS: 405 as well', $r->status, 405);

finish('ServerCardTest');
