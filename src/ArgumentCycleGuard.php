<?php

namespace MediaWiki\Extension\Wikidebates;

use MediaWiki\Content\WikitextContent;
use MediaWiki\Context\IContextSource;
use MediaWiki\EditPage\EditPage;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\IDBAccessObject;

/** Check newly introduced literal argument edges, not unchanged editorial content. */
final class ArgumentCycleGuard {
	private const MAX_TITLES = 250;
	private const MAX_EDGES = 1500;

	private static function targets( string $text, array $config ): ?array {
		$targets = [];
		foreach ( $config['types'] as $role => $map ) {
			if ( $map['order'] !== 'argument' ) {
				continue;
			}
			$list = AutoParentLink::relationTargets( $text, $role, $config );
			if ( $list === null ) {
				return null;
			}
			foreach ( $list as $name ) {
				// A string prefix avoids PHP's numeric array-key coercion.
				$targets['t:' . $name] = $name;
			}
		}
		return $targets;
	}

	private static function isArgument( string $text, array $config ): bool {
		// Also recognize a broken canonical opener so a newly malformed list
		// cannot bypass validation just because the strict scanner returns null.
		if ( preg_match( '/^\s*\{\{\s*' . preg_quote( $config['argumentTemplate'], '/' )
			. '(?=[\s|}]|$)/u', $text ) ) {
			return true;
		}
		$root = TemplateSyntax::parse( $text );
		return $root !== null && $root['name'] === $config['argumentTemplate'];
	}

	/** A title can be encountered through several independent redirect chains. */
	private static function observe( array &$observed, string $key, ?array $identity ): bool {
		$key = 't:' . $key;
		if ( array_key_exists( $key, $observed ) ) {
			return $observed[$key] === $identity;
		}
		$observed[$key] = $identity;
		return true;
	}

