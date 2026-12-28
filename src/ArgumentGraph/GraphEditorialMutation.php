<?php

namespace MediaWiki\Extension\Wikidebates\ArgumentGraph;

use MediaWiki\Content\WikitextContent;
use MediaWiki\Context\RequestContext;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\Wikidebates\ArgumentCandidates;
use MediaWiki\Extension\Wikidebates\AutoParentLink;
use MediaWiki\Extension\Wikidebates\Reading\CachePreparationQueue;
use MediaWiki\Extension\Wikidebates\TemplateSyntax;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\WikiMap\WikiMap;
use Wikimedia\Rdbms\IDBAccessObject;

/**
 * A committed mutation may wake the existing private observer, never repair
 * or publish the SQL graph. Editorial readiness is separate from cache
 * preparation and must not turn a successful write into an apparent failure.
 */
final class GraphEditorialMutation {
	// Optional editorial continuations only; never a limit on saved relations.
	private const MAX_RELATED_ARGUMENTS = 32;

	public static function signal( CachePreparationQueue $queue ): void {
		try {
			$queue->signalGraphMutation();
		} catch ( \Throwable $error ) {
			self::logFailure( $error );
		}
	}

	/** Native completion hooks for mutations without a cache preparation record. */
	public static function notifyAfterCommit(): void {
		try {
			if ( !GraphReadReview::enabled() ) {
				return;
			}
			$services = MediaWikiServices::getInstance();
			$directory = $services->getMainConfig()->get( 'WikidebatesCachePreparationDirectory' );
			if ( !is_string( $directory ) || $directory === '' ) {
				return;
			}
			$wiki = WikiMap::getCurrentWikiId();
			$services->getConnectionProvider()->getPrimaryDatabase()->onTransactionCommitOrIdle(
				static function () use ( $directory, $wiki ): void {
					try {
						self::signal( new CachePreparationQueue( $directory, $wiki ) );
					} catch ( \Throwable $error ) {
						self::logFailure( $error );
					}
				}, __METHOD__
			);
		} catch ( \Throwable $error ) {
			self::logFailure( $error );
		}
	}

	public static function onAfterImportPage( $title, $foreignTitle, $revCount, $savedRevCount, $pageInfo ): void {
		if ( $savedRevCount > 0 ) {
			self::notifyAfterCommit();
		}
	}

