<?php

namespace MediaWiki\Extension\Wikidebates;

use MediaWiki\Api\ApiMain;
use MediaWiki\Api\ApiUsageException;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Context\DerivativeContext;
use MediaWiki\Context\IContextSource;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\EditPage\EditPage;
use MediaWiki\Html\Html;
use MediaWiki\MediaWikiServices;
use MediaWiki\Request\DerivativeRequest;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Session\CsrfTokenSet;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Title\Title;
use MediaWiki\WikiMap\WikiMap;
use Wikimedia\Rdbms\DBQueryError;
use Wikimedia\Rdbms\IDBAccessObject;

/** Explicit editorial follow-up to a successful interactive page move. */
final class ArgumentRename {
	private const SESSION_KEY = 'wikidebates-argument-rename';
	private const PROPOSAL_VERSION = 3;
	private const MAX_ALIASES = 100;
	private const MAX_PARENTS = 200;
	private const TTL = 1800;

	/** Native move hook: also covers moves with no eligible displayed titles. */
	public static function onPageMoveCompleting( $old, $new, $user, $pageid, $redirid, $reason, $revision ): void {
		// A move out of an excluded namespace can preserve the revision ID.
		// Restore ordinary queue admission independently of argument rename rules.
		if ( Reading\CachePreparationCoordinator::isExcludedNamespace( $old->getNamespace() ) &&
			!Reading\CachePreparationCoordinator::isExcludedNamespace( $new->getNamespace() ) ) {
			Hooks::queueMovedPageAfterCommit( (int)$pageid );
		}
		if ( $old->getNamespace() !== NS_MAIN ||
			$new->getNamespace() !== NS_MAIN ) {
			return;
		}
		$config = self::config();
		if ( $config === null ) {
			return;
		}
		$content = $revision->getContent( SlotRecord::MAIN );
		if ( !$content instanceof WikitextContent || $content->isRedirect() ) {
			return;
		}
		$root = TemplateSyntax::parse( $content->getText() );
		if ( !$root || $root['start'] !== 0 || $root['name'] !== $config['argumentTemplate'] ) {
			return;
		}
		$child = Title::newFromLinkTarget( $new );
		$sources = $redirid ? [
			[ 'title' => Title::newFromLinkTarget( $old ), 'id' => (int)$redirid, 'revision' => null ],
		] : [];
		ArgumentRelationRefresh::afterRename( $child, (int)$pageid, $sources );
		// Native moves can preserve the revision and omit the edit hook.
		// Queue the actual committed identity for later preparation; the
		// directory change is only a wakeup hint, never a graph certificate.
		if ( ArgumentGraph\GraphReadReview::enabled() ) {
			Hooks::queueMovedPageAfterCommit( (int)$pageid );
		}
	}

	public static function onSpecialMovepageAfterMove( $movePage, Title $oldTitle, Title $newTitle ): void {
		$context = $movePage->getContext();
		if ( !$context->getUser()->isRegistered() || $oldTitle->getNamespace() !== NS_MAIN ||
			$newTitle->getNamespace() !== NS_MAIN ) {
			return;
		}
		try {
			self::rememberMovedArgument( $context, $newTitle );
			$proposal = self::prepare( $context, $oldTitle->getText(), $newTitle->getText(),
				ArgumentGraph\GraphMoveViewGate::enabled() );
			// A real parent can have a customized or absent display label,
			// or be read-only for this editor. Its navigation still depends
			// on the move, even when no editorial confirmation is offered.
			if ( $proposal && !empty( $proposal['viewParents'] ) ) {
				self::rememberMovedArgument( $context, $newTitle, $proposal['child'], $proposal['viewParents'] );
			}
			if ( $proposal === null || !$proposal['parents'] ) {
				return;
			}
			$session = $context->getRequest()->getSession();
			$proposal['version'] = self::PROPOSAL_VERSION;
			$proposal['id'] = bin2hex( random_bytes( 16 ) );
			$proposal['expires'] = time() + self::TTL;
			$proposal['user'] = $context->getUser()->getId();
			$proposal['wiki'] = WikiMap::getCurrentWikiId();
			$session->set( self::SESSION_KEY, $proposal );
			$context->getOutput()->enableOOUI();
			// The native move form loads mediawiki.special, but its success screen does not.
			$context->getOutput()->addModuleStyles( [ 'mediawiki.special', 'ext.wikidebates.argumentRename.styles' ] );
			$context->getOutput()->addModules( 'ext.wikidebates.argumentRename' );
			$context->getOutput()->addHTML( self::form( $context, $proposal ) );
		} catch ( \Throwable $e ) {
			// A failure of this optional follow-up must never turn a completed
			// native move into an apparent failure.
			wfDebugLog( 'Wikidebates', 'Argument rename proposal failed: ' . $e->getMessage() );
			$context->getOutput()->addHTML( Html::element( 'p', [ 'class' => 'warningbox' ],
				$context->msg( 'wikidebates-rename-title-unavailable' )->text() ) );
		}
	}

