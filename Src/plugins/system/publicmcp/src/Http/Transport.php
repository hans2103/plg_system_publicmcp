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

use HKweb\Plugin\System\PublicMcp\Protocol\JsonRpc;
use HKweb\Plugin\System\PublicMcp\Protocol\McpError;
use HKweb\Plugin\System\PublicMcp\Protocol\McpServer;

/**
 * Streamable HTTP transport for the MCP server: POST only, stateless, JSON responses. No Joomla dependency.
 *
 * @since  __DEPLOY_VERSION__
 */
final class Transport
{
	/** Largest accepted request body in bytes (64 KiB). */
	public const MAX_BODY = 65536;

	/** Request headers a browser client may send (CORS preflight answer). */
	public const CORS_ALLOW_HEADERS = 'Content-Type, Accept, MCP-Protocol-Version, Mcp-Method, Mcp-Name, Mcp-Session-Id, Last-Event-ID';

	/** Seconds a browser may cache a preflight answer. */
	public const CORS_MAX_AGE = '7200';

	/** @var  callable(int): bool|null */
	private $charge;

	/**
	 * @param   McpServer      $server          The protocol server.
	 * @param   array<string>  $allowedOrigins  Extra allowed Origin values besides the site origin.
	 * @param   string         $siteOrigin      The origin of this site (scheme://host[:port]).
	 * @param   callable|null  $charge          fn(int $units): bool, charges extra work (the tool calls of a
	 *                                          batch beyond the first) against the rate limit; false = over it.
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function __construct(
		private readonly McpServer $server,
		private readonly array $allowedOrigins,
		private readonly string $siteOrigin,
		?callable $charge = null
	) {
		$this->charge = $charge;
	}

	/**
	 * Handles one HTTP request.
	 *
	 * @param   string                $method   The HTTP method.
	 * @param   array<string,string>  $headers  The request headers, names in lower case.
	 * @param   string                $body     The raw request body.
	 *
	 * @return  HttpResponse
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function handle(string $method, array $headers, string $body): HttpResponse
	{
		$origin = $headers['origin'] ?? null;

		if ($origin !== null && !$this->originAllowed($origin)) {
			return $this->json(403, JsonRpc::error(null, JsonRpc::INVALID_REQUEST, 'Origin not allowed'));
		}

		return $this->route(strtoupper($method), $headers, $body)
			->withHeaders(self::corsHeaders($origin, $this->allowedOrigins, $this->siteOrigin));
	}

	/**
	 * CORS headers for an answer to an allowed Origin (the origin echoed, Vary: Origin); none when the
	 * request has no Origin or a foreign one.
	 *
	 * @param   string|null    $origin          The Origin request header.
	 * @param   array<string>  $allowedOrigins  Extra allowed origins.
	 * @param   string         $siteOrigin      The origin of this site.
	 *
	 * @return  array<string, string>
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public static function corsHeaders(?string $origin, array $allowedOrigins, string $siteOrigin): array
	{
		if ($origin === null || ($origin !== $siteOrigin && !\in_array($origin, $allowedOrigins, true))) {
			return [];
		}

		return [
			'Access-Control-Allow-Origin'   => $origin,
			'Access-Control-Expose-Headers' => 'Retry-After',
			'Vary'                          => 'Origin',
		];
	}

	/**
	 * Answers a request whose Origin (if any) is allowed.
	 *
	 * @param   string                $method   The HTTP method, upper case.
	 * @param   array<string,string>  $headers  The request headers.
	 * @param   string                $body     The raw request body.
	 *
	 * @return  HttpResponse
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private function route(string $method, array $headers, string $body): HttpResponse
	{
		if ($method === 'OPTIONS') {
			$preflight = isset($headers['origin']) ? [
				'Access-Control-Allow-Methods' => 'POST, OPTIONS',
				'Access-Control-Allow-Headers' => self::CORS_ALLOW_HEADERS,
				'Access-Control-Max-Age'       => self::CORS_MAX_AGE,
			] : [];

			return new HttpResponse(204, ['Allow' => 'POST, OPTIONS', 'Cache-Control' => 'no-store'] + $preflight, '');
		}

		if ($method !== 'POST') {
			return new HttpResponse(
				405,
				['Allow' => 'POST', 'Content-Type' => 'application/json', 'Cache-Control' => 'no-store'],
				JsonRpc::encode(JsonRpc::error(null, JsonRpc::INVALID_REQUEST, 'Method not allowed; use POST'))
			);
		}

		if (\strlen($body) > self::MAX_BODY) {
			return $this->json(413, JsonRpc::error(null, JsonRpc::INVALID_REQUEST, 'Request body too large'));
		}

		[$valid, $decoded] = JsonRpc::parse($body);

		// Each tool call of a batch beyond the first costs one more unit of the rate limit.
		if ($valid && \is_array($decoded) && \count($decoded) <= McpServer::MAX_BATCH && $this->charge !== null) {
			$extra = McpServer::toolCallsIn($decoded) - 1;

			if ($extra > 0 && !($this->charge)($extra)) {
				return HttpResponse::error(429, -32000, 'Rate limit exceeded; retry in 60 seconds', ['Retry-After' => '60']);
			}
		}

		// Broken JSON, batches and anything that is not one object go through the server (legacy semantics).
		if (!$valid || !$decoded instanceof \stdClass) {
			return $this->fromBody($this->server->handle($body));
		}

		if ($this->server->eraOf($decoded) !== 'modern') {
			return $this->fromBody($this->server->handle($body));
		}

		$failure = $this->validateModern($decoded, $headers);

		if ($failure !== null) {
			return $this->json(400, $failure);
		}

		$response = $this->server->handleMessage($decoded);

		if ($response === null) {
			return new HttpResponse(202, ['Cache-Control' => 'no-store'], '');
		}

		$code = $response['error']['code'] ?? null;
		$status = match ($code) {
			JsonRpc::METHOD_NOT_FOUND => 404,
			JsonRpc::INVALID_REQUEST  => 400,
			default                   => 200,
		};

		return $this->json($status, $response);
	}

	/**
	 * Checks the version and the three routing headers of a modern request.
	 *
	 * @param   \stdClass             $message  The decoded request.
	 * @param   array<string,string>  $headers  The request headers.
	 *
	 * @return  array<string, mixed>|null  The JSON-RPC error to answer with, or null when all is well.
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private function validateModern(\stdClass $message, array $headers): ?array
	{
		$id      = isset($message->id) && (\is_int($message->id) || \is_string($message->id)) ? $message->id : null;
		$version = $this->server->modernVersionOf($message);

		if ($version === null || !\in_array($version, McpServer::MODERN_VERSIONS, true)) {
			return JsonRpc::error(
				$id,
				McpError::UNSUPPORTED_VERSION,
				'Unsupported protocol version',
				['supported' => McpServer::MODERN_VERSIONS, 'requested' => $version]
			);
		}

		$mismatch = static fn (string $what): array => JsonRpc::error($id, McpError::HEADER_MISMATCH, 'Header mismatch: ' . $what);

		if (!$this->isPlain($headers['mcp-protocol-version'] ?? null) || $headers['mcp-protocol-version'] !== $version) {
			return $mismatch('MCP-Protocol-Version must equal the protocol version in _meta');
		}

		$method = $message->method ?? null;

		// A body without a method is answered by the server as an invalid request.
		if (!\is_string($method)) {
			return null;
		}

		if (!$this->isPlain($headers['mcp-method'] ?? null) || $headers['mcp-method'] !== $method) {
			return $mismatch('Mcp-Method must equal the method in the body');
		}

		if ($method === 'tools/call') {
			$name   = $message->params->name ?? null;
			$header = $headers['mcp-name'] ?? null;

			if (!$this->isPlain($header) || !\is_string($name) || $this->decodeName($header) !== $name) {
				return $mismatch('Mcp-Name must equal params.name');
			}
		}

		return null;
	}

	/**
	 * Tells whether a header value is present and holds only printable ASCII.
	 *
	 * @param   mixed  $value  The header value.
	 *
	 * @return  boolean
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private function isPlain(mixed $value): bool
	{
		return \is_string($value) && $value !== '' && preg_match('/^[\x20-\x7E]+$/', $value) === 1;
	}

	/**
	 * Decodes an Mcp-Name value that may be written as =?base64?...?=.
	 *
	 * @param   string  $value  The header value.
	 *
	 * @return  string|null  The name, or null when the base64 is broken.
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private function decodeName(string $value): ?string
	{
		if (preg_match('/^=\?base64\?(.*)\?=$/', $value, $matches) !== 1) {
			return $value;
		}

		$decoded = base64_decode($matches[1], true);

		return $decoded === false ? null : $decoded;
	}

	/**
	 * Tells whether an Origin header value may pass.
	 *
	 * @param   string  $origin  The Origin header value.
	 *
	 * @return  boolean
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private function originAllowed(string $origin): bool
	{
		return $origin === $this->siteOrigin || \in_array($origin, $this->allowedOrigins, true);
	}

	/**
	 * Wraps a server answer (JSON string or null for notifications).
	 *
	 * @param   string|null  $body  The server answer.
	 *
	 * @return  HttpResponse
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private function fromBody(?string $body): HttpResponse
	{
		if ($body === null) {
			return new HttpResponse(202, ['Cache-Control' => 'no-store'], '');
		}

		return new HttpResponse(200, ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store'], $body);
	}

	/**
	 * Builds a JSON response.
	 *
	 * @param   int                   $status   The HTTP status.
	 * @param   array<string, mixed>  $payload  The JSON-RPC response.
	 *
	 * @return  HttpResponse
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private function json(int $status, array $payload): HttpResponse
	{
		return new HttpResponse(
			$status,
			['Content-Type' => 'application/json', 'Cache-Control' => 'no-store'],
			JsonRpc::encode($payload)
		);
	}
}
