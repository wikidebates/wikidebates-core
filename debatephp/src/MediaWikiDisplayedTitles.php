<?php

namespace MediaWiki\Extension\DebatePHP;

use MediaWiki\Extension\Wikidebates\ArgumentCandidates;
use MediaWiki\Extension\Wikidebates\ArgumentTitleUpdate;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\Parser;
use MediaWiki\Title\Title;

/** Read-only redirect resolution at parse/map rendering time, never per ordinary HTTP cache hit. */
final class MediaWikiDisplayedTitles {
	private static function literal( string $name ): bool {
		return ArgumentTitleUpdate::safeLabel( $name ) && preg_match( '//u', $name ) === 1 &&
			!preg_match( '/[\p{C}\x{27EC}\x{27ED}]/u', $name );
	}

	private static function key( string $raw ): ?string {
		if ( !self::literal( $raw ) ) {
			return null;
		}
		$title = ArgumentCandidates::title( $raw );
		return $title ? $title->getDBkey() : null;
	}

	public static function resolve( Parser $parser, array $columns ): array {
		$output = $parser->getOutput();
		return AutomaticArgumentTitles::resolve( $columns, self::key(...),
			self::lookup(...),
			static function ( string $name, int $id, int $revision ) use ( $parser, $output ): void {
				$title = Title::makeTitle( NS_MAIN, $name );
				if ( !$title->equals( $parser->getTitle() ) ) {
					// Only actual redirect paths, never the ordinary direct children.
					// A missing endpoint is also a dependency (native creation invalidation).
					$output->addTemplate( $title, $id, $revision );
				}
			}, static function () use ( $output ): void {
				$output->updateCacheExpiry( 0 );
			} );
	}

	private static function lookup( array $keys, bool $redirectsOnly ): array {
		$services = MediaWikiServices::getInstance();
		$db = $services->getConnectionProvider()->getPrimaryDatabase();
		$query = $db->newSelectQueryBuilder()
			->select( [ 'page_id', 'page_namespace', 'page_title', 'page_latest', 'page_is_redirect',
				'page_content_model', 'rev_deleted', 'rd_from', 'rd_namespace', 'rd_title', 'rd_interwiki', 'rd_fragment' ] )
			->from( 'page' )
			->leftJoin( 'revision', null, 'rev_id = page_latest AND rev_page = page_id' )
			->leftJoin( 'redirect', null, 'rd_from = page_id' )
			->where( [ 'page_namespace' => NS_MAIN, 'page_title' => $keys ] );
		if ( $redirectsOnly ) {
			$query->andWhere( [ 'page_is_redirect' => 1 ] );
		}
		$rows = $query->caller( __METHOD__ )->fetchResultSet();
		$anon = $services->getUserFactory()->newAnonymous();
		$permissions = $services->getPermissionManager();
		$result = [];
		foreach ( $rows as $row ) {
			$name = (string)$row->page_title;
			$title = Title::newFromRow( $row );
			$result[$name] = [ 'status' => 'uncertain' ];
			if ( !$title || (int)$row->page_id < 1 || (int)$row->page_latest < 1 ||
				!isset( $row->rev_deleted ) || (int)$row->rev_deleted !== 0 ||
				!$permissions->userCan( 'read', $anon, $title ) ) {
				continue;
			}
			$entry = [ 'id' => (int)$row->page_id, 'revision' => (int)$row->page_latest ];
			if ( !(int)$row->page_is_redirect ) {
				// A public local page is sufficient for a label; this does not
				// certify that it is an editorially valid argument or change the link.
				$label = $title->getText();
				$result[$name] = $entry + [ 'status' => 'direct', 'label' => self::literal( $label ) ? $label : null ];
				continue;
			}
			// An incomplete redirect table row is not a certified missing page.
			if ( !isset( $row->rd_from, $row->rd_namespace, $row->rd_title ) ) {
				continue;
			}
			$target = null;
			if ( (int)$row->rd_namespace === NS_MAIN && (string)$row->rd_interwiki === '' &&
				(string)$row->rd_fragment === '' ) {
				$target = self::key( (string)$row->rd_title );
				if ( $target !== (string)$row->rd_title ) {
					$target = null;
				}
			}
			$result[$name] = $entry + [ 'status' => 'redirect', 'target' => $target ];
		}
		return $result;
	}
}
