<?php

declare(strict_types=1);

/**
 * Article text to Markdown: listener HTML, plugin tags, opt-in content plugins, security.
 * Run: php tests/unit/TextRendererTest.php
 */

require __DIR__ . '/../bootstrap.php';

use HKweb\Plugin\System\PublicMcp\Content\ItemRow;
use HKweb\Plugin\System\PublicMcp\Content\TextRenderer;

$row = static fn (string $intro = '', string $full = ''): ItemRow => new ItemRow(
	1, 'Titel', 'titel', 2, '*', $intro, $full, '2026-01-01 10:00:00', null, '2026-01-01 10:00:00', '', [], []
);
$noEvent  = static fn (ItemRow $r): ?string => null;
$noPlugin = static function (string $html, ItemRow $r): string {
	throw new LogicException('content plugins must not run');
};
$plain = static fn (): TextRenderer => new TextRenderer($noEvent, $noPlugin, false);

// Source of the HTML.
check('introtext and fulltext are joined', $plain()->markdown($row('<p>een</p>', '<p>twee</p>')), "een\n\ntwee");
$listener = new TextRenderer(static fn (ItemRow $r): ?string => '<p>van listener</p>', $noPlugin, false);
check('listener html wins over introtext', $listener->markdown($row('<p>intro</p>', '<p>full</p>')), 'van listener');
$empty = new TextRenderer(static fn (ItemRow $r): ?string => '', $noPlugin, false);
check('empty listener html is still the listener result', $empty->markdown($row('<p>intro</p>')), '');
$spy = new TextRenderer(static function (ItemRow $r): ?string {
	return 'id' . $r->id;
}, $noPlugin, false);
check('listener receives the row', $spy->markdown($row()), 'id1');

// Plugin tags.
check('plugin tags are removed', $plain()->markdown($row('<p>a {loadposition banner} b {field 12} c</p>')), 'a b c');
check('tag with attributes removed', $plain()->markdown($row('<p>x {gallery folder="a/b" limit=3}y</p>')), 'x y');
check('listener html also loses plugin tags', (new TextRenderer(static fn (ItemRow $r): ?string => '<p>{loadmodule x}ok</p>', $noPlugin, false))->markdown($row()), 'ok');

// HTML to Markdown.
check('heading and paragraph', $plain()->markdown($row('<h2>Titel</h2><p>tekst</p>')), "## Titel\n\ntekst");
check('list uses dash', $plain()->markdown($row('<ul><li>a</li><li>b</li></ul>')), "- a\n- b");
check('link kept', $plain()->markdown($row('<p><a href="https://example.org/x">site</a></p>')), '[site](https://example.org/x)');

// Dropped content.
foreach (['script' => '<script>alert(1)</script>', 'style' => '<style>p{color:red}</style>', 'iframe' => '<iframe src="https://evil.example"></iframe>', 'form' => '<form action="/x"><input name="a"></form>'] as $tag => $html) {
	$out = $plain()->markdown($row('<p>zichtbaar</p>' . $html));
	check("$tag is gone", $out, 'zichtbaar');
}
$out = $plain()->markdown($row('<p>a</p><div class="x"><span>b</span></div><button onclick="x()">c</button>'));
check('unknown tags keep only their text', str_contains($out, '<') || str_contains($out, 'onclick'), false);

