<?php

/** Isolated real MW 1.43 schema, hooks and reads without SMW. */
$language = $argv[1] ?? '';
if ( !in_array( $language, [ 'fr', 'en' ], true ) ) {
	throw new RuntimeException( 'Expected fr or en' );
}
putenv( 'WD_TEST_LANGUAGE=' . $language );
require __DIR__ . '/mediawikiEnvironment.php';
require __DIR__ . '/fullstackSupport.php';

use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\Wikidebates\Bibliography\ReferenceIndex;
use MediaWiki\Extension\Wikidebates\Search\MetadataIndex;
use MediaWiki\Extension\Wikidebates\Search\SearchCriteria;
use MediaWiki\MediaWikiServices;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Title\Title;
use MediaWiki\User\User;

check( !ExtensionRegistry::getInstance()->isLoaded( 'SemanticMediaWiki' ), 'Metadata lab does not load SMW' );
$services = MediaWikiServices::getInstance();
$db = MetadataIndex::database();
$context = RequestContext::getMain();
$fsUser = User::newSystemUser( 'WD metadata test', [ 'steal' => false ] );
check( $fsUser !== null, 'Isolated writer' );
same( null, MetadataIndex::refresh( 1, $language ), 'No change before schema installation' );
$db->sourceFile( dirname( __DIR__ ) . '/sql/' . $db->getType() . '/bibliography.sql' );
$db->sourceFile( dirname( __DIR__ ) . '/sql/' . $db->getType() . '/page-metadata.sql' );
check( MetadataIndex::available( $db ), 'Shadow table installed' );

$names = SearchCriteria::names( $language );
$fr = $language === 'fr';
$debateRoot = $fr ? 'Débat' : 'Debate';
$keyword = $fr ? 'mots-clés' : 'keywords';
$author = $fr ? 'auteurs' : 'authors';
$work = $fr ? 'ouvrage' : 'work';
$slot = $fr ? 'références-bibliographiques' : 'bibliography';
$ref = $fr ? 'Référence bibliographique' : 'Bibliographical reference';
$webSlot = $fr ? 'références-sitographiques' : 'webliography';
$webRef = $fr ? 'Référence sitographique' : 'Web reference';
fsSave( 'Template:Argument', '<includeonly>[[Category:' . $names['arguments'] . ']]</includeonly>' );
fsSave( 'Template:' . $debateRoot, '<includeonly>[[Category:' . $names['debates'] . ']]</includeonly>' );
$source = static fn ( string $name, string $key, string $book ): string =>
	'{{Argument|' . $keyword . '=' . $key . '|' . $slot . '={{' . $ref . '|' . $author .
	'=' . $name . '|' . $work . '=' . $book . '}}|' . $webSlot . '={{' . $webRef .
	'|' . $author . '=Web Person|page=An article, intact|site=Journal}}}}';
fsSave( 'WD meta one', $source( 'Émile, Ada, Ada', 'Science,0,Science', 'A book, intact' ) );
fsSave( 'WD meta two', $source( 'Émile', 'Science', 'A book, intact' ) );
fsSave( 'WD meta hidden', $source( 'Hidden Name', 'Secret', 'Hidden Book' ) );
fsSave( 'WD meta empty', '{{Argument}}' );
fsSave( 'WD meta debate', '{{' . $debateRoot . '|' . $keyword . '=Science}}' );
fsSave( 'WD meta alias', '#REDIRECT [[WD meta one]]' );
fsSave( 'WD meta unrelated', 'Other content' );
fsSave( 'WD meta partial', '{{Argument|' . $keyword . '=Other|' . $slot . '=dynamic {{Other}}}}' );
fsFlush();

$id = static fn ( string $name ): int => Title::newFromText( $name )->getArticleID();
$matches = static fn ( string $field, string $value, string $kind = 'arguments' ): array =>
	MetadataIndex::matchingIds( $context, $field, $value, $kind );
$suggest = static fn ( string $field, string $prefix, int $limit = 21 ): array =>
	MetadataIndex::suggest( $context, $field, $prefix, $limit );
