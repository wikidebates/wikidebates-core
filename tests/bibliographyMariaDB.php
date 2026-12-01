<?php

/**
 * Synthetic search workload on an explicitly disposable MariaDB installation.
 * No production pages, configuration, or database are used.
 */
if ( getenv( 'WD_TEST_DISPOSABLE_MARIADB' ) !== '1' || !getenv( 'WD_TEST_MARIADB_SOCKET' ) ) {
	throw new RuntimeException( 'A disposable MariaDB Unix socket is required.' );
}
require __DIR__ . '/mediawikiEnvironment.php';

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\Wikidebates\Bibliography\ReferenceExtractor;
use MediaWiki\Extension\Wikidebates\Bibliography\ReferenceIndex;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use Wikimedia\Rdbms\IDBAccessObject;

$services = MediaWikiServices::getInstance();
$db = ReferenceIndex::database();
same( 'mysql', $db->getType(), 'MariaDB adapter' );
$db->sourceFile( dirname( __DIR__ ) . '/sql/mysql/bibliography.sql' );
$user = User::newSystemUser( 'WD bibliography benchmark', [ 'steal' => false ] );
check( $user !== null, 'Benchmark author exists' );
$factory = $services->getWikiPageFactory();
$lookup = $services->getRevisionLookup();
$rows = 0;
$pages = 100;
$perPage = 100;
for ( $i = 1; $i <= $pages; $i++ ) {
	$title = Title::newFromText( "WD bibliography benchmark $i" );
	$references = [];
	for ( $j = 1; $j <= $perPage; $j++ ) {
		$id = ( $i - 1 ) * $perPage + $j;
		$references[] = '{{Bibliographical reference|work=Économie du document ' . $id .
			'|authors=Author ' . ( $id % 100 ) . '|publisher=Press|date=2020}}';
	}
	$text = '{{Argument|bibliography=' . implode( "\n", $references ) . '}}';
	$updater = $factory->newFromTitle( $title )->newPageUpdater( $user );
	$updater->setContent( SlotRecord::MAIN, new WikitextContent( $text ) );
	$updater->saveRevision( CommentStoreComment::newUnsavedComment( 'Synthetic reference fixture' ) );
	check( $updater->wasSuccessful(), 'Synthetic source saved' );
	$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
	DeferredUpdates::doUpdates();
	$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
	$revision = $lookup->getRevisionByTitle( $title, 0, IDBAccessObject::READ_LATEST );
	$rows += (int)$db->newSelectQueryBuilder()->select( 'COUNT(*)' )
		->from( ReferenceIndex::TABLE )->where( [ 'wbr_page' => $revision->getPageId() ] )
		->caller( __METHOD__ )->fetchField();
}
same( $pages * $perPage, $rows, 'All synthetic sources indexed by real save hooks' );
$queries = [
	'rare_title' => 'Economie du document 10000',
	'author' => 'Author 42',
	'common' => 'economie',
	'absent' => 'No matching reference here',
];
$report = [];
foreach ( $queries as $name => $query ) {
	$ms = [];
	$result = [];
	for ( $i = 0; $i < 25; $i++ ) {
		$start = hrtime( true );
		$result = ReferenceIndex::search( $query, 'work', $user );
		$duration = ( hrtime( true ) - $start ) / 1e6;
		if ( $i >= 5 ) {
			$ms[] = $duration;
		}
	}
	sort( $ms, SORT_NUMERIC );
	$report[$name] = [
		'median_ms' => round( ( $ms[9] + $ms[10] ) / 2, 3 ),
		'p95_ms' => round( $ms[18], 3 ),
		'results' => count( $result ),
	];
	check( count( $result ) <= 10, 'Bounded result set' );
	if ( $name === 'rare_title' ) {
		same( 'Économie du document 10000', $result[0]['work'] ?? null, 'Accents and full title find exact source' );
	} elseif ( $name === 'absent' ) {
		same( [], $result, 'Absent reference returns no results' );
	} else {
		check( count( $result ) > 0, 'Common and author queries return candidates' );
	}
}
echo json_encode( [
	'synthetic' => true, 'pages' => $pages, 'index_rows' => $rows,
	'warmup' => 5, 'measurements' => 20, 'queries' => $report,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) . "\n";
