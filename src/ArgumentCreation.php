<?php

namespace MediaWiki\Extension\Wikidebates;

use MediaWiki\Content\WikitextContent;
use MediaWiki\Context\IContextSource;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\DebatePHP\MessageCatalog;
use MediaWiki\Html\Html;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\IDBAccessObject;

/** Native handoff to the site's existing PageForms creation form. */
final class ArgumentCreation {
	private const MARKER = 'wkaddargument';
	private const PARENT = 'wkaddargumentparent';
	private const RELATION = 'wkaddargumentrelation';
	private const RECOVERY_SESSION_KEY = 'wikidebates-addargument-recoveries';
	private const MAX_RECOVERIES = 5;

	private static ?Title $activeTarget = null;
	private static int $failedRevisionId = 0;

	/** Scoped handlers live only during the explicitly marked FormEdit request. */
	private static array $guards = [];

	/**
	 * The exact-title check is authoritative even when lexical search is down.
	 * Recheck creation and parent edit permissions in the actual creation request.
	 */
	public static function validate( IContextSource $context, int $parentId, string $type, string $query ): array {
		$parent = ArgumentCandidates::parent( $context, $parentId, $type );
		if ( $parent === null ) {
			return [ 'status' => 'invalid-context' ];
		}
		$title = ArgumentCandidates::creationTitle( $query );
		if ( $title === null ) {
			return [ 'status' => 'invalid-title' ];
		}
		$exact = ArgumentCandidates::exactForCreation( $context, $title->getPrefixedText(), $parent );
		if ( $exact['status'] !== 'missing' ) {
			return [ 'status' => $exact['status'] ];
		}
		if ( !$context->getAuthority()->authorizeWrite( 'create', $title ) ||
			!$context->getAuthority()->authorizeWrite( 'edit', $title ) ) {
			return [ 'status' => 'creation-denied' ];
		}
		$plan = AutoParentLink::planLink( $parent['content']->getText(), $title->getText(), $type, $parent['config'] );
		if ( !in_array( $plan['status'], [ 'insert', 'already-linked' ], true ) ) {
			return [ 'status' => 'invalid-context' ];
		}
		return [ 'status' => 'missing', 'title' => $title, 'parent' => $parent ];
	}

	private static function formName( IContextSource $context ): ?string {
		$services = MediaWikiServices::getInstance();
		if ( !$services->getSpecialPageFactory()->exists( 'FormEdit' ) || !defined( 'PF_NS_FORM' ) ) {
			return null;
		}
		$lang = $services->getContentLanguage()->getCode();
		$names = MessageCatalog::siteNames( $lang, [ 'wk-reading-form-name' ] );
		$name = $names['wk-reading-form-name'] ?? '';
		$form = Title::makeTitleSafe( PF_NS_FORM, $name );
		if ( !$form || !$context->getAuthority()->authorizeRead( 'read', $form ) ) {
			return null;
		}
		$revision = $services->getRevisionLookup()->getRevisionByTitle( $form, 0, IDBAccessObject::READ_LATEST );
		$content = $revision ? $revision->getContent( SlotRecord::MAIN ) : null;
		// Do not open an absent, hidden or redirected form on an unverified schema.
		if ( !$content instanceof WikitextContent || trim( $content->getText() ) === '' ||
			$content->getRedirectTarget() !== null ) {
			return null;
		}
		return $form->getText();
	}

	public static function handoff(
		IContextSource $context, int $parentId, string $type, string $query, string $original = ''
	): array {
		$result = self::validate( $context, $parentId, $type, $query );
		if ( $result['status'] !== 'missing' ) {
			return $result;
		}
		$form = self::formName( $context );
		if ( $form === null ) {
			return [ 'status' => 'form-unavailable' ];
		}
		$config = $result['parent']['config'];
		$params = [
			'form' => $form,
			'target' => $result['title']->getPrefixedText(),
			self::MARKER => '1',
			self::PARENT => $parentId,
			self::RELATION => $type,
			$config['argumentTemplate'] . '[' . $config['initializationParam'] . ']' => $type . '@' . $parentId,
		];
		$original = $original !== '' ? $original : $query;
		if ( self::matchesCorrection( $original, $result['title'] ) ) {
			$params[EditorialTitle::ORIGINAL] = $original;
		}
		return [ 'status' => 'form', 'url' => SpecialPage::getTitleFor( 'FormEdit' )->getLocalURL( $params ) ];
	}

	/** Validate the notice against native title identity, including first-letter case. */
	private static function matchesCorrection( string $original, Title $target ): bool {
		return EditorialTitle::hasRemovablePeriod( $original ) &&
			ArgumentCandidates::creationTitle( $original )?->equals( $target ) === true;
	}

