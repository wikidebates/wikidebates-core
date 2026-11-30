<?php

namespace MediaWiki\Extension\Wikidebates;

use MediaWiki\Api\ApiMain;
use MediaWiki\Api\ApiUsageException;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Context\DerivativeContext;
use MediaWiki\Context\IContextSource;
use MediaWiki\EditPage\EditPage;
use MediaWiki\Html\Html;
use MediaWiki\MediaWikiServices;
use MediaWiki\Request\DerivativeRequest;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Session\CsrfTokenSet;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Title\Title;
use MediaWiki\WikiMap\WikiMap;
use Wikimedia\Rdbms\IDBAccessObject;

/** Explicit editorial follow-up to a successful interactive page move. */
final class ArgumentRename {
	private const SESSION_KEY = 'wikidebates-argument-rename';
	private const MAX_ALIASES = 100;
	private const MAX_PARENTS = 200;
	private const TTL = 1800;

	public static function onSpecialMovepageAfterMove( $movePage, Title $oldTitle, Title $newTitle ): void {
		$context = $movePage->getContext();
		if ( !$context->getUser()->isRegistered() || $oldTitle->getNamespace() !== NS_MAIN ||
			$newTitle->getNamespace() !== NS_MAIN ) {
			return;
		}
		try {
			$proposal = self::prepare( $context, $oldTitle->getText(), $newTitle->getText() );
			if ( $proposal === null || ( !$proposal['parents'] && !$proposal['argument'] ) ) {
				return;
			}
			$session = $context->getRequest()->getSession();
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
		IContextSource $context, int $id, string $old, string $new, array $config, callable $resolve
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
		$content = $revision ? $revision->getContent( SlotRecord::MAIN ) : null;
		if ( !$content instanceof WikitextContent || $revision->getPageId() !== $id ) {
			return null;
		}
		$plan = ArgumentTitleUpdate::plan( $content->getText(), $old, $new, $config, $resolve );
		return $plan + [ 'title' => $title, 'revision' => $revision->getId() ];
	}

	private static function ownName(
		IContextSource $context, array $child, string $old, string $new, array $config
	): ?array {
		$title = $child['title'];
		if ( !$context->getAuthority()->authorizeWrite( 'edit', $title ) ) {
			return null;
		}
		return ArgumentTitleUpdate::planName( $child['content']->getText(), $old, $new, $config ) +
			[ 'title' => $title, 'revision' => $child['revision']->getId() ];
	}

	private static function snapshot( array $plan ): array {
		return [
			'title' => $plan['title']->getPrefixedText(),
			'revision' => $plan['revision'],
			'count' => $plan['changed'],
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
			if ( $plan === null ) {
				continue;
			}
			if ( $plan['changed'] ) {
				$parents[$parentId] = self::snapshot( $plan );
			}
		}
		uasort( $parents, static fn ( array $a, array $b ): int => strcmp( $a['title'], $b['title'] ) );
		$own = self::ownName( $context, $child, $old, $new, $config );
		return [ 'old' => $old, 'new' => $new, 'child' => $id, 'parents' => $parents,
			'argument' => $own && $own['changed'] ? self::snapshot( $own ) : null,
			'targets' => $candidates['targets'] ];
	}

	private static function form( IContextSource $context, array $proposal ): string {
		$msg = static fn ( string $key, ...$params ): string => $context->msg( 'wikidebates-rename-title-' . $key, ...$params )->text();
		$token = ( new CsrfTokenSet( $context->getRequest() ) )->getToken()->toString();
		$parentCount = count( $proposal['parents'] );
		$own = $proposal['argument'] !== null;
		$count = $parentCount + (int)$own;
		$intro = $parentCount ? $msg( 'intro', $parentCount ) : $msg( 'intro-argument' );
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
		if ( $own ) {
			$items[] = new \OOUI\FieldLayout(
				new \OOUI\CheckboxInputWidget( [
					'name' => 'argument',
					'value' => '1',
					'inputId' => 'wk-rename-argument-name',
					'selected' => true,
				] ),
				[ 'label' => $msg( 'own-name' ), 'align' => 'inline', 'classes' => [ 'wk-rename-parent' ] ]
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
				'label' => $msg( $parentCount ? 'heading' : 'heading-argument' ),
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

	/** Validate the session-bound proposal and accept only explicitly offered parent IDs. */
	public static function apply( IContextSource $context ): ?array {
		$request = $context->getRequest();
		$session = $request->getSession();
		$user = $context->getUser();
		if ( !$request->wasPosted() || !$user->isRegistered() || $session->getUser()->getId() !== $user->getId() ||
			!( new CsrfTokenSet( $request ) )->matchToken( $request->getText( 'wpEditToken' ) ) ) {
			return null;
		}
		$proposal = $session->get( self::SESSION_KEY );
		if ( !is_array( $proposal ) || !hash_equals( $proposal['id'], $request->getText( 'proposal' ) ) ||
			$proposal['expires'] < time() || $proposal['user'] !== $user->getId() ||
			$proposal['wiki'] !== WikiMap::getCurrentWikiId() ) {
			return null;
		}
		$chosen = $request->getArray( 'parents', [] );
		if ( !is_array( $chosen ) || count( $chosen ) > self::MAX_PARENTS ) {
			return null;
		}
		$selected = [];
		foreach ( $chosen as $id ) {
			if ( !is_string( $id ) || !ctype_digit( $id ) || (string)(int)$id !== $id ||
				!isset( $proposal['parents'][(int)$id] ) ) {
				return null;
			}
			$selected[(int)$id] = $proposal['parents'][(int)$id];
		}
		$own = $request->getVal( 'argument', '' );
		if ( $own !== '' ) {
			if ( $own !== '1' || !isset( $proposal['argument'] ) ) {
				return null;
			}
			$selected[$proposal['child']] = $proposal['argument'];
		}
		// Single active proposal per session; a replay cannot offer new edits.
		$session->set( self::SESSION_KEY, null );
		$config = self::config();
		$result = [ 'updated' => 0, 'skipped' => count( $selected ), 'new' => $proposal['new'] ];
		if ( $config === null || MediaWikiServices::getInstance()->getReadOnlyMode()->isReadOnly() ) {
			return $result;
		}
		foreach ( $selected as $id => $snapshot ) {
			try {
				if ( self::save( $context, $id, $snapshot, $proposal, $config ) ) {
					$result['updated']++;
					$result['skipped']--;
				}
			} catch ( \Throwable $e ) {
				// Stop on infrastructure failure rather than attempting further
				// writes in a potentially failed database transaction.
				wfDebugLog( 'Wikidebates', 'Argument rename update interrupted: ' . $e->getMessage() );
				break;
			}
		}
		return $result;
	}

	private static function freshPlan(
		IContextSource $context, int $id, array $snapshot, array $proposal, array $config
	): ?array {
		$child = self::movedArgument( $context, $proposal['new'], $config, $proposal['child'] );
		if ( !$child ) {
			return null;
		}
		if ( $id === $proposal['child'] ) {
			$plan = self::ownName( $context, $child, $proposal['old'], $proposal['new'], $config );
		} else {
			$resolve = self::resolver( $context, $config, $proposal['child'], $proposal['new'], $proposal['targets'] );
			$plan = self::parent( $context, $id, $proposal['old'], $proposal['new'], $config, $resolve );
		}
		if ( !$plan || $plan['title']->getPrefixedText() !== $snapshot['title'] ||
			$plan['revision'] !== $snapshot['revision'] || $plan['changed'] !== $snapshot['count'] ||
			!hash_equals( $snapshot['hash'], hash( 'sha256', $plan['text'] ) ) ) {
			return null;
		}
		return $plan;
	}

	/** Use the rendered section title, in the wiki's content language.
	 * A multi-section edit has no single accurate section link.
	 */
	private static function editSummary( array $plan, string $new ): string {
		$summary = wfMessage( 'wikidebates-rename-title-summary', $new )->inContentLanguage()->plain();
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
		IContextSource $context, int $id, array $snapshot, array $proposal, array $config
	): bool {
		$plan = self::freshPlan( $context, $id, $snapshot, $proposal, $config );
		if ( $plan === null ) {
			return false;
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
			return ( $edit['result'] ?? '' ) === 'Success' && (int)( $edit['pageid'] ?? 0 ) === $id &&
				(int)( $edit['newrevid'] ?? 0 ) > 0;
		} catch ( ApiUsageException $e ) {
			return false;
		} finally {
			$wgTitle = $oldTitle;
			$wgRequest = $oldRequest;
			$guard = null;
		}
	}
}