same( [ 'Émile' ], $suggest( 'authors', 'emil' ), 'Case/accent-independent suggestions' );
same( [ 'A book, intact' ], $suggest( 'work', 'a book' ), 'Complete title with comma, deduplicated' );
same( [ 'An article, intact' ], $suggest( 'article', 'an article' ), 'Web page title is not a work title' );
same( [ 'Web Person' ], $suggest( 'authors', 'web' ), 'Authors of web references included' );
same( [ '0' ], $suggest( 'keywords', '0' ), 'Literal zero' );
same( [], $suggest( 'keywords', '' ), 'No full catalogue' );
same( [], $suggest( 'authors', '%' ), 'SQL wildcards are not executable' );
same( [ $id( 'WD meta one' ), $id( 'WD meta two' ) ], $matches( 'authors', 'Émile' ), 'Exact page-value lookup' );
same( [], $matches( 'authors', 'Emile' ), 'Exact lookup is not accent-folded identity' );
same( [ $id( 'WD meta debate' ) ], $matches( 'keywords', 'Science', 'debates' ), 'Page category is part of filter' );
same( 'complete:arguments', $db->newSelectQueryBuilder()->select( 'wpm_value' )->from( MetadataIndex::TABLE )
	->where( [ 'wpm_page' => $id( 'WD meta empty' ), 'wpm_field' => 0 ] )->caller( __METHOD__ )->fetchField(),
	'Empty projection has its own current observation marker' );
same( 'partial:arguments', $db->newSelectQueryBuilder()->select( 'wpm_value' )->from( MetadataIndex::TABLE )
	->where( [ 'wpm_page' => $id( 'WD meta partial' ), 'wpm_field' => 0 ] )->caller( __METHOD__ )->fetchField(),
	'Partial projection remains explicitly marked' );
same( 0, (int)$db->newSelectQueryBuilder()->select( 'COUNT(*)' )->from( MetadataIndex::TABLE )
	->where( [ 'wpm_page' => $id( 'WD meta alias' ) ] )->caller( __METHOD__ )->fetchField(),
	'Redirect never contributes metadata' );

// The old bibliography records are untouched by shadow refresh.
$editionBefore = ReferenceIndex::search( 'a book', 'work', $fsUser );
check( $editionBefore !== [], 'Existing edition index remains available' );
MetadataIndex::refresh( $id( 'WD meta one' ), $language );
same( $editionBefore, ReferenceIndex::search( 'a book', 'work', $fsUser ), 'No edition-index changes' );

$db->update( 'revision', [ 'rev_deleted' => RevisionRecord::DELETED_TEXT ],
	[ 'rev_page' => $id( 'WD meta hidden' ) ], __METHOD__ );
$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
same( [], $suggest( 'authors', 'hidden' ), 'Visibility join rejects stale hidden metadata' );
same( [], $matches( 'keywords', 'Secret' ), 'Hidden source not found by exact lookup' );

$before = (int)$db->newSelectQueryBuilder()->select( 'page_latest' )->from( 'page' )
	->where( [ 'page_id' => $id( 'WD meta one' ) ] )->caller( __METHOD__ )->fetchField();
fsSave( 'WD meta one', $source( 'New Name', 'Different', 'New Book' ) );
fsFlush();
same( [ $id( 'WD meta two' ) ], $matches( 'authors', 'Émile' ), 'Old values removed on save' );
same( [ 'New Name' ], $suggest( 'authors', 'new' ), 'New values indexed automatically' );
// Force old revision in only the isolated derived table to prove that
// reads do not disclose the old snapshot even before deferred repair.
$db->update( MetadataIndex::TABLE, [ 'wpm_revision' => $before ],
	[ 'wpm_page' => $id( 'WD meta one' ) ], __METHOD__ );
$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
same( [], $suggest( 'authors', 'new' ), 'Stale revision cannot be read' );
MetadataIndex::refresh( $id( 'WD meta one' ), $language );
same( [ 'New Name' ], $suggest( 'authors', 'new' ), 'Refresh reads current revision' );
fsSave( 'WD meta one', '#REDIRECT [[WD meta two]]' );
fsFlush();
same( [], $suggest( 'authors', 'new' ), 'Redirect conversion removes previous values' );
echo "OK: shadow metadata index ($language, " . $db->getType() . ")\n";