	private static function stop( SpecialPage $special, string $status, int $parentId, string $type, string $query ): bool {
		$out = $special->getOutput();
		$out->setPageTitleMsg( $special->msg( 'addargument' ) );
		$out->setRobotPolicy( 'noindex,nofollow' );
		$out->enableClientCache( false );
		$key = $status === 'exact' ? 'occupied' : $status;
		$out->addHTML( Html::element( 'p', [ 'class' => 'error', 'role' => 'alert' ],
			$special->msg( 'wikidebates-addargument-' . $key )->text() ) );
		$url = SpecialPage::getTitleFor( 'AddArgument' )->getLocalURL( [
			'parent' => $parentId, 'relation' => $type, 'q' => $query,
		] );
		$out->addHTML( Html::rawElement( 'p', [], Html::element( 'a', [ 'href' => $url ],
			$special->msg( 'wikidebates-addargument-back' )->text() ) ) );
		return false;
	}

	public static function onSpecialPageBeforeExecute( $special, $subPage ): bool {
		if ( $special->getName() !== 'FormEdit' ) {
			return true;
		}
		self::$guards = [];
		self::$activeTarget = null;
		self::$failedRevisionId = 0;
		$request = $special->getRequest();
		if ( $request->getText( self::MARKER ) !== '1' ) {
			return true;
		}
		$parentId = $request->getInt( self::PARENT );
		$type = $request->getText( self::RELATION );
		$query = $request->getText( 'target' );
		$context = $special->getContext();
		$result = self::validate( $context, $parentId, $type, $query );
		if ( $result['status'] !== 'missing' ) {
			return self::stop( $special, $result['status'], $parentId, $type, $query );
		}
		$form = self::formName( $context );
		if ( $form === null || $request->getText( 'form' ) !== $form ) {
			return self::stop( $special, 'form-unavailable', $parentId, $type, $query );
		}

		$target = $result['title'];
		// Never silently change the target of an already submitted form.
		// GET handoffs (including an old bookmark) can be corrected safely.
		$requested = ArgumentCandidates::title( $query );
		if ( $request->wasPosted() && ( !$requested || !$requested->equals( $target ) ) ) {
			return self::stop( $special, 'creation-conflict', $parentId, $type, $query );
		}
		$original = $request->getText( EditorialTitle::ORIGINAL ) ?: $query;
		if ( !$request->wasPosted() && self::matchesCorrection( $original, $target ) ) {
			$special->getOutput()->addHTML( Html::element( 'p', [
				'class' => 'mw-message-box mw-message-box-notice', 'role' => 'status',
				'id' => 'wk-title-period-notice',
			], $special->msg( EditorialTitle::NOTICE )->text() ) );
		}
		$config = $result['parent']['config'];
		if ( $request->wasPosted() ) {
			self::$activeTarget = $target;
		}
		$special->getOutput()->enableClientCache( false );
		$special->getOutput()->setRobotPolicy( 'noindex,nofollow' );

		// Standard PageForms input names: prefill when the field is exposed.
		// The WritePageData guard also supplies it if the form omits that field.
		$template = $config['argumentTemplate'];
		$values = $request->getArray( $template, [] );
		$values[$config['initializationParam']] = $type . '@' . $parentId;
		$request->setVal( $template, $values );
		$request->setVal( 'target', $target->getPrefixedText() );
		$request->setVal( 'form', $form );

		$hooks = MediaWikiServices::getInstance()->getHookContainer();
		self::$guards[] = $hooks->scopedRegister( 'PageForms::HTMLBeforeForm',
			static function ( &$formTarget, &$html ) use ( $form, $target, $parentId, $type ): void {
				// Preserve the marked workflow across form submissions, including previews.
				$html .= Html::hidden( self::MARKER, '1' ) .
					Html::hidden( self::PARENT, (string)$parentId ) .
					Html::hidden( self::RELATION, $type ) .
					Html::hidden( 'form', $form ) .
					Html::hidden( 'target', $target->getPrefixedText() );
			}
		);
		self::$guards[] = $hooks->scopedRegister( 'PageForms::WritePageData',
			static function ( $formName, &$formTarget, &$text ) use ( $context, $form, $target, $parentId, $type, $config ): void {
				$fresh = self::validate( $context, $parentId, $type, $target->getPrefixedText() );
				if ( $fresh['status'] !== 'missing' || !$formTarget instanceof Title || !$formTarget->equals( $target ) ||
					str_replace( '_', ' ', $formName ) !== $form || !is_string( $text ) ) {
					throw new \RuntimeException( wfMessage( 'wikidebates-addargument-creation-conflict' )->text() );
				}
				$initialised = AutoParentLink::initialiseNewArgument( $text, $parentId, $type, $config );
				if ( $initialised === null ) {
					throw new \RuntimeException( wfMessage( 'wikidebates-addargument-form-unavailable' )->text() );
				}
				$text = $initialised;
			}
		);
		self::$guards[] = $hooks->scopedRegister( 'MultiContentSave',
			static function ( $rendered, $user, $summary, $flags, $status ) use (
				$context, $target, $parentId, $type, $config
			): bool {
				$revision = $rendered->getRevision();
				$title = Title::castFromLinkTarget( $revision->getPageAsLinkTarget() );
				if ( !$title || !$title->equals( $target ) ) {
					// The creation hook may subsequently edit the parent.
					return true;
				}
				$content = $revision->getContent( SlotRecord::MAIN );
				if ( !self::creationAllowed( $context, $target, $parentId, $type, $config, $flags, $content ) ) {
					$status->fatal( 'wikidebates-addargument-creation-conflict' );
					return false;
				}
				return true;
			}
		);
		return true;
	}

