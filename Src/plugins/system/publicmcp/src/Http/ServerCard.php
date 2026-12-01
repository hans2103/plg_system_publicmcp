<?php

/**
 * @package     Public MCP
 * @subpackage  plg_system_publicmcp
 *
 * @copyright   (C) 2026 Hans Kuijpers <https://hkweb.nl>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace HKweb\Plugin\System\PublicMcp\Http;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use HKweb\Plugin\System\PublicMcp\Protocol\McpServer;

/**
 * The MCP server card at /.well-known/mcp/server-card.json (SEP-1649; schema of
 * modelcontextprotocol/experimental-ext-server-card): name, title, description, version and a
 * streamable-http remote. Tools and capabilities are left out on purpose, clients discover them
 * after connecting. No Joomla dependency.
 *
 * @since  __DEPLOY_VERSION__
 */
final class ServerCard
{
	/** Schema URL every card must declare. */
	public const SCHEMA = 'https://static.modelcontextprotocol.io/schemas/v1/server-card.schema.json';

	/** Path of the card, relative to the site base. */
	public const PATH = '/.well-known/mcp/server-card.json';

	/**
	 * Builds the card.
	 *
	 * The schema wants a reverse-DNS registry name (`org.example/mcp`); it is derived from the host
	 * of the endpoint. The human name goes into `title`.
	 *
	 * @param   string  $name         Human readable server name.
	 * @param   string  $description  Short description (the name when empty: the schema requires one).
	 * @param   string  $version      Plugin version.
	 * @param   string  $endpointUrl  Absolute URL of the MCP endpoint.
	 *
	 * @return  array<string, mixed>
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public static function build(string $name, string $description, string $version, string $endpointUrl): array
	{
		$title = trim($name) !== '' ? trim($name) : 'Public MCP';

		return [
			'$schema'     => self::SCHEMA,
			'name'        => self::registryName($endpointUrl),
			'title'       => $title,
			'description' => trim($description) !== '' ? trim($description) : $title,
			'version'     => $version,
			'remotes'     => [
				[
					'type'                      => 'streamable-http',
					'url'                       => $endpointUrl,
					'supportedProtocolVersions' => McpServer::SUPPORTED_VERSIONS,
				],
			],
		];
	}

	/**
	 * Reverse-DNS name from the host of a URL, e.g. https://www.oeteldonk.org/mcp -> org.oeteldonk.www/mcp.
	 *
	 * @param   string  $endpointUrl  Absolute URL.
	 *
	 * @return  string
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private static function registryName(string $endpointUrl): string
	{
		$host   = strtolower((string) parse_url($endpointUrl, PHP_URL_HOST));
		$labels = array_filter(explode('.', preg_replace('/[^a-z0-9.-]/', '', $host) ?? ''), static fn (string $l): bool => $l !== '');

		$reversed = implode('.', array_reverse($labels));

		return ($reversed !== '' ? $reversed : 'localhost') . '/mcp';
	}

	/**
	 * Tells whether a request path is the card: exactly {base}/.well-known/mcp/server-card.json.
	 *
	 * @param   string  $requestPath  The path of the request.
	 * @param   string  $basePath     The path Joomla is installed under ('' for the root).
	 *
	 * @return  boolean
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public static function isCardPath(string $requestPath, string $basePath): bool
	{
		return $requestPath === rtrim($basePath, '/') . self::PATH;
	}

	/**
	 * The HTTP answer: GET (and HEAD without body) serve the card, any other method gets 405.
	 *
	 * @param   string               $method  The request method.
	 * @param   array<string, mixed>  $card    The card.
	 *
	 * @return  HttpResponse
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public static function respond(string $method, array $card): HttpResponse
	{
		$method = strtoupper($method);

		if ($method !== 'GET' && $method !== 'HEAD') {
			return new HttpResponse(
				405,
				['Allow' => 'GET, HEAD', 'Content-Type' => 'application/json', 'Cache-Control' => 'no-store'],
				(string) json_encode(['error' => 'Method not allowed; use GET'])
			);
		}

		return new HttpResponse(
			200,
			['Content-Type' => 'application/json', 'Cache-Control' => 'public, max-age=3600'],
			$method === 'HEAD' ? '' : (string) json_encode($card, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)
		);
	}
}