	/**
	 * Recheck the public identities consulted during a successful traversal
	 * in one primary read. This also covers intermediate redirects and
	 * previously missing terminals, not only the argument revisions.
	 * This is a drift check, not a transactional graph lock: it cannot
	 * rule out later changes or a database transaction's older snapshot.
	 */
	private static function observationsMatch( array $observed ): bool {
		if ( !$observed ) {
			return true;
		}
		$db = MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase();
		$rows = $db->newSelectQueryBuilder()
			->select( [ 'page_title', 'page_id', 'page_latest', 'rev_deleted' ] )
			->from( 'page' )
			->leftJoin( 'revision', null, [ 'rev_id = page_latest', 'rev_page = page_id' ] )
			->where( [
				'page_namespace' => NS_MAIN,
				'page_title' => array_map( static fn( string $key ): string => substr( $key, 2 ),
					array_keys( $observed ) ),
			] )
			->caller( __METHOD__ )->fetchResultSet();
		foreach ( $rows as $row ) {
			$key = 't:' . $row->page_title;
			if ( ( $observed[$key] ?? null ) !== [
				'id' => (int)$row->page_id, 'revision' => (int)$row->page_latest,
			] || $row->rev_deleted === null || (int)$row->rev_deleted !== 0 ) {
				return false;
			}
			unset( $observed[$key] );
		}
		// Missing observations must still be missing; any remaining
		// existing observation means a title or page identity disappeared.
		foreach ( $observed as $identity ) {
			if ( $identity !== null ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Read-only reachability test for the effective proposed graph. Both roles
	 * share one graph: changing a justification into an objection does not add
	 * a new directed edge. Missing leaves are allowed, but a missing leaf with
	 * the edited page's title (including via a redirect) is a cycle on creation.
	 *
	 * This check is bounded and fail-closed for new edges. It does not claim
	 * global serialization against concurrent edits, moves or low-level writers.
	 */
	public static function validate(
		IContextSource $context, Title $subject, ?string $before, string $after, array $config
	): string {
		if ( $subject->getNamespace() !== NS_MAIN || $after === $before || !self::isArgument( $after, $config ) ) {
			return 'ok';
		}
		$new = self::targets( $after, $config );
		if ( $new === null ) {
			return 'unverified';
		}
		$old = $before === null ? [] : ( self::targets( $before, $config ) ?? [] );
		$added = array_diff_key( $new, $old );
		if ( !$added ) {
			return 'ok';
		}

		$resolved = [];
		$observed = [];
		$edges = 0;
		$resolve = static function ( string $name ) use ( $context, $config, &$resolved, &$observed, &$edges ): array {
			if ( ++$edges > self::MAX_EDGES ) {
				return [ 'status' => 'budget' ];
			}
			$title = ArgumentCandidates::title( $name );
			if ( !$title ) {
				return [ 'status' => 'invalid' ];
			}
			$key = 't:' . $title->getDBkey();
			if ( !isset( $resolved[$key] ) ) {
				if ( count( $resolved ) >= self::MAX_TITLES ) {
					return [ 'status' => 'budget' ];
				}
				// Request the public trace contract: restricted revisions or
				// redirects must not be used to establish a safe graph.
				$trace = [];
				$item = ArgumentCandidates::resolveArgument(
					$context, $title, $config, IDBAccessObject::READ_LATEST, $trace
				);
				foreach ( $trace as $step ) {
					if ( !self::observe( $observed, $step['title'], [
						'id' => $step['id'], 'revision' => $step['revision'],
					] ) ) {
						return [ 'status' => 'changed' ];
					}
				}
				if ( $item['status'] === 'missing' &&
					!self::observe( $observed, $item['title']->getDBkey(), null ) ) {
					return [ 'status' => 'changed' ];
				}
				$resolved[$key] = $item;
			}
			return $resolved[$key];
		};
		$identity = static function ( array $record ): ?string {
			return match ( $record['status'] ) {
				'argument' => 'p:' . $record['revision']->getPageId(),
				'missing' => 't:' . $record['title']->getDBkey(),
				default => null,
			};
		};

		// Resolve old edges only when the literal list introduces a new target.
		// Canonicalization through an alias preserves the same edge and must
		// not trigger an expensive traversal of an already attached branch.
		$oldIdentities = [];
		foreach ( $old as $name ) {
			$item = $resolve( $name );
			if ( in_array( $item['status'], [ 'budget', 'changed' ], true ) ) {
				return $item['status'];
			}
			$key = $identity( $item );
			if ( $key !== null ) {
				$oldIdentities[$key] = true;
			}
		}
		$pending = [];
		foreach ( $added as $name ) {
			$item = $resolve( $name );
			$key = $identity( $item );
			if ( $key !== null && isset( $oldIdentities[$key] ) ) {
				continue;
			}
			if ( ArgumentCandidates::title( $name )?->equals( $subject ) ||
				( $item['title'] ?? null )?->equals( $subject ) ) {
				return 'cycle';
			}
			if ( $item['status'] === 'argument' ) {
				$pending[] = $item;
			} elseif ( $item['status'] !== 'missing' ) {
				return in_array( $item['status'], [ 'budget', 'changed' ], true ) ? $item['status'] : 'unverified';
			}
		}

		$seen = [];
		while ( $pending ) {
			$item = array_pop( $pending );
			$id = $item['revision']->getPageId();
			if ( isset( $seen[$id] ) ) {
				continue;
			}
			$seen[$id] = true;
			$targets = self::targets( $item['content']->getText(), $config );
			if ( $targets === null ) {
				return 'unverified';
			}
			foreach ( $targets as $name ) {
				if ( ArgumentCandidates::title( $name )?->equals( $subject ) ) {
					return 'cycle';
				}
				$child = $resolve( $name );
				if ( ( $child['title'] ?? null )?->equals( $subject ) ) {
					return 'cycle';
				}
				if ( $child['status'] === 'argument' ) {
					$pending[] = $child;
				} elseif ( $child['status'] !== 'missing' ) {
					return in_array( $child['status'], [ 'budget', 'changed' ], true ) ? $child['status'] : 'unverified';
				}
			}
		}
		return self::observationsMatch( $observed ) ? 'ok' : 'changed';
	}

	/** Native EditPage runs this on the merged text, including PageForms and action=edit. */
	public static function onEditFilterMergedContent( $context, $content, $status, $summary, $user, $minor ): bool {
		$title = $context->getTitle();
		if ( !$title || $title->getNamespace() !== NS_MAIN || !$content instanceof WikitextContent ) {
			return true;
		}
		$services = MediaWikiServices::getInstance();
		$config = AutoParentLink::supportedConfig( $services->getContentLanguage()->getCode() );
		$text = $content->getText();
		if ( $config === null || !self::isArgument( $text, $config ) ||
			ArgumentAttachment::isGuardedEdit( $title, $text ) ) {
			return true;
		}
		$revision = $services->getRevisionLookup()->getRevisionByTitle( $title, 0, IDBAccessObject::READ_LATEST );
		$previous = $revision?->getContent( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC );
		if ( $revision && !$previous instanceof WikitextContent ) {
			$result = 'unverified';
		} else {
			$result = self::validate( $context, $title, $previous?->getText(), $text, $config );
		}
		if ( $result === 'ok' ) {
			return true;
		}
		$status->fatal( 'wikidebates-argument-relation-' . $result );
		$status->value = EditPage::AS_HOOK_ERROR_EXPECTED;
		return false;
	}
}