// Security: javascript links and comments.
foreach (['javascript:alert(1)', 'JaVaScRiPt:alert(1)', '  javascript:alert(1)', "java\tscript:alert(1)", 'jav&#x61;script:alert(1)', 'vbscript:x', 'data:text/html,<b>x</b>', 'javascript&colon;alert(1)', 'javascript&Tab;:alert(1)', 'java&NewLine;script:alert(1)', 'javascript&#58;alert(1)', 'javascript&amp;colon;alert(1)'] as $href) {
	$out = $plain()->markdown($row('<p><a href="' . $href . '">klik</a> na</p>'));
	check("unsafe href dropped: $href", $out, 'klik na');
}
check('mailto link kept', $plain()->markdown($row('<p><a href="mailto:a@example.org">mail</a></p>')), '[mail](mailto:a@example.org)');
check('relative link kept', $plain()->markdown($row('<p><a href="/agenda">agenda</a></p>')), '[agenda](/agenda)');
check('javascript image dropped, alt kept as text', $plain()->markdown($row('<p><img src="javascript:x" alt="plaatje"></p>')), 'plaatje');
check('relative url with colon after ?', $plain()->markdown($row('<p><a href="/a?b=c:d">x</a></p>')), '[x](/a?b=c:d)');
check('relative url with colon in fragment', $plain()->markdown($row('<p><a href="#a:b">x</a></p>')), '[x](#a:b)');
check('colon before slash is a scheme', $plain()->markdown($row('<p><a href="foo:/a">x</a></p>')), 'x');
check('nested tags removed', $plain()->markdown($row('<p>a{lo{x}adposition y}b</p>')), 'ab');
$out = $plain()->markdown($row('<p>zicht<!-- geheim --><!--[if IE]>x<![endif]-->baar</p>'));
check('html comments removed', [str_contains($out, 'geheim'), str_contains($out, '<!--'), str_contains($out, 'zicht')], [false, false, true]);

// Content plugins: opt-in only.
$calls = 0;
$runner = static function (string $html, ItemRow $r) use (&$calls): string {
	$calls++;

	return $html . '<p>door plugin</p>';
};
$off = new TextRenderer($noEvent, $runner, false);
$off->markdown($row('<p>x</p>'));
check('runner never called without allowed plugins', $calls, 0);
$on = new TextRenderer($noEvent, $runner, true);
check('runner called with allowed plugins, tags already gone', $on->markdown($row('<p>x {field 1}</p>')), "x\n\ndoor plugin");
check('runner called once', $calls, 1);

// Failures are contained.
$errors = [];
$log    = static function (Throwable $e) use (&$errors): void {
	$errors[] = $e->getMessage();
};
$boom   = new TextRenderer(static function (ItemRow $r): ?string {
	throw new RuntimeException('listener');
}, static function (string $html, ItemRow $r): string {
	throw new RuntimeException('plugin');
}, true, $log);
check('throwing listener and plugin: falls back to the raw text', $boom->markdown($row('<p>intro</p>', '<p>full</p>')), "intro\n\nfull");
check('both failures reported', $errors, ['listener', 'plugin']);
$quiet = new TextRenderer(static function (ItemRow $r): ?string {
	throw new RuntimeException('x');
}, $noPlugin, false, static function (Throwable $e): void {
	throw new RuntimeException('logger broke');
});
check('throwing logger is contained too', $quiet->markdown($row('<p>ok</p>')), 'ok');
check('throwing listener without logger', (new TextRenderer(static function (ItemRow $r): ?string {
	throw new RuntimeException('x');
}, $noPlugin, false))->markdown($row('<p>ok</p>')), 'ok');

// Summary.
$long = $plain()->summary($row('<p>' . str_repeat('woord ', 200) . '</p>'));
check('summary at most 301 chars', mb_strlen($long) <= 301, true);
check('summary ends with ellipsis', str_ends_with($long, '…'), true);
check('summary cuts on a word boundary', preg_match('/^(woord )*woord…$/u', $long), 1);
check('short text unchanged', $plain()->summary($row('<p>kort</p>')), 'kort');
check('summary is plain text', $plain()->summary($row('<h2>Kop</h2><p>met <a href="/x">link</a> en <strong>vet</strong></p><ul><li>punt</li></ul>')), 'Kop met link en vet punt');
check('summary custom limit', $plain()->summary($row('<p>een twee drie vier</p>'), 8), 'een twee…');
check('summary of nothing is empty', $plain()->summary($row()), '');

