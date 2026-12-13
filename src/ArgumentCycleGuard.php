<?php

namespace MediaWiki\Extension\Wikidebates;

use MediaWiki\Content\WikitextContent;
use MediaWiki\Context\IContextSource;
use MediaWiki\EditPage\EditPage;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphCycleProof;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\IDBAccessObject;

/** Check newly introduced literal argument edges, not unchanged editorial content. */
final class ArgumentCycleGuard {
	// Ordinary attachment and redirect edits both inspect a destination's
	// descendants. Use the same reviewed literal fallback for both paths.
	public const MAX_TITLES = 2000;
	public const MAX_EDGES = 12000;

	/** Shared resource limits; invalid configuration retains the safe defaults. */
	public static function limits(): array {
		$config = MediaWikiServices::getInstance()->getMainConfig();
		$titles = $config->get( 'WikidebatesArgumentRelationMaxTitles' );
		$edges = $config->get( 'WikidebatesArgumentRelationMaxEdges' );
		return [
			is_int( $titles ) && $titles >= self::MAX_TITLES && $titles <= 10000 ? $titles : self::MAX_TITLES,
			is_int( $edges ) && $edges >= self::MAX_EDGES && $edges <= 60000 ? $edges : self::MAX_EDGES,
		];
	}
	private static array $pending = [];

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

	/**
	 * Treat a local redirect as one prospective outgoing edge. Retargeting
	 * it can redirect an incoming argument edge even when no argument page
	 * is edited. Non-main/fragment/external redirects are outside the
	 * literal argument resolver's graph.
	 */
	private static function shape( string $text, array $config ): ?array {
		$redirect = ( new WikitextContent( $text ) )->getRedirectTarget();
		if ( $redirect !== null ) {
			if ( $redirect->isExternal() || $redirect->getNamespace() !== NS_MAIN ||
				$redirect->getFragment() !== '' ) {
				return [ 'kind' => 'other', 'targets' => [] ];
			}
			$name = $redirect->getText();
			return [ 'kind' => 'redirect', 'targets' => [ 't:' . $name => $name ] ];
		}
		if ( !self::isArgument( $text, $config ) ) {
			return [ 'kind' => 'other', 'targets' => [] ];
		}
		$targets = self::targets( $text, $config );
		return $targets === null ? null : [ 'kind' => 'argument', 'targets' => $targets ];
	}

