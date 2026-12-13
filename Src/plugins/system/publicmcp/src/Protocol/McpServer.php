<?php

/**
 * @package     Public MCP
 * @subpackage  plg_system_publicmcp
 *
 * @copyright   (C) 2026 Hans Kuijpers <https://hkweb.nl>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace HKweb\Plugin\System\PublicMcp\Protocol;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Handles MCP requests (JSON-RPC 2.0) for a fixed set of read-only tools. No Joomla dependency.
 *
 * @since  26.49.1
 */
final class McpServer
{
	/** Every protocol version this server speaks, newest first. */
	public const SUPPORTED_VERSIONS = ['2026-07-28', '2025-11-25', '2025-06-18', '2025-03-26'];

	/** Most messages one batch may hold (batches exist only in protocol 2025-03-26). */
	public const MAX_BATCH = 10;

	/** Versions of the stateless era (per-request _meta, no initialize). */
	public const MODERN_VERSIONS = ['2026-07-28'];

	private const VERSION_KEY = 'io.modelcontextprotocol/protocolVersion';

	private const SERVER_INFO_KEY = 'io.modelcontextprotocol/serverInfo';

	/** @var  array<string, ToolInterface> */
	private array $tools = [];

	/**
	 * @param   string         $name          Server name.
	 * @param   string         $version       Server version.
	 * @param   string         $instructions  Instructions for the client.
	 * @param   ToolInterface  ...$tools      The tools.
	 *
	 * @throws  \InvalidArgumentException  When two tools share a name.
	 *
	 * @since   26.49.1
	 */
	public function __construct(
		private readonly string $name,
		private readonly string $version,
		private readonly string $instructions,
		ToolInterface ...$tools
	) {
		foreach ($tools as $tool) {
			if (isset($this->tools[$tool->name()])) {
				throw new \InvalidArgumentException('Duplicate tool name: ' . $tool->name());
			}

			$this->tools[$tool->name()] = $tool;
		}
	}

	/**
	 * Handles a request body (single request or batch). A batch of more than MAX_BATCH messages is
	 * refused as a whole with -32600.
	 *
	 * @param   string  $body  The raw JSON body.
	 *
	 * @return  string|null  The JSON response, or null when no response is needed.
	 *
	 * @since   26.49.1
	 */
	public function handle(string $body): ?string
	{
		[$valid, $decoded] = JsonRpc::parse($body);

		if (!$valid) {
			return JsonRpc::encode(JsonRpc::error(null, JsonRpc::PARSE_ERROR, 'Parse error'));
		}

		if (\is_array($decoded)) {
			if ($decoded === []) {
				return JsonRpc::encode(JsonRpc::error(null, JsonRpc::INVALID_REQUEST, 'Invalid request'));
			}

			// One HTTP request must not fan out into hundreds of tool calls.
			if (\count($decoded) > self::MAX_BATCH) {
				return JsonRpc::encode(
					JsonRpc::error(null, JsonRpc::INVALID_REQUEST, 'Batch too large; at most ' . self::MAX_BATCH . ' messages per request')
				);
			}

			$responses = [];

			foreach ($decoded as $item) {
				// Batches exist only in the legacy era.
				$response = $item instanceof \stdClass && $this->eraOf($item) === 'modern'
					? JsonRpc::error($this->idOf($item), JsonRpc::INVALID_REQUEST, 'Batch requests are not supported in protocol 2026-07-28')
					: $this->dispatch($item);

				if ($response !== null) {
					$responses[] = $response;
				}
			}

			return $responses === [] ? null : JsonRpc::encode($responses);
		}

		$response = $this->dispatch($decoded);

		return $response === null ? null : JsonRpc::encode($response);
	}

	/**
	 * Counts the tool calls in a decoded batch (what the rate limiter charges for beyond the request itself).
	 *
	 * @param   array<mixed>  $batch  The decoded JSON array.
	 *
	 * @return  integer
	 *
	 * @since   26.49.1
	 */
	public static function toolCallsIn(array $batch): int
	{
		$count = 0;

		foreach ($batch as $item) {
			if ($item instanceof \stdClass && ($item->method ?? null) === 'tools/call' && property_exists($item, 'id')) {
				$count++;
			}
		}

		return $count;
	}

	/**
	 * Handles one decoded message (the transport has already validated headers where needed).
	 *
	 * @param   \stdClass  $message  The decoded message (as JsonRpc::parse yields it).
	 *
	 * @return  array<string, mixed>|null  The response, or null for a notification.
	 *
	 * @since   26.49.1
	 */
	public function handleMessage(\stdClass $message): ?array
	{
		return $this->dispatch($message);
	}