// Entities: the Markdown shows what a visitor sees, not the library's htmlspecialchars() output.
check('&amp; in heading', $plain()->markdown($row('<h1>Bouwen &amp; bouwhal</h1>')), '# Bouwen & bouwhal');
check('&amp; in paragraph', $plain()->markdown($row('<p>Verkiezing &amp; Kèk</p>')), 'Verkiezing & Kèk');
check('literal & in heading and paragraph', $plain()->markdown($row('<h2>R & B</h2><p>Q & A</p>')), "## R & B\n\nQ & A");
check('&quot; in heading and paragraph', $plain()->markdown($row('<h2>&quot;Kop&quot;</h2><p>&quot;tekst&quot;</p>')), "## \"Kop\"\n\n\"tekst\"");
check('&lt; and &gt; that cannot open markup are plain', $plain()->markdown($row('<h2>a &lt; b</h2><p>3 &gt; 2 &lt;3</p>')), "## a < b\n\n3 > 2 <3");
check('&lt; before a tag name keeps its entity', $plain()->markdown($row('<h2>&lt;b&gt;</h2><p>&lt;script&gt;x&lt;/script&gt;</p>')), "## &lt;b>\n\n&lt;script>x&lt;/script>");
check('&lt; before a comment keeps its entity, no stray backslash', $plain()->markdown($row('<p>&lt;!-- x --&gt; y</p>')), '&lt;!-- x --> y');
check('&lt; before an autolink keeps its entity', $plain()->markdown($row('<p>&lt;https://x.nl&gt;</p>')), '&lt;https://x.nl>');
check('leading &gt; is no blockquote', $plain()->markdown($row('<p>a<br>&gt; b</p>')), "a  \n\\> b");
check('leading &gt; in a div keeps its entity', $plain()->markdown($row('<div>&gt; b &gt; c</div>')), '&gt; b > c');
check('visible entity text decoded only once', $plain()->markdown($row('<p>&amp;amp; &amp;lt;</p>')), '&amp; &lt;');
check('& in link text', $plain()->markdown($row('<p><a href="/x?a=1&amp;b=2">Q &amp; A</a></p>')), '[Q & A](/x?a=1&b=2)');
check('& and quotes in image alt', $plain()->markdown($row('<p><img src="/x.jpg" alt="R &amp; &quot;B&quot; [1]"></p>')), '![R & "B" &#91;1&#93;](/x.jpg)');
check('code keeps its characters', $plain()->markdown($row('<p><code>a &amp;&amp; b &lt; c</code></p>')), '`a && b < c`');
check('summary shows & < > as characters', $plain()->summary($row('<h1>Bouwen &amp; bouwhal</h1><p>&lt;b&gt; &quot;x&quot;</p>')), 'Bouwen & bouwhal <b> "x"');

// htmlToMarkdown (editor fields): same pipeline, no content plugins.
check('htmlToMarkdown strips plugin tags and converts', $plain()->htmlToMarkdown('<p>Prijs {loadposition x}<strong>5 euro</strong></p>'), 'Prijs **5 euro**');
check('htmlToMarkdown drops unsafe links', $plain()->htmlToMarkdown('<a href="javascript:alert(1)">x</a>'), 'x');
check('htmlToMarkdown of nothing is empty', $plain()->htmlToMarkdown('  '), '');

// isSafeUrl fails closed when the regex fails on invalid UTF-8 (M2).
$isSafe = new ReflectionMethod(TextRenderer::class, 'isSafeUrl');
check('invalid UTF-8 URL is unsafe', $isSafe->invoke($plain(), "java\xffscript:alert(1)"), false);
check('invalid UTF-8 relative-looking URL is unsafe too', $isSafe->invoke($plain(), "/x\xff"), false);
check('valid relative URL is still safe', $isSafe->invoke($plain(), '/agenda'), true);

finish('TextRenderer');
