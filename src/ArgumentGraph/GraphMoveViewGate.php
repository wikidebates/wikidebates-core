<?php

namespace MediaWiki\Extension\Wikidebates\ArgumentGraph;

use MediaWiki\Context\IContextSource;
use MediaWiki\Extension\DebatePHP\NativeSemanticApi;
use MediaWiki\Extension\Wikidebates\Reading\AnonymousCacheSafety;
use MediaWiki\Extension\Wikidebates\Reading\CachePreparationQueue;
use MediaWiki\Html\Html;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\ParserOutput;
use MediaWiki\Title\Title;
use MediaWiki\WikiMap\WikiMap;
use OutputPage;
use Wikimedia\Rdbms\DBConnRef;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\IDBAccessObject;
use Wikimedia\Rdbms\ILoadBalancer;

/**
 * An editorial continuation, not a graph repair or cache authority.
 * The successful write is never replayed. Only a complete, verified first
 * article is released. Pending work uses bounded automatic GET retries.
 */
final class GraphMoveViewGate {
	private const SESSION = 'wikidebates-post-move-view';
	private const TARGET = 'wikidebates-post-move-target';
	private const PROOF = 'wikidebates-post-move-render-proof';
	private const SEMANTIC_OUTPUT = 'wikidebates-post-move-semantic-output';
	private const SCOPED = 'wikidebates-post-move-scoped-proof';
	private const SCOPED_OUTPUT = 'wikidebates-post-move-scoped-output';
	private const WAITING = 'wikidebates-post-move-waiting';
	private const RETRY_SECONDS = 120;
	private const INTERVAL_SECONDS = 1;
	// The native move proposal accepts at most 200 direct parents.
	private const MAX_TARGETS = 201;
	private const MAX_WAKE_HINTS = 3;

	public static function enabled(): bool {
		return GraphReadReview::enabled() && !NativeSemanticApi::available();
	}

	private static function key( Title $title ): string {
		return hash( 'sha256', WikiMap::getCurrentWikiId() . "\n" . $title->getDBkey() );
	}

	/** One committed editorial operation, with a shared notification budget. */
	public static function remember( IContextSource $context, Title $title, int $id, int $revision ): void {
		self::rememberMany( $context, [ [
			'title' => $title, 'id' => $id, 'revision' => $revision, 'parent' => false,
		] ] );
	}

	/** @param array $subjects Exact server-observed argument identities, never request input. */
	public static function rememberMany( IContextSource $context, array $subjects ): void {
		if ( !self::enabled() || !$context->getUser()->isRegistered() ) {
			return;
		}
		$session = $context->getRequest()->getSession();
		$user = $context->getUser()->getId();
		if ( $session->getUser()->getId() !== $user ) {
			return;
		}
		$targets = $session->get( self::SESSION );
		$targets = is_array( $targets ) ? $targets : [];
		$now = time();
		// Do not accumulate unused historical parent continuations.
		foreach ( $targets as $key => $record ) {
			if ( !is_array( $record ) || ( !empty( $record['parent'] ) && empty( $record['started'] ) &&
				$record['retry_until'] <= $now ) ) {
				unset( $targets[$key] );
			}
		}
		$nonce = bin2hex( random_bytes( 16 ) );
		foreach ( $subjects as $subject ) {
			$title = $subject['title'];
			$id = $subject['id'];
			$revision = $subject['revision'];
			if ( $title->getNamespace() !== NS_MAIN || $title->isExternal() || $id < 1 || $revision < 1 ) {
				continue;
			}
			$key = self::key( $title );
			unset( $targets[$key] );
			$targets[$key] = [
				'wiki' => WikiMap::getCurrentWikiId(), 'user' => $user,
				'title' => $title->getDBkey(), 'id' => $id, 'revision' => $revision,
				'nonce' => $nonce, 'retry_until' => $now + self::RETRY_SECONDS,
				'wake_tokens' => [], 'parent' => (bool)$subject['parent'],
			];
		}
		$session->set( self::SESSION, array_slice( $targets, -self::MAX_TARGETS, null, true ) );
	}

