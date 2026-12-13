<?php

declare(strict_types=1);

/**
 * Tools of other extensions: checked up front, and a broken one costs only itself.
 * Run: php tests/unit/ExtensionToolTest.php
 */

require __DIR__ . '/../bootstrap.php';

use HKweb\Plugin\System\PublicMcp\Protocol\McpServer;
use HKweb\Plugin\System\PublicMcp\Protocol\ToolException;
use HKweb\Plugin\System\PublicMcp\Protocol\ToolInterface;
use HKweb\Plugin\System\PublicMcp\Protocol\ToolResult;
use HKweb\Plugin\System\PublicMcp\Tools\ExtensionTool;

/** A tool as an extension could write it. */
$tool = static fn (string $name, ?\Closure $call = null, array $schema = ['type' => 'object'], string $description = 'Does it'): ToolInterface => new class ($name, $call, $schema, $description) implements ToolInterface {
	public function __construct(private string $n, private ?\Closure $c, private array $s, private string $d)
	{
	}

	public function name(): string
	{
		return $this->n;
	}

	public function title(): string
	{
		return '';
	}

	public function description(): string
	{
		return $this->d;
	}

	public function inputSchema(): array
	{
		return $this->s;
	}

	public function outputSchema(): ?array
	{
		return null;
	}

	public function call(array $arguments): ToolResult
	{
		return $this->c === null ? new ToolResult('ok', []) : ($this->c)($arguments);
	}
};

$errors  = [];
$onError = static function (\Throwable $e) use (&$errors): void {
	$errors[] = $e->getMessage();
};
$collect = static function (array ...$perListener) use ($onError, &$errors): array {
	$errors = [];

	return ExtensionTool::collect(array_map(static fn (array $tools): \Closure => static fn (): array => $tools, $perListener), ['search'], $onError, 'Er ging iets mis.');
};
$names = static fn (array $tools): array => array_map(static fn (ToolInterface $t): string => $t->name(), $tools);

check('two listeners', $names($collect([$tool('faq')], [$tool('shops'), $tool('menu-card')])), ['faq', 'shops', 'menu-card']);
check('no errors', $errors, []);
check('an empty title falls back to the name', $collect([$tool('faq')])[0]->title(), 'faq');
check('a built-in name cannot be replaced', [$names($collect([$tool('search'), $tool('faq')])), $errors], [['faq'], ['Tool name already in use: search']]);
check('the first of two equal names wins', [$names($collect([$tool('faq')], [$tool('faq')])), \count($errors)], [['faq'], 1]);
check('an invalid name is left out', $names($collect([$tool('my tool'), $tool("faq\n"), $tool(''), $tool('faq')])), ['faq']);
check('without a description it is left out', $names($collect([$tool('faq', null, ['type' => 'object'], ' ')])), []);
check('a schema that is no object is left out', $names($collect([$tool('faq', null, [])])), []);
check('a definition that cannot be encoded is left out', $names($collect([$tool('faq', null, ['type' => 'object', 'x' => "\xE9"])])), []);
check('something that is no tool is left out', [$names($collect(['faq', $tool('shops')])), $errors], [['shops'], ['Not a ToolInterface: string']]);

$errors = [];
$broken = static function (): array {
	throw new \RuntimeException('stuk');
};
check('a listener that throws costs only its own tools', $names(ExtensionTool::collect([$broken, static fn (): array => [$tool('faq')], static fn (): mixed => null], [], $onError, 'x')), ['faq']);
check('and is logged', $errors, ['stuk', 'Not a ToolInterface: null']);

// While running: the client never sees exception text.
$list = $collect([
	$tool('crash', static fn (array $a): ToolResult => throw new \RuntimeException('SELECT * FROM #__users')),
	$tool('refuse', static fn (array $a): ToolResult => throw new ToolException('Onbekende winkel')),
	$tool('echo', static fn (array $a): ToolResult => new ToolResult('hallo ' . $a['q'], ['q' => $a['q']])),
]);
$server = new McpServer('T', '1', '', ...$list);
$text   = static fn (string $name): array => json_decode((string) $server->handle('{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"' . $name . '","arguments":{"q":"x"}}}'), true)['result'];
check('a failure becomes a generic message', [$text('crash')['content'][0]['text'], $text('crash')['isError'], $errors[0]], ['Er ging iets mis.', true, 'SELECT * FROM #__users']);
check('a ToolException is passed on', $text('refuse')['content'][0]['text'], 'Onbekende winkel');
check('a result is passed on', $text('echo')['structuredContent'], ['q' => 'x']);

finish('ExtensionToolTest');