	/**
	 * MediaWiki 1.43 calls RevisionFromEditComplete after updateRevisionOn,
	 * still inside the native page transaction. Classify the exact saved
	 * source before its capture token becomes visible to other readers.
	 * A refusal leaves the existing conservative journal path unchanged.
	 */
	public static function onRevisionFromEditComplete( $wikiPage, $revisionRecord ): void {
		try {
			if ( PHP_SAPI === 'cli' || !GraphRenderCache::semanticEnabled() ) {
				return;
			}
			$title = $wikiPage->getTitle();
			if ( !in_array( $title->getNamespace(), [ NS_MAIN, NS_TEMPLATE ], true ) || $title->isExternal() ||
				$revisionRecord->getVisibility() !== 0 || $revisionRecord->getParentId() < 1 ) {
				return;
			}
			$services = MediaWikiServices::getInstance();
			$language = $services->getContentLanguage()->getCode();
			$contract = GraphReadReview::configuredContract( $language );
			$content = $revisionRecord->getContent( SlotRecord::MAIN );
			$previous = $services->getRevisionLookup()->getRevisionById(
				$revisionRecord->getParentId(), IDBAccessObject::READ_LATEST
			);
			$old = $previous && $previous->getPageId() === $revisionRecord->getPageId() &&
				$previous->getVisibility() === 0 ? $previous->getContent( SlotRecord::MAIN ) : null;
			if ( $contract === null || !$content instanceof WikitextContent ||
				!$old instanceof WikitextContent || $content->isRedirect() || $old->isRedirect() ) {
				return;
			}
			if ( $title->inNamespace( NS_TEMPLATE ) ) {
				// Documentation and unrelated forwarding fields are ignored
				// only when both definitions implement the known relation map.
				$model = str_replace( '_', ' ', $title->getDBkey() );
				$sameDefinition = GraphLiteralEvidence::verifyDefinition( $language, $model, $old->getText() ) &&
					GraphLiteralEvidence::verifyDefinition( $language, $model, $content->getText() );
				$db = GraphStore::database();
				if ( $db->getType() === 'mysql' && $db->trxLevel() ) {
					require_once dirname( __DIR__, 2 ) . '/maintenance/ArgumentGraphDependencySeal.php';
					$db->doAtomicSection( __METHOD__, static fn () =>
						\ArgumentGraphDependencySeal::classifyNeutralTemplate( (int)$revisionRecord->getPageId(),
							$title->getDBkey(), (int)$revisionRecord->getId(), $contract, $sameDefinition ),
						\Wikimedia\Rdbms\IDatabase::ATOMIC_CANCELABLE );
				}
				return;
			}
			$projection = GraphLiteralEvidence::project( $content->getText(), $language );
			if ( !GraphLiteralEvidence::sameRelations( $projection, GraphLiteralEvidence::project( $old->getText(), $language ) ) ) {
				return;
			}
			$db = GraphStore::database();
			if ( $db->getType() === 'mysql' && $db->trxLevel() ) {
				$classified = $db->doAtomicSection( __METHOD__, static fn () =>
					GraphStore::markNeutralEditorialRevision( $title, $revisionRecord, $contract ), \Wikimedia\Rdbms\IDatabase::ATOMIC_CANCELABLE );
				wfDebugLog( 'WikidebatesGraphMove', $classified ?
					'Native neutral relation token classified' : 'Native neutral relation token refused' );
			}
		} catch ( \Throwable $error ) {
			self::logFailure( $error );
		}
	}

