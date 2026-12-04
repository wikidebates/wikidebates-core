<?php

namespace MediaWiki\Extension\Wikidebates;

use MediaWiki\Content\WikitextContent;
use MediaWiki\Context\IContextSource;
use MediaWiki\Html\Html;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\IDBAccessObject;

/** Apply the shared editorial rule only to explicit human creation/move targets. */
final class EditorialTitleHooks {
	private static array $guards = [];

	public static function onSpecialPageBeforeExecute( $special, $subPage ): bool {
		if ( $special->including() ) {
			return true;
		}
		if ( $special->getName() === 'Movepage' ) {
			return self::move( $special, $subPage );
		}
		if ( $special->getName() !== 'FormEdit' ) {
			return true;
		}
		self::$guards = [];
		// The native AddArgument handoff has stronger, relation-specific guards.
		if ( $special->getRequest()->getText( 'wkaddargument' ) === '1' ) {
			return true;
		}
		return self::form( $special, $subPage );
	}

	/** Release request-scoped hooks before another special page is dispatched. */
	public static function onSpecialPageAfterExecute( $special, $subPage ): void {
		if ( $special->getName() === 'FormEdit' ) {
			self::$guards = [];
		}
	}

	private static function config(): ?array {
		return AutoParentLink::supportedConfig( MediaWikiServices::getInstance()->getContentLanguage()->getCode() );
	}

	private static function exists( Title $title ): bool {
		return $title->getArticleID( IDBAccessObject::READ_LATEST ) > 0;
	}

	private static function content( IContextSource $context, Title $title ): ?WikitextContent {
		if ( !$context->getAuthority()->authorizeRead( 'read', $title ) ) {
			return null;
		}
		$revision = MediaWikiServices::getInstance()->getRevisionLookup()
			->getRevisionByTitle( $title, 0, IDBAccessObject::READ_LATEST );
		$content = $revision?->getContent( SlotRecord::MAIN );
		return $content instanceof WikitextContent && $content->getRedirectTarget() === null ? $content : null;
	}

	private static function notice( SpecialPage $special ): void {
		$special->getOutput()->addHTML( Html::element( 'p', [
			'class' => 'mw-message-box mw-message-box-notice', 'role' => 'status',
			'id' => 'wk-title-period-notice',
		], $special->msg( EditorialTitle::NOTICE )->text() ) );
	}

	private static function stop( SpecialPage $special, string $key, string $back ): bool {
		$special->getOutput()->setPageTitleMsg( $special->msg( strtolower( $special->getName() ) ) );
		$special->getOutput()->setRobotPolicy( 'noindex,nofollow' );
		$special->getOutput()->enableClientCache( false );
		$special->getOutput()->addHTML( Html::element( 'p', [
			'class' => 'mw-message-box mw-message-box-warning', 'role' => 'alert',
		], $special->msg( $key )->text() ) . Html::rawElement( 'p', [],
			Html::element( 'a', [ 'href' => $back ], $special->msg( 'wikidebates-addargument-back' )->text() ) ) );
		return false;
	}

	/** Native MovePage still owns tokens, permissions, protection, logs and redirects. */
	private static function move( SpecialPage $special, ?string $subPage ): bool {
		$request = $special->getRequest();
		if ( !$request->wasPosted() || ( $config = self::config() ) === null ) {
			return true;
		}
		$old = ArgumentCandidates::title( $request->getText( 'wpOldTitle',
			$subPage ?? $request->getText( 'target' ) ) );
		if ( !$old ) {
			return true;
		}
		$legacy = $request->getText( 'wpNewTitle' );
		$new = $legacy !== '' ? ArgumentCandidates::title( $legacy ) :
			( $request->getInt( 'wpNewTitleNs', $old->getNamespace() ) === NS_MAIN ?
				Title::makeTitleSafe( NS_MAIN, $request->getText( 'wpNewTitleMain' ) ) : null );
		if ( !$new || $new->getNamespace() !== NS_MAIN || $new->isExternal() ||
			$new->getFragment() !== '' || $new->equals( $old ) ||
			!EditorialTitle::hasRemovablePeriod( $new->getText() ) ) {
			return true;
		}
		$content = self::content( $special->getContext(), $old );
		$root = $content ? TemplateSyntax::parse( $content->getText() ) : null;
		if ( !$root || $root['start'] !== 0 ||
			!in_array( $root['name'], [ $config['argumentTemplate'], $config['debateTemplate'] ], true ) ) {
			return true;
		}
		$target = ArgumentCandidates::creationTitle( $new->getText() );
		if ( !$target ) {
			return true;
		}
		$back = SpecialPage::getTitleFor( 'Movepage' )->getLocalURL( [ 'target' => $old->getPrefixedText() ] );
		if ( $target->equals( $old ) ) {
			return self::stop( $special, 'wikidebates-title-period-unchanged', $back );
		}
		// Never carry an authorization to overwrite one destination over to
		// another. Nor create a competing spelling of an existing destination.
		if ( $request->getBool( 'wpDeleteAndMove' ) || $request->getBool( 'wpMoveOverSharedFile' ) ||
			self::exists( $new ) || self::exists( $target ) ) {
			return self::stop( $special, 'wikidebates-title-period-conflict', $back );
		}
		$request->setVal( $legacy !== '' ? 'wpNewTitle' : 'wpNewTitleMain', $target->getPrefixedText() );
		self::notice( $special );
		return true;
	}

