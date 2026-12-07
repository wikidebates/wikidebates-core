<?php

declare( strict_types=1 );

use MediaWiki\Content\TextContent;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Title\Title;

require_once __DIR__ . '/RetiringSemanticPropertySignals.php';
require_once ( getenv( 'MW_INSTALL_PATH' ) ?: dirname( __DIR__, 3 ) ) . '/maintenance/Maintenance.php';

/** Inspect only the earlier audit candidates, not the entire wiki again. */
final class ReviewRetiringSemanticProperties extends Maintenance {
	private const LABELS = [
		'Nom de débat', 'Debate name', "Nom de page d'argument", 'Argument page name',
		"Titre d'argument", 'Argument title', 'Rubrique', 'Section', 'Sujet de débat', 'Debate topic',
		'Domaine', 'Domain', 'Titre de débat', 'Debate title',
	];

	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Read exact public dependency evidence from an existing audit; never modify a page.' );
		$this->addOption( 'report', 'Existing private audit JSONL', true, true );
	}

	private function emit( array $record ): void {
		$this->output( json_encode( $record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE |
			JSON_UNESCAPED_SLASHES ) . "\n" );
	}

	private function source( Title $title, int $id, int $revisionId ): ?array {
		$services = MediaWikiServices::getInstance();
		$permissions = $services->getPermissionManager();
		$anon = $services->getUserFactory()->newAnonymous();
		if ( !$permissions->userCan( 'read', $anon, $title ) ) {
			return null;
		}
		$revision = $services->getRevisionLookup()->getRevisionById( $revisionId );
		if ( !$revision || (int)$revision->getPageId() !== $id ||
			$revision->isDeleted( RevisionRecord::DELETED_TEXT ) ) {
			return null;
		}
		$slots = [];
		foreach ( $revision->getSlotRoles() as $role ) {
			$content = $revision->getContent( $role, RevisionRecord::FOR_PUBLIC );
			if ( !$content ) {
				return null;
			}
			$text = $content instanceof TextContent ? $content->getText() : $content->serialize();
			if ( !is_string( $text ) || !mb_check_encoding( $text, 'UTF-8' ) ) {
				return null;
			}
			$slots[$role] = $text;
		}
		$db = $services->getConnectionProvider()->getPrimaryDatabase();
		$current = $db->newSelectQueryBuilder()->select( [ 'p.page_namespace', 'p.page_title', 'p.page_latest', 'r.rev_deleted' ] )
			->from( 'page', 'p' )->join( 'revision', 'r', 'r.rev_id = p.page_latest AND r.rev_page = p.page_id' )
			->where( [ 'p.page_id' => $id ] )->caller( __METHOD__ )->fetchRow();
		if ( !$current || (int)$current->page_namespace !== $title->getNamespace() ||
			$current->page_title !== $title->getDBkey() || (int)$current->page_latest !== $revisionId ||
			( (int)$current->rev_deleted & RevisionRecord::DELETED_TEXT ) ||
			!$permissions->userCan( 'read', $anon, $title ) ) {
			return null;
		}
		return $slots;
	}

	public function execute() {
		$services = MediaWikiServices::getInstance();
		$db = $services->getConnectionProvider()->getPrimaryDatabase();
		$language = $services->getContentLanguage()->getCode();
		$raw = file_get_contents( $this->getOption( 'report' ) );
		$records = array_map( static fn ( string $line ): array =>
			json_decode( $line, true, 64, JSON_THROW_ON_ERROR ),
			explode( "\n", trim( $raw ) ) );
		$summary = array_pop( $records );
		if ( ( $summary['type'] ?? null ) !== 'summary' || $summary['wiki'] !== $db->getDBname() ||
			$summary['language'] !== $language || !$summary['range_exhausted'] || $summary['start_after'] !== 0 ||
			$summary['errors'] || $summary['nonpublic_or_unavailable'] ) {
			$this->fatalError( 'Report does not describe a completed audit of this wiki' );
		}
		$counts = [ 'reviewed' => 0, 'archive' => 0, 'unavailable' => 0, 'changed_revision' => 0 ];
		foreach ( $records as $record ) {
			if ( $record['type'] !== 'candidate' ) {
				continue;
			}
			$ns = (int)$record['namespace'];
			$syntax = in_array( 'syntax', array_merge( ...array_values( $record['signals'] ) ), true );
			// Also review technical mentions: they may represent aliases or dynamically
			// constructed names. Ordinary prose-only mentions need no source export.
			if ( !$syntax && !in_array( $ns, [ NS_MEDIAWIKI, NS_TEMPLATE, 102, 106, 828, 3200 ], true ) ) {
				continue;
			}
			$row = $db->newSelectQueryBuilder()->select( [ 'page_id', 'page_namespace', 'page_title', 'page_latest' ] )
				->from( 'page' )->where( [ 'page_id' => (int)$record['page_id'] ] )
				->caller( __METHOD__ )->fetchRow();
			if ( !$row || (int)$row->page_namespace !== $ns ) {
				$counts['unavailable']++;
				$this->emit( [ 'type' => 'unavailable', 'page_id' => $record['page_id'] ] );
				continue;
			}
			$title = Title::makeTitle( $ns, $row->page_title );
			$slots = $this->source( $title, (int)$row->page_id, (int)$row->page_latest );
			if ( $slots === null ) {
				$counts['unavailable']++;
				$this->emit( [ 'type' => 'unavailable', 'page_id' => (int)$row->page_id ] );
				continue;
			}
			$changed = (int)$row->page_latest !== (int)$record['revision_id'];
			$counts['changed_revision'] += (int)$changed;
			$counts['reviewed']++;
			$out = [ 'type' => 'review', 'title' => $title->getPrefixedText(), 'page_id' => (int)$row->page_id,
				'revision_id' => (int)$row->page_latest, 'changed_revision' => $changed ];
			if ( in_array( $ns, [ 3200, NS_TEMPLATE, 828 ], true ) ) {
				$out['direct_transclusions'] = (int)$db->newSelectQueryBuilder()->select( 'COUNT(*)' )
					->from( 'templatelinks', 'tl' )->join( 'linktarget', 'lt', 'tl_target_id = lt_id' )
					->where( [ 'lt_namespace' => $ns, 'lt_title' => $row->page_title ] )
					->caller( __METHOD__ )->fetchField();
			}
			if ( $ns === 3200 ) {
				$counts['archive']++;
				$out['nonincludable_namespace'] = in_array( $ns,
					$services->getMainConfig()->get( 'NonincludableNamespaces' ), true );
				if ( $out['nonincludable_namespace'] && !$out['direct_transclusions'] ) {
					$this->emit( $out );
					continue;
				}
			}
			foreach ( $slots as $role => $source ) {
				if ( in_array( $ns, [ 102, 106 ], true ) ) {
					// Complete form and property definitions are needed to distinguish
					// template parameter names from actual property-based autocompletion.
					$out['sources'][$role] = $source;
				} else {
					$lines = explode( "\n", $source );
					$evidence = [];
					foreach ( $lines as $i => $line ) {
						$signals = RetiringSemanticPropertySignals::scan( $line,
							in_array( $ns, [ NS_MEDIAWIKI, NS_TEMPLATE, 828, 3200 ], true ) );
						if ( !$signals ) {
							continue;
						}
						$evidence[] = [ 'line' => $i + 1, 'signals' => $signals, 'text' => mb_substr( $line, 0, 2500 ),
							'truncated' => mb_strlen( $line ) > 2500 ];
					}
					$out['evidence'][$role] = [ 'whole_slot_signals' =>
						RetiringSemanticPropertySignals::scan( $source, $ns !== NS_MAIN ),
						'lines' => array_slice( $evidence, 0, 40 ), 'matching_lines' => count( $evidence ) ];
				}
			}
			$this->emit( $out );
		}
		foreach ( self::LABELS as $label ) {
			$title = Title::makeTitle( 102, $label );
			$row = $db->newSelectQueryBuilder()->select( [ 'page_id', 'page_latest' ] )->from( 'page' )
				->where( [ 'page_namespace' => 102, 'page_title' => $title->getDBkey() ] )
				->caller( __METHOD__ )->fetchRow();
			if ( !$row ) {
				$this->emit( [ 'type' => 'property-definition', 'label' => $label, 'exists' => false ] );
				continue;
			}
			$slots = $this->source( $title, (int)$row->page_id, (int)$row->page_latest );
			$this->emit( [ 'type' => 'property-definition', 'label' => $label, 'exists' => true,
				'revision_id' => (int)$row->page_latest, 'sources' => $slots ] );
		}
		$this->emit( [ 'type' => 'summary', 'language' => $language ] + $counts );
		return $counts['unavailable'] === 0;
	}
}

$maintClass = ReviewRetiringSemanticProperties::class;
require_once RUN_MAINTENANCE_IF_MAIN;
