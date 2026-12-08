<?php

namespace MediaWiki\Extension\Wikidebates;

use MediaWiki\Content\TextContent;
use MediaWiki\Revision\RevisionLookup;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\IReadableDatabase;

/**
 * Conservative inventory of current stored content. Never executes wikitext,
 * fetches remote extracts, edits pages, or emits their source.
 */
final class InterwikiExtractUsageAudit {
	// Exact DB keys, not form names or the still-used article field markers.
	private const LEGACY_TEMPLATES = [
		'See_also_Wikipedia', 'See_also_on_Wikipedia',
		'Voir_aussi_Wikipédia', 'Voir_aussi_Wikipedia',
		'Voir_aussi_sur_Wikipédia', 'Voir_aussi_sur_Wikipedia',
		'Wikipedia_link_hover', 'Survol_de_lien_Wikipédia', 'Survol_de_lien_Wikipedia'
	];

	/**
	 * Detect an obsolete template page even if its own body has no lexical
	 * references. Archive names retain the original template namespace prefix.
	 */
	public static function isLegacyTemplateTitle( string $dbKey, int $namespace, array $archiveNamespaces ): bool {
		if ( $namespace === NS_TEMPLATE ) {
			return in_array( $dbKey, self::LEGACY_TEMPLATES, true );
		}
		if ( !in_array( $namespace, $archiveNamespaces, true ) ) {
			return false;
		}
		$title = Title::newFromText( $dbKey, NS_TEMPLATE );
		return $title && $title->getNamespace() === NS_TEMPLATE &&
			in_array( $title->getDBkey(), self::LEGACY_TEMPLATES, true );
	}

