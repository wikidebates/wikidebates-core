<?php

use MediaWiki\Content\WikitextContent;
use MediaWiki\Extension\Wikidebates\Bibliography\Reconciliation;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\WikiMap\WikiMap;
use Wikimedia\Rdbms\IDBAccessObject;

require_once ( getenv( 'MW_INSTALL_PATH' ) ?: dirname( __DIR__, 3 ) ) . '/maintenance/Maintenance.php';
// Support a separate read-only worktree without deploying the new extension.
foreach ( [
	\MediaWiki\Extension\Wikidebates\TemplateSyntax::class => '/src/TemplateSyntax.php',
	\MediaWiki\Extension\Wikidebates\Bibliography\ReferenceExtractor::class => '/src/Bibliography/ReferenceExtractor.php',
	Reconciliation::class => '/src/Bibliography/Reconciliation.php',
	\MediaWiki\Extension\Wikidebates\Bibliography\ReferenceAuthorAudit::class => '/src/Bibliography/ReferenceAuthorAudit.php',
] as $class => $file ) {
	if ( !class_exists( $class, false ) ) {
		require_once dirname( __DIR__ ) . $file;
	}
}

class PreviewBibliographyCorrections extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->requireExtension( 'Wikidebates' );
		$this->addDescription( 'Simulate a reviewed bibliography plan; never save wiki pages.' );
		$this->addOption( 'snapshot', 'Original export file.', true, true );
		$this->addOption( 'plan', 'Plan referring to the exact export SHA-256.', true, true );
		$this->addOption( 'output', 'New preview report JSON.', true, true );
	}

	public function execute() {
		$services = MediaWikiServices::getInstance();
		$input = Reconciliation::readJson( $this->getOption( 'snapshot' ) );
		$plan = Reconciliation::readJson( $this->getOption( 'plan' ) );
		$snapshot = $input['data'];
		$language = $services->getContentLanguage()->getCode();
		$output = $this->getOption( 'output' );
		if ( ( $snapshot['wiki'] ?? null ) !== WikiMap::getCurrentWikiId() ||
			( $snapshot['language'] ?? null ) !== $language || file_exists( $output ) ) {
			$this->fatalError( 'Wrong wiki/language or output already exists.' );
		}
		$actions = Reconciliation::plan( $snapshot, $input['sha256'], $plan['data'] );
		$factory = $services->getWikiPageFactory();
		$lookup = $services->getRevisionLookup();
		$permissions = $services->getPermissionManager();
		$anonymous = $services->getUserFactory()->newAnonymous();
		$report = [];
		foreach ( $actions as $id => $action ) {
			$page = $factory->newFromID( $id );
			$rev = $page ? $lookup->getRevisionByTitle( $page->getTitle(), 0, IDBAccessObject::READ_LATEST ) : null;
			if ( !$page || $page->getTitle()->getNamespace() !== NS_MAIN ||
				!$permissions->userCan( 'read', $anonymous, $page->getTitle() ) ||
				!$rev || (int)$rev->getPageId() !== $id || (int)$rev->getId() !== $action['revision'] ||
				$rev->getVisibility() !== 0 ) {
				$report[] = [ 'id' => $id, 'status' => 'stale_or_unavailable' ];
				continue;
			}
			$content = $rev->getContent( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC );
			if ( !$content instanceof WikitextContent ) {
				$report[] = [ 'id' => $id, 'status' => 'not_wikitext' ];
				continue;
			}
			try {
				$preview = Reconciliation::rewrite( $content->getText(), $language, $action['rules'] );
				$report[] = [
					'id' => $id, 'revision' => $action['revision'], 'status' => 'ready',
					'old_sha256' => hash( 'sha256', $content->getText() ),
					'new_sha256' => hash( 'sha256', $preview['text'] ),
					'occurrences' => $preview['occurrences'],
					'rules' => $action['rules'],
				];
			} catch ( RuntimeException $e ) {
				$report[] = [ 'id' => $id, 'status' => 'refused', 'reason' => $e->getMessage() ];
			}
		}
		Reconciliation::writeJson( $output, [
			'version' => Reconciliation::VERSION, 'wiki' => WikiMap::getCurrentWikiId(),
			'snapshot_sha256' => $input['sha256'], 'plan_sha256' => $plan['sha256'],
			'pages' => $report,
		] );
		$ready = count( array_filter( $report, static fn ( array $row ): bool => $row['status'] === 'ready' ) );
		$this->output( "$ready / " . count( $report ) . " pages can be changed. No wiki page was edited.\n" );
	}
}

$maintClass = PreviewBibliographyCorrections::class;
require_once RUN_MAINTENANCE_IF_MAIN;
