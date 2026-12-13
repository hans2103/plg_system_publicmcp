<?php

/**
 * @package     Public MCP
 * @subpackage  plg_system_publicmcp
 *
 * @copyright   (C) 2026 Hans Kuijpers <https://hkweb.nl>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace HKweb\Plugin\System\PublicMcp\Tools;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use HKweb\Plugin\System\PublicMcp\Cache\ResponseCache;
use HKweb\Plugin\System\PublicMcp\Protocol\ToolInterface;
use HKweb\Plugin\System\PublicMcp\Protocol\ToolResult;

/**
 * Caches the result of a tool (not the HTTP response) under ResponseCache::key(): name, resolved
 * arguments, site root and language. The result is the same in both protocol eras, so the era is not
 * part of the key. Errors (a ToolException) are never cached.
 *
 * @since  26.49.1
 */
final class CachedTool implements ToolInterface
{
	private const FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

	/** @var  callable(string, array<string, mixed>): array<string, mixed>|null */
	private $resolve;

	/**
	 * @param   ToolInterface  $inner     The tool.
	 * @param   ResponseCache  $cache     The cache.
	 * @param   string         $siteRoot  Uri::root() of the request (part of the key).
	 * @param   string         $language  Active language tag (part of the key).
	 * @param   callable|null  $resolve   fn(string $name, array $arguments): array, the arguments as the key
	 *                                    should see them (e.g. a defaulted date filled in); null keeps them.
	 *
	 * @since   26.49.1
	 */
	public function __construct(
		private readonly ToolInterface $inner,
		private readonly ResponseCache $cache,
		private readonly string $siteRoot,
		private readonly string $language,
		?callable $resolve = null
	) {
		$this->resolve = $resolve;
	}

	/**
	 * @inheritDoc
	 *
	 * @since   26.49.1
	 */
	public function name(): string
	{
		return $this->inner->name();
	}

	/**
	 * @inheritDoc
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function title(): string
	{
		return $this->inner->title();
	}

	/**
	 * @inheritDoc
	 *
	 * @since   26.49.1
	 */
	public function description(): string
	{
		return $this->inner->description();
	}

	/**
	 * @inheritDoc
	 *
	 * @since   26.49.1
	 */
	public function inputSchema(): array
	{
		return $this->inner->inputSchema();
	}

	/**
	 * @inheritDoc
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function outputSchema(): ?array
	{
		return $this->inner->outputSchema();
	}

	/**
	 * @inheritDoc
	 *
	 * @since   26.49.1
	 */
	public function call(array $arguments): ToolResult
	{
		$json = $this->cache->remember(
			ResponseCache::key($this->inner->name(), $this->keyArguments($arguments), $this->siteRoot, $this->language),
			fn (): string => self::encode($this->inner->call($arguments))
		);

		return self::decode($json) ?? $this->inner->call($arguments);
	}

	/**
	 * The arguments the key is built from.
	 *
	 * @param   array<string, mixed>  $arguments  The call arguments.
	 *
	 * @return  array<string, mixed>
	 *
	 * @since   26.49.1
	 */
	private function keyArguments(array $arguments): array
	{
		return $this->resolve === null ? $arguments : (array) ($this->resolve)($this->inner->name(), $arguments);
	}

	/**
	 * Serialises a result; empty objects stay objects.
	 *
	 * @param   ToolResult  $result  The result.
	 *
	 * @return  string
	 *
	 * @since   26.49.1
	 */
	public static function encode(ToolResult $result): string
	{
		return (string) json_encode(
			['text' => $result->text, 'structured' => $result->structured === [] ? new \stdClass() : $result->structured],
			self::FLAGS
		);
	}

	/**
	 * Restores a serialised result; nested JSON objects come back as stdClass, so `{}` stays `{}`.
	 *
	 * @param   string  $json  From encode().
	 *
	 * @return  ToolResult|null  Null when the string is not a serialised result.
	 *
	 * @since   26.49.1
	 */
	public static function decode(string $json): ?ToolResult
	{
		$data = json_decode($json, false);

		if (!$data instanceof \stdClass || !\is_string($data->text ?? null) || !($data->structured ?? null) instanceof \stdClass) {
			return null;
		}

		return new ToolResult($data->text, get_object_vars($data->structured));
	}
}
