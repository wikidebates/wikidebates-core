<?php

use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\Wikidebates\ArgumentTargetMaintenance;
use MediaWiki\MediaWikiServices;
use MediaWiki\WikiMap\WikiMap;

require_once ( getenv( 'MW_INSTALL_PATH' ) ?: dirname( __DIR__, 3 ) ) . '/maintenance/Maintenance.php';

class CanonicalizeArgumentTargets extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->requireExtension( 'Wikidebates' );
		$this->addDescription( 'Canonicalize literal argument page targets, never displayed titles. Preview by default.' );
		$this->addOption( 'actor', 'Existing registered wiki account for permission checks and edits.', true, true );
		$this->addOption( 'expected-wiki', 'Exact WikiMap wiki ID; prevent accidental operation on another wiki.', true, true );
		$this->addOption( 'write', 'Save the verified changes; otherwise only report them.' );
		$this->addOption( 'after', 'Only page IDs above this cursor (default 0).', false, true );
		$this->addOption( 'limit', 'Maximum candidate pages to scan; 0 means no limit (default 0).', false, true );
		$this->addOption( 'all-pages', 'Audit all main-namespace nonredirect pages instead of using backlinks.' );
	}

	public function execute() {
		$services = MediaWikiServices::getInstance();
		$wiki = WikiMap::getCurrentWikiId();
		if ( $wiki !== $this->getOption( 'expected-wiki' ) ) {
			$this->fatalError( 'Wrong wiki; no edits attempted.' );
		}
		$actor = $services->getUserFactory()->newFromName( $this->getOption( 'actor' ) );
		$after = filter_var( $this->getOption( 'after', 0 ), FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 0 ] ] );
		$limit = filter_var( $this->getOption( 'limit', 0 ), FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 0 ] ] );
		if ( !$actor || !$actor->isRegistered() || $after === false || $limit === false ) {
			$this->fatalError( 'Invalid actor or batch range; no edits attempted.' );
		}
		$write = $this->hasOption( 'write' );
		if ( $write && ( $services->getReadOnlyMode()->isReadOnly() ||
			realpath( dirname( ( new ReflectionClass( ArgumentTargetMaintenance::class ) )->getFileName(), 2 ) ) !==
				realpath( dirname( __DIR__ ) ) ) ) {
			$this->fatalError( 'Read-only wiki or mismatched installed code; no edits attempted.' );
		}
		$context = new RequestContext();
		$context->setUser( $actor );
		$runner = new ArgumentTargetMaintenance( $context );
		$report = function ( array $event ): void {
			$this->output( json_encode( $event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ) . "\n" );
		};
		$report( [ 'type' => 'start', 'wiki' => $wiki, 'actor' => $actor->getName(), 'write' => $write ] );
		$stats = $runner->run( $write, $after, $limit, $this->hasOption( 'all-pages' ), $report );
		$report( [ 'type' => 'summary' ] + $stats );
		if ( $stats['skipped'] ) {
			$this->fatalError( 'One or more pages require review; consult the preceding results.' );
		}
	}
}

$maintClass = CanonicalizeArgumentTargets::class;
require_once RUN_MAINTENANCE_IF_MAIN;