	/** A continuation can never turn an already committed move into a failed write. */
	private static function rememberMovedArgument( IContextSource $context, Title $title, int $id = 0,
		array $parents = [] ): void {
		try {
			$config = self::config();
			if ( $config === null || !ArgumentGraph\GraphMoveViewGate::enabled() ||
				!( $child = self::movedArgument( $context, $title->getText(), $config, $id ) ) ) {
				return;
			}
			$targets = [ [
				'title' => $child['title'], 'id' => $child['revision']->getPageId(),
				'revision' => $child['revision']->getId(), 'parent' => false,
			] ];
			foreach ( $parents as $parent ) {
				$parentTitle = ArgumentCandidates::title( $parent['title'] );
				if ( $parentTitle ) {
					$targets[] = [
						'title' => $parentTitle, 'id' => $parent['id'],
						'revision' => $parent['revision'], 'parent' => true,
					];
				}
			}
			ArgumentGraph\GraphMoveViewGate::rememberMany( $context, $targets );
		} catch ( \Throwable $error ) {
			wfDebugLog( 'WikidebatesGraphMove', 'Could not record the post-move view continuation' );
		}
	}

	/** Native backlinks are candidates only; never use their presence as proof of a relation. */
	private static function candidateIds( Title $old, Title $new ): array {
		$db = MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase();
		$titles = array_values( array_unique( [ $old->getDBkey(), $new->getDBkey() ] ) );
		$frontier = $titles;
		// Include aliases from earlier renames, within the same bound as the
		// existing argument resolver. Recheck each actual redirect on use.
		for ( $depth = 0; $depth < 5 && $frontier; $depth++ ) {
			$aliases = $db->newSelectQueryBuilder()
				->select( 'page_title' )
				->from( 'redirect' )
				->join( 'page', null, 'page_id = rd_from' )
				->where( [
					'rd_namespace' => NS_MAIN, 'rd_title' => $frontier,
					'page_namespace' => NS_MAIN, 'page_is_redirect' => 1,
				] )
				->limit( self::MAX_ALIASES + 1 )->caller( __METHOD__ )->fetchFieldValues();
			$frontier = array_values( array_diff( $aliases, $titles ) );
			$titles = array_values( array_unique( array_merge( $titles, $frontier ) ) );
			if ( count( $titles ) > self::MAX_ALIASES ) {
				throw new \RuntimeException( 'Argument rename alias limit exceeded' );
			}
		}
		$ids = $db->newSelectQueryBuilder()
			->select( 'pl_from' )->distinct()
			->from( 'pagelinks' )
			->join( 'linktarget', null, 'lt_id = pl_target_id' )
			->join( 'page', null, 'page_id = pl_from' )
			->where( [
				'lt_namespace' => NS_MAIN, 'lt_title' => $titles,
				'page_namespace' => NS_MAIN, 'page_is_redirect' => 0,
			] )
			->orderBy( 'pl_from' )->limit( self::MAX_PARENTS + 1 )
			->caller( __METHOD__ )->fetchFieldValues();
		if ( count( $ids ) > self::MAX_PARENTS ) {
			throw new \RuntimeException( 'Argument rename parent limit exceeded' );
		}
		return [ 'ids' => array_map( 'intval', $ids ), 'targets' => $titles ];
	}

