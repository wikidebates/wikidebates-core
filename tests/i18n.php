<?php

require_once __DIR__ . '/bootstrap.php';

use MediaWiki\Extension\DebatePHP\I18n;
use MediaWiki\Extension\DebatePHP\MessageCatalog;

foreach ([false, true] as $memoize) {
	$messages = I18n::bundled($memoize);
	foreach (['Debate', 'Argument'] as $kind) {
		same('https://en.wikidebates.org/w/resources/assets/logo-wikidebates-twitter.png',
			$messages->message($kind . '.seo', 'en', 'image'), 'Exact accessible EN social image');
	}
	same('Modifier', $messages->message('Common.labels', 'fr-ca', 'edit_label'), 'French regional rendering language');
	same('Pro argument', $messages->message('Argument.props', 'en', 'arg_pro'), 'Stable technical property name');
	same('Modifier', $messages->message('Argument.text', 'fr', 'edit_label'), 'Common message alias');
	$quotedValue = '[https://example.test/a?x=1&y=2 Title $1 100%]';
	same('“' . $quotedValue . '”', $messages->message('Common.text', 'en', 'quoted_text', $quotedValue), 'English quotation wrapper preserves the entire parameter');
	same('« ' . $quotedValue . ' »', $messages->message('Common.text', 'fr-ca', 'quoted_text', $quotedValue), 'French quotation wrapper preserves historical spacing');
	same('“' . $quotedValue . '”', $messages->message('Common.text', 'de', 'quoted_text', $quotedValue), 'Unsupported renderer languages fall back to English');
	same('missing', $messages->message('Missing', 'en', 'missing'), 'Unknown key fallback');
}
same('Title then $2', MessageCatalog::substitute('$2 then $1', ['$2', 'Title']), 'Substitution does not reinterpret parameter content');
same('100%: A', MessageCatalog::substitute('100%: $1', ['A']), 'Literal percent is preserved');
same('No parameters', MessageCatalog::substitute('No parameters', [new stdClass]), 'Unused arguments are not converted');
same('TEN', MessageCatalog::substitute('$10', [...array_fill(0, 9, new stdClass), 'TEN']), 'Multi-digit parameters do not consume unused arguments');
same('B / A', sprintf(MessageCatalog::legacyTemplate('$2 / $1'), 'A', 'B'), 'Deferred legacy parameter order');

same('100% literal', MessageCatalog::legacyTemplate('100% literal'), 'Literal percentages stay unchanged without placeholders');
same('$0 and $foo', MessageCatalog::legacyTemplate('$0 and $foo'), 'Non-placeholder dollar text stays unchanged');
same('$2 then $1', MessageCatalog::substitute('$2 then $1', []), 'Absent arguments leave the template unchanged');
foreach (['en', 'fr', 'fr-ca', 'de'] as $language) {
	$names = MessageCatalog::siteNames($language);
	$selected = ['wikidebates-recent-changes-parent-property', 'wikidebates-recent-changes-breadcrumb-property'];
	same(array_intersect_key($names, array_fill_keys($selected, true)),
		MessageCatalog::siteNames($language, [...$selected, $selected[0], 'unknown']),
		'Selective lookup preserves content language, values, order and ignores duplicate or absent keys');
	same([], MessageCatalog::siteNames($language, []), 'Empty selection resolves nothing');
}

echo "OK: canonical catalogue, regional rendering, stable names and parameters\n";