	/**
	 * Tells which protocol era a message belongs to: modern when params._meta carries a protocol version.
	 *
	 * @param   \stdClass  $message  The decoded message (as JsonRpc::parse yields it).
	 *
	 * @return  string  'modern' or 'legacy'.
	 *
	 * @since   26.49.1
	 */
	public function eraOf(\stdClass $message): string
	{
		$params  = $message->params ?? null;
		$meta    = $params instanceof \stdClass ? ($params->_meta ?? null) : null;

		return $meta instanceof \stdClass && property_exists($meta, self::VERSION_KEY) ? 'modern' : 'legacy';
	}

	/**
	 * Returns the protocol version a modern message asks for.
	 *
	 * @param   \stdClass  $message  The decoded message (as JsonRpc::parse yields it).
	 *
	 * @return  string|null  The version, or null for a legacy message or a non-string version.
	 *
	 * @since   26.49.1
	 */
	public function modernVersionOf(\stdClass $message): ?string
	{

		if ($this->eraOf($message) !== 'modern') {
			return null;
		}

		$version = $message->params->_meta->{self::VERSION_KEY};

		return \is_string($version) ? $version : null;
	}

	/**
	 * Returns the request id when it is valid, otherwise null.
	 *
	 * @param   \stdClass  $message  The message.
	 *
	 * @return  int|string|null
	 *
	 * @since   26.49.1
	 */
	private function idOf(\stdClass $message): int|string|null
	{
		return isset($message->id) && (\is_int($message->id) || \is_string($message->id)) ? $message->id : null;
	}

	/**
	 * Validates one message and routes it to the era that serves it.
	 *
	 * @param   mixed  $message  The decoded message.
	 *
	 * @return  array<string, mixed>|null
	 *
	 * @since   26.49.1
	 */
	private function dispatch(mixed $message): ?array
	{
		if (!$message instanceof \stdClass || !isset($message->method) || !\is_string($message->method)) {
			return JsonRpc::error(null, JsonRpc::INVALID_REQUEST, 'Invalid request');
		}

		// A notification (no id) never gets a response, not even an error.
		if (!property_exists($message, 'id')) {
			return null;
		}

		// An id that is present must be an integer or a string.
		if (!\is_int($message->id) && !\is_string($message->id)) {
			return JsonRpc::error(null, JsonRpc::INVALID_REQUEST, 'Invalid request');
		}

		$id     = $message->id;
		$params = $message->params ?? new \stdClass;

		if (!$params instanceof \stdClass) {
			return JsonRpc::error($id, JsonRpc::INVALID_PARAMS, 'Invalid params');
		}

		try {
			return $this->eraOf($message) === 'modern'
				? $this->handleModern($id, $message->method, $params)
				: $this->handleLegacy($id, $message->method, $params);
		} catch (\Throwable) {
			// Never expose the exception text to the client.
			return JsonRpc::error($id, JsonRpc::INTERNAL_ERROR, 'Internal error');
		}
	}

	/**
	 * Serves a legacy-era request (initialize handshake).
	 *
	 * @param   int|string  $id      The request id.
	 * @param   string      $method  The method.
	 * @param   \stdClass   $params  The params.
	 *
	 * @return  array<string, mixed>
	 *
	 * @since   26.49.1
	 */
	private function handleLegacy(int|string $id, string $method, \stdClass $params): array
	{
		return match ($method) {
			'initialize' => JsonRpc::result($id, $this->initialize($params)),
			'ping'       => JsonRpc::result($id, []),
			'tools/list' => JsonRpc::result($id, ['tools' => $this->listTools()]),
			'tools/call' => $this->callTool($id, $params, false),
			default      => JsonRpc::error($id, JsonRpc::METHOD_NOT_FOUND, 'Method not found'),
		};
	}

