<?php

declare(strict_types=1);

/**
 * How a search term is split into words (ContentRepository::searchWords).
 * Run: php tests/unit/SearchWordsTest.php
 */

require __DIR__ . '/../bootstrap.php';

use HKweb\Plugin\System\PublicMcp\Content\ContentRepository;

foreach ([
	'one word'                          => ['intocht', ['intocht']],
	'several words, extra spaces'       => ["  jeugdprins \t intocht ", ['jeugdprins', 'intocht']],
	'a quoted phrase stays together'    => ['"jeugdprins joep" intocht', ['jeugdprins joep', 'intocht']],
	'typographic quotes'                => ['“jeugdprins joep”', ['jeugdprins joep']],
	'an unclosed quote is punctuation'  => ['"jeugdprins joep', ['jeugdprins', 'joep']],
	'punctuation around a word'         => ['intocht, (kaarten)?', ['intocht', 'kaarten']],
	'punctuation inside a word stays'   => ["Z.K.H. carnaval's en/of", ['Z.K.H', "carnaval's", 'en/of']],
	'duplicates count once'             => ['Prins prins PRINS', ['Prins']],
	'only punctuation is kept'          => ['?', ['?']],
	'empty quotes are kept'             => ['""', ['""']],
	'LIKE characters are kept'          => ['100% _ \\', ['100%', '_', '\\']],
	'accents'                           => ['één Één café', ['één', 'café']],
] as $label => [$term, $expected]) {
	check($label, ContentRepository::searchWords($term), $expected);
}

check('at most MAX_WORDS words', ContentRepository::searchWords('a b c d e f g h i j k l'), ['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'i', 'j']);
check('invalid UTF-8 is used as it is', ContentRepository::searchWords("caf\xE9 x"), ["caf\xE9 x"]);

finish('SearchWordsTest');
