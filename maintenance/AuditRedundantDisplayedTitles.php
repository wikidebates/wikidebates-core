<?php

use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\Wikidebates\ArgumentTargetMaintenance;
use MediaWiki\MediaWikiServices;
use MediaWiki\WikiMap\WikiMap;

require_once ( getenv( 'MW_INSTALL_PATH' ) ?: dirname( __DIR__, 3 ) ) . '/maintenance/Maintenance.php';

class AuditRedundantDisplayedTitles extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->requireExtension( 'Wikidebates' );
		$this->addDescription( 'Read-only census of redundant literal relation display titles. No edits.' );
		$this->addOption( 'actor', 'Optional registered reader; default anonymous public audit.', false, true );
		$this->addOption( 'summary-only', 'Return one aggregate JSON object; omit per-page events.' );
		$this->addOption( 'expected-wiki', 'Exact WikiMap wiki ID.', true, true );
		$this->addOption( 'after', 'Page ID cursor (default 0).', false, true );
		$this->addOption( 'limit', 'Number of pages to inspect (1-1000, default 100).', false, true );
	}

	public function execute() {
		$wiki = WikiMap::getCurrentWikiId();
		if ( $wiki !== $this->getOption( 'expected-wiki' ) ) {
			$this->fatalError( 'Wrong wiki; census refused.' );
		}
		$services = MediaWikiServices::getInstance();
		$actor = $this->hasOption( 'actor' ) ?
			$services->getUserFactory()->newFromName( $this->getOption( 'actor' ) ) :
			$services->getUserFactory()->newAnonymous();
		$after = filter_var( $this->getOption( 'after', 0 ), FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 0 ] ] );
		$limit = filter_var( $this->getOption( 'limit', 100 ), FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 1, 'max_range' => 1000 ] ] );
		if ( !$actor || ( $this->hasOption( 'actor' ) && !$actor->isRegistered() ) ||
			$after === false || $limit === false ||
			realpath( dirname( ( new ReflectionClass( ArgumentTargetMaintenance::class ) )->getFileName(), 2 ) ) !==
				realpath( dirname( __DIR__ ) ) ) {
			$this->fatalError( 'Invalid actor, range or installed code; census refused.' );
		}
		$context = new RequestContext();
		$context->setUser( $actor );
		$runner = new ArgumentTargetMaintenance( $context, true );
		$summaryOnly = $this->hasOption( 'summary-only' );
		$report = function ( array $event ) use ( $summaryOnly ): void {
			if ( $summaryOnly && $event['type'] !== 'summary' ) {
				return;
			}
			$this->output( json_encode( $event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ) . "\n" );
		};
		$report( [ 'type' => 'start', 'wiki' => $wiki, 'actor' => $actor->getName(), 'read_only' => true,
			'after' => $after, 'limit' => $limit ] );
		$stats = $runner->run( false, $after, $limit, true, $report );
		$stats['candidate_removals'] = $stats['targets'];
		unset( $stats['targets'] );
		$report( [ 'type' => 'summary', 'wiki' => $wiki, 'read_only' => true,
			'authorization' => false, 'start_after' => $after, 'limit' => $limit,
			'end_reached' => $stats['scanned'] < $limit ] + $stats );
	}
}

$maintClass = AuditRedundantDisplayedTitles::class;
require_once RUN_MAINTENANCE_IF_MAIN;