	/**
	 * Native article and PageForms saves, undo and rollback share PageSaveComplete.
	 * The exact committed public argument and directly affected existing
	 * children get the first-view continuation. A debate itself never
	 * needs an argument stamp. No failed edit, CLI or unrelated session.
	 * Specialized AddArgument and move flows keep their current sequencing.
	 */
	public static function afterSave( $wikiPage, $user, $revisionRecord ): void {
		try {
			if ( PHP_SAPI === 'cli' || !GraphMoveViewGate::enabled() ) {
				return;
			}
			$title = $wikiPage->getTitle();
			if ( $title->inNamespace( NS_TEMPLATE ) && !$title->isExternal() && GraphRenderCache::semanticEnabled() ) {
				$language = MediaWikiServices::getInstance()->getContentLanguage()->getCode();
				$contract = GraphReadReview::configuredContract( $language );
				if ( $contract !== null ) {
					DeferredUpdates::addCallableUpdate( static function () use ( $contract ): void {
						try {
							$db = GraphStore::database();
							$db->doAtomicSection( __METHOD__, static fn () =>
								GraphChangeJournal::acknowledgeNeutralTemplates( $db, $contract ),
								\Wikimedia\Rdbms\IDatabase::ATOMIC_CANCELABLE );
						} catch ( \Throwable $error ) {
							self::logFailure( $error );
						}
					}, DeferredUpdates::PRESEND );
				}
				return;
			}
			if ( !$title->inNamespace( NS_MAIN ) || $title->isExternal() ||
				$revisionRecord->getVisibility() !== 0 ) {
				return;
			}
			$context = RequestContext::getMain();
			$request = $context->getRequest();
			$action = $request->getVal( 'action' );
			$actor = $context->getUser();
			$posted = $request->getMethod() === 'POST';
			$api = defined( 'MW_API' ) && MW_API;
			if ( !$actor->isRegistered() || $actor->getId() !== $user->getId() ||
				( !$posted && $action !== 'rollback' ) ) {
				return;
			}
			// The committed hook supplies the saved identity. PageForms can
			// use a special-page request or a temporarily substituted article
			// title, without the native action=submit on the original request.
			$native = in_array( $action, [ 'submit', 'edit', 'rollback' ], true ) &&
				( $api || $context->getTitle()?->equals( $title ) );
			$form = !$native && !$api && $posted && !$request->getCheck( 'wkaddargument' ) &&
				( $action === 'formedit' || $request->getCheck( 'wpSave' ) ) &&
				self::formSaveMatches( $context, $title );
			if ( !$native && !$form ) {
				return;
			}
			$services = MediaWikiServices::getInstance();
			$config = AutoParentLink::supportedConfig( $services->getContentLanguage()->getCode() );
			if ( $config === null ) {
				return;
			}
			$id = (int)$revisionRecord->getPageId();
			$revision = (int)$revisionRecord->getId();
			if ( $id < 1 || $revision < 1 ) {
				return;
			}
			DeferredUpdates::addCallableUpdate( static function () use ( $context, $title, $id, $revision, $config ): void {
				try {
					$services = MediaWikiServices::getInstance();
					$lookup = $services->getRevisionLookup();
					$current = $lookup->getRevisionByTitle( $title, 0, IDBAccessObject::READ_LATEST );
					if ( !$current || $current->getPageId() !== $id || $current->getId() !== $revision ||
						$current->getVisibility() !== 0 ||
						!$context->getAuthority()->authorizeRead( 'read', $title ) ||
						!$services->getPermissionManager()->userCan( 'read', $services->getUserFactory()->newAnonymous(), $title ) ) {
						return;
					}
					$content = $current->getContent( SlotRecord::MAIN );
					$kind = self::literalKind( $content, $config );
					$previousId = $current->getParentId();
					$previous = $previousId > 0 ?
						$lookup->getRevisionById( $previousId, IDBAccessObject::READ_LATEST ) : null;
					$oldContent = $previous && $previous->getPageId() === $id && $previous->getVisibility() === 0 ?
						$previous->getContent( SlotRecord::MAIN ) : null;
					$oldKind = self::literalKind( $oldContent, $config );
					if ( $kind === null && $oldKind === null ) {
						return;
					}
					// A literal text edit does not need a private publication
					// or a waiting article. The existing verified writer can
					// reconcile only this bounded equivalent graph scope.
					if ( GraphRenderCache::semanticEnabled() && $kind !== null && $kind === $oldKind ) {
						$language = $services->getContentLanguage()->getCode();
						$projection = GraphLiteralEvidence::project( $content->getText(), $language );
						if ( GraphLiteralEvidence::sameRelations( $projection,
							GraphLiteralEvidence::project( $oldContent->getText(), $language ) ) ) {
							try {
								require_once dirname( __DIR__, 2 ) . '/maintenance/ArgumentGraphDependencySeal.php';
								\ArgumentGraphDependencySeal::reconcileLiteralEdit( $id, $revision );
							} catch ( \Throwable $error ) {
								self::logFailure( $error );
							}
						}
					}
					$subjects = [];
					// An ordinary edit of an existing argument changes its own
					// wikitext immediately. Only the incoming navigation depends
					// on the SQL graph. The native renderer already withholds an
					// unproved panel and marks that output uncacheable; do not
					// gate the entire saved article on a graph publication.
					$localArticle = GraphRenderCache::semanticEnabled() &&
						$kind === $config['argumentTemplate'] && $oldKind === $kind;
					if ( $kind === $config['argumentTemplate'] && !$localArticle ) {
						$subjects[$id] = [
							'title' => $title, 'id' => $id, 'revision' => $revision, 'parent' => false,
						];
					}
					// Compare literal, public old/new source relations. These
					// are only candidate continuation targets, never a proof
					// of completeness or permission to serve stale edges.
					$names = self::changedTargets( $oldContent, $content, $config );
					foreach ( $names as $candidate ) {
						$trace = [];
						$resolved = ArgumentCandidates::resolveArgument(
							$context, $candidate, $config, IDBAccessObject::READ_LATEST, $trace
						);
						if ( $resolved['status'] !== 'argument' ) {
							continue;
						}
						$child = $resolved['revision'];
						$childId = (int)$child->getPageId();
						// A self-link or cycle still cannot delay the article's
						// own body; its uncertain navigation stays unavailable.
						if ( !( $localArticle && $childId === $id ) && !isset( $subjects[$childId] ) ) {
							$subjects[$childId] = [
								'title' => $resolved['title'], 'id' => $childId,
								'revision' => (int)$child->getId(), 'parent' => true,
							];
						}
					}
					if ( !$subjects ) {
						return;
					}
					GraphMoveViewGate::rememberMany( $context, array_values( $subjects ) );
					// A single request budget remains shared with all other
					// editorial readiness observations. No wait per child.
					$first = reset( $subjects );
					GraphMoveReadiness::awaitAfterCommit( $first['title'], $first['id'], $first['revision'] );
				} catch ( \Throwable $error ) {
					self::logFailure( $error );
				}
			}, DeferredUpdates::PRESEND, $services->getConnectionProvider()->getPrimaryDatabase() );
		} catch ( \Throwable $error ) {
			self::logFailure( $error );
		}
	}