	private static function config(): ?array {
		return AutoParentLink::supportedConfig( MediaWikiServices::getInstance()->getContentLanguage()->getCode() );
	}

	/** Ensure the destination is still this exact nonredirect argument, not a later rename. */
	private static function movedArgument( IContextSource $context, string $new, array $config, int $id = 0 ): ?array {
		$title = ArgumentCandidates::title( $new );
		if ( !$title ) {
			return null;
		}
		$item = ArgumentCandidates::resolveArgument( $context, $title, $config, IDBAccessObject::READ_LATEST );
		if ( $item['status'] !== 'argument' || !$item['title']->equals( $title ) ||
			( $id && $item['revision']->getPageId() !== $id ) ) {
			return null;
		}
		return $item;
	}

	private static function resolver( IContextSource $context, array $config, int $id, string $new, array $targets ): callable {
		$cache = [];
		$allowed = array_fill_keys( $targets, true );
		return static function ( string $name ) use ( $context, $config, $id, $new, $allowed, &$cache ): bool {
			$title = ArgumentCandidates::title( $name );
			if ( !$title ) {
				return false;
			}
			$key = $title->getDBkey();
			if ( !isset( $allowed[$key] ) ) {
				return false;
			}
			if ( !array_key_exists( $key, $cache ) ) {
				$item = ArgumentCandidates::resolveArgument( $context, $title, $config, IDBAccessObject::READ_LATEST );
				$cache[$key] = $item['status'] === 'argument' &&
					$item['revision']->getPageId() === $id && $item['title']->getText() === $new;
			}
			return $cache[$key];
		};
	}

	private static function parent(
		IContextSource $context, int $id, string $old, string $new, array $config, callable $resolve,
		?int $expectedRevision = null, ?callable $onRelated = null
	): ?array {
		$services = MediaWikiServices::getInstance();
		$page = $services->getWikiPageFactory()->newFromID( $id, IDBAccessObject::READ_LATEST );
		if ( !$page ) {
			return null;
		}
		$title = $page->getTitle();
		if ( $title->getNamespace() !== NS_MAIN || !$context->getAuthority()->authorizeRead( 'read', $title ) ) {
			return null;
		}
		$canEdit = $context->getAuthority()->authorizeWrite( 'edit', $title );
		if ( !$canEdit && $onRelated === null ) {
			return null;
		}
		$revision = $services->getRevisionLookup()->getRevisionByTitle( $title, 0, IDBAccessObject::READ_LATEST );
		// A stale revision can never be confirmed; do not decode or transform it.
		if ( !$revision || $revision->getPageId() !== $id ||
			( $expectedRevision !== null && $revision->getId() !== $expectedRevision ) ) {
			return null;
		}
		$content = $revision->getContent( SlotRecord::MAIN );
		if ( !$content instanceof WikitextContent ) {
			return null;
		}
		$text = $content->getText();
		// A literal exact-match label necessarily contains the old title bytes.
		$hasOld = str_contains( $text, $old );
		if ( !$hasOld && $onRelated === null ) {
			return null;
		}
		$related = false;
		$matches = $onRelated === null ? $resolve :
			static function ( string $name ) use ( $resolve, &$related ): bool {
				$match = $resolve( $name );
				$related = $related || $match;
				return $match;
			};
		$plan = ArgumentTitleUpdate::plan( $text, $old, $new, $config, $matches, true );
		if ( $related && $onRelated !== null && $revision->getVisibility() === 0 ) {
			$root = TemplateSyntax::parse( $text );
			// Only root arguments emit the parent-navigation banner and
			// produce the required navigation stamp. A debate must not be
			// held waiting for a stamp that its renderer never produces.
			if ( $root && $root['start'] === 0 && $root['name'] === $config['argumentTemplate'] &&
				$services->getPermissionManager()->userCan( 'read', $services->getUserFactory()->newAnonymous(), $title ) ) {
				$onRelated( [
					'title' => $title->getPrefixedText(), 'id' => $id,
					'revision' => $revision->getId(),
				] );
			}
		}
		// Do not expand the set of writable proposals. Read-only related
		// arguments are targets for navigation, never for a save.
		return $canEdit && $hasOld && $plan['labelsChanged'] ?
			$plan + [ 'title' => $title, 'revision' => $revision->getId() ] : null;
	}