	/** No work for ordinary anonymous reads, other pages or historical views. */
	private static function target( IContextSource $context ): ?array {
		$title = $context->getTitle();
		if ( !$title || $title->getNamespace() !== NS_MAIN || $title->isExternal() ||
			!$context->getUser()->isRegistered() || !self::enabled() ) {
			return null;
		}
		$request = $context->getRequest();
		if ( $request->getMethod() !== 'GET' || $request->getVal( 'action', 'view' ) !== 'view' ) {
			return null;
		}
		foreach ( [ 'oldid', 'diff', 'direction', 'section', 'veaction', 'printable', 'useformat' ] as $parameter ) {
			if ( $request->getCheck( $parameter ) ) {
				return null;
			}
		}
		$session = $request->getSession();
		$user = $context->getUser()->getId();
		if ( $session->getUser()->getId() !== $user ) {
			return null;
		}
		$targets = $session->get( self::SESSION );
		$record = is_array( $targets ) ? ( $targets[self::key( $title )] ?? null ) : null;
		if ( !is_array( $record ) || ( $record['wiki'] ?? null ) !== WikiMap::getCurrentWikiId() ||
			( $record['user'] ?? null ) !== $user || ( $record['title'] ?? null ) !== $title->getDBkey() ) {
			return null;
		}
		// Unvisited related pages expire; a continuation already opened stays
		// fail-closed after the automatic retry budget rather than releasing
		// an incomplete article. A subsequent exact save can replace it.
		if ( !empty( $record['parent'] ) && empty( $record['started'] ) &&
			$record['retry_until'] <= time() ) {
			unset( $targets[self::key( $title )] );
			$session->set( self::SESSION, $targets ?: null );
			return null;
		}
		if ( !empty( $record['parent'] ) && empty( $record['started'] ) ) {
			$record['started'] = true;
			$targets[self::key( $title )] = $record;
			$session->set( self::SESSION, $targets );
		}
		return $record;
	}

	private static function forget( OutputPage $out, array $record ): void {
		$session = $out->getRequest()->getSession();
		$targets = $session->get( self::SESSION );
		$key = self::key( $out->getTitle() );
		// Do not consume a newer move or rewrite from another tab.
		if ( is_array( $targets ) && ( $targets[$key] ?? null ) === $record ) {
			unset( $targets[$key] );
			$session->set( self::SESSION, $targets ?: null );
		}
	}

