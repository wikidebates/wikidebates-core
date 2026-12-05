<?php

namespace MediaWiki\Extension\Wikidebates;

use MediaWiki\Api\ApiMain;
use MediaWiki\Api\ApiUsageException;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Context\DerivativeContext;
use MediaWiki\Context\IContextSource;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\EditPage\EditPage;
use MediaWiki\Extension\DebatePHP\NativeSemanticApi;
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

/** Canonical target maintenance and optional editorial follow-up to an interactive move. */
final class ArgumentRename {
	private const SESSION_KEY = 'wikidebates-argument-rename';
	private const PROPOSAL_VERSION = 2;
	private const MAX_ALIASES = 100;
	private const MAX_PARENTS = 200;
	private const TTL = 1800;

	/** Native move hook: also covers moves with no eligible displayed titles. */
	public static function onPageMoveCompleting( $old, $new, $user, $pageid, $redirid, $reason, $revision ): void {
		if ( !NativeSemanticApi::available() || $old->getNamespace() !== NS_MAIN ||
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
		ArgumentSemanticRefresh::afterRename( $child, (int)$pageid, $sources );
	}

	public static function onSpecialMovepageAfterMove( $movePage, Title $oldTitle, Title $newTitle ): void {
		$context = $movePage->getContext();
		if ( !$context->getUser()->isRegistered() || $oldTitle->getNamespace() !== NS_MAIN ||
			$newTitle->getNamespace() !== NS_MAIN ) {
			return;
		}
		try {
			$proposal = self::prepare( $context, $oldTitle->getText(), $newTitle->getText() );
			if ( $proposal === null || !$proposal['parents'] ) {
				return;
			}
			$session = $context->getRequest()->getSession();
			$session->set( self::SESSION_KEY, null );
			// With no editorial decision to make, apply technical updates on
			// the native POST itself. Keep native success output and report refusals.
			if ( !self::editorialParents( $proposal ) ) {
				$config = self::config();
				$token = ( new CsrfTokenSet( $context->getRequest() ) )->getToken()->toString();
				self::schedule( $context, $proposal, [], $config, $token,
					static function ( array $result ) use ( $context ): void {
						$context->getOutput()->addHTML( Html::element( 'p', [],
							$context->msg( 'wikidebates-rename-title-updated', $result['updated'] )->text() ) );
						if ( $result['skipped'] ) {
							$context->getOutput()->addHTML( Html::element( 'p', [ 'class' => 'warningbox' ],
								$context->msg( 'wikidebates-rename-title-technical-skipped', $result['skipped'] )->text() ) );
						}
					} );
				return;
			}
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
		?int $expectedRevision = null, ?bool $withLabels = null
	): ?array {
		$services = MediaWikiServices::getInstance();
		$page = $services->getWikiPageFactory()->newFromID( $id, IDBAccessObject::READ_LATEST );
		if ( !$page ) {
			return null;
		}
		$title = $page->getTitle();
		if ( $title->getNamespace() !== NS_MAIN || !$context->getAuthority()->authorizeRead( 'read', $title ) ||
			!$context->getAuthority()->authorizeWrite( 'edit', $title ) ) {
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
		$identity = [ 'title' => $title, 'revision' => $revision->getId() ];
		// Old aliases and customized labels may not contain the old title at all.
		if ( $withLabels !== null ) {
			return ArgumentTitleUpdate::plan( $text, $old, $new, $config, $resolve, true, $withLabels ) + $identity;
		}
		$combined = ArgumentTitleUpdate::plan( $text, $old, $new, $config, $resolve, true, true );
		$technical = $combined['labelsChanged']
			? ArgumentTitleUpdate::plan( $text, $old, $new, $config, $resolve, true, false )
			: $combined;
		return $identity + [ 'combined' => $combined, 'technical' => $technical ];
	}

	private static function snapshot( array $plan ): array {
		return [
			'title' => $plan['title']->getPrefixedText(),
			'revision' => $plan['revision'],
			'count' => $plan['changed'],
			'labels' => $plan['labelsChanged'],
			'targets' => $plan['targetsChanged'],
			'hash' => hash( 'sha256', $plan['text'] ),
		];
	}

	/** Read-only snapshot. Page identities and revisions, not client-supplied text, are authoritative. */
	public static function prepare( IContextSource $context, string $old, string $new ): ?array {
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
		foreach ( $candidates['ids'] as $parentId ) {
			if ( $parentId === $id ) {
				continue;
			}
			$plan = self::parent( $context, $parentId, $old, $new, $config, $resolve );
			if ( $plan && $plan['combined']['changed'] ) {
				$parents[$parentId] = [
					'title' => $plan['title']->getPrefixedText(),
					'count' => $plan['combined']['labelsChanged'],
					'combined' => self::snapshot( $plan['combined'] + $plan ),
					'technical' => self::snapshot( $plan['technical'] + $plan ),
				];
			}
		}
		uasort( $parents, static fn ( array $a, array $b ): int => strcmp( $a['title'], $b['title'] ) );
		return [ 'old' => $old, 'new' => $new, 'child' => $id, 'parents' => $parents,
			'targets' => $candidates['targets'] ];
	}

	private static function editorialParents( array $proposal ): array {
		return array_filter( $proposal['parents'], static fn ( array $parent ): bool => $parent['count'] > 0 );
	}

	private static function form( IContextSource $context, array $proposal ): string {
		$msg = static fn ( string $key, ...$params ): string => $context->msg( 'wikidebates-rename-title-' . $key, ...$params )->text();
		$token = ( new CsrfTokenSet( $context->getRequest() ) )->getToken()->toString();
		$editorial = self::editorialParents( $proposal );
		$count = count( $editorial );
		$intro = $msg( 'intro', $count );
		$hasTechnical = (bool)array_filter( $proposal['parents'],
			static fn ( array $parent ): bool => $parent['technical']['count'] > 0 );
		$items = [ new \OOUI\PanelLayout( [
			'expanded' => false,
			'content' => [ new \OOUI\HtmlSnippet(
				( $hasTechnical ? Html::element( 'p', [], $msg( 'technical-intro' ) ) : '' ) .
					Html::element( 'p', [], $intro )
			) ],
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
		foreach ( $editorial as $id => $parent ) {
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
				new \OOUI\ButtonInputWidget( [
					'id' => 'wk-rename-preserve-titles',
					'type' => 'submit',
					'name' => 'preserveTitles',
					'value' => '1',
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
		if ( !is_array( $proposal ) || ( $proposal['version'] ?? null ) !== self::PROPOSAL_VERSION ||
			!hash_equals( $proposal['id'], $request->getText( 'proposal' ) ) ||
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
				(int)$id === $proposal['child'] || empty( $proposal['parents'][(int)$id]['count'] ) ) {
				$finish( null );
				return;
			}
			$selected[(int)$id] = true;
		}
		// Reject obsolete own-name confirmations, including a form opened
		// before deployment. This operation must never edit the moved page.
		if ( isset( $proposal['argument'] ) || $request->getVal( 'argument', '' ) !== '' ) {
			$finish( null );
			return;
		}
		$preserve = $request->getVal( 'preserveTitles', '' );
		if ( !in_array( $preserve, [ '', '1' ], true ) ) {
			$finish( null );
			return;
		}
		// Single active proposal per session; a replay cannot offer new edits.
		$session->set( self::SESSION_KEY, null );
		self::schedule( $context, $proposal, $preserve === '1' ? [] : $selected,
			self::config(), $request->getText( 'wpEditToken' ), $finish );
	}

	private static function schedule(
		IContextSource $context, array $proposal, array $selected, ?array $config, string $token, callable $finish
	): void {
		$plans = [];
		foreach ( $proposal['parents'] as $id => $parent ) {
			$withLabels = isset( $selected[$id] );
			$snapshot = $parent[$withLabels ? 'combined' : 'technical'];
			if ( $snapshot['count'] ) {
				$plans[$id] = $snapshot + [ 'withLabels' => $withLabels ];
			}
		}
		$result = [ 'updated' => 0, 'skipped' => count( $plans ), 'new' => $proposal['new'],
			'technicalSkipped' => count( array_filter( $plans, static fn ( array $plan ): bool => !$plan['withLabels'] ) ) ];
		if ( !$plans || $config === null || MediaWikiServices::getInstance()->getReadOnlyMode()->isReadOnly() ) {
			$finish( $result );
			return;
		}

		// Native deferred updates run after the main request transaction and
		// before output. Each affected parent gets a fresh transaction round,
		// rather than sharing a potentially old InnoDB read view with every
		// preceding edit. MediaWiki owns commit, rollback and error logging.
		$sources = [];
		foreach ( $plans as $id => $snapshot ) {
			self::scheduleSave( $context, $id, $snapshot, $proposal, $config, $token, $result, $sources );
		}
		$db = MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase();
		DeferredUpdates::addCallableUpdate( static function () use ( $proposal, &$result, &$sources, $finish ): void {
			if ( $sources ) {
				ArgumentSemanticRefresh::afterRename(
					ArgumentCandidates::title( $proposal['new'] ), $proposal['child'], $sources
				);
			}
			$finish( $result );
		}, DeferredUpdates::PRESEND, $db );
	}

	private static function scheduleSave(
		IContextSource $context, int $id, array $snapshot, array $proposal, array $config,
		string $token, array &$result, array &$sources, bool $firstAttempt = true
	): void {
		$services = MediaWikiServices::getInstance();
		$db = $services->getConnectionProvider()->getPrimaryDatabase();
		DeferredUpdates::addCallableUpdate( static function () use (
			$context, $id, $snapshot, $proposal, $config, $token, &$result, &$sources, $firstAttempt
		): void {
			if ( !$firstAttempt ) {
				// Discard only process-local title/link state after rollback.
				// freshPlan will reread the reviewed revision on the primary.
				Title::clearCaches();
			}
			try {
				$revisionId = self::save( $context, $id, $snapshot, $proposal, $config, $token );
			} catch ( DBQueryError $e ) {
				// MariaDB snapshot isolation can abort the entire transaction
				// at the initial page row lock, even for a page_touched change.
				// Never retry a query in the failed transaction. Queue at most
				// one fresh round, then let DeferredUpdates roll back this one.
				if ( $firstAttempt && (int)$e->errno === 1020 && $e->fname === 'WikiPage::lockAndGetLatest' ) {
					self::scheduleSave( $context, $id, $snapshot, $proposal, $config, $token, $result, $sources, false );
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
					if ( !$snapshot['withLabels'] ) {
						$result['technicalSkipped']--;
					}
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
		$plan = self::parent( $context, $id, $proposal['old'], $proposal['new'], $config, $resolve,
			$snapshot['revision'], $snapshot['withLabels'] );
		if ( !$plan || $plan['title']->getPrefixedText() !== $snapshot['title'] ||
			$plan['changed'] !== $snapshot['count'] || $plan['labelsChanged'] !== $snapshot['labels'] ||
			$plan['targetsChanged'] !== $snapshot['targets'] ||
			!hash_equals( $snapshot['hash'], hash( 'sha256', $plan['text'] ) ) ) {
			return null;
		}
		return $plan;
	}

	/** Use the rendered section title, in the wiki's content language.
	 * A multi-section edit has no single accurate section link.
	 */
	private static function editSummary( array $plan, string $new ): string {
		$key = $plan['labelsChanged'] ? 'summary' : 'summary-target';
		$summary = wfMessage( 'wikidebates-rename-title-' . $key, $new )->inContentLanguage()->plain();
		if ( count( $plan['roles'] ) !== 1 ) {
			return $summary;
		}
		$key = match ( $plan['roles'][0] ) {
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
		IContextSource $context, int $id, array $snapshot, array $proposal, array $config, string $token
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
			'assert' => 'user', 'token' => $token,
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
