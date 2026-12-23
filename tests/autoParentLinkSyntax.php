<?php

namespace MediaWiki\Title {
	// Standalone double only. The same checks run with the real Title class in
	// mediawikiParentCAS.php; this double is never loaded by MediaWiki.
	class Title {
		private function __construct( private string $key ) {
		}

		public static function newFromText( string $text, int $namespace = 0 ): ?self {
			$text = trim( preg_replace( '/[ _]+/', ' ', $text ) );
			if ( $text === '' || strpbrk( $text, '{}[]|<>' ) !== false ) {
				return null;
			}
			if ( str_starts_with( $text, 'Template:' ) ) {
				$namespace = 10;
				$text = substr( $text, 9 );
			}
			return new self( $namespace . ':' . ucfirst( $text ) );
		}

		public function equals( self $other ): bool {
			return $this->key === $other->key;
		}
	}
}

namespace {
	define( 'NS_MAIN', 0 );
	define( 'NS_TEMPLATE', 10 );
	require __DIR__ . '/bootstrap.php';
	require __DIR__ . '/autoParentLinkChecks.php';

	// Search's optional scanner must reproduce the complete parser result,
	// including byte offsets, original parts and failure on ambiguous syntax.
	$parse = static fn ( string $text, bool $fast ) =>
		\MediaWiki\Extension\Wikidebates\TemplateSyntax::parse( $text, $fast );
	$fixtures = [
		'', 'texte ordinaire', '{{Débat}}', '{{Argument|résumé=é}}',
		'{{ Debate | title=x | text={{Nested|a=b}} }}tail',
		'{{Argument|x={{{parameter|default}}}|y=[[Link|label]]}}',
		'{{Argument|x=<!-- }} | [[ -->after|y=<nowiki>{{}}|[[</nowiki>}}',
		'<!-- {{Argument}} -->{{Débat}}', '<nowiki>{{Argument}}</nowiki>{{Débat}}',
		'{{Argument|x=<NOWIKI a=">" b=\'|\'>[[}}{{</NOWIKI >}}',
		'{{Argument|x=<nowiki />after}}', '{{Argument|x=<nowiki/>after}}',
		'{{Argument|x=<nowiki>unclosed}}', '{{Argument|x=<!-- unclosed}}',
		'{{{{dynamic}}}}', '{{{parameter}}}', '{{Argument|x={{{{dynamic}}}}}}',
		'{{Argument|x={{{parameter}}}}}', '{{Argument|x={{{parameter}}}}',
		'{{Argument|x=[[unclosed}}', '{{Argument|x=]]}}',
		'{{Argument|x=[a] {b} = c}}', '{{Argument|x=}}}}',
		'{{Argument|x=foo<bar>baz}}', '{{Argument|x=<', '{{Argument|x=',
		"{{Argument|x=é\0\xff[[a|b]]}}", "{{\0Argument\0}}",
		'{{Argument|text=' . str_repeat( 'ordinary words é ', 4000 ) . '}}',
		'{{Argument|text=' . str_repeat( '[[a|b]] {{t|x=y}} <!-- }} --> ', 300 ) . '}}',
	];
	// All possible byte values, including NUL and invalid UTF-8.
	for ( $i = 0; $i < 256; $i++ ) {
		$fixtures[] = '{{Argument|x=a' . chr( $i ) . 'b}}';
		$fixtures[] = chr( $i ) . '{{Argument|x=a}}';
	}
	// Reproducible, deliberately malformed combinations; no external corpus.
	$chunks = [ 'a', 'é', "\0", '<', '{{', '}}', '{{{', '}}}', '{{{{',
		'{', '}', '[', ']', '[[', ']]', '|', '=', '<!--', '-->',
		'<nowiki>', '</nowiki>', '<NOWIKI x=">">', '<nowiki/>', "\n" ];
	mt_srand( 20443 );
	for ( $i = 0; $i < 4000; $i++ ) {
		$text = $i % 3 === 0 ? '{{Argument|' : ( $i % 3 === 1 ? '{{Débat|' : '' );
		$n = mt_rand( 0, 30 );
		for ( $j = 0; $j < $n; $j++ ) {
			$text .= $chunks[mt_rand( 0, count( $chunks ) - 1 )];
		}
		$fixtures[] = $text . ( $i % 2 === 0 ? '}}' : '' );
	}
	foreach ( $fixtures as $i => $text ) {
		same( $parse( $text, false ), $parse( $text, true ), 'Identical fast template parse #' . $i );
	}
	echo 'OK: fast template scanner equivalent on ' . count( $fixtures ) . " byte-level fixtures\n";

}