	/** Article::view has authorized the read. Never delay a ready article. */
	public static function onArticleViewHeader( $article, &$outputDone, &$useParserCache ): void {
		if ( $outputDone || !( $record = self::target( $article->getContext() ) ) ) {
			return;
		}
		$out = $article->getContext()->getOutput();
		$title = $out->getTitle();
		try {
			$services = MediaWikiServices::getInstance();
			$revision = $services->getRevisionLookup()
				->getRevisionByTitle( $title, 0, IDBAccessObject::READ_LATEST );
			if ( !$revision || $revision->getPageId() !== $record['id'] ||
				$revision->getId() !== $record['revision'] || $revision->getVisibility() !== 0 ) {
				// A later edit, deletion or replacement supersedes this exact move.
				self::forget( $out, $record );
				return;
			}
			$out->setProperty( self::TARGET, $record );
			$contract = GraphReadReview::configuredContract( $services->getContentLanguage()->getCode() );
			$db = $services->getDBLoadBalancer()->getConnection(
				ILoadBalancer::DB_PRIMARY, [], false, ILoadBalancer::CONN_TRX_AUTOCOMMIT );
			if ( $contract !== null && $db->getType() === 'mysql' &&
				$db->getReferenceRole() === ILoadBalancer::DB_PRIMARY && !$db->trxLevel() &&
				!$db->getFlag( IDatabase::DBO_TRX ) ) {
				if ( GraphChangeJournal::matchesFence( $db, $contract, time() ) ) {
					// v4 ParserCache admission already validates the complete current
					// reverse witness. Keep normal cache selection and separately
					// revalidate the actual output at finishView. Legacy continuations
					// still require a fresh actual render.
					if ( !GraphRenderCache::semanticEnabled() ) {
						$useParserCache = false;
					}
					return;
				}
				self::renotifyPending( $out, $record, $db );
				// A reviewed unaffected scoped read may be ready even when the
				// global graph is dirty. Let the actual cache or renderer prove it.
				if ( GraphScopedNavigationProof::enabledForContract( $contract ) ) {
					$scope = GraphScopedNavigationProof::load( $db, $contract, time() );
					if ( $scope !== null && isset( $scope['index_seal'] ) &&
						!in_array( $record['id'], GraphScopedNavigationProof::incomingImpact( $scope ), true ) ) {
						if ( !GraphRenderCache::semanticEnabled() ) {
							$useParserCache = false;
						}
						return;
					}
				}
				// Publication may have completed while notifying or inspecting scope.
				if ( GraphChangeJournal::matchesFence( $db, $contract, time() ) ) {
					if ( !GraphRenderCache::semanticEnabled() ) {
						$useParserCache = false;
					}
					return;
				}
			}
		} catch ( \Throwable $error ) {
			// A temporary failure is not completion of this editorial continuation.
		}
		// Avoid repeated full parsing while the graph is known to be dirty.
		// Retry only the authorized GET; the successful POST remains committed.
		$latest = $out->getProperty( self::TARGET );
		self::showWait( $out, is_array( $latest ) ? $latest : $record );
		$outputDone = true;
		$useParserCache = false;
	}

	/**
	 * A late SQL touch can arrive after the initial post-commit hint was
	 * consumed. For this exact authorized editorial continuation only,
	 * re-notify the existing private observer about actual ordinary pending
	 * work. Neither repair nor journal mutation is permitted from this GET.
	 */
	private static function renotifyPending( OutputPage $out, array $record, DBConnRef $db ): void {
		$seen = $record['wake_tokens'] ?? [];
		if ( time() >= $record['retry_until'] || !is_array( $seen ) || count( $seen ) >= self::MAX_WAKE_HINTS ) {
			return;
		}
		$pending = GraphChangeJournal::pending( $db, 1 );
		// Global quarantine sorts first. An expired seal without a real
		// pending row is not a request for targeted maintenance either.
		if ( !$pending || $pending[0]['namespace'] < 0 ) {
			return;
		}
		$token = $pending[0]['token'];
		if ( in_array( $token, $seen, true ) ) {
			return;
		}
		$directory = MediaWikiServices::getInstance()->getMainConfig()->get( 'WikidebatesCachePreparationDirectory' );
		if ( !is_string( $directory ) || $directory === '' ) {
			return;
		}
		$session = $out->getRequest()->getSession();
		$targets = $session->get( self::SESSION );
		$key = self::key( $out->getTitle() );
		if ( !is_array( $targets ) || ( $targets[$key] ?? null ) !== $record ) {
			return;
		}
		// Consume the bounded attempt even if notification fails. A new
		// continuation or independent dirty token can still request service.
		$record['wake_tokens'] = [ ...$seen, $token ];
		// Opening a different parent of the same move is not a new
		// editorial mutation. Share the original three-token budget.
		foreach ( $targets as $targetKey => $target ) {
			if ( is_array( $target ) && ( $target['nonce'] ?? null ) === $record['nonce'] ) {
				$targets[$targetKey]['wake_tokens'] = $record['wake_tokens'];
			}
		}
		$targets[$key] = $record;
		$session->set( self::SESSION, $targets );
		$out->setProperty( self::TARGET, $record );
		$queue = new CachePreparationQueue( $directory, WikiMap::getCurrentWikiId() );
		$queue->signalGraphMutation();
		wfDebugLog( 'WikidebatesGraphMove', 'Post-move pending graph re-notified' );
	}

