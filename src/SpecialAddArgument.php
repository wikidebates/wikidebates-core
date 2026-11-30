<?php

namespace MediaWiki\Extension\Wikidebates;

use MediaWiki\Extension\DebatePHP\MessageCatalog;
use MediaWiki\Html\Html;
use MediaWiki\Session\CsrfTokenSet;
use MediaWiki\SpecialPage\UnlistedSpecialPage;
use MediaWiki\Title\Title;

/** Unlisted unified search and attachment; historical creation links are not switched yet. */
final class SpecialAddArgument extends UnlistedSpecialPage {
	public function __construct() {
		parent::__construct( 'AddArgument', 'edit' );
	}

	public function execute( $subPage ) {
		$this->setHeaders();
		$this->checkPermissions();
		$out = $this->getOutput();
		$out->setRobotPolicy( 'noindex,nofollow' );
		$out->enableClientCache( false );
		$request = $this->getRequest();
		$parentId = $request->getInt( 'parent' );
		$type = $request->getText( 'relation' );
		$notice = '';
		if ( $request->wasPosted() && $request->getText( 'intent' ) === 'attach' ) {
			$attachment = ArgumentAttachment::attach(
				$this->getContext(), $parentId, $type, $request->getText( 'child' ), $request->getText( 'wpEditToken' )
			);
			if ( in_array( $attachment['status'], [ 'attached', 'already-linked' ], true ) ) {
				$out->redirect( $attachment['parent']['title']->getLocalURL(), '303' );
				return;
			}
			$notice = Html::element( 'p', [ 'class' => 'error', 'role' => 'alert' ],
				$this->msg( 'wikidebates-addargument-' . $attachment['status'] )->text() );
			if ( isset( $attachment['detail'] ) ) {
				$notice .= Html::element( 'p', [], $attachment['detail'] );
			}
		}
		$parent = ArgumentCandidates::parent( $this->getContext(), $parentId, $type );
		if ( $parent === null ) {
			$out->addHTML( Html::element( 'p', [], $this->msg( 'wikidebates-addargument-invalid-context' )->text() ) );
			return;
		}
		$query = trim( $request->getText( 'q' ) );
		$out->addHTML( $notice );
		if ( !$this->getUser()->isRegistered() ) {
			$out->addHTML( Html::element( 'p', [], $this->msg( 'wikidebates-addargument-login' )->text() ) );
		}
		$out->addHTML( Html::element( 'p', [],
			$this->msg( 'wikidebates-addargument-parent', $parent['title']->getPrefixedText() )->text() ) );
		$out->addHTML( Html::element( 'p', [], $this->msg( 'wikidebates-addargument-context', $type )->text() ) );
		$fields = Html::hidden( 'title', $this->getPageTitle()->getPrefixedText() )
			. Html::hidden( 'parent', (string)$parentId ) . Html::hidden( 'relation', $type )
			. Html::element( 'label', [ 'for' => 'wk-addargument-query' ],
				$this->msg( 'wikidebates-addargument-title' )->text() )
			. Html::element( 'input', [
				'id' => 'wk-addargument-query', 'name' => 'q', 'type' => 'search',
				'value' => $query, 'maxlength' => 255, 'required' => true,
			] )
			. Html::element( 'button', [ 'type' => 'submit' ], $this->msg( 'wikidebates-addargument-search' )->text() );
		$out->addHTML( Html::rawElement( 'form', [
			'id' => 'wk-addargument-form', 'method' => 'get', 'action' => $this->getConfig()->get( 'Script' ),
		], $fields ) );
		if ( $this->getUser()->isRegistered() ) {
			$token = ( new CsrfTokenSet( $request ) )->getToken()->toString();
			$out->addHTML( Html::rawElement( 'form', [
				'id' => 'wk-addargument-attach', 'method' => 'post', 'action' => $this->getPageTitle()->getLocalURL(),
			], Html::hidden( 'parent', (string)$parentId ) . Html::hidden( 'relation', $type )
				. Html::hidden( 'intent', 'attach' ) . Html::hidden( 'wpEditToken', $token )
				. Html::hidden( 'q', $query ) ) );
		}
		$results = $query === '' ? '' : $this->results( ArgumentCandidates::find( $this->getContext(), $query, $parent ) );
		$out->addHTML( Html::rawElement( 'div', [ 'id' => 'wk-addargument-results', 'aria-live' => 'polite' ], $results ) );

		// The production RunQuery contract only passes the relation and parent ID.
		// Do not guess its unverified title-field or creation-form parameters.
		$lang = \MediaWiki\MediaWikiServices::getInstance()->getContentLanguage()->getCode();
		$base = MessageCatalog::json( 'resources/wiki-names.json' )['rendering']['Debate.forms.new_arg_title'][$lang];
		$legacy = Title::newFromText( 'Special:RunQuery/' . $base );
		$out->addHTML( Html::rawElement( 'p', [], Html::element( 'a', [
			'href' => $legacy->getLocalURL( [ $base . '[type]' => $type, $base . '[ID]' => $parentId, '_run' => '1' ] ),
		], $this->msg( 'wikidebates-addargument-legacy' )->text() ) ) );
		$out->addModules( 'ext.wikidebates.addArgument' );
	}

	private function results( array $result ): string {
		$key = match ( $result['status'] ) {
			'exact' => 'wikidebates-addargument-exact',
			'occupied' => 'wikidebates-addargument-occupied',
			'invalid-title' => 'wikidebates-addargument-invalid-title',
			default => !$result['searchAvailable'] ? 'wikidebates-addargument-search-failed' :
				( $result['similar'] ? 'wikidebates-addargument-similar' : 'wikidebates-addargument-no-results' )
		};
		$html = Html::element( 'p', [], $this->msg( $key )->text() );
		$items = $result['exact'] ? [ $result['exact'] ] : $result['similar'];
		if ( $items ) {
			$list = '';
			foreach ( $items as $item ) {
				$link = Html::element( 'a', [ 'href' => $item['url'] ], $item['title'] );
				if ( $this->getUser()->isRegistered() ) {
					$link .= ' ' . Html::element( 'button', [
						'type' => 'submit', 'form' => 'wk-addargument-attach', 'name' => 'child',
						'value' => $item['selection'],
						'aria-label' => $this->msg( 'wikidebates-addargument-attach-label', $item['title'] )->text(),
					], $this->msg( 'wikidebates-addargument-attach' )->text() );
				}
				$list .= Html::rawElement( 'li', [], $link );
			}
			$html .= Html::rawElement( 'ul', [], $list );
		}
		return $html;
	}
}
