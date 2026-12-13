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

/**
 * Finds out what answers on the public URLs: this plugin, or something in front of it (a redirect, a
 * password, a firewall, Cloudflare, another extension). It asks the site for /mcp and the server card
 * the way an AI client would, and names the likely cause when the answer is not ours. No Joomla
 * dependency; the request itself is injected.
 *
 * @since  __DEPLOY_VERSION__
 */
final class ConnectionCheck
{
	public const OK = 'ok';

	public const WARNING = 'warning';

	public const ERROR = 'error';

	private const INITIALIZE = '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-11-25",'
		. '"capabilities":{},"clientInfo":{"name":"publicmcp-connection-check","version":"1.0"}}}';

	/** @var callable(string, string, array<string, string>, ?string): HttpResponse */
	private $request;

	/**
	 * @param   callable  $request  fn(string $method, string $url, array $headers, ?string $body): HttpResponse,
	 *                              with lower-case header names, without following redirects; throws when
	 *                              there is no answer.
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function __construct(callable $request)
	{
		$this->request = $request;
	}

	/**
	 * Runs the checks.
	 *
	 * @param   string  $root         Absolute site root, e.g. https://example.org/.
	 * @param   bool    $liveSite     Whether live_site is configured.
	 * @param   int     $collections  Number of configured collections.
	 *
	 * @return  list<array{status: string, key: string, args: list<string>}>  key: message key without prefix.
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function run(string $root, bool $liveSite, int $collections): array
	{
		$base    = rtrim($root, '/');
		$results = [];

		if (!str_starts_with(strtolower($root), 'https://')) {
			$results[] = self::result(self::WARNING, 'CHECK_NO_HTTPS');
		}

		if (!$liveSite) {
			$results[] = self::result(self::WARNING, 'CHECK_NO_LIVE_SITE');
		}

		if ($collections === 0) {
			$results[] = self::result(self::WARNING, 'CHECK_NO_COLLECTIONS');
		}

		$results[] = $this->endpoint($base . '/mcp');
		$results[] = $this->card($base . '/.well-known/mcp/server-card.json', $base . '/mcp');

		return $results;
	}

	/**
	 * Checks the endpoint with an initialize request.
	 *
	 * @param   string  $url  The endpoint.
	 *
	 * @return  array{status: string, key: string, args: list<string>}
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private function endpoint(string $url): array
	{
		try {
			$response = ($this->request)(
				'POST',
				$url,
				['Content-Type' => 'application/json', 'Accept' => 'application/json, text/event-stream'],
				self::INITIALIZE
			);
		} catch (\Throwable $e) {
			return self::result(self::ERROR, 'CHECK_UNREACHABLE', $url, self::clip($e->getMessage()));
		}

		$json = json_decode($response->body, true);

		if ($response->status === 200 && isset($json['result']['protocolVersion'], $json['result']['serverInfo'])) {
			return self::result(self::OK, 'CHECK_ENDPOINT_OK', $url);
		}

		// Our own refusals are JSON-RPC errors; they say more than the status alone.
		if (isset($json['error']['code']) && $response->status === 429) {
			return self::result(self::WARNING, 'CHECK_RATE_LIMITED', $url);
		}

		if (isset($json['error']['code']) && $response->status === 503) {
			return self::result(self::WARNING, 'CHECK_OFFLINE', $url);
		}

		return $this->diagnose($response, $url, self::ERROR) ?? self::result(self::ERROR, 'CHECK_NOT_MCP', $url, (string) $response->status);
	}

	/**
	 * Checks the server card.
	 *
	 * @param   string  $url       The card URL.
	 * @param   string  $endpoint  The endpoint it should point to.
	 *
	 * @return  array{status: string, key: string, args: list<string>}
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private function card(string $url, string $endpoint): array
	{
		try {
			$response = ($this->request)('GET', $url, ['Accept' => 'application/json'], null);
		} catch (\Throwable $e) {
			return self::result(self::WARNING, 'CHECK_UNREACHABLE', $url, self::clip($e->getMessage()));
		}

		$json   = json_decode($response->body, true);
		$listed = $json['remotes'][0]['url'] ?? null;

		if ($response->status === 200 && \is_string($listed)) {
			return $listed === $endpoint
				? self::result(self::OK, 'CHECK_CARD_OK', $url)
				: self::result(self::WARNING, 'CHECK_CARD_OTHER_URL', self::clip($listed), $endpoint);
		}

		// Clients work without the card, so this is never more than a warning.
		if ($response->status === 404) {
			return self::result(self::WARNING, 'CHECK_CARD_NOT_FOUND', $url);
		}

		return $this->diagnose($response, $url, self::WARNING) ?? self::result(self::WARNING, 'CHECK_CARD_INVALID', $url, (string) $response->status);
	}

	/**
	 * Names what answered instead of this plugin.
	 *
	 * @param   HttpResponse  $response  The answer (lower-case header names).
	 * @param   string        $url       The URL.
	 * @param   string        $status    Severity of the result.
	 *
	 * @return  array{status: string, key: string, args: list<string>}|null  Null when the cause is unknown.
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private function diagnose(HttpResponse $response, string $url, string $status): ?array
	{
		$code       = $response->status;
		$cloudflare = isset($response->headers['cf-mitigated'])
			|| str_contains(strtolower($response->headers['server'] ?? ''), 'cloudflare');

		return match (true) {
			$code >= 300 && $code < 400        => self::result($status, 'CHECK_REDIRECT', $url, self::clip($response->headers['location'] ?? '?')),
			$code === 401                      => self::result($status, 'CHECK_PASSWORD', $url),
			$code === 403 && $cloudflare       => self::result($status, 'CHECK_CLOUDFLARE', $url),
			\in_array($code, [403, 406], true) => self::result($status, 'CHECK_FORBIDDEN', $url, (string) $code),
			$code === 404                      => self::result($status, 'CHECK_NOT_FOUND', $url),
			$code >= 500                       => self::result($status, 'CHECK_SERVER_ERROR', $url, (string) $code),
			default                            => null,
		};
	}

	/**
	 * One result.
	 *
	 * @param   string  $status   OK, WARNING or ERROR.
	 * @param   string  $key      Message key.
	 * @param   string  ...$args  Message arguments.
	 *
	 * @return  array{status: string, key: string, args: list<string>}
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private static function result(string $status, string $key, string ...$args): array
	{
		return ['status' => $status, 'key' => $key, 'args' => array_values($args)];
	}

	/**
	 * Shortens text that came from outside.
	 *
	 * @param   string  $text  The text.
	 *
	 * @return  string
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private static function clip(string $text): string
	{
		return mb_strimwidth($text, 0, 200, '…', 'UTF-8');
	}
}