	/** Independent, read-only audit of the actual edit guard's lexical contract. */
	public static function literalShapeForAudit( string $text, array $config ): ?array {
		return self::shape( $text, $config );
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

	/** Capture every revision traversed by a local redirect resolution. */
	public static function observeResolution( array &$observed, array $item, array $trace ): bool {
		foreach ( $trace as $step ) {
			if ( !self::observe( $observed, $step['title'], [
				'id' => $step['id'], 'revision' => $step['revision'],
			] ) ) {
				return false;
			}
		}
		return $item['status'] !== 'missing' || self::observe( $observed, $item['title']->getDBkey(), null );
	}

	/**
	 * Recheck the public identities consulted during a successful traversal
	 * in one primary read. This also covers intermediate redirects and
	 * previously missing terminals, not only the argument revisions.
	 * The early check may use a snapshot; the optional final locking read
	 * is used at the native save boundary. Missing-key locking depends on
	 * the database engine and isolation level.
	 */
	private static function observationsMatch( array $observed, bool $lock = false ): bool {
		if ( !$observed ) {
			return true;
		}
		$db = MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase();
		$query = $db->newSelectQueryBuilder()
			->select( [ 'page_title', 'page_id', 'page_latest', 'rev_deleted' ] )
			->from( 'page' )
			->leftJoin( 'revision', null, [ 'rev_id = page_latest', 'rev_page = page_id' ] )
			->where( [
				'page_namespace' => NS_MAIN,
				'page_title' => array_map( static fn( string $key ): string => substr( $key, 2 ),
					array_keys( $observed ) ),
			] )
			->caller( __METHOD__ );
		if ( $lock ) {
			// A locking read sees current InnoDB rows even in an older
			// repeatable-read snapshot. Keep the locks in the native write
			// transaction; do not commit or open an independent transaction.
			if ( !$db->trxLevel() ) {
				return false;
			}
			$query->orderBy( 'page_title' )->forUpdate();
		}
		$rows = $query->fetchResultSet();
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
	 * This check is bounded and fail-closed for new edges. The read set may
	 * be passed to the final save hook for transaction-bound verification.
	 */
	public static function validate(
		IContextSource $context, Title $subject, ?string $before, string $after, array $config,
		?array &$proof = null, ?array &$sqlProof = null
	): string {
		if ( $sqlProof !== null ) {
			$sqlProof = [];
		}
		if ( $subject->getNamespace() !== NS_MAIN || $after === $before ) {
			return 'ok';
		}
		$newShape = self::shape( $after, $config );
		if ( $newShape === null ) {
			return 'unverified';
		}
		if ( $newShape['kind'] === 'other' ) {
			return 'ok';
		}
		$oldShape = $before === null ? null : self::shape( $before, $config );
		$old = $oldShape !== null && $oldShape['kind'] === $newShape['kind'] ? $oldShape['targets'] : [];
		$added = array_diff_key( $newShape['targets'], $old );
		if ( !$added ) {
			return 'ok';
		}

		$isRedirect = $newShape['kind'] === 'redirect';
		[ $maxTitles, $maxEdges ] = self::limits();
		$resolved = [];
		$observed = [];
		$edges = 0;
		$resolve = static function ( string $name ) use ( $context, $subject, $config,
			$maxTitles, $maxEdges, &$resolved, &$observed, &$edges ): array {
			if ( ++$edges > $maxEdges ) {
				return [ 'status' => 'budget' ];
			}
			$title = ArgumentCandidates::title( $name );
			if ( !$title ) {
				return [ 'status' => 'invalid' ];
			}
			if ( $title->equals( $subject ) ) {
				return [ 'status' => 'subject' ];
			}
			$key = 't:' . $title->getDBkey();
			if ( !isset( $resolved[$key] ) ) {
				if ( count( $resolved ) >= $maxTitles ) {
					return [ 'status' => 'budget' ];
				}
				// Request the public trace contract: restricted revisions or
				// redirects must not be used to establish a safe graph.
				$trace = [];
				$item = ArgumentCandidates::resolveArgument(
					$context, $title, $config, IDBAccessObject::READ_LATEST, $trace, true
				);
				// Stop at the edited identity, even when it is currently a
				// redirect to a different argument. Its proposed outgoing
				// edge replaces the old one; resolving through it would
				// inspect the wrong (pre-edit) graph.
				if ( in_array( $subject->getDBkey(), array_column( $trace, 'title' ), true ) ||
					( $item['title'] ?? null )?->equals( $subject ) ) {
					return [ 'status' => 'subject' ];
				}
				if ( !self::observeResolution( $observed, $item, $trace ) ) {
					return [ 'status' => 'changed' ];
				}
				// Count the complete public read set, including aliases and
				// missing terminals, in every literal edit path.
				if ( count( $observed ) > $maxTitles ) {
					return [ 'status' => 'budget' ];
				}
				$resolved[$key] = $item;
				if ( in_array( $item['status'], [ 'argument', 'nonargument', 'missing' ], true ) ) {
					// The suffix of a successfully resolved public chain has the
					// same terminal and cannot exceed the resolver's hop limit.
					// Reuse it only after recording every revision in the proof.
					foreach ( $trace as $step ) {
						$resolved['t:' . $step['title']] ??= $item;
					}
					$resolved['t:' . $item['title']->getDBkey()] ??= $item;
				}
			}
			return $resolved[$key];
		};
		$identity = static function ( array $record ): ?string {
			return match ( $record['status'] ) {
				'argument', 'nonargument' => 'p:' . $record['revision']->getPageId(),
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
			if ( $item['status'] === 'subject' ) {
				return 'cycle';
			}
			$key = $identity( $item );
			if ( $key !== null && isset( $oldIdentities[$key] ) ) {
				continue;
			}
			if ( $item['status'] === 'argument' ) {
				$pending[] = $item;
			} elseif ( $item['status'] !== 'missing' &&
				!( $newShape['kind'] === 'redirect' && $item['status'] === 'nonargument' ) ) {
				return in_array( $item['status'], [ 'budget', 'changed' ], true ) ? $item['status'] : 'unverified';
			}
		}

		// The resolved graph is sufficient only when the old source is an
		// existing argument. An old alias or a missing name has no such SQL
		// identity. Only callers that can carry the final write fence may
		// accept a negative; all others keep the live traversal.
		if ( $isRedirect && ( $oldShape['kind'] ?? null ) === 'argument' &&
			count( $pending ) === 1 && $proof !== null && $sqlProof !== null ) {
			$candidate = GraphCycleProof::tryNegative( $context, $subject, $before, $pending[0] );
			if ( $candidate !== null ) {
				if ( !self::observe( $observed, $subject->getDBkey(), $candidate['source'] ) ||
					!self::observationsMatch( $observed ) ) {
					return 'changed';
				}
				$proof = $observed;
				// Bind the literal redirect name as well as its resolved endpoint.
				$sqlProof = $candidate + [ 'shape' => $newShape ];
				return 'ok';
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
				$child = $resolve( $name );
				if ( $child['status'] === 'subject' ) {
					return 'cycle';
				}
				if ( $child['status'] === 'argument' ) {
					$pending[] = $child;
				} elseif ( $child['status'] !== 'missing' ) {
					return in_array( $child['status'], [ 'budget', 'changed' ], true ) ? $child['status'] : 'unverified';
				}
			}
		}
		if ( !self::observationsMatch( $observed ) ) {
			return 'changed';
		}
		if ( $proof !== null ) {
			$proof = $observed;
		}
		return 'ok';
	}

	/** Discard a proof if its native write was not reached. */
	public static function discard( Title $title ): void {
		unset( self::$pending[$title->getDBkey()] );
	}

	/**
	 * Bind the successful reachability check to the intended source revision
	 * and relation set. It is request-local and consumed only once.
	 */
	public static function stage(
		Title $title, ?RevisionRecord $previous, string $text, array $config, array $observed,
		array $sqlProof = []
	): bool {
		self::discard( $title );
		$shape = self::shape( $text, $config );
		if ( $shape === null ) {
			return false;
		}
		if ( $observed && !self::observe( $observed, $title->getDBkey(), $previous ? [
			'id' => (int)$previous->getPageId(), 'revision' => (int)$previous->getId(),
		] : null ) ) {
			return false;
		}
		if ( $sqlProof && ( $shape['kind'] !== 'redirect' || !$previous ||
			( $sqlProof['shape'] ?? null ) !== $shape ||
			( $sqlProof['source'] ?? null ) !== [
				'id' => (int)$previous->getPageId(), 'revision' => (int)$previous->getId(),
			] || ( $observed['t:' . $title->getDBkey()] ?? null ) !== $sqlProof['source'] ||
			( $observed['t:' . ( $sqlProof['target_title'] ?? '' )] ?? null ) !== ( $sqlProof['target'] ?? null ) ) ) {
			return false;
		}
		self::$pending[$title->getDBkey()] = [
			'base' => (int)( $previous?->getId() ?? 0 ),
			'config' => $config,
			'shape' => $shape,
			'observed' => $observed,
			'sql' => $sqlProof,
		];
		return true;
	}

	/**
	 * PageUpdater calls this on the actual post-PST revision immediately
	 * before writing. Literal proofs lock their read set; a separately
	 * approved SQL proof additionally locks the clean journal boundary.
	 * All locks are transaction-bound and released by MediaWiki. Low-level writers without a staged proof
	 * retain their existing contract.
	 */
	public static function onMultiContentSave( $rendered, $user, $summary, $flags, $status ): bool {
		$revision = $rendered->getRevision();
		$title = Title::castFromLinkTarget( $revision->getPageAsLinkTarget() );
		if ( !$title || $title->getNamespace() !== NS_MAIN ||
			!isset( self::$pending[$title->getDBkey()] ) ) {
			return true;
		}
		$proof = self::$pending[$title->getDBkey()];
		self::discard( $title );
		$content = $revision->getContent( SlotRecord::MAIN );
		$actual = $content instanceof WikitextContent
			? self::shape( $content->getText(), $proof['config'] ) : null;
		// A null edit retains the old revision ID rather than its parent ID.
		$base = (int)( $revision->getId() ?: $revision->getParentId() );
		// CLI callers may deliberately use autocommit. The native web path
		// must have an active transaction for the locks to protect the save.
		$lock = PHP_SAPI !== 'cli' ||
			MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase()->trxLevel() > 0;
		if ( $actual === null || $actual != $proof['shape'] || $base !== $proof['base'] ||
			( $proof['sql'] && !GraphCycleProof::lockConfigured( $proof['sql'] ) ) ||
			!self::observationsMatch( $proof['observed'], $lock ) ||
			( $proof['sql'] && $proof['sql']['approval']['valid_until'] <= time() ) ) {
			$status->fatal( 'wikidebates-argument-relation-changed' );
			$status->value = EditPage::AS_HOOK_ERROR_EXPECTED;
			return false;
		}
		return true;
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
		if ( $config === null || ( !$content->isRedirect() && !self::isArgument( $text, $config ) ) ||
			ArgumentAttachment::isGuardedEdit( $title, $text ) ) {
			return true;
		}
		self::discard( $title );
		$revision = $services->getRevisionLookup()->getRevisionByTitle( $title, 0, IDBAccessObject::READ_LATEST );
		$previous = $revision?->getContent( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC );
		if ( $revision && !$previous instanceof WikitextContent ) {
			$result = 'unverified';
		} else {
			$proof = $sqlProof = [];
			$result = self::validate( $context, $title, $previous?->getText(), $text, $config, $proof, $sqlProof );
			if ( $result === 'ok' ) {
				if ( self::stage( $title, $revision, $text, $config, $proof, $sqlProof ) ) {
					return true;
				}
				$result = 'changed';
			}
		}
		$status->fatal( 'wikidebates-argument-relation-' . $result );
		$status->value = EditPage::AS_HOOK_ERROR_EXPECTED;
		return false;
	}
}
