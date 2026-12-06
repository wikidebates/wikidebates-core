<?php

namespace MediaWiki\Extension\Wikidebates\ArgumentGraph;

use MediaWiki\Content\WikitextContent;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\IDBAccessObject;

/**
 * Independent storage witness for already observed public inputs.
 *
 * A current revision ID alone does not establish immutable content:
 * exceptional maintenance can change a slot or blob in place while
 * RevisionLookup still returns cached data. Compare actual current
 * primary slot/content/text rows with the revision service.
 * No cache invalidation, parsing, storage writes or authority here.
 *
 * Deliberately support only single-main-slot local UTF-8 wikitext,
 * including MW's gzdeflate representation. External stores, legacy
 * encodings, other slot layouts/models and budget excess are unavailable
 * evidence. This does not prove complete parser inputs or dependencies.
 */
final class GraphInputEvidence {
	private const INPUT_LIMIT = 1000;
	private const BLOB_LIMIT = 4194304;

	/** @return array{status:string,text?:string} */
	private static function decodeLocalBlob( object $row ): array {
		if ( !is_string( $row->old_flags ) ) {
			return [ 'status' => 'unsupported-blob-flags' ];
		}
		$flags = explode( ',', $row->old_flags );
		$flags = array_map( static fn ( string $flag ): string => $flag === 'utf8' ? 'utf-8' : $flag, $flags );
		sort( $flags, SORT_STRING );
		if ( $flags !== [ 'utf-8' ] && $flags !== [ 'gzip', 'utf-8' ] ) {
			return [ 'status' => 'unsupported-blob-flags' ];
		}
		if ( (int)$row->raw_size > self::BLOB_LIMIT || !is_string( $row->raw_text ) ) {
			return [ 'status' => 'blob-budget' ];
		}
		$text = $row->raw_text;
		if ( in_array( 'gzip', $flags, true ) ) {
			// SqlBlobStore uses gzdeflate/gzinflate, not gzencode.
			$text = @gzinflate( $text, self::BLOB_LIMIT );
		}
		if ( !is_string( $text ) || strlen( $text ) > self::BLOB_LIMIT ||
			preg_match( '//u', $text ) !== 1 ) {
			return [ 'status' => 'invalid-local-blob' ];
		}
		return [ 'status' => 'decoded', 'text' => $text ];
	}

	private static function compareRecord( ?RevisionRecord $record, object $row, string $text ): string {
		if ( !$record || $record->getId() !== (int)$row->rev_id ||
			$record->getPageId() !== (int)$row->rev_page || $record->getVisibility() !== 0 ||
			$record->getSlotRoles() !== [ SlotRecord::MAIN ] ) {
			return 'revision-service-mismatch';
		}
		$slot = $record->getSlot( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC );
		if ( $slot->getContentId() !== (int)$row->slot_content_id ||
			$slot->getOrigin() !== (int)$row->slot_origin ||
			$slot->getAddress() !== $row->content_address ||
			$slot->getSha1() !== $row->content_sha1 ||
			$slot->getSize() !== (int)$row->content_size ||
			$slot->getModel() !== 'wikitext' ) {
			return 'slot-service-mismatch';
		}
		$content = $record->getContent( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC );
		return $content instanceof WikitextContent && $content->getText() === $text ?
			'agrees' : 'content-service-mismatch';
	}

