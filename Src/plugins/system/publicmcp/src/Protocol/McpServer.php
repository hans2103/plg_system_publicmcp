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
 * @since  __DEPLOY_VERSION__
 */
final class McpServer
{
	public const SUPPORTED_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26'];

	/** @var  array<string, ToolInterface> */
	private array $tools = [];

	/**
	 * @param   string         $name          Server name.
	 * @param   string         $version       Server version.
	 * @param   string         $instructions  Instructions for the client.
	 * @param   ToolInterface  ...$tools      The tools.
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function __construct(
		private readonly string $name,
		private readonly string $version,
		private readonly string $instructions,
		ToolInterface ...$tools
	) {
		foreach ($tools as $tool) {
			$this->tools[$tool->name()] = $tool;
		}
	}

	/**
	 * Handles a request body (single request or batch).
	 *
	 * @param   string  $body  The raw JSON body.
	 *
	 * @return  string|null  The JSON response, or null when no response is needed.
	 *
	 * @since   __DEPLOY_VERSION__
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

			$responses = [];

			foreach ($decoded as $item) {
				$response = $this->handleOne($item);

				if ($response !== null) {
					$responses[] = $response;
				}
			}

			return $responses === [] ? null : JsonRpc::encode($responses);
		}

		$response = $this->handleOne($decoded);

		return $response === null ? null : JsonRpc::encode($response);
	}

	/**
	 * Handles one decoded message.
	 *
	 * @param   mixed  $message  The decoded message.
	 *
	 * @return  array<string, mixed>|null
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private function handleOne(mixed $message): ?array
	{
		if (!$message instanceof \stdClass || !isset($message->method) || !\is_string($message->method)) {
			return JsonRpc::error(null, JsonRpc::INVALID_REQUEST, 'Invalid request');
		}

		$hasId = property_exists($message, 'id');
		$id    = $hasId && (\is_int($message->id) || \is_string($message->id)) ? $message->id : null;

		// A notification (no id) never gets a response, not even an error.
		if (!$hasId) {
			return null;
		}

		$params = $message->params ?? new \stdClass;

		if (!$params instanceof \stdClass) {
			return JsonRpc::error($id, JsonRpc::INVALID_PARAMS, 'Invalid params');
		}

		try {
			return match ($message->method) {
				'initialize' => JsonRpc::result($id, $this->initialize($params)),
				'ping'       => JsonRpc::result($id, []),
				'tools/list' => JsonRpc::result($id, ['tools' => $this->listTools()]),
				'tools/call' => $this->callTool($id, $params),
				default      => JsonRpc::error($id, JsonRpc::METHOD_NOT_FOUND, 'Method not found'),
			};
		} catch (\Throwable) {
			// Never expose the exception text to the client.
			return JsonRpc::error($id, JsonRpc::INTERNAL_ERROR, 'Internal error');
		}
	}

	/**
	 * Builds the initialize result.
	 *
	 * @param   \stdClass  $params  The request params.
	 *
	 * @return  array<string, mixed>
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private function initialize(\stdClass $params): array
	{
		$requested = $params->protocolVersion ?? null;
		$version   = \is_string($requested) && \in_array($requested, self::SUPPORTED_VERSIONS, true)
			? $requested
			: self::SUPPORTED_VERSIONS[0];

		return [
			'protocolVersion' => $version,
			'capabilities'    => ['tools' => ['listChanged' => false]],
			'serverInfo'      => ['name' => $this->name, 'version' => $this->version],
			'instructions'    => $this->instructions,
		];
	}

	/**
	 * Describes all tools.
	 *
	 * @return  array<int, array<string, mixed>>
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private function listTools(): array
	{
		$list = [];

		foreach ($this->tools as $tool) {
			$list[] = [
				'name'        => $tool->name(),
				'description' => $tool->description(),
				'inputSchema' => $tool->inputSchema(),
			];
		}

		return $list;
	}

	/**
	 * Runs a tool call.
	 *
	 * @param   int|string|null  $id      The request id.
	 * @param   \stdClass        $params  The request params.
	 *
	 * @return  array<string, mixed>
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	private function callTool(int|string|null $id, \stdClass $params): array
	{
		$name = $params->name ?? null;

		if (!\is_string($name) || !isset($this->tools[$name])) {
			return JsonRpc::error($id, JsonRpc::INVALID_PARAMS, 'Unknown tool');
		}

		$arguments = $params->arguments ?? new \stdClass;

		if (!$arguments instanceof \stdClass) {
			return JsonRpc::error($id, JsonRpc::INVALID_PARAMS, 'Invalid arguments');
		}

		try {
			$result = $this->tools[$name]->call(json_decode(json_encode($arguments), true) ?: []);
		} catch (ToolException $e) {
			return JsonRpc::result($id, [
				'content' => [['type' => 'text', 'text' => $e->getMessage()]],
				'isError' => true,
			]);
		}

		return JsonRpc::result($id, [
			'content'           => [['type' => 'text', 'text' => $result->text]],
			'structuredContent' => $result->structured === [] ? new \stdClass : $result->structured,
		]);
	}
}