	private static function snapshot( array $plan ): array {
		return [
			'title' => $plan['title']->getPrefixedText(),
			'revision' => $plan['revision'],
			'count' => $plan['labelsChanged'],
			'hash' => hash( 'sha256', $plan['text'] ),
		];
	}

	/** Read-only snapshot. Page identities and revisions, not client-supplied text, are authoritative. */
	public static function prepare( IContextSource $context, string $old, string $new,
		bool $includeViewParents = false ): ?array {
		$config = self::config();
		if ( $config === null || $old === $new ||
			!ArgumentTitleUpdate::safeLabel( $old ) || !ArgumentTitleUpdate::safeLabel( $new ) ) {
			return null;
		}
		$oldTitle = ArgumentCandidates::title( $old );
		$child = self::movedArgument( $context, $new, $config );
		if ( !$oldTitle || !$child ) {
			return null;
		}
		$id = $child['revision']->getPageId();
		$candidates = self::candidateIds( $oldTitle, $child['title'] );
		$resolve = self::resolver( $context, $config, $id, $new, $candidates['targets'] );
		$parents = [];
		$viewParents = [];
		$onRelated = $includeViewParents ? static function ( array $parent ) use ( &$viewParents ): void {
			$viewParents[$parent['id']] = $parent;
		} : null;
		foreach ( $candidates['ids'] as $parentId ) {
			if ( $parentId === $id ) {
				continue;
			}
			$plan = self::parent( $context, $parentId, $old, $new, $config, $resolve, null, $onRelated );
			if ( $plan && $plan['changed'] ) {
				$parents[$parentId] = self::snapshot( $plan );
			}
		}
		uasort( $parents, static fn ( array $a, array $b ): int => strcmp( $a['title'], $b['title'] ) );
		return [ 'old' => $old, 'new' => $new, 'child' => $id, 'parents' => $parents,
			'targets' => $candidates['targets'] ] + ( $includeViewParents ? [ 'viewParents' => $viewParents ] : [] );
	}