	/**
	 * Caller supplies current public identity observations from
	 * AnonymousCacheSafety, within the same primary audit transaction.
	 * Do not query nonpublic or missing inputs. Recheck current public
	 * revision metadata in SQL before reading the blob. Return only
	 * fixed status codes keyed by the original observation keys.
	 */
	public static function inspect( IDatabase $db, array $observations, array $parsedHashes = [] ): array {
		$byRevision = $result = [];
		foreach ( $observations as $key => $observation ) {
			if ( ( $observation['status'] ?? null ) !== 'public' ) {
				continue;
			}
			$id = $observation['identity']['pageId'] ?? null;
			$revision = $observation['identity']['revisionId'] ?? null;
			if ( !is_int( $id ) || $id < 1 || !is_int( $revision ) || $revision < 1 ) {
				throw new \InvalidArgumentException( 'Expected observed public revision identity' );
			}
			$byRevision[$revision][$key] = $id;
			$result[$key] = 'missing-current-slot';
		}
		if ( count( $byRevision ) > self::INPUT_LIMIT ) {
			return array_fill_keys( array_keys( $result ), 'input-budget' );
		}
		$lookup = MediaWikiServices::getInstance()->getRevisionLookup();
		foreach ( array_chunk( array_keys( $byRevision ), 100 ) as $chunk ) {
			$rows = [];
			foreach ( $db->newSelectQueryBuilder()->select( [
				'r.rev_id', 'r.rev_page', 's.slot_content_id', 's.slot_origin',
				'sr.role_name', 'cm.model_name', 'c.content_size', 'c.content_sha1', 'c.content_address',
			] )->from( 'revision', 'r' )
				->join( 'page', 'p', 'p.page_id=r.rev_page AND p.page_latest=r.rev_id' )
				->leftJoin( 'slots', 's', 's.slot_revision_id=r.rev_id' )
				->leftJoin( 'slot_roles', 'sr', 'sr.role_id=s.slot_role_id' )
				->leftJoin( 'content', 'c', 'c.content_id=s.slot_content_id' )
				->leftJoin( 'content_models', 'cm', 'cm.model_id=c.content_model' )
				->where( [ 'r.rev_id' => $chunk, 'r.rev_deleted' => 0 ] )
				->caller( __METHOD__ )->fetchResultSet() as $row ) {
				$rows[(int)$row->rev_id][] = $row;
			}
			$byBlob = [];
			foreach ( $rows as $revision => $slots ) {
				$row = $slots[0];
				$keys = [];
				foreach ( $byRevision[$revision] as $key => $id ) {
					if ( (int)$row->rev_page === $id ) {
						$keys[] = $key;
					}
				}
				if ( !$keys ) {
					continue;
				}
				$status = 'unsupported-slot-layout';
				if ( count( $slots ) === 1 && $row->role_name === SlotRecord::MAIN ) {
					$status = 'unsupported-content-model';
					if ( $row->model_name === 'wikitext' ) {
						$status = 'unsupported-content-address';
						if ( is_string( $row->content_address ) &&
							preg_match( '/\Att:([1-9][0-9]*)\z/D', $row->content_address, $match ) &&
							(string)(int)$match[1] === $match[1] ) {
							$status = 'blob-budget';
							if ( $row->content_size !== null && (int)$row->content_size >= 0 &&
								(int)$row->content_size <= self::BLOB_LIMIT ) {
								$status = 'missing-local-blob';
								$byBlob[(int)$match[1]][] = [ $row, $keys ];
							}
						}
					}
				}
				foreach ( $keys as $key ) {
					$result[$key] = $status;
				}
			}
			// Bound transfer size and inflation. Oversized rows are not
			// transferred to PHP just to reject them.
			foreach ( array_chunk( array_keys( $byBlob ), 8 ) as $blobIds ) {
				foreach ( $db->newSelectQueryBuilder()->select( [
					'old_id', 'old_flags', 'raw_size' => 'LENGTH(old_text)',
					'raw_text' => 'CASE WHEN LENGTH(old_text)<=' . self::BLOB_LIMIT . ' THEN old_text ELSE NULL END',
				] )->from( 'text' )->where( [ 'old_id' => $blobIds ] )
					->caller( __METHOD__ )->fetchResultSet() as $blob ) {
					$decoded = self::decodeLocalBlob( $blob );
					foreach ( $byBlob[(int)$blob->old_id] as [ $row, $keys ] ) {
						$status = $decoded['status'];
						if ( $status === 'decoded' ) {
							$text = $decoded['text'];
							$status = 'content-digest-mismatch';
							if ( strlen( $text ) === (int)$row->content_size &&
								is_string( $row->content_sha1 ) &&
								SlotRecord::base36Sha1( $text ) === $row->content_sha1 ) {
								$record = $lookup->getRevisionById( (int)$row->rev_id, IDBAccessObject::READ_LATEST );
								$status = self::compareRecord( $record, $row, $text );
							}
						}
						foreach ( $keys as $key ) {
							// The parse witness contains the distinct SHA-256
							// hashes actually passed to the parser for this
							// input, potentially from several sources.
							$expected = $parsedHashes[$key] ?? null;
							$result[$key] = $status === 'agrees' && $expected !== null &&
								( count( $expected ) !== 1 || !isset( $expected[hash( 'sha256', $text )] ) ) ?
								'parsed-text-mismatch' : $status;
						}
					}
				}
			}
		}
		return $result;
	}
}