	/** A special move/new-page continuation retains its exact-read contract. */
	public static function requiresVerifiedView( OutputPage $out ): bool {
		return is_array( $out->getProperty( self::TARGET ) );
	}

	/** A scoped result is request-local: never serialize it into ParserCache. */
	public static function recordScopedRender( OutputPage $out, ParserOutput $output, array $result ): void {
		$record = $out->getProperty( self::TARGET );
		$stamp = $result['cache_stamp'] ?? null;
		if ( is_array( $record ) && ( $result['scoped'] ?? false ) === true &&
			is_array( $stamp ) && self::matchesTarget( $stamp, $record ) ) {
			$out->setProperty( self::SCOPED_OUTPUT, [
				'output' => $output, 'result' => $result,
			] );
		}
	}

	private static function matchesTarget( array $stamp, array $record ): bool {
		return ( $stamp['page_id'] ?? null ) === $record['id'] &&
			( $stamp['title'] ?? null ) === $record['title'] &&
			( $stamp['revision'] ?? null ) === $record['revision'];
	}

	/** Capture the actual root-navigation stamp from the first render. */
	public static function onOutputPageParserOutput( $out, $parserOutput ): void {
		$record = $out->getProperty( self::TARGET );
		if ( !is_array( $record ) ) {
			return;
		}
		$stamp = $parserOutput->getExtensionData( GraphNavigationCache::DATA_KEY );
		if ( is_array( $stamp ) && self::matchesTarget( $stamp, $record ) ) {
			$out->setProperty( self::PROOF, $stamp );
			$semantic = $parserOutput->getExtensionData( GraphRenderCache::DATA_KEY );
			$out->setProperty( self::SEMANTIC_OUTPUT,
				is_array( $semantic ) && ( $semantic['version'] ?? null ) === GraphRenderCache::SEMANTIC_PROOF_VERSION ?
					$parserOutput : null );
		} elseif ( $stamp === [ 'status' => 'scoped-uncacheable' ] ) {
			$render = $out->getProperty( self::SCOPED_OUTPUT );
			if ( is_array( $render ) && $render['output'] === $parserOutput ) {
				$out->setProperty( self::SCOPED, $render['result'] );
			}
		}
	}

	/**
	 * A cache hit for an already-current article needs the same proof at
	 * response time as any other semantic cache consumer. An older root
	 * stamp alone cannot certify this. Also respect MediaWiki's ordinary
	 * ParserOutput expiry/touched checks: the graph digest says nothing
	 * about unrelated dynamic content on the article.
	 */
	private static function semanticStillCurrent( OutputPage $out, array $record ): bool {
		$output = $out->getProperty( self::SEMANTIC_OUTPUT );
		if ( !GraphRenderCache::semanticEnabled() || !$output instanceof ParserOutput ||
			!$output->isCacheable() || (int)$output->getCacheRevisionId() !== $record['revision'] ) {
			return false;
		}
		try {
			$title = $out->getTitle();
			$identity = AnonymousCacheSafety::forTitle( $title );
			if ( $identity === null || $identity['pageId'] !== $record['id'] ||
				$identity['revisionId'] !== $record['revision'] || $output->expired( $identity['touched'] ) ) {
				return false;
			}
			return GraphRenderCache::admits( $output->getExtensionData( GraphRenderCache::DATA_KEY ),
				$title, $record['id'], $record['revision'], $identity['touched'], 'page-view' );
		} catch ( \Throwable $error ) {
			return false;
		}
	}

