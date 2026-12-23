<?php

use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\Wikidebates\Bibliography\CorrectionWriter;
use MediaWiki\Extension\Wikidebates\Bibliography\Reconciliation;
use MediaWiki\Extension\Wikidebates\Bibliography\ReferenceIndex;
use MediaWiki\MediaWikiServices;
use MediaWiki\WikiMap\WikiMap;

require_once ( getenv( 'MW_INSTALL_PATH' ) ?: dirname( __DIR__, 3 ) ) . '/maintenance/Maintenance.php';

class ApplyBibliographyCorrections extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->requireExtension( 'Wikidebates' );
		$this->addDescription( 'Apply only explicitly approved bibliography corrections, with normal MediaWiki revisions.' );
		$this->addOption( 'snapshot', 'Original export file.', true, true );
		$this->addOption( 'plan', 'Reviewed plan JSON.', true, true );
		$this->addOption( 'preview', 'Reviewed preview JSON.', true, true );
		$this->addOption( 'approve', 'Exact SHA-256 of the manually approved preview file.', true, true );
		$this->addOption( 'actor', 'Existing registered wiki account name for the edits.', true, true );
		$this->addOption( 'journal', 'New JSON-lines journal file (must not exist).', true, true );
		$this->addOption( 'write', 'Actually save revisions. Without this option, refuse.' );
		$this->addOption( 'limit', 'Maximum approved pages to attempt, 1–500 (default 20).', false, true );
		$this->addOption( 'after', 'Only page IDs strictly greater than this cursor (default 0).', false, true );
	}

	private static function record( $handle, array $event ): void {
		$line = json_encode( $event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ) . "\n";
		if ( fwrite( $handle, $line ) !== strlen( $line ) || !fflush( $handle ) || !fsync( $handle ) ) {
			throw new RuntimeException( 'Journal write failed; stop and inspect before continuing.' );
		}
	}

	public function execute() {
		if ( !$this->hasOption( 'write' ) ) {
			throw new RuntimeException( 'No edits made: --write is required after review of the preview.' );
		}
		// Unlike export/preview, never execute a writer from a separate
		// worktree with mismatching installed extension code.
		$installed = dirname( ( new ReflectionClass( Reconciliation::class ) )->getFileName(), 3 );
		if ( realpath( $installed ) !== realpath( dirname( __DIR__ ) ) ||
			!ReferenceIndex::available( ReferenceIndex::database() ) ) {
			throw new RuntimeException( 'Deploy the matching extension and run its schema update first.' );
		}
		$services = MediaWikiServices::getInstance();
		$language = $services->getContentLanguage()->getCode();
		$wiki = WikiMap::getCurrentWikiId();
		$input = Reconciliation::readJson( $this->getOption( 'snapshot' ) );
		$plan = Reconciliation::readJson( $this->getOption( 'plan' ) );
		$preview = Reconciliation::readJson( $this->getOption( 'preview' ) );
		$approval = $this->getOption( 'approve' );
		$limit = filter_var( $this->getOption( 'limit', 20 ), FILTER_VALIDATE_INT, [
			'options' => [ 'min_range' => 1, 'max_range' => 500 ],
		] );
		$after = filter_var( $this->getOption( 'after', 0 ), FILTER_VALIDATE_INT, [
			'options' => [ 'min_range' => 0 ],
		] );
		if ( $limit === false || $after === false ||
			( $input['data']['wiki'] ?? null ) !== $wiki ||
			( $input['data']['language'] ?? null ) !== $language ) {
			throw new RuntimeException( 'Wrong wiki/language or invalid batch range.' );
		}
		$actions = Reconciliation::approvedActions(
			$input['data'], $input['sha256'], $plan['data'], $plan['sha256'],
			$preview['data'], $preview['sha256'], $approval
		);
		$actor = $services->getUserFactory()->newFromName( $this->getOption( 'actor' ) );
		if ( !$actor || !$actor->isRegistered() ) {
			throw new RuntimeException( 'Use an existing registered account with edit rights; no account is created.' );
		}
		if ( $services->getReadOnlyMode()->isReadOnly() ) {
			throw new RuntimeException( 'Wiki is read-only.' );
		}

		$handle = fopen( $this->getOption( 'journal' ), 'xb' );
		if ( !$handle ) {
			throw new RuntimeException( 'Cannot create journal; no edits attempted.' );
		}
		$attempted = $saved = 0;
		$cursor = $after;
		try {
			self::record( $handle, [
				'type' => 'start', 'wiki' => $wiki, 'actor_id' => $actor->getId(),
				'snapshot_sha256' => $input['sha256'], 'plan_sha256' => $plan['sha256'],
				'preview_sha256' => $approval, 'limit' => $limit, 'after' => $after,
			] );
			foreach ( $actions as $id => $action ) {
				if ( $id <= $after ) {
					continue;
				}
				if ( $attempted >= $limit ) {
					break;
				}
				$attempted++;
				// Journal the intention before touching the page, so an
				// interrupted run can be reconciled with revision history.
				self::record( $handle, [
					'type' => 'attempt', 'id' => $id, 'old_revision' => $action['revision'],
					'old_sha256' => $action['old_sha256'], 'new_sha256' => $action['new_sha256'],
				] );
				$result = CorrectionWriter::apply( $id, $action, $language, $actor, $approval );
				$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
				self::record( $handle, [ 'type' => 'result', 'id' => $id ] + $result );
				$cursor = $id;
				if ( $result['status'] === 'saved_unexpected_content' ) {
					throw new RuntimeException( 'Saved content differs from preview; inspect the recorded revision before continuing.' );
				}
				$saved += (int)( $result['status'] === 'saved' );
				// Process normal post-save hooks (including bibliography
				// indexing) with bounded transaction rounds.
				DeferredUpdates::doUpdates();
				$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
				$this->output( "Page $id: {$result['status']}\n" );
			}
			self::record( $handle, [
				'type' => 'summary', 'attempted' => $attempted, 'saved' => $saved, 'resume_after' => $cursor,
			] );
		} finally {
			fclose( $handle );
		}
		$this->output( "$saved / $attempted pages saved. Resume after page $cursor.\n" );
	}
}

$maintClass = ApplyBibliographyCorrections::class;
require_once RUN_MAINTENANCE_IF_MAIN;