	/** Called by the save hook only when automatic source attachment failed. */
	public static function recordLinkFailure( Title $title, int $revisionId ): void {
		if ( self::$activeTarget !== null && self::$activeTarget->equals( $title ) && $revisionId > 0 ) {
			self::$failedRevisionId = $revisionId;
		}
	}

	public static function onSpecialPageAfterExecute( $special, $subPage ): void {
		if ( $special->getName() !== 'FormEdit' ) {
			return;
		}
		$target = self::$activeTarget;
		self::$guards = [];
		$out = $special->getOutput();
		// No deferred notice is needed for previews or rejected child saves.
		if ( $target === null || !$out->getRedirect() ) {
			self::$activeTarget = null;
			self::$failedRevisionId = 0;
			return;
		}

		// PageUpdater queues PageSaveComplete in PRESEND, after committing
		// the child revision. SpecialPageAfterExecute generally runs earlier.
		// Queue behind that update instead of forcing a transaction commit
		// or examining the eventually consistent semantic store.
		DeferredUpdates::addCallableUpdate( static function () use ( $special, $target ): void {
			if ( self::$activeTarget !== $target ) {
				return;
			}
			$revisionId = self::$failedRevisionId;
			self::$activeTarget = null;
			self::$failedRevisionId = 0;
			if ( $revisionId > 0 && $special->getOutput()->getRedirect() ) {
				self::redirectToRecovery( $special, $target, $revisionId );
			}
		}, DeferredUpdates::PRESEND, MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase() );
	}

	private static function redirectToRecovery( SpecialPage $special, Title $target, int $revisionId ): void {
		$out = $special->getOutput();
		$request = $special->getRequest();
		$params = [
			'parent' => $request->getInt( self::PARENT ),
			'relation' => $request->getText( self::RELATION ),
			'q' => $target->getPrefixedText(),
		];
		// A bounded, private, one-shot notice survives the normal POST redirect.
		// A guessed or shared URL alone can never assert that a save occurred.
		$session = $request->getSession();
		$recoveries = $session->get( self::RECOVERY_SESSION_KEY, [] );
		$recoveries[$revisionId] = $params;
		$session->set( self::RECOVERY_SESSION_KEY, array_slice( $recoveries, -self::MAX_RECOVERIES, null, true ) );
		if ( !$session->isPersistent() ) {
			$session->persist();
		}
		$params['recover'] = $revisionId;
		foreach ( [ 'useskin', 'uselang' ] as $key ) {
			$value = $request->getText( $key );
			if ( $value !== '' ) {
				$params[$key] = $value;
			}
		}
		$url = SpecialPage::getTitleFor( 'AddArgument' )->getFullURL( $params );
		$out->redirect( $url, '303' );
		// The production PageForms fork also emits X-Location during its save.
		$request->response()->header( 'X-Location: ' . $url );
	}

	public static function consumeRecovery( IContextSource $context, int $parentId, string $type, string $query ): bool {
		$request = $context->getRequest();
		$revisionId = $request->getInt( 'recover' );
		if ( $request->wasPosted() || $revisionId <= 0 ) {
			return false;
		}
		$session = $request->getSession();
		$recoveries = $session->get( self::RECOVERY_SESSION_KEY, [] );
		if ( ( $recoveries[$revisionId] ?? null ) !== [
			'parent' => $parentId, 'relation' => $type, 'q' => $query,
		] ) {
			return false;
		}
		unset( $recoveries[$revisionId] );
		if ( $recoveries ) {
			$session->set( self::RECOVERY_SESSION_KEY, $recoveries );
		} else {
			$session->remove( self::RECOVERY_SESSION_KEY );
		}
		return true;
	}

	/**
	 * Reject an update even if PageForms has already opened an existing page
	 * after an intervening creation. EDIT_NEW also makes PageUpdater reject
	 * a conflicting creation after this hook. The parent hook is untouched.
	 */
	public static function creationAllowed(
		IContextSource $context, Title $target, int $parentId, string $type, array $config, int $flags, $content
	): bool {
		if ( !( $flags & EDIT_NEW ) || ( $flags & EDIT_UPDATE ) || !$content instanceof WikitextContent ) {
			return false;
		}
		$text = $content->getText();
		return self::validate( $context, $parentId, $type, $target->getPrefixedText() )['status'] === 'missing' &&
			AutoParentLink::initialiseNewArgument( $text, $parentId, $type, $config ) === $text;
	}
}
