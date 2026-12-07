<?php

use MediaWiki\Extension\Wikidebates\Bibliography\ReferenceExtractor;
use MediaWiki\Extension\Wikidebates\Search\MetadataProjection;

foreach ( [
	'fr' => [
		'Débat', 'mots-clés', 'auteurs', 'ouvrage', 'édition', 'lieu',
		'bibliographie-pour', 'Référence bibliographique pour',
		'sitographie-contre', 'Référence sitographique contre',
		'vidéographie-ni-pour-ni-contre', 'Référence vidéographique',
		'citations', 'Citation', 'références-bibliographiques', 'Référence bibliographique',
		'références-sitographiques', 'Référence sitographique',
		'références-vidéographiques', 'Référence vidéographique',
	],
	'en' => [
		'Debate', 'keywords', 'authors', 'work', 'publisher', 'place',
		'pro-bibliography', 'Pro bibliographical reference',
		'con-webliography', 'Con web reference',
		'videography', 'Video reference',
		'quotes', 'Quote', 'bibliography', 'Bibliographical reference',
		'webliography', 'Web reference', 'videography', 'Video reference',
	],
] as $language => $schema ) {
	[ $root, $keyword, $author, $work, $publisher, $place, $bSlot, $bTemplate,
		$wSlot, $wTemplate, $vSlot, $vTemplate, $qSlot, $qTemplate, $aBSlot,
		$aBTemplate, $aWSlot, $aWTemplate, $aVSlot, $aVTemplate ] = $schema;
	$reference = '{{' . $bTemplate . '|' . $author . '=Ada, Émile, Ada|article=Un titre, entier|' .
		$work . '=Œuvre &amp; société|' . $publisher . '=Press|' . $place . '=Paris}}';
	$web = '{{' . $wTemplate . '|' . $author . '=Béa|page=Article web|site=Journal}}';
	$video = '{{' . $vTemplate . '|' . $author . '=Cam|title=Not an article|titre=Pas un article}}';
	$source = '{{' . $root . '|' . $keyword . '=Science, 0, Science, Éthique|' .
		$bSlot . '=' . $reference . $reference . '|' . $wSlot . '=' . $web . '|' . $vSlot . '=' . $video . '}}';
	$actual = MetadataProjection::extract( $source, $language );
	same( 'complete', $actual['status'], 'Complete canonical debate' );
	same( 'debates', $actual['kind'], 'Debate type' );
	same( [
		'keywords' => [ 'Science', '0', 'Éthique' ],
		'authors' => [ 'Ada', 'Émile', 'Béa', 'Cam' ],
		'work' => [ 'Œuvre & société' ],
		'article' => [ 'Un titre, entier', 'Article web' ],
		'publisher' => [ 'Press' ],
		'place' => [ 'Paris' ],
		'site' => [ 'Journal' ],
	], $actual['values'], 'All reference formats, exact titles, individual authors, no duplicate page values' );
	same( 1, count( ReferenceExtractor::extract( $source, $language ) ),
		'Full edition index excludes web/video and retains its exact identity' );
	$argument = '{{Argument|' . $keyword . '=0|' .
		$qSlot . '={{' . $qTemplate . '|' . $author . '=Dora|article=A, B}}|' .
		$aBSlot . '={{' . $aBTemplate . '|' . $author . '=Eve|' . $publisher . '=Press}}|' .
		$aWSlot . '={{' . $aWTemplate . '|site=Site|' . $author . '=Fred}}|' .
		$aVSlot . '={{' . $aVTemplate . '|' . $author . '=Gina}}}}';
	$actual = MetadataProjection::extract( $argument, $language );
	same( 'complete', $actual['status'], 'Complete canonical argument' );
	same( 'arguments', $actual['kind'], 'Argument type' );
	same( [ 'Dora', 'Eve', 'Fred', 'Gina' ], $actual['values']['authors'], 'All argument references, including incomplete metadata' );
	same( [ 'A, B' ], $actual['values']['article'], 'Do not reproduce historical title fragmentation' );
	same( [ 'Press' ], $actual['values']['publisher'], 'Independent value from an incomplete reference' );
	same( [ 'Site' ], $actual['values']['site'], 'Website from an argument' );
	$dynamic = MetadataProjection::extract( '{{Argument|' . $keyword . '=Good,{{Other|a,b}}|' .
		$qSlot . '={{' . $qTemplate . '|' . $author . '=Alice, preface by Bob|article=Kept}}}}', $language );
	same( 'partial', $dynamic['status'], 'Dynamic/annotated values require review' );
	same( [], $dynamic['values']['keywords'], 'No partial dynamic keyword tokens' );
	same( [], $dynamic['values']['authors'], 'No inferred author from a role label' );
	same( [ 'Kept' ], $dynamic['values']['article'], 'Independent literal values may be observed, but not certified' );
	same( [ 'unsupported-value', 'unsupported-value' ], array_column( $dynamic['issues'], 'code' ), 'Explicit diagnostics' );
	$encoded = MetadataProjection::extract( '{{Argument|' . $keyword . '=&#123;&#123;Other&#125;&#125;|' .
		$qSlot . '={{' . $qTemplate . '|' . $author . '=O&#39;Connor|article=X &#38; Y}}}}', $language );
	same( 'partial', $encoded['status'], 'Encoded dynamic delimiters rejected' );
	same( [ "O'Connor" ], $encoded['values']['authors'], 'Escaped apostrophe is a name' );
	same( [ 'X & Y' ], $encoded['values']['article'], 'Decode ampersand once' );
	$badList = MetadataProjection::extract( '{{Argument|' . $aBSlot . '=text ' . $reference . '}}', $language );
	same( 'partial', $badList['status'], 'Nonliteral list is reported' );
	same( [], $badList['values']['work'], 'No guessing from malformed list' );
	same( 'not-canonical', MetadataProjection::extract( '{{Other|example=' . $source . '}}', $language )['status'],
		'Nested example does not become a source' );
	same( 'not-canonical', MetadataProjection::extract( '#REDIRECT [[Elsewhere]]', $language )['status'], 'Redirect text has no source root' );
	$two = MetadataProjection::extract( $source . $source, $language );
	same( 'partial', $two['status'], 'Ambiguous roots not certified' );
	same( [], $two['values']['authors'], 'No union of multiple roots' );
	$wrapper = MetadataProjection::extract( '<div>' . $source . '</div>', $language );
	same( 'partial', $wrapper['status'], 'Embedded example is not certified' );
	$duplicate = MetadataProjection::extract( '{{Argument|' . $keyword . '=Old|' . $keyword . '=New}}', $language );
	same( [ 'New' ], $duplicate['values']['keywords'], 'MediaWiki last parameter semantics' );
	$comment = MetadataProjection::extract( '<!--comment-->{{Argument|' . $keyword . '=A|' . $qSlot . '=<!--' .
		$reference . '-->}}', $language );
	same( 'complete', $comment['status'], 'Comments are not references' );
	same( [], $comment['values']['authors'], 'Commented reference excluded' );
}
echo "OK: native metadata source projection, FR/EN, partial-source refusal and edition-index isolation\n";