	/** Bind ordinary form saves to the actual committed title, never to an unrelated side effect. */
	private static function formSaveMatches( RequestContext $context, Title $saved ): bool {
		$title = $context->getTitle();
		if ( $title?->equals( $saved ) ) {
			return true;
		}
		if ( !$title?->isSpecial( 'FormEdit' ) ) {
			return false;
		}
		$target = $context->getRequest()->getText( 'target' );
		if ( $target === '' ) {
			[ , $subpage ] = MediaWikiServices::getInstance()->getSpecialPageFactory()
				->resolveAlias( $title->getDBkey() );
			[ , $target ] = array_pad( explode( '/', $subpage ?? '', 2 ), 2, '' );
		}
		return $target !== '' && Title::newFromText( $target )?->equals( $saved ) === true;
	}

	private static function literalKind( $content, array $config ): ?string {
		if ( !$content instanceof WikitextContent || $content->isRedirect() ) {
			return null;
		}
		$text = $content->getText();
		$root = TemplateSyntax::parse( $text );
		// A form may preserve leading whitespace. This is only an
		// editorial hint; the reader still requires its full proof.
		return $root && trim( substr( $text, 0, $root['start'] ) ) === '' &&
			in_array( $root['name'], [ $config['argumentTemplate'], $config['debateTemplate'] ], true ) ?
			$root['name'] : null;
	}

	/** @return Title[] Bounded, deduplicated hints from both public revisions. */
	private static function changedTargets( $oldContent, $newContent, array $config ): array {
		$oldKind = self::literalKind( $oldContent, $config );
		$newKind = self::literalKind( $newContent, $config );
		$result = [];
		foreach ( $config['types'] as $role => $map ) {
			$old = self::roleTargets( $oldContent, $oldKind, $role, $map, $config );
			$new = self::roleTargets( $newContent, $newKind, $role, $map, $config );
			foreach ( array_diff_key( $old, $new ) + array_diff_key( $new, $old ) as $key => $title ) {
				$result[$key] = $title;
				if ( count( $result ) >= self::MAX_RELATED_ARGUMENTS ) {
					return array_values( $result );
				}
			}
		}
		return array_values( $result );
	}

	private static function roleTargets( $content, ?string $kind, string $role, array $map, array $config ): array {
		if ( $kind !== $map['parentTemplate'] ) {
			return [];
		}
		$result = [];
		foreach ( AutoParentLink::relationTargets( $content->getText(), $role, $config ) ?? [] as $name ) {
			$title = ArgumentCandidates::title( $name );
			if ( $title ) {
				$result['t:' . $title->getDBkey()] = $title;
			}
		}
		return $result;
	}

	private static function logFailure( \Throwable $error ): void {
		LoggerFactory::getInstance( 'WikidebatesGraphMove' )->warning(
			'Committed graph mutation continuation failed ({type}).', [ 'type' => get_class( $error ) ]
		);
	}
}
