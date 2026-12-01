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
 * Minimal JSON-RPC 2.0 helpers: parsing and response/error building.
 *
 * @since  __DEPLOY_VERSION__
 */
final class JsonRpc
{
	public const PARSE_ERROR      = -32700;
	public const INVALID_REQUEST  = -32600;
	public const METHOD_NOT_FOUND = -32601;
	public const INVALID_PARAMS   = -32602;
	public const INTERNAL_ERROR   = -32603;

	private const FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

	/**
	 * Decodes a request body.
	 *
	 * @param   string  $body  The raw body.
	 *
	 * @return  array{0: bool, 1: mixed}  [valid, decoded value]
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public static function parse(string $body): array
	{
		try {
			return [true, json_decode($body, false, 64, JSON_THROW_ON_ERROR)];
		} catch (\JsonException) {
			return [false, null];
		}
	}

	/**
	 * Builds a success response.
	 *
	 * @param   int|string|null  $id      The request id.
	 * @param   mixed            $result  The result; an empty array becomes {}.
	 *
	 * @return  array<string, mixed>
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public static function result(int|string|null $id, mixed $result): array
	{
		return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result === [] ? new \stdClass : $result];
	}

	/**
	 * Builds an error response.
	 *
	 * @param   int|string|null  $id       The request id, null when unknown.
	 * @param   int              $code     The JSON-RPC error code.
	 * @param   string           $message  A short, safe message.
	 * @param   mixed            $data     Optional error data; omitted when null.
	 *
	 * @return  array<string, mixed>
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public static function error(int|string|null $id, int $code, string $message, mixed $data = null): array
	{
		$error = ['code' => $code, 'message' => $message];

		if ($data !== null) {
			$error['data'] = $data;
		}

		return ['jsonrpc' => '2.0', 'id' => $id, 'error' => $error];
	}

	/**
	 * Encodes a response (or a list of responses).
	 *
	 * @param   array<mixed>  $payload  The payload.
	 *
	 * @return  string
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public static function encode(array $payload): string
	{
		return json_encode($payload, self::FLAGS) ?: json_encode(
			self::error(null, self::INTERNAL_ERROR, 'Internal error'),
			self::FLAGS
		);
	}
}