	/**
	 * Serves a request of the stateless 2026-07-28 era.
	 *
	 * @param   int|string  $id      The request id.
	 * @param   string      $method  The method.
	 * @param   \stdClass   $params  The params.
	 *
	 * @return  array<string, mixed>
	 *
	 * @since   26.49.1
	 */
	private function handleModern(int|string $id, string $method, \stdClass $params): array
	{
		$version = $params->_meta->{self::VERSION_KEY};

		if (!\is_string($version) || !\in_array($version, self::MODERN_VERSIONS, true)) {
			return JsonRpc::error(
				$id,
				McpError::UNSUPPORTED_VERSION,
				'Unsupported protocol version',
				['supported' => self::MODERN_VERSIONS, 'requested' => \is_string($version) ? $version : null]
			);
		}

		return match ($method) {
			'server/discover' => JsonRpc::result($id, [
				'resultType'        => 'complete',
				'supportedVersions' => self::SUPPORTED_VERSIONS,
				'capabilities'      => ['tools' => new \stdClass],
				'_meta'             => $this->serverMeta(),
				'instructions'      => $this->instructions,
				'ttlMs'             => 3600000,
				'cacheScope'        => 'public',
			]),
			'tools/list' => JsonRpc::result($id, [
				'resultType' => 'complete',
				'_meta'      => $this->serverMeta(),
				'tools'      => $this->listTools(),
				'ttlMs'      => 300000,
				'cacheScope' => 'public',
			]),
			'tools/call' => $this->callTool($id, $params, true),
			'initialize' => JsonRpc::error(
				$id,
				JsonRpc::METHOD_NOT_FOUND,
				'initialize does not exist in protocol 2026-07-28; send _meta with each request or use server/discover'
			),
			default      => JsonRpc::error($id, JsonRpc::METHOD_NOT_FOUND, 'Method not found'),
		};
	}

	/**
	 * Builds the initialize result (legacy era; negotiates only legacy versions).
	 *
	 * @param   \stdClass  $params  The request params.
	 *
	 * @return  array<string, mixed>
	 *
	 * @since   26.49.1
	 */
	private function initialize(\stdClass $params): array
	{
		$legacy    = array_values(array_diff(self::SUPPORTED_VERSIONS, self::MODERN_VERSIONS));
		$requested = $params->protocolVersion ?? null;
		$version   = \is_string($requested) && \in_array($requested, $legacy, true) ? $requested : $legacy[0];

		return [
			'protocolVersion' => $version,
			'capabilities'    => ['tools' => ['listChanged' => false]],
			'serverInfo'      => ['name' => $this->name, 'version' => $this->version],
			'instructions'    => $this->instructions,
		];
	}

	/**
	 * The _meta of a 2026-07-28 result: every result identifies the server.
	 *
	 * @return  array<string, array<string, string>>
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private function serverMeta(): array
	{
		return [self::SERVER_INFO_KEY => ['name' => $this->name, 'version' => $this->version]];
	}

	/**
	 * Describes all tools, the same in both eras: annotations exist since 2025-03-26, title and
	 * outputSchema since 2025-06-18, and a client ignores the keys it does not know.
	 *
	 * @return  array<int, array<string, mixed>>
	 *
	 * @since   26.49.1
	 */
	private function listTools(): array
	{
		$list = [];

		foreach ($this->tools as $tool) {
			$definition = [
				'name'        => $tool->name(),
				'title'       => $tool->title(),
				'description' => $tool->description(),
				'inputSchema' => $tool->inputSchema(),
			];

			$outputSchema = $tool->outputSchema();

			if ($outputSchema !== null) {
				$definition['outputSchema'] = $outputSchema;
			}

			// Every tool here only reads this site; without the hints clients assume it may write.
			$definition['annotations'] = [
				'title'           => $tool->title(),
				'readOnlyHint'    => true,
				'destructiveHint' => false,
				'idempotentHint'  => true,
				'openWorldHint'   => false,
			];

			$list[] = $definition;
		}

		return $list;
	}

	/**
	 * Runs a tool call.
	 *
	 * @param   int|string  $id      The request id.
	 * @param   \stdClass   $params  The request params.
	 * @param   bool        $modern  Whether to answer in the 2026-07-28 shape.
	 *
	 * @return  array<string, mixed>
	 *
	 * @since   26.49.1
	 */
	private function callTool(int|string $id, \stdClass $params, bool $modern): array
	{
		$name = $params->name ?? null;

		if (!\is_string($name) || !isset($this->tools[$name])) {
			return JsonRpc::error($id, JsonRpc::INVALID_PARAMS, 'Unknown tool');
		}

		$arguments = $params->arguments ?? new \stdClass;

		if (!$arguments instanceof \stdClass) {
			return JsonRpc::error($id, JsonRpc::INVALID_PARAMS, 'Invalid arguments');
		}

		$extra = $modern ? ['resultType' => 'complete', '_meta' => $this->serverMeta()] : [];

		try {
			$result = $this->tools[$name]->call(json_decode(json_encode($arguments), true) ?: []);
		} catch (ToolException $e) {
			return JsonRpc::result($id, $extra + [
				'content' => [['type' => 'text', 'text' => $e->getMessage()]],
				'isError' => true,
			]);
		}

		return JsonRpc::result($id, $extra + [
			'content'           => [['type' => 'text', 'text' => $result->text]],
			'structuredContent' => $result->structured === [] ? new \stdClass : $result->structured,
		] + ($modern ? ['isError' => false] : []));
	}
}
