<?php

/** The real graph staging reader on the already initialized pinned SMW fixture. */
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphCandidate;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore;
use MediaWiki\Extension\Wikidebates\Reading\AnonymousCacheSafety;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\IDBAccessObject;

$graphServices = MediaWikiServices::getInstance();
$graphDb = GraphStore::database();
foreach ( [ 'page', 'edge' ] as $table ) {
	$graphDb->sourceFile( dirname( __DIR__ ) . '/sql/' . $graphDb->getType() . "/argument-graph-$table.sql" );
}
$graphName = 'WD FS graph cold staging';
$graphSource = '{{#debate:render|lang=en|topic=Graph staging|pro-arguments={{WD FS graph cold list}}}}';
fsSave( 'Template:WD FS graph cold list', 'WD FS graph missing child⟬Graph label⟬⟭' );
fsSave( $graphName, $graphSource );
fsFlush();
$graphTitle = Title::newFromText( $graphName );
$graphIdentity = AnonymousCacheSafety::forTitle( $graphTitle );
$graphPage = $graphServices->getPageStore()->getPageById( $graphIdentity['pageId'], IDBAccessObject::READ_LATEST );
$graphOptions = ParserOptions::newFromAnon();
$graphOptions->setRenderReason( 'wikidebates-argument-map' );
$graphServices->getParserCache()->deleteOptionsKey( $graphPage );
$graphServices->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
check( !$graphServices->getParserCache()->get( $graphPage, $graphOptions ), 'Graph fixture is cold' );
$graphBefore = fsStored( $graphName );
check( $graphBefore['properties'] !== [], 'Fixture has real stored semantic data' );
$graphResult = GraphCandidate::inspect( $graphTitle, true );
same( 'candidate', $graphResult['status'], 'Graph private projection with real SMW' );
same( 'private-projection', $graphResult['origin'], 'Graph did not rely on a cached native render' );
same( [ 'missing' ], array_column( $graphResult['candidate']->edges, 'wage_resolution' ),
	'Graph extracts red-link occurrence' );
same( $graphBefore, fsStored( $graphName ), 'Graph candidate read does not alter persisted semantic values' );
same( 'staged', GraphStore::inspectPage( $graphIdentity['pageId'], true, true )['write'],
	'Explicit graph staging on real SMW fixture' );
$graphServices->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
same( $graphBefore, fsStored( $graphName ), 'Explicit graph staging preserves existing semantic values' );
check( !$graphServices->getJobQueueGroup()->queuesHaveJobs(), 'Graph staging enqueues no jobs in this native fixture' );
check( !$graphServices->getParserCache()->get( $graphPage, $graphOptions ), 'Graph staging never publishes the private output' );
fsFlush();
same( $graphBefore, fsStored( $graphName ), 'Flushing deferred updates does not alter stored values' );
echo "OK: real SMW graph cold candidate and explicit staging preserve semantic data, job queue and parser cache\n";