	private static function form( IContextSource $context, array $proposal ): string {
		$msg = static fn ( string $key, ...$params ): string => $context->msg( 'wikidebates-rename-title-' . $key, ...$params )->text();
		$token = ( new CsrfTokenSet( $context->getRequest() ) )->getToken()->toString();
		$count = count( $proposal['parents'] );
		$intro = $msg( 'intro', $count );
		$items = [ new \OOUI\PanelLayout( [
			'expanded' => false,
			'content' => [ new \OOUI\HtmlSnippet( Html::element( 'p', [], $intro ) ) ],
		] ) ];
		if ( $count > 1 ) {
			$toggle = new \OOUI\ButtonInputWidget( [
				'id' => 'wk-rename-toggle',
				'type' => 'button',
				'label' => $msg( 'deselect-all' ),
				'framed' => false,
				'flags' => [ 'progressive' ],
			] );
			// A nonfunctional control must not appear without JavaScript.
			$toggle->toggle( false );
			$items[] = new \OOUI\PanelLayout( [ 'expanded' => false, 'content' => [ $toggle ] ] );
		}
		foreach ( $proposal['parents'] as $id => $parent ) {
			$label = $parent['title'];
			if ( $parent['count'] > 1 ) {
				$label .= ' ' . $msg( 'occurrences', $parent['count'] );
			}
			$items[] = new \OOUI\FieldLayout(
				new \OOUI\CheckboxInputWidget( [
					'name' => 'parents[]',
					'value' => (string)$id,
					'inputId' => 'wk-rename-parent-' . $id,
					'selected' => true,
				] ),
				[ 'label' => $label, 'align' => 'inline', 'classes' => [ 'wk-rename-parent' ] ]
			);
		}
		$new = ArgumentCandidates::title( $proposal['new'] );
		$items[] = new \OOUI\PanelLayout( [
			'expanded' => false,
			'classes' => [ 'wk-rename-actions' ],
			'content' => [
				new \OOUI\ButtonInputWidget( [
					'id' => 'wk-rename-submit',
					'type' => 'submit',
					'label' => $msg( 'submit-count', $count ),
					'flags' => [ 'primary', 'progressive' ],
				] ),
				new \OOUI\ButtonWidget( [
					'href' => $new->getLocalURL(),
					'label' => $msg( 'skip' ),
					'framed' => false,
				] ),
			],
		] );
		$form = new \OOUI\FormLayout( [
			'id' => 'wk-rename-form',
			'method' => 'post',
			'action' => SpecialPage::getTitleFor( 'UpdateArgumentTitles' )->getLocalURL(),
			'items' => [ new \OOUI\FieldsetLayout( [
				'id' => 'wk-rename-heading',
				'label' => $msg( 'heading' ),
				'items' => $items,
			] ) ],
		] );
		$form->appendContent( new \OOUI\HtmlSnippet(
			Html::hidden( 'proposal', $proposal['id'] ) . Html::hidden( 'wpEditToken', $token )
		) );
		return (string)new \OOUI\PanelLayout( [
			'classes' => [ 'movepage-wrapper', 'wk-rename-panel' ],
			'expanded' => false,
			'padded' => true,
			'framed' => true,
			'content' => [ $form ],
		] );
	}

	/**
	 * Validate and consume the session-bound proposal in the main request.
	 * Complete the response only after the independent edit transactions.
	 * The callback receives null for an invalid proposal.
	 */
	public static function apply( IContextSource $context, callable $finish ): void {
		$request = $context->getRequest();
		$session = $request->getSession();
		$user = $context->getUser();
		if ( !$request->wasPosted() || !$user->isRegistered() || $session->getUser()->getId() !== $user->getId() ||
			!( new CsrfTokenSet( $request ) )->matchToken( $request->getText( 'wpEditToken' ) ) ) {
			$finish( null );
			return;
		}
		$proposal = $session->get( self::SESSION_KEY );
		if ( !is_array( $proposal ) || ( $proposal['version'] ?? null ) !== self::PROPOSAL_VERSION || !hash_equals( $proposal['id'], $request->getText( 'proposal' ) ) ||
			$proposal['expires'] < time() || $proposal['user'] !== $user->getId() ||
			$proposal['wiki'] !== WikiMap::getCurrentWikiId() ) {
			$finish( null );
			return;
		}
		$chosen = $request->getArray( 'parents', [] );
		if ( !is_array( $chosen ) || count( $chosen ) > self::MAX_PARENTS ) {
			$finish( null );
			return;
		}
		$selected = [];
		foreach ( $chosen as $id ) {
			if ( !is_string( $id ) || !ctype_digit( $id ) || (string)(int)$id !== $id ||
				(int)$id === $proposal['child'] || !isset( $proposal['parents'][(int)$id] ) ) {
				$finish( null );
				return;
			}
			$selected[(int)$id] = $proposal['parents'][(int)$id];
		}
		// Reject obsolete own-name confirmations, including a form opened
		// before deployment. This operation must never edit the moved page.
		if ( isset( $proposal['argument'] ) || $request->getVal( 'argument', '' ) !== '' ) {
			$finish( null );
			return;
		}
		// Single active proposal per session; a replay cannot offer new edits.
		$session->set( self::SESSION_KEY, null );
		$config = self::config();
		$result = [ 'updated' => 0, 'skipped' => count( $selected ), 'new' => $proposal['new'] ];
		if ( !$selected || $config === null || MediaWikiServices::getInstance()->getReadOnlyMode()->isReadOnly() ) {
			$finish( $result );
			return;
		}

		// Native deferred updates run after the main request transaction and
		// before output. Each selected parent gets a fresh transaction round,
		// rather than sharing a potentially old InnoDB read view with every
		// preceding edit. MediaWiki owns commit, rollback and error logging.
		$sources = [];
		foreach ( $selected as $id => $snapshot ) {
			self::scheduleSave( $context, $id, $snapshot, $proposal, $config, $result, $sources );
		}
		$db = MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase();
		DeferredUpdates::addCallableUpdate( static function () use ( $context, $proposal, &$result, &$sources, $finish ): void {
			if ( $sources ) {
				$title = ArgumentCandidates::title( $proposal['new'] );
				if ( $title ) {
					$parents = $proposal['viewParents'] ?? [];
					foreach ( $sources as $source ) {
						if ( isset( $parents[$source['id']] ) ) {
							// Record only the revision that actually committed,
							// not a proposal revision or a skipped edit.
							$parents[$source['id']] = [
								'title' => $source['title']->getPrefixedText(), 'id' => $source['id'],
								'revision' => $source['revision'],
							];
						}
					}
					// Even a parent viewed after the move needs a new
					// continuation when confirmation makes the graph dirty.
					self::rememberMovedArgument( $context, $title, $proposal['child'], $parents );
				}
				ArgumentRelationRefresh::afterRename(
					ArgumentCandidates::title( $proposal['new'] ), $proposal['child'], $sources
				);
			}
			$finish( $result );
		}, DeferredUpdates::PRESEND, $db );
	}

