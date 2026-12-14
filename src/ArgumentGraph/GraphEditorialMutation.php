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
use MediaWiki\WikiMap\WikiMap;
use Wikimedia\Rdbms\IDBAccessObject;

/**
 * A committed mutation may wake the existing private observer, never repair
 * or publish the SQL graph. Editorial readiness is separate from cache
 * preparation and must not turn a successful write into an apparent failure.
 */
final class GraphEditorialMutation {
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
	 * Native article save, undo and rollback share PageSaveComplete.
	 * The exact committed public argument gets the existing first-view
	 * continuation and bounded readiness observation. Do not register a
	 * redirect, debate root, failed edit, CLI import or unrelated session.
	 * Specialized AddArgument and move flows keep their current sequencing.
	 */
	public static function afterSave( $wikiPage, $user, $revisionRecord ): void {
		try {
			if ( PHP_SAPI === 'cli' || !GraphMoveViewGate::enabled() ) {
				return;
			}
			$title = $wikiPage->getTitle();
			if ( !$title->inNamespace( NS_MAIN ) || $title->isExternal() ||
				$revisionRecord->getVisibility() !== 0 ) {
				return;
			}
			$context = RequestContext::getMain();
			$request = $context->getRequest();
			$action = $request->getVal( 'action' );
			$actor = $context->getUser();
			if ( !$actor->isRegistered() || $actor->getId() !== $user->getId() ||
				!in_array( $action, [ 'submit', 'edit', 'rollback' ], true ) ||
				( $request->getMethod() !== 'POST' && $action !== 'rollback' ) ) {
				return;
			}
			// A browser edit is bound to the exact edited article; API calls
			// use the actual saved identity from the hook, not a title parameter.
			if ( !( defined( 'MW_API' ) && MW_API ) && !$context->getTitle()?->equals( $title ) ) {
				return;
			}
			$services = MediaWikiServices::getInstance();
			$config = AutoParentLink::supportedConfig( $services->getContentLanguage()->getCode() );
			$content = $revisionRecord->getContent( SlotRecord::MAIN );
			if ( $config === null || !$content instanceof WikitextContent || $content->isRedirect() ) {
				return;
			}
			$root = TemplateSyntax::parse( $content->getText() );
			if ( !$root || $root['start'] !== 0 || $root['name'] !== $config['argumentTemplate'] ) {
				return;
			}
			$id = (int)$revisionRecord->getPageId();
			$revision = (int)$revisionRecord->getId();
			if ( $id < 1 || $revision < 1 ) {
				return;
			}
			DeferredUpdates::addCallableUpdate( static function () use ( $context, $title, $id, $revision, $config ): void {
				try {
					$trace = [];
					$current = ArgumentCandidates::resolveArgument(
						$context, $title, $config, IDBAccessObject::READ_LATEST, $trace
					);
					if ( $current['status'] !== 'argument' || !$current['title']->equals( $title ) ||
						$current['revision']->getPageId() !== $id || $current['revision']->getId() !== $revision ) {
						return;
					}
					// The unused continuation expires like a related parent
					// target; a genuine incomplete first view retains retry.
					GraphMoveViewGate::rememberMany( $context, [ [
						'title' => $title, 'id' => $id, 'revision' => $revision, 'parent' => true,
					] ] );
					GraphMoveReadiness::awaitAfterCommit( $title, $id, $revision );
				} catch ( \Throwable $error ) {
					self::logFailure( $error );
				}
			}, DeferredUpdates::PRESEND, $services->getConnectionProvider()->getPrimaryDatabase() );
		} catch ( \Throwable $error ) {
			self::logFailure( $error );
		}
	}

	private static function logFailure( \Throwable $error ): void {
		LoggerFactory::getInstance( 'WikidebatesGraphMove' )->warning(
			'Committed graph mutation continuation failed ({type}).', [ 'type' => get_class( $error ) ]
		);
	}
}
