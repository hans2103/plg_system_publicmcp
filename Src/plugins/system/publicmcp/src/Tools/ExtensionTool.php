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

use HKweb\Plugin\System\PublicMcp\Protocol\ToolException;
use HKweb\Plugin\System\PublicMcp\Protocol\ToolInterface;
use HKweb\Plugin\System\PublicMcp\Protocol\ToolResult;

/**
 * A tool of another extension, contained: its definition is read and checked once, up front, so it
 * cannot break tools/list later, and a failure while it runs is logged and becomes a generic
 * message, so no exception text leaks.
 *
 * @since  __DEPLOY_VERSION__
 */
final class ExtensionTool implements ToolInterface
{
	/** Names every MCP client accepts. */
	private const NAME_PATTERN = '/^[a-zA-Z0-9_-]{1,64}$/D';

	private readonly string $name;

	private readonly string $title;

	private readonly string $description;

	/** @var array<string, mixed> */
	private readonly array $inputSchema;

	/** @var array<string, mixed>|null */
	private readonly ?array $outputSchema;

	/** @var callable(\Throwable): void */
	private $onError;

	/**
	 * @param   ToolInterface  $inner         The tool of the extension.
	 * @param   callable       $onError       fn(\Throwable): void, logs a failure.
	 * @param   string         $errorMessage  What the client sees when the tool fails.
	 *
	 * @throws  \InvalidArgumentException  When the definition is not usable.
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function __construct(private readonly ToolInterface $inner, callable $onError, private readonly string $errorMessage)
	{
		$this->onError      = $onError;
		$this->name         = $inner->name();
		$this->title        = trim($inner->title()) ?: $this->name;
		$this->description  = trim($inner->description());
		$this->inputSchema  = $inner->inputSchema();
		$this->outputSchema = $inner->outputSchema();

		if (preg_match(self::NAME_PATTERN, $this->name) !== 1) {
			throw new \InvalidArgumentException('Invalid tool name: ' . $this->name);
		}

		if ($this->description === '') {
			throw new \InvalidArgumentException('Tool ' . $this->name . ' has no description');
		}

		foreach (['inputSchema' => $this->inputSchema, 'outputSchema' => $this->outputSchema] as $what => $schema) {
			if ($schema !== null && ($schema['type'] ?? null) !== 'object') {
				throw new \InvalidArgumentException('Tool ' . $this->name . ': ' . $what . ' must have type object');
			}
		}

		// One definition that cannot be encoded would break the whole tools/list answer.
		json_encode([$this->title, $this->description, $this->inputSchema, $this->outputSchema], JSON_THROW_ON_ERROR);
	}

	/**
	 * Wraps the tools that extensions offer. Each source is one listener: when it throws, or offers
	 * something unusable, only that is left out. A name that is taken keeps the first tool.
	 *
	 * @param   iterable<callable>  $sources       Each fn(): iterable, the tools of one listener.
	 * @param   list<string>        $taken         Names that cannot be used (the built-in tools).
	 * @param   callable            $onError       fn(\Throwable): void.
	 * @param   string              $errorMessage  What the client sees when a tool fails.
	 *
	 * @return  list<ExtensionTool>
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public static function collect(iterable $sources, array $taken, callable $onError, string $errorMessage): array
	{
		$tools = [];

		foreach ($sources as $source) {
			try {
				$offered = $source();
			} catch (\Throwable $e) {
				$onError($e);

				continue;
			}

			foreach (is_iterable($offered) ? $offered : [$offered] as $tool) {
				try {
					if (!$tool instanceof ToolInterface) {
						throw new \InvalidArgumentException('Not a ToolInterface: ' . get_debug_type($tool));
					}

					$wrapped = new self($tool, $onError, $errorMessage);

					if (\in_array($wrapped->name, $taken, true)) {
						throw new \InvalidArgumentException('Tool name already in use: ' . $wrapped->name);
					}

					$taken[] = $wrapped->name;
					$tools[] = $wrapped;
				} catch (\Throwable $e) {
					$onError($e);
				}
			}
		}

		return $tools;
	}

	/**
	 * @inheritDoc
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function name(): string
	{
		return $this->name;
	}

	/**
	 * @inheritDoc
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function title(): string
	{
		return $this->title;
	}

	/**
	 * @inheritDoc
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function description(): string
	{
		return $this->description;
	}

	/**
	 * @inheritDoc
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function inputSchema(): array
	{
		return $this->inputSchema;
	}

	/**
	 * @inheritDoc
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function outputSchema(): ?array
	{
		return $this->outputSchema;
	}

	/**
	 * @inheritDoc
	 *
	 * @since   __DEPLOY_VERSION__
	 */
	public function call(array $arguments): ToolResult
	{
		try {
			return $this->inner->call($arguments);
		} catch (ToolException $e) {
			throw $e;
		} catch (\Throwable $e) {
			($this->onError)($e);

			throw new ToolException($this->errorMessage);
		}
	}
}