	private static function scheduleSave(
		IContextSource $context, int $id, array $snapshot, array $proposal, array $config,
		array &$result, array &$sources, bool $firstAttempt = true
	): void {
		$services = MediaWikiServices::getInstance();
		$db = $services->getConnectionProvider()->getPrimaryDatabase();
		DeferredUpdates::addCallableUpdate( static function () use (
			$context, $id, $snapshot, $proposal, $config, &$result, &$sources, $firstAttempt
		): void {
			if ( !$firstAttempt ) {
				// Discard only process-local title/link state after rollback.
				// freshPlan will reread the reviewed revision on the primary.
				Title::clearCaches();
			}
			try {
				$revisionId = self::save( $context, $id, $snapshot, $proposal, $config );
			} catch ( DBQueryError $e ) {
				// MariaDB snapshot isolation can abort the entire transaction
				// at the initial page row lock, even for a page_touched change.
				// Never retry a query in the failed transaction. Queue at most
				// one fresh round, then let DeferredUpdates roll back this one.
				if ( $firstAttempt && (int)$e->errno === 1020 && $e->fname === 'WikiPage::lockAndGetLatest' ) {
					self::scheduleSave( $context, $id, $snapshot, $proposal, $config, $result, $sources, false );
				}
				throw $e;
			}
			if ( $revisionId === null ) {
				return;
			}
			// A successful API result is not yet a committed revision. Count
			// only after native commit, and refresh only committed parents.
			MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase()
				->onTransactionCommitOrIdle( static function () use (
					$id, $snapshot, $revisionId, &$result, &$sources
				): void {
					$result['updated']++;
					$result['skipped']--;
					$sources[] = [
						'title' => Title::newFromText( $snapshot['title'] ),
						'id' => $id,
						'revision' => $revisionId,
					];
				}, __METHOD__ );
		}, DeferredUpdates::PRESEND, $firstAttempt ? $db : [] );
		// A retry deliberately has no dependency on the aborted transaction.
	}

	private static function freshPlan(
		IContextSource $context, int $id, array $snapshot, array $proposal, array $config
	): ?array {
		if ( $id === $proposal['child'] ||
			!self::movedArgument( $context, $proposal['new'], $config, $proposal['child'] ) ) {
			return null;
		}
		$resolve = self::resolver( $context, $config, $proposal['child'], $proposal['new'], $proposal['targets'] );
		$plan = self::parent( $context, $id, $proposal['old'], $proposal['new'], $config, $resolve, $snapshot['revision'] );
		if ( !$plan || $plan['title']->getPrefixedText() !== $snapshot['title'] ||
			$plan['labelsChanged'] !== $snapshot['count'] ||
			!hash_equals( $snapshot['hash'], hash( 'sha256', $plan['text'] ) ) ) {
			return null;
		}
		return $plan;
	}