	public static function signals( string $source ): array {
		$withoutComments = preg_replace( '~<!--.*?-->~s', '', $source );
		if ( $withoutComments === null ) {
			throw new \RuntimeException( 'Cannot normalize source' );
		}
		$text = $source . "\n" . html_entity_decode( $withoutComments, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$patterns = [
			'interwiki_extract' => '~(?:interwiki[ _]*extracts?|extrait[ _]*interwiki|extracto[ _]*interwiki|ИзвозМеђувикија|ИзвозИнтервикија|IzvozMeđuvikija|IzvozIntervikija)~iu',
			'legacy_hover_template' => '~(?:survol[ _]+de[ _]+lien[ _]+wikip[eé]dia|wikipedia[ _]+link[ _]+hover)~iu',
			'legacy_wikipedia_banner' => '~(?:see[ _\p{Z}\t]+also[ _\p{Z}\t]+wikipedia|voir[ _\p{Z}\t]+aussi[ _\p{Z}\t]+wikip[eé]dia)~iu',
			// The longer variants are also active *form* names: distinguish
			// explicit template references from normal PageForms links.
			'legacy_wikipedia_banner_variant' => '~(?:\{\{\s*(?:(?:safe)?subst\s*:\s*)?(?:(?:template|mod[eè]le)\s*:\s*)?|(?:template|mod[eè]le)\s*:\s*)(?:see[ _\p{Z}\t]+also[ _\p{Z}\t]+on[ _\p{Z}\t]+wikipedia|voir[ _\p{Z}\t]+aussi[ _\p{Z}\t]+sur[ _\p{Z}\t]+wikip[eé]dia)~iu',
			'dynamic_parser_name' => '~\{\{\s*(?:(?:safe)?subst\s*:\s*)?#\s*(?:[\p{L}_-]+\s*)?\{\{~iu'
		];
		$signals = [];
		foreach ( $patterns as $kind => $pattern ) {
			$match = preg_match( $pattern, $text );
			if ( $match === false ) {
				throw new \RuntimeException( 'Cannot scan source' );
			}
			if ( $match === 1 ) {
				$signals[] = $kind;
			}
		}
		return $signals;
	}

	/**
	 * Compare a second primary page-identity pass with the scanned identities.
	 * A changed page, move, creation or deletion makes this evidence provisional.
	 * This is not a transactional snapshot or a proof about arbitrary dynamic code.
	 */
	public static function scan( IReadableDatabase $db, RevisionLookup $lookup, array $archiveNamespaces,
		array $nonincludableNamespaces, callable $emit, int $batch = 200
	): array {
		if ( $batch < 1 || $batch > 1000 ) {
			throw new \InvalidArgumentException( 'Invalid batch size' );
		}
		$summary = [
			'type' => 'summary', 'pages' => 0, 'slots' => 0, 'active_candidates' => 0,
			'archive_candidates' => 0, 'dynamic_candidates' => 0, 'errors' => 0, 'unreadable' => 0
		];
		$before = self::walkPages( $db, $batch, static function ( $row ) use (
			$lookup, $archiveNamespaces, $nonincludableNamespaces, $emit, &$summary
		): void {
			$summary['pages']++;
			$id = (int)$row->page_id;
			$namespace = (int)$row->page_namespace;
			$archived = in_array( $namespace, $archiveNamespaces, true ) &&
				in_array( $namespace, $nonincludableNamespaces, true );
			$base = [
				'page_id' => $id, 'revision_id' => (int)$row->page_latest, 'namespace' => $namespace,
				'title' => Title::makeTitle( $namespace, $row->page_title )->getPrefixedText(),
				'nonincludable_archive' => $archived
			];
			$direct = false;
			$dynamic = false;
			try {
				$revision = $lookup->getRevisionById( $base['revision_id'] );
				if ( !$revision || (int)$revision->getPageId() !== $id ||
					$revision->isDeleted( RevisionRecord::DELETED_TEXT ) || !$revision->getSlotRoles() ) {
					$summary['unreadable']++;
					$emit( [ 'type' => 'unreadable' ] + $base );
					return;
				}
				foreach ( $revision->getSlotRoles() as $role ) {
					$content = $revision->getContent( $role, RevisionRecord::FOR_PUBLIC );
					if ( !$content ) {
						$summary['unreadable']++;
						$emit( [ 'type' => 'unreadable', 'slot' => $role ] + $base );
						continue;
					}
					$source = $content instanceof TextContent ? $content->getText() : $content->serialize();
					if ( !is_string( $source ) ) {
						throw new \RuntimeException( 'Nonserializable content' );
					}
					$summary['slots']++;
					$signals = self::signals( $source );
					if ( self::isLegacyTemplateTitle( $row->page_title, $namespace, $archiveNamespaces ) ) {
						$signals[] = 'legacy_template_title';
					}
					if ( $signals ) {
						$emit( [ 'type' => 'candidate', 'slot' => $role, 'model' => $content->getModel(),
							'signals' => $signals ] + $base );
						$direct = $direct || (bool)array_diff( $signals, [ 'dynamic_parser_name' ] );
						$dynamic = $dynamic || in_array( 'dynamic_parser_name', $signals, true );
					}
				}
			} catch ( \Throwable $error ) {
				$summary['errors']++;
				$emit( [ 'type' => 'error', 'exception' => get_class( $error ) ] + $base );
			}
			if ( $direct ) {
				$summary[$archived ? 'archive_candidates' : 'active_candidates']++;
			}
			$summary['dynamic_candidates'] += (int)( $dynamic && !$archived );
		} );
		$after = self::walkPages( $db, $batch, static function (): void {} );
		$summary['page_identity_sha256'] = $before;
		$summary['stable_page_identities'] = hash_equals( $before, $after );
		$summary['full_current_scan'] = $summary['stable_page_identities'] &&
			$summary['errors'] === 0 && $summary['unreadable'] === 0;
		$summary['requires_manual_review'] = true;
		return $summary;
	}

	/**
	 * Stored template dependencies complement source scanning (including names
	 * assembled dynamically). Links can lag deferred refreshes: review rather
	 * than treating their presence/absence as a transclusion proof.
	 */
	public static function templateDependencies( IReadableDatabase $db, callable $emit ): int {
		$count = 0;
		$rows = $db->newSelectQueryBuilder()
			->select( [ 'page_id', 'page_latest', 'page_namespace', 'page_title', 'lt_title' ] )
			->from( 'templatelinks' )
			->join( 'linktarget', null, 'lt_id = tl_target_id' )
			->join( 'page', null, 'page_id = tl_from' )
			->where( [
				'lt_namespace' => NS_TEMPLATE,
				'lt_title' => self::LEGACY_TEMPLATES
			] )->orderBy( [ 'page_id', 'lt_title' ] )->caller( __METHOD__ )->fetchResultSet();
		foreach ( $rows as $row ) {
			$namespace = (int)$row->page_namespace;
			$emit( [
				'type' => 'stored_template_dependency',
				'page_id' => (int)$row->page_id,
				'revision_id' => (int)$row->page_latest,
				'namespace' => $namespace,
				'title' => Title::makeTitle( $namespace, $row->page_title )->getPrefixedText(),
				'target' => Title::makeTitle( NS_TEMPLATE, $row->lt_title )->getPrefixedText()
			] );
			$count++;
		}
		return $count;
	}

	private static function walkPages( IReadableDatabase $db, int $batch, callable $visit ): string {
		$hash = hash_init( 'sha256' );
		$after = 0;
		do {
			$rows = $db->newSelectQueryBuilder()
				->select( [ 'page_id', 'page_latest', 'page_namespace', 'page_title' ] )
				->from( 'page' )->where( $db->expr( 'page_id', '>', $after ) )
				->orderBy( 'page_id' )->limit( $batch )->caller( __METHOD__ )->fetchResultSet();
			$count = 0;
			foreach ( $rows as $row ) {
				$after = (int)$row->page_id;
				$count++;
				hash_update( $hash, serialize( [ $after, (int)$row->page_latest,
					(int)$row->page_namespace, $row->page_title ] ) );
				$visit( $row );
			}
		} while ( $count === $batch );
		return hash_final( $hash );
	}
}