	/** Only explicit FormEdit targets with a verified editorial form schema. */
	private static function form( SpecialPage $special, ?string $subPage ): bool {
		$request = $special->getRequest();
		if ( !defined( 'PF_NS_FORM' ) || ( $config = self::config() ) === null ) {
			return true;
		}
		$formName = $request->getText( 'form' );
		$raw = $request->getText( 'target' );
		if ( $formName === '' && $raw === '' ) {
			[ $formName, $raw ] = array_pad( explode( '/', $subPage ?? '', 2 ), 2, '' );
		}
		$requested = ArgumentCandidates::title( trim( $raw ) );
		if ( $formName === '' || !$requested ) {
			// A formula-generated target has not been chosen yet. Leave its
			// original PageForms workflow alone rather than guessing a title.
			return true;
		}
		$original = $request->getText( EditorialTitle::ORIGINAL );
		$source = ArgumentCandidates::title( $original );
		$target = ArgumentCandidates::creationTitle( $original );
		$marked = $source && $target && !$source->equals( $target ) &&
			EditorialTitle::hasRemovablePeriod( $original ) && $requested->equals( $target );
		if ( !$marked ) {
			// Existing page edits and all their historical titles stay literal.
			if ( !EditorialTitle::hasRemovablePeriod( $requested->getText() ) || self::exists( $requested ) ) {
				return true;
			}
			$source = $requested;
			$target = ArgumentCandidates::creationTitle( $raw );
			$original = $requested->getPrefixedText();
			if ( !$target || $source->equals( $target ) ) {
				return true;
			}
		}
		$searchBack = SpecialPage::getTitleFor( 'Search' )->getLocalURL( [ 'search' => $target->getText() ] );
		$form = Title::makeTitleSafe( PF_NS_FORM, trim( $formName ) );
		$formContent = $form ? self::content( $special->getContext(), $form ) : null;
		if ( !$formContent || !preg_match( '/\{\{\{\s*for template\s*\|\s*([^|{}\r\n]+)[|}]/iu',
			$formContent->getText(), $match ) ||
			!in_array( trim( str_replace( '_', ' ', $match[1] ) ),
				[ $config['argumentTemplate'], $config['debateTemplate'] ], true ) ) {
			return $marked ? self::stop( $special, 'wikidebates-title-period-conflict', $searchBack ) : true;
		}
		$back = SpecialPage::getTitleFor( 'FormEdit' )->getLocalURL( [
			'form' => $form->getText(), 'target' => $source->getPrefixedText(),
		] );
		if ( self::exists( $source ) || self::exists( $target ) ||
			!$special->getContext()->getAuthority()->authorizeRead( 'read', $target ) ) {
			// A corrected new title must not silently open the editor of an
			// existing page. Offer a way back without exposing hidden pages.
			return self::stop( $special, 'wikidebates-title-period-conflict', $searchBack );
		}
		if ( !$marked ) {
			if ( $request->wasPosted() || $request->getCheck( 'wpSave' ) ||
				$request->getCheck( 'wpPreview' ) || $request->getCheck( 'wpDiff' ) ) {
				// Do not retarget an already-composed submission.
				return self::stop( $special, 'wikidebates-title-period-stale-form', $back );
			}
			$params = $request->getValues();
			unset( $params['title'] );
			$params['form'] = $form->getText();
			$params['target'] = $target->getPrefixedText();
			$params[EditorialTitle::ORIGINAL] = $original;
			$special->getOutput()->enableClientCache( false );
			$special->getOutput()->redirect( SpecialPage::getTitleFor( 'FormEdit' )->getLocalURL( $params ) );
			return false;
		}

		$request->setVal( 'form', $form->getText() );
		$request->setVal( 'target', $target->getPrefixedText() );
		$special->getOutput()->enableClientCache( false );
		if ( !$request->wasPosted() ) {
			self::notice( $special );
		}
		$hooks = MediaWikiServices::getInstance()->getHookContainer();
		self::$guards[] = $hooks->scopedRegister( 'PageForms::HTMLBeforeForm',
			static function ( &$formTarget, &$html ) use ( $form, $target, $original ): void {
				$html .= Html::hidden( 'form', $form->getText() )
					. Html::hidden( 'target', $target->getPrefixedText() )
					. Html::hidden( EditorialTitle::ORIGINAL, $original );
			}
		);
		self::$guards[] = $hooks->scopedRegister( 'PageForms::WritePageData',
			static function ( $name, &$formTarget, &$text ) use ( $form, $source, $target ): void {
				if ( str_replace( '_', ' ', $name ) !== $form->getText() ||
					!$formTarget instanceof Title || !$formTarget->equals( $target ) ||
					self::exists( $source ) || self::exists( $target ) ) {
					throw new \RuntimeException( wfMessage( 'wikidebates-title-period-conflict' )->text() );
				}
			}
		);
		self::$guards[] = $hooks->scopedRegister( 'MultiContentSave',
			static function ( $rendered, $user, $summary, $flags, $status ) use ( $source, $target ): bool {
				$revision = $rendered->getRevision();
				$title = Title::castFromLinkTarget( $revision->getPageAsLinkTarget() );
				if ( !$title || !$title->equals( $target ) ) {
					return true;
				}
				if ( !( $flags & EDIT_NEW ) || ( $flags & EDIT_UPDATE ) ||
					self::exists( $source ) || self::exists( $target ) ) {
					$status->fatal( 'wikidebates-title-period-conflict' );
					return false;
				}
				return true;
			}
		);
		return true;
	}
}
