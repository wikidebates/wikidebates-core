<?php

use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphParentNavigation;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReadReview;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore;
use MediaWiki\Maintenance\Maintenance;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\ILoadBalancer;

require_once ( getenv( 'MW_INSTALL_PATH' ) ?: dirname( __DIR__, 3 ) ) . '/maintenance/Maintenance.php';

/**
 * Read-only production diagnostic, also runnable from a private temporary file.
 * No content, graph mutations, cache purges or checkpoint publication.
 */
class DiagnoseParentNavigation extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Inspect the current reviewed parent navigation of one canonical argument.' );
		$this->addOption( 'page', 'Exact current argument title', true, true );
		$this->requireExtension( 'Wikidebates' );
	}

	public function execute() {
		$report = [];
		try {
			$this->inspect( $report );
		} catch ( \Throwable $error ) {
			$report['status'] = 'unavailable';
			$report['error_class'] = get_class( $error );
		}
		$this->output( json_encode( $report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES ) . "\n" );
	}

	private function inspect( array &$report ): void {
		$services = MediaWikiServices::getInstance();
		$language = $services->getContentLanguage()->getCode();
		$report = [ 'language' => $language, 'mediawiki' => MW_VERSION,
			'status' => 'unavailable', 'stage' => 'configuration',
			'reader_enabled' => GraphReadReview::enabled() ];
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
		$control = $db->newSelectQueryBuilder()->select( [
			'wagc_generation', 'wagc_checkpoint', 'wagc_valid_until', 'wagc_contract'
		] )->from( GraphChangeJournal::TABLE )->where( [
			'wagc_namespace' => -1, 'wagc_title' => '', 'wagc_page' => 0
		] )->caller( __METHOD__ )->fetchRow();
		if ( !$control ) {
			return;
		}
		$report['control'] = [
			'epoch' => (int)$control->wagc_generation,
			'checkpoint' => (int)$control->wagc_checkpoint,
			'seconds_remaining' => (int)$control->wagc_valid_until - time(),
			'contract_matches' => $contract !== null && $control->wagc_contract === $contract,
		];
		$report['pending'] = (int)$db->newSelectQueryBuilder()->select( 'COUNT(*)' )
			->from( GraphChangeJournal::TABLE )->where( 'wagc_namespace<>-1' )->caller( __METHOD__ )->fetchField();
		$report['quarantine'] = (bool)$db->newSelectQueryBuilder()->select( 'wagc_namespace' )
			->from( GraphChangeJournal::TABLE )->where( [ 'wagc_namespace' => -2 ] )
			->caller( __METHOD__ )->fetchRow();
		$report['fence_matches'] = $contract !== null && GraphChangeJournal::matchesFence( $db, $contract, time() );
		$report['stage'] = 'subject';
		$title = Title::newFromText( $this->getOption( 'page' ) );
		if ( !$title || !$title->canExist() || $title->isExternal() ||
			$title->getNamespace() !== NS_MAIN || $title->getFragment() !== '' ||
			!$services->getPermissionManager()->userCan( 'read', $services->getUserFactory()->newAnonymous(), $title ) ) {
			return;
		}
		$row = $db->newSelectQueryBuilder()->select( [ 'page_id', 'page_latest', 'page_touched' ] )
			->from( 'page' )->where( [ 'page_namespace' => NS_MAIN, 'page_title' => $title->getDBkey(),
				'page_is_redirect' => 0 ] )->caller( __METHOD__ )->fetchRow();
		if ( !$row ) {
			return;
		}
		$id = (int)$row->page_id;
		$revision = (int)$row->page_latest;
		$report['page_id'] = $id;
		$report['revision_id'] = $revision;
		$report['subject_pending'] = (int)$db->newSelectQueryBuilder()->select( 'COUNT(*)' )
			->from( GraphChangeJournal::TABLE )->where( [ 'wagc_page' => $id, 'wagc_namespace' => NS_MAIN ] )
			->caller( __METHOD__ )->fetchField();
		$staged = $db->newSelectQueryBuilder()->select( [
			'wagp_title', 'wagp_revision', 'wagp_touched', 'wagp_status', 'wagp_valid_until'
		] )->from( GraphStore::PAGES )->where( [ 'wagp_page' => $id ] )->caller( __METHOD__ )->fetchRow();
		$report['projection'] = $staged ? [
			'status' => $staged->wagp_status,
			'title_matches' => $staged->wagp_title === $title->getDBkey(),
			'revision_matches' => (int)$staged->wagp_revision === $revision,
			'touched_matches' => $staged->wagp_touched === $row->page_touched,
			'seconds_remaining' => (int)$staged->wagp_valid_until - time(),
		] : null;
		$report['stage'] = 'fence';
		if ( !$report['reader_enabled'] || !$report['fence_matches'] || $contract === null ) {
			return;
		}
		$report['stage'] = 'navigation';
		$started = hrtime( true );
		$result = GraphParentNavigation::observeCurrentOnPrimary( $db, $id, $title->getDBkey(), $revision,
			$language, $contract );
		$report['navigation'] = [
			'status' => $result['status'],
			'reason' => $result['reason'] ?? null,
			'public_nodes' => $result['current_public_nodes_observed'] ?? null,
			'milliseconds' => round( ( hrtime( true ) - $started ) / 1e6, 2 ),
		];
		if ( $result['status'] === 'candidate' ) {
			$report['status'] = 'available';
			$report['stage'] = 'complete';
		}
	}
}

$maintClass = DiagnoseParentNavigation::class;
require_once RUN_MAINTENANCE_IF_MAIN;
