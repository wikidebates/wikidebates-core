<?php

use MediaWiki\Maintenance\Maintenance;
use MediaWiki\MediaWikiServices;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Title\Title;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReadReview;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRecentDebates;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphTraversal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\RelationRows;
use MediaWiki\Extension\Wikidebates\RecentDebateChanges;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\ILoadBalancer;

require_once ( getenv( 'MW_INSTALL_PATH' ) ?: dirname( __DIR__, 3 ) ) . '/maintenance/Maintenance.php';

/**
 * Read-only graph diagnostic. Can be run from a private temporary file
 * against the already installed Core, without deploying new runtime PHP.
 * Never writes a graph row, checkpoint, cache file, revision or configuration.
 */
class DiagnoseRecentDebateChanges extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Inspect one native recent-contribution panel without emitting revision content.' );
		$this->addOption( 'page', 'Exact canonical debate title', true, true );
		$this->requireExtension( 'Wikidebates' );
	}

	public function execute() {
		$report = [];
		try {
			$this->inspect( $report );
		} catch ( \Throwable $error ) {
			// No database exception message, title, raw SQL or private hash.
			$report['error_class'] = get_class( $error );
			$report['status'] = 'unavailable';
		}
		$this->output( json_encode( $report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES ) . "\n" );
	}

	private function inspect( array &$report ): void {
		$services = MediaWikiServices::getInstance();
		$language = $services->getContentLanguage()->getCode();
		$registry = ExtensionRegistry::getInstance();
		$report = [ 'language' => $language, 'mediawiki' => MW_VERSION,
			'status' => 'unavailable', 'stage' => 'runtime',
			'smw_loaded' => $registry->isLoaded( 'SemanticMediaWiki' ),
			'srf_loaded' => $registry->isLoaded( 'SemanticResultFormats' ),
			'sesp_loaded' => $registry->isLoaded( 'SemanticExtraSpecialProperties' ),
			'maps_loaded' => $registry->isLoaded( 'Maps' ),
			'native_reader_present' => method_exists( RecentDebateChanges::class, 'queryNativeRecentChanges' ) ];
		if ( !in_array( $language, [ 'fr', 'en' ], true ) || !$report['native_reader_present'] ||
			!class_exists( GraphReadReview::class ) ) {
			return;
		}
		$report['reader_enabled'] = GraphReadReview::enabled();
		$contract = GraphReadReview::configuredContract( $language );
		$report['configured_contract_valid'] = $contract !== null;
		$report['stage'] = 'primary';
		$db = $services->getDBLoadBalancer()->getConnection(
			ILoadBalancer::DB_PRIMARY, [], false, ILoadBalancer::CONN_TRX_AUTOCOMMIT );
		if ( $db->getType() !== 'mysql' || $db->getReferenceRole() !== ILoadBalancer::DB_PRIMARY ||
			$db->trxLevel() || $db->getFlag( IDatabase::DBO_TRX ) ) {
			return;
		}
		$report['stage'] = 'control';
		$now = time();
		$control = $db->newSelectQueryBuilder()->select( [
			'wagc_generation', 'wagc_checkpoint', 'wagc_valid_until', 'wagc_contract'
		] )->from( GraphChangeJournal::TABLE )->where( [
			'wagc_namespace' => -1, 'wagc_title' => '', 'wagc_page' => 0
		] )->caller( __METHOD__ )->fetchRow();
		if ( !$control ) {
			return;
		}
		$epoch = (int)$control->wagc_generation;
		$report['control'] = [
			'epoch' => $epoch, 'checkpoint' => (int)$control->wagc_checkpoint,
			'seconds_remaining' => (int)$control->wagc_valid_until - $now,
			'contract_present' => is_string( $control->wagc_contract ) && $control->wagc_contract !== '',
			'contract_matches' => $contract !== null && $control->wagc_contract === $contract
		];
		$report['pending'] = (int)$db->newSelectQueryBuilder()->select( 'COUNT(*)' )
			->from( GraphChangeJournal::TABLE )->where( 'wagc_namespace<>-1' )->caller( __METHOD__ )->fetchField();
		$report['stage'] = 'fence';
		$report['fence_matches'] = $contract !== null && GraphChangeJournal::matchesFence( $db, $contract, time() );
		if ( !$report['reader_enabled'] || !$report['fence_matches'] || $epoch < 1 ) {
			return;
		}
		$report['stage'] = 'root';
		$title = Title::newFromText( $this->getOption( 'page' ) );
		if ( !$title || !$title->canExist() || $title->isExternal() ||
			$title->getNamespace() !== NS_MAIN || $title->getFragment() !== '' ||
			!$services->getPermissionManager()->userCan( 'read', $services->getUserFactory()->newAnonymous(), $title ) ) {
			return;
		}
		$root = $db->newSelectQueryBuilder()->select( [ 'page_id', 'page_latest', 'page_touched' ] )
			->from( 'page' )->where( [ 'page_namespace' => NS_MAIN, 'page_title' => $title->getDBkey(),
				'page_is_redirect' => 0 ] )->caller( __METHOD__ )->fetchRow();
		if ( !$root ) {
			return;
		}
		$method = new ReflectionMethod( RecentDebateChanges::class, 'queryNativeRecentChanges' );
		// Older deployed versions have no optional internal diagnostic. Check
		// the first bounded stages with exactly the deployed reader's budgets.
		if ( $method->getNumberOfParameters() === 2 ) {
			$report['stage'] = 'descendants';
			$walk = GraphTraversal::walk( $db, (int)$root->page_id, 'down', 10000, $contract, time(), false, $epoch );
			$report['descendants'] = [ 'status' => $walk['status'], 'reason' => $walk['reason'] ?? null ];
			if ( $walk['status'] !== 'candidate' || $walk['nodes'][(int)$root->page_id]['kind'] !== RelationRows::DEBATE ) {
				return;
			}
			$report['descendants']['count'] = count( $walk['nodes'] ) - 1;
			$report['stage'] = 'root-proof';
			$proof = GraphRecentDebates::observeOnPrimary( $db, $services, [
				[ 'id' => (int)$root->page_id, 'title' => $title->getDBkey(),
					'revision' => (int)$root->page_latest, 'touched' => (string)$root->page_touched ]
			], $language, $contract, $epoch );
			$report['root_proof'] = [ 'status' => $proof['status'], 'reason' => $proof['reason'] ?? null ];
			if ( $proof['status'] !== 'candidate' ) {
				return;
			}
		}
		$report['stage'] = 'native-query';
		$started = hrtime( true );
		$diagnostic = [];
		$result = $method->getNumberOfParameters() === 3
			? $method->invokeArgs( null, [ $title, 100, &$diagnostic ] )
			: $method->invoke( null, $title, 100 );
		$report['native_query'] = $diagnostic ?: [
			'status' => is_array( $result ) ? 'available' : 'unavailable',
			'count' => is_array( $result ) ? count( $result ) : null,
			'milliseconds' => round( ( hrtime( true ) - $started ) / 1e6, 2 )
		];
		$report['status'] = is_array( $result ) ? 'available' : 'unavailable';
		$report['stage'] = $report['status'] === 'available' ? 'complete' : ( $diagnostic['stage'] ?? 'native-query' );
	}
}

$maintClass = DiagnoseRecentDebateChanges::class;
require_once RUN_MAINTENANCE_IF_MAIN;