	/** Re-observe the actual scoped navigation; a mere marker is not a proof. */
	private static function scopedStillCurrent( OutputPage $out, array $record ): bool {
		$previous = $out->getProperty( self::SCOPED );
		if ( !is_array( $previous ) || !self::matchesTarget( $previous['cache_stamp'], $record ) ) {
			return false;
		}
		try {
			$language = MediaWikiServices::getInstance()->getContentLanguage()->getCode();
			$contract = GraphReadReview::configuredContract( $language );
			if ( $contract === null || $previous['cache_stamp']['contract'] !== $contract ) {
				return false;
			}
			$current = GraphParentNavigation::observeCurrent( $record['id'], $record['title'],
				$record['revision'], $language, $contract, viewer: $out->getContext()->getAuthority() );
			return $current['status'] === 'candidate' &&
				$current['cache_witness'] === $previous['cache_witness'] &&
				$current['navigation'] == $previous['navigation'];
		} catch ( \Throwable $error ) {
			return false;
		}
	}

	/**
	 * A clean preflight alone is not success: the graph may change during
	 * rendering. Do not release the session target until the actual output
	 * has a successful root-navigation stamp and no unavailable marker.
	 */
	public static function finishView( OutputPage $out ): void {
		$record = $out->getProperty( self::TARGET );
		if ( !is_array( $record ) || $out->getProperty( self::WAITING ) ) {
			return;
		}
		$stamp = $out->getProperty( self::PROOF );
		// When an actual v4 output exists, prefer its complete semantic
		// proof over the old root's exact-generation shortcut. It can
		// survive a newer clean epoch or a sealed unaffected pending scope.
		$verified = $out->getProperty( self::SEMANTIC_OUTPUT ) instanceof ParserOutput ?
			self::semanticStillCurrent( $out, $record ) :
			( ( is_array( $stamp ) &&
				is_string( $stamp['contract'] ?? null ) && is_int( $stamp['epoch'] ?? null ) &&
				is_int( $stamp['valid_until'] ?? null ) &&
				GraphReadReview::currentEpochMatches( $stamp['contract'], $stamp['epoch'], $stamp['valid_until'] ) ) ||
				self::scopedStillCurrent( $out, $record ) );
		if ( $verified &&
			(int)$out->getRevisionId() === $record['revision'] &&
			!str_contains( $out->getHTML(), 'wk-graph-navigation-unavailable' ) &&
			!str_contains( $out->getHTML(), 'data-wk-graph-navigation="unavailable"' ) ) {
			self::forget( $out, $record );
			return;
		}
		// Missing OR superseded proof means no first article yet. Never
		// present the known incomplete header as a successful saved view.
		self::showWait( $out, $record, true );
	}

	/** No sleeping PHP worker, repeated POST, global purge or cached error page. */
	private static function showWait( OutputPage $out, array $record, bool $late = false ): void {
		$out->setProperty( self::WAITING, true );
		$out->disableClientCache();
		$out->lowerCdnMaxage( 0 );
		$out->setRobotPolicy( 'noindex,nofollow' );
		$out->setArticleRelated( false );
		$out->setStatusCode( 503 );
		// OutputPage::output sends its initial status before BeforePageDisplay.
		if ( $late ) {
			$out->getRequest()->response()->statusHeader( 503 );
		}
		$retry = time() < $record['retry_until'];
		if ( $retry ) {
			$out->getRequest()->response()->header( 'Retry-After: ' . self::INTERVAL_SECONDS );
			$out->addHeadItem( 'wikidebates-post-move-retry', Html::element( 'meta', [
				'http-equiv' => 'refresh', 'content' => (string)self::INTERVAL_SECONDS,
			] ) );
		}
		$out->clearHTML();
		$out->addHTML( Html::rawElement( 'div', [
			'class' => 'wk-graph-post-move-wait', 'role' => 'status',
		], Html::element( 'p', [], $out->msg( $retry ?
			'wikidebates-post-move-wait' : 'wikidebates-post-move-retry' )->text() ) .
			Html::rawElement( 'p', [], Html::element( 'a', [
				'href' => $out->getTitle()->getLocalURL(),
			], $out->msg( 'wikidebates-post-move-retry-link' )->text() ) ) ) );
	}
}
