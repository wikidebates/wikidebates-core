<?php

declare( strict_types=1 );

use MediaWiki\Content\TextContent;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Title\Title;

require_once __DIR__ . '/RetiringSemanticPropertySignals.php';
require_once ( getenv( 'MW_INSTALL_PATH' ) ?: dirname( __DIR__, 3 ) ) . '/maintenance/Maintenance.php';

/** Read current public revision slots only. No parser, SMW query, save or purge. */
final class AuditRetiringSemanticProperties extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Inventory possible consumers of the four redundant semantic properties and the English form label.' );
		$this->addOption( 'additional-only', 'Scan only the additionally discovered Domaine/Domain and debate title labels' );
		$this->addOption( 'after', 'Resume after page ID (default 0)', false, true );
		$this->addOption( 'through', 'Fixed inclusive upper page ID (default current maximum)', false, true );
		$this->addOption( 'limit', 'Maximum pages in this invocation (default 500)', false, true );
	}

	private function emit( array $record ): void {
		$this->output( json_encode( $record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE |
			JSON_UNESCAPED_SLASHES ) . "\n" );
	}

	public function execute() {
		$services = MediaWikiServices::getInstance();
		$language = $services->getContentLanguage()->getCode();
		if ( !in_array( $language, [ 'fr', 'en' ], true ) ) {
			$this->fatalError( 'Only the audited FR and EN wikis are supported' );
		}
		$db = $services->getConnectionProvider()->getPrimaryDatabase();
		$lookup = $services->getRevisionLookup();
		$permissions = $services->getPermissionManager();
		$anon = $services->getUserFactory()->newAnonymous();
		$after = (int)$this->getOption( 'after', 0 );
		$limit = (int)$this->getOption( 'limit', 500 );
		$upper = $this->hasOption( 'through' ) ? (int)$this->getOption( 'through' ) :
			(int)$db->newSelectQueryBuilder()->select( 'MAX(page_id)' )->from( 'page' )
				->caller( __METHOD__ )->fetchField();
		if ( $after < 0 || $upper < $after || $limit < 1 || $limit > 100000 ) {
			$this->fatalError( 'Invalid scan bounds' );
		}
		$summary = [
			'type' => 'summary', 'language' => $language, 'wiki' => $db->getDBname(),
			'start_after' => $after, 'through' => $upper, 'pages' => 0, 'public_slots' => 0,
			'nonpublic_or_unavailable' => 0, 'errors' => 0, 'candidate_pages' => 0, 'signals' => [],
		];
		$additionalOnly = $this->hasOption( 'additional-only' );
		$summary['additional_only'] = $additionalOnly;
		$exhausted = false;
		while ( $summary['pages'] < $limit && $after < $upper ) {
			$rows = $db->newSelectQueryBuilder()->select( [
				'page_id', 'page_namespace', 'page_title', 'page_latest',
			] )->from( 'page' )->where( [
				$db->expr( 'page_id', '>', $after ), $db->expr( 'page_id', '<=', $upper ),
			] )->orderBy( 'page_id' )->limit( min( 200, $limit - $summary['pages'] ) )
				->caller( __METHOD__ )->fetchResultSet();
			$found = 0;
			foreach ( $rows as $row ) {
				$found++;
				$after = (int)$row->page_id;
				$summary['pages']++;
				$ns = (int)$row->page_namespace;
				$revId = (int)$row->page_latest;
				try {
					$title = Title::makeTitle( $ns, $row->page_title );
					$rev = $lookup->getRevisionById( $revId );
					if ( !$permissions->userCan( 'read', $anon, $title ) || !$rev ||
						(int)$rev->getPageId() !== $after || $rev->isDeleted( RevisionRecord::DELETED_TEXT ) ) {
						$summary['nonpublic_or_unavailable']++;
						continue;
					}
					$technical = in_array( $ns, [ NS_MEDIAWIKI, NS_TEMPLATE, NS_HELP, NS_PROJECT, 102, 106, 828 ], true );
					$matches = [];
					$titleSignals = RetiringSemanticPropertySignals::scan( $title->getText(), $technical, $additionalOnly );
					if ( $titleSignals ) {
						$matches['title'] = $titleSignals;
					}
					foreach ( $rev->getSlotRoles() as $role ) {
						$content = $rev->getContent( $role, RevisionRecord::FOR_PUBLIC );
						if ( !$content ) {
							$summary['nonpublic_or_unavailable']++;
							continue;
						}
						$source = $content instanceof TextContent ? $content->getText() : $content->serialize();
						if ( !is_string( $source ) || !mb_check_encoding( $source, 'UTF-8' ) ) {
							$summary['errors']++;
							continue;
						}
						$summary['public_slots']++;
						$signals = RetiringSemanticPropertySignals::scan( $source, $technical, $additionalOnly );
						if ( $signals ) {
							$matches['slot:' . $role] = $signals;
						}
					}
					if ( !$matches ) {
						continue;
					}
					// Before emitting a public title, ensure the selected current
					// revision, identity and visibility still match the primary.
					$live = $db->newSelectQueryBuilder()
						->select( [ 'p.page_namespace', 'p.page_title', 'p.page_latest', 'r.rev_deleted' ] )
						->from( 'page', 'p' )->join( 'revision', 'r', 'r.rev_id = p.page_latest AND r.rev_page = p.page_id' )
						->where( [ 'p.page_id' => $after ] )->caller( __METHOD__ )->fetchRow();
					if ( !$live || (int)$live->page_namespace !== $ns || $live->page_title !== $row->page_title ||
						(int)$live->page_latest !== $revId ||
						( (int)$live->rev_deleted & RevisionRecord::DELETED_TEXT ) ||
						!$permissions->userCan( 'read', $anon, $title ) ) {
						$summary['nonpublic_or_unavailable']++;
						continue;
					}
					$summary['candidate_pages']++;
					foreach ( $matches as $signals ) {
						foreach ( $signals as $family => $kind ) {
							$key = $family . ':' . $kind;
							$summary['signals'][$key] = ( $summary['signals'][$key] ?? 0 ) + 1;
						}
					}
					$this->emit( [ 'type' => 'candidate', 'page_id' => $after, 'revision_id' => $revId,
						'namespace' => $ns, 'title' => $title->getPrefixedText(), 'signals' => $matches ] );
				} catch ( Throwable $e ) {
					$summary['errors']++;
					$this->emit( [ 'type' => 'error', 'page_id' => $after, 'class' => get_class( $e ) ] );
				}
			}
			if ( !$found ) {
				$exhausted = true;
				break;
			}
		}
		$summary['resume_after'] = $after;
		$summary['range_exhausted'] = $exhausted || $after >= $upper;
		$summary['scope'] = 'Lexical public current slots; no source text or values exported. Not an atomic snapshot. Dynamic property names, aliases and unexecuted syntax require separate review.';
		$this->emit( $summary );
		return $summary['errors'] === 0;
	}
}

$maintClass = AuditRetiringSemanticProperties::class;
require_once RUN_MAINTENANCE_IF_MAIN;