	private static function editSummary( array $plan, string $new ): string {
		$summary = wfMessage( 'wikidebates-rename-title-summary', $new )->inContentLanguage()->plain();
		return self::sectionedSummary( $plan['roles'], $summary );
	}

	/** Use the rendered section title, in the wiki's content language.
	 * A multi-section edit has no single accurate section link.
	 */
	public static function sectionedSummary( array $roles, string $summary ): string {
		if ( count( $roles ) !== 1 ) {
			return $summary;
		}
		$key = match ( $roles[0] ) {
			'Argument pour', 'Pro argument' => 'wikidebates-debate-text-args-pro-title',
			'Argument contre', 'Con argument' => 'wikidebates-debate-text-args-con-title',
			'Justification' => 'wikidebates-common-labels-justifications-label',
			'Objection' => 'wikidebates-common-labels-objections-label',
			default => null,
		};
		return $key === null ? $summary :
			'/* ' . wfMessage( $key )->inContentLanguage()->plain() . ' */ ' . $summary;
	}

	/** Standard edit API: no bypass of protection, filters, blocks or cache invalidation. */
	private static function save(
		IContextSource $context, int $id, array $snapshot, array $proposal, array $config
	): ?int {
		$plan = self::freshPlan( $context, $id, $snapshot, $proposal, $config );
		if ( $plan === null ) {
			return null;
		}
		$services = MediaWikiServices::getInstance();
		$title = $plan['title'];
		// Reject even a normally mergeable concurrent edit. The proposal is
		// only valid for the reviewed revision and the same resolved child.
		$guard = $services->getHookContainer()->scopedRegister( 'EditFilterMergedContent',
			static function ( $editContext, $content, $status, $summary, $user, $minor ) use (
				$context, $id, $snapshot, $proposal, $config, $plan, $title
			): bool {
				if ( !$editContext->getTitle()->equals( $title ) ) {
					return true;
				}
				$fresh = self::freshPlan( $context, $id, $snapshot, $proposal, $config );
				if ( !$content instanceof WikitextContent || !$fresh || $fresh['text'] !== $plan['text'] ||
					$content->getText() !== $plan['text'] ) {
					$status->fatal( 'wikidebates-rename-title-conflict' );
					$status->value = EditPage::AS_HOOK_ERROR_EXPECTED;
					return false;
				}
				return true;
			}
		);
		$request = $context->getRequest();
		$editContext = new DerivativeContext( $context );
		$editContext->setTitle( $title );
		$editContext->setRequest( new DerivativeRequest( $request, [
			'action' => 'edit', 'pageid' => $id, 'baserevid' => $snapshot['revision'],
			'text' => $plan['text'], 'nocreate' => 1, 'notminor' => 1, 'watchlist' => 'nochange',
			'assert' => 'user', 'token' => $request->getText( 'wpEditToken' ),
			'summary' => self::editSummary( $plan, $proposal['new'] ),
		], true ) );
		global $wgTitle, $wgRequest;
		$oldTitle = $wgTitle;
		$oldRequest = $wgRequest;
		try {
			$api = new ApiMain( $editContext, true, true );
			$api->execute();
			$edit = $api->getResult()->getResultData( [ 'edit' ], [ 'Strip' => 'all' ] );
			$revisionId = (int)( $edit['newrevid'] ?? 0 );
			return ( $edit['result'] ?? '' ) === 'Success' && (int)( $edit['pageid'] ?? 0 ) === $id &&
				$revisionId > 0 ? $revisionId : null;
		} catch ( ApiUsageException $e ) {
			return null;
		} finally {
			$wgTitle = $oldTitle;
			$wgRequest = $oldRequest;
			$guard = null;
		}
	}
}
