<?php

/**
 * @package     Public MCP
 * @subpackage  plg_system_publicmcp
 *
 * @copyright   (C) 2026 Hans Kuijpers <https://hkweb.nl>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace HKweb\Plugin\System\PublicMcp\Extension;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use HKweb\Plugin\System\PublicMcp\Config\Collection;
use HKweb\Plugin\System\PublicMcp\Config\CollectionConfig;
use HKweb\Plugin\System\PublicMcp\Http\Endpoint;
use HKweb\Plugin\System\PublicMcp\Http\HttpResponse;
use HKweb\Plugin\System\PublicMcp\Http\RateLimiter;
use HKweb\Plugin\System\PublicMcp\Http\Transport;
use HKweb\Plugin\System\PublicMcp\Protocol\McpServer;
use Joomla\CMS\Cache\CacheControllerFactoryInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Uri\Uri;
use Joomla\Event\SubscriberInterface;

/**
 * Public MCP: a public, read-only MCP endpoint for Joomla content.
 *
 * @since  26.49.0
 */
final class PublicMcp extends CMSPlugin implements SubscriberInterface
{
	/** Cache group that holds the rate limit counters. */
	private const RATE_GROUP = 'plg_system_publicmcp_rate';

	/**
	 * Returns the events this plugin listens to.
	 *
	 * @return  array<string, string>
	 *
	 * @since   26.49.0
	 */
	public static function getSubscribedEvents(): array
	{
		return [
			'onAfterInitialise' => 'onAfterInitialise',
		];
	}

	/**
	 * Tells whether a request path is the MCP endpoint: exactly {base}/mcp, with or without a trailing slash.
	 *
	 * @param   string  $requestPath  The path of the request.
	 * @param   string  $basePath     The path Joomla is installed under ('' for the root).
	 *
	 * @return  boolean
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public static function isMcpPath(string $requestPath, string $basePath): bool
	{
		$base = rtrim($basePath, '/');
		$path = rtrim($requestPath, '/');

		return $path === $base . '/mcp' || $path === $base . '/index.php/mcp';
	}

	/**
	 * Entry point of the MCP endpoint: answers requests for /mcp and ends the request.
	 *
	 * @return  void
	 *
	 * @since   26.49.0
	 */
	public function onAfterInitialise(): void
	{
		$app = $this->getApplication();

		if (!$app->isClient('site') || !self::isMcpPath(Uri::getInstance()->getPath(), Uri::base(true))) {
			return;
		}

		$endpoint = new Endpoint(
			fn (): bool => $this->rateLimiter()->allow($this->clientIp(), time()),
			fn (): HttpResponse => $this->serve()
		);

		$this->send($app, $endpoint->run());
	}

	/**
	 * Returns the configured collections, keyed by name; an invalid configuration yields none (never throws).
	 *
	 * @return  array<string, Collection>
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function collections(): array
	{
		// The Registry may hold the subform as stdClass; normalise to arrays.
		$param = json_decode((string) json_encode($this->params->get('collections', [])), true);

		try {
			return CollectionConfig::fromParams(\is_array($param) ? $param : []);
		} catch (\InvalidArgumentException) {
			return [];
		}
	}

	/**
	 * Builds the server and transport and handles the current request.
	 *
	 * @return  HttpResponse
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private function serve(): HttpResponse
	{
		// Until the tools arrive (task 8) the list is empty.
		$server = new McpServer(
			trim((string) $this->params->get('server_name', '')) ?: 'Public MCP',
			$this->pluginVersion(),
			trim((string) $this->params->get('server_description', ''))
		);

		$allowed = preg_split('/\R/', (string) $this->params->get('allowed_origins', '')) ?: [];
		$allowed = array_values(array_filter(array_map(static fn (string $o): string => rtrim(trim($o), '/'), $allowed)));

		$transport = new Transport($server, $allowed, $this->siteOrigin());

		return $transport->handle(
			(string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
			$this->requestHeaders(),
			(string) file_get_contents('php://input', false, null, 0, Transport::MAX_BODY + 1)
		);
	}

	/**
	 * Returns the origin (scheme://host[:port]) of the configured site root, not of the request Host header.
	 *
	 * @return  string
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private function siteOrigin(): string
	{
		$root = new Uri(Uri::root());

		return $root->toString(['scheme', 'host', 'port']);
	}

	/**
	 * Reads the plugin version from its manifest.
	 *
	 * @return  string
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private function pluginVersion(): string
	{
		$xml = @simplexml_load_file(\dirname(__DIR__, 2) . '/publicmcp.xml');

		return $xml !== false && (string) $xml->version !== '' ? (string) $xml->version : '0.0.0';
	}

	/**
	 * Sends a response and ends the request.
	 *
	 * @param   \Joomla\CMS\Application\CMSApplicationInterface  $app       The application.
	 * @param   HttpResponse                                        $response  The response.
	 *
	 * @return  never
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private function send($app, HttpResponse $response): never
	{
		// Joomla starts a session before this event; an anonymous, stateless endpoint must not set its cookie.
		header_remove('Set-Cookie');
		http_response_code($response->status);

		foreach ($response->headers as $name => $value) {
			header($name . ': ' . $value, true);
		}

		echo $response->body;

		$app->close();

		exit;
	}

	/**
	 * Collects the request headers with lower-case names.
	 *
	 * @return  array<string, string>
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private function requestHeaders(): array
	{
		$headers = [];

		foreach ($_SERVER as $key => $value) {
			if (\is_string($value) && str_starts_with($key, 'HTTP_')) {
				$headers[strtolower(str_replace('_', '-', substr($key, 5)))] = $value;
			}
		}

		return $headers;
	}

	/**
	 * Returns the client IP: from the configured header when that holds a valid address, otherwise REMOTE_ADDR.
	 *
	 * @return  string
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private function clientIp(): string
	{
		$header = trim((string) $this->params->get('client_ip_header', ''));

		if ($header !== '') {
			$value = trim((string) ($_SERVER['HTTP_' . strtoupper(str_replace('-', '_', $header))] ?? ''));

			if (filter_var($value, FILTER_VALIDATE_IP) !== false) {
				return $value;
			}
		}

		return (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
	}

	/**
	 * Builds the rate limiter on Joomla's cache; it works also when global caching is off.
	 *
	 * @return  RateLimiter
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private function rateLimiter(): RateLimiter
	{
		$cache = Factory::getContainer()->get(CacheControllerFactoryInterface::class)->createCacheController('output', [
			'defaultgroup' => self::RATE_GROUP,
			'caching'      => true,
			'lifetime'     => 2,
		]);

		return new RateLimiter(
			static function (string $key) use ($cache): ?array {
				$value = $cache->get($key);

				return \is_string($value) && \is_array($decoded = json_decode($value, true)) ? $decoded : null;
			},
			static function (string $key, array $value) use ($cache): void {
				$cache->store((string) json_encode($value), $key);
			},
			(int) $this->params->get('rate_limit_per_minute', 60)
		);
	}
}
