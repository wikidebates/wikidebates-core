<?php

namespace MediaWiki\Extension\Wikidebates;

use MediaWiki\Html\Html;
use MediaWiki\Session\CsrfTokenSet;
use MediaWiki\SpecialPage\UnlistedSpecialPage;

/** Unlisted unified search, existing-argument attachment and new creation. */
final class SpecialAddArgument extends UnlistedSpecialPage {
	public function __construct() {
		parent::__construct( 'AddArgument', 'edit' );
	}

	/** Explicit attachment POST uses the native edit pipeline. */
	public function doesWrites() {
		return true;
	}

	public function execute( $subPage ) {
		$this->setHeaders();
		$this->checkPermissions();
		$out = $this->getOutput();
		$out->setRobotPolicy( 'noindex,nofollow' );
		$out->enableClientCache( false );
		$out->setPageTitleMsg( $this->msg( 'wikidebates-addargument-page-title' ) );
		$out->addBodyClasses( 'wk-addargument-page' );
		$out->enableOOUI();
		$out->addModuleStyles( 'ext.wikidebates.addArgument.styles' );
		$request = $this->getRequest();
		$parentId = $request->getInt( 'parent' );
		$type = $request->getText( 'relation' );
		$notice = '';
		$query = trim( $request->getText( 'q' ) );
		$recovery = ArgumentCreation::consumeRecovery( $this->getContext(), $parentId, $type, $query );
		$original = $request->getText( EditorialTitle::ORIGINAL );
		// Recovery references an existing identity. Attachment itself is
		// always revision-bound, independently of this editorial query.
		$preserve = $recovery;
		if ( !$preserve ) {
			if ( EditorialTitle::hasRemovablePeriod( $query ) || $original === '' ) {
				$original = $query;
			}
			$query = EditorialTitle::normalize( $query );
		}
		$corrected = !$preserve && EditorialTitle::wasCorrected( $original, $query );
		if ( $request->wasPosted() && $request->getText( 'intent' ) === 'attach' ) {
			$attachment = ArgumentAttachment::attach(
				$this->getContext(), $parentId, $type, $request->getText( 'child' ), $request->getText( 'wpEditToken' )
			);
			if ( in_array( $attachment['status'], [ 'attached', 'already-linked' ], true ) ) {
				$out->redirect( $attachment['parent']['title']->getLocalURL(), '303' );
				return;
			}
			$notice = Html::element( 'p', [ 'class' => 'wk-addargument__notice wk-addargument__notice--error', 'role' => 'alert' ],
				$this->msg( 'wikidebates-addargument-' . $attachment['status'] )->text() );
			if ( isset( $attachment['detail'] ) ) {
				$notice .= Html::element( 'p', [], $attachment['detail'] );
			}
		}
		$parent = ArgumentCandidates::parent( $this->getContext(), $parentId, $type );
		if ( $recovery ) {
			$child = ArgumentCandidates::title( $query );
			if ( $child !== null && $this->getAuthority()->authorizeRead( 'read', $child ) ) {
				// A concurrent correction may already have completed the link.
				if ( $parent !== null && AutoParentLink::planLink( $parent['content']->getText(), $child->getText(),
					$type, $parent['config'] )['status'] === 'already-linked' ) {
					$out->redirect( $child->getLocalURL() );
					return;
				}
				$link = Html::element( 'a', [ 'href' => $child->getLocalURL() ],
					$this->msg( 'wikidebates-addargument-recovery-view' )->text() );
			} else {
				$link = '';
			}
			$notice .= Html::rawElement( 'div', [
				'id' => 'wk-addargument-recovery', 'class' => 'wk-addargument__notice wk-addargument__notice--error',
				'role' => 'alert',
			], Html::element( 'p', [], $this->msg( 'wikidebates-addargument-recovery' )->text() ) . $link );
		}
		if ( $parent === null ) {
			$out->addHTML( Html::rawElement( 'div', [ 'class' => 'wk-addargument' ], $notice .
				Html::element( 'p', [ 'class' => 'wk-addargument__notice wk-addargument__notice--error', 'role' => 'alert' ],
					$this->msg( 'wikidebates-addargument-invalid-context' )->text() ) ) );
			return;
		}
		$result = null;
		if ( $query !== '' && !$request->wasPosted() && $request->getText( 'intent' ) === 'create' ) {
			// An unreviewed title must receive its first duplicate search, also
			// without JavaScript. Handoff always checks the exact title again
			// on the primary, independently of the similarity index.
			if ( $request->getText( 'reviewed' ) !== $query ) {
				$result = ArgumentCandidates::find( $this->getContext(), $query, $parent );
			}
			if ( $result === null || ( $result['status'] === 'missing' &&
				!$result['similar'] && empty( $result['additionalSimilar'] ) ) ) {
				$handoff = ArgumentCreation::handoff( $this->getContext(), $parentId, $type, $query, $corrected ? $original : '' );
				if ( $handoff['status'] === 'form' ) {
					$out->redirect( $handoff['url'] );
					return;
				}
				if ( !in_array( $handoff['status'], [ 'exact', 'occupied', 'invalid-title' ], true ) ) {
					$notice .= Html::element( 'p', [ 'class' => 'wk-addargument__notice wk-addargument__notice--error', 'role' => 'alert' ],
						$this->msg( 'wikidebates-addargument-' . $handoff['status'] )->text() );
				}
				// Recompute on a race: display the newly existing candidate.
				$result = ArgumentCandidates::find( $this->getContext(), $query, $parent );
			}
		}
		if ( $result === null && $query !== '' ) {
			$result = $preserve ? ArgumentCandidates::exact( $this->getContext(), $query, $parent ) :
				ArgumentCandidates::find( $this->getContext(), $query, $parent );
		}
		$state = $result === null ? 'idle' : self::resultState( $result );
		$relation = match ( $type ) {
			'Argument pour', 'Pro argument' => 'pro',
			'Argument contre', 'Con argument' => 'con',
			'Justification' => 'justification',
			'Objection' => 'objection',
		};
		$parentTitle = $parent['title'];
		$parentLink = Html::element( 'a', [
			'href' => $parentTitle->getLocalURL(), 'title' => $parentTitle->getPrefixedText(),
		], $parentTitle->getPrefixedText() );
		// No current argument exists yet: use the existing full parent map.
		$parentLink = Html::rawElement( 'span', [ 'class' => 'hover-map' ], $parentLink );
		$iconClass = in_array( $relation, [ 'pro', 'justification' ], true ) ? 'is-pro' : 'is-against';
		// Use the same banner and relation icons as ArgumentRenderer.
		$banner = Html::rawElement( 'div', [
			'class' => 'wk-addargument__parent-banner bandeau-en-tete searchaux wk-icon-before wk-icon-argument ' . $iconClass,
		], $this->msg( 'wikidebates-addargument-relation-' . $relation )->rawParams( $parentLink )->escaped() );
		if ( !$this->getUser()->isRegistered() ) {
			$notice .= Html::element( 'p', [ 'class' => 'wk-addargument__notice' ],
				$this->msg( 'wikidebates-addargument-login' )->text() );
		}
		$fields = Html::hidden( 'title', $this->getPageTitle()->getPrefixedText() )
			. Html::hidden( 'parent', (string)$parentId ) . Html::hidden( 'relation', $type )
			. Html::hidden( 'intent', 'create' )
			. Html::hidden( EditorialTitle::ORIGINAL, $corrected ? $original : '' )
			. Html::hidden( 'reviewed', $result !== null && $result['searchAvailable'] ? $query : '' )
			. Html::rawElement( 'div', [ 'class' => 'wk-addargument__guidance' ],
				Html::element( 'h2', [ 'class' => 'wk-addargument__recommendations-heading' ],
					$this->msg( 'wikidebates-addargument-recommendations-heading' )->text() )
				. $this->msg( 'wikidebates-addargument-recommendations' )->parseAsBlock() )
			. Html::element( 'label', [ 'for' => 'wk-addargument-query', 'class' => 'wk-addargument__sr-only' ],
				$this->msg( 'wikidebates-addargument-title' )->text() )
			. Html::rawElement( 'div', [ 'class' => 'wk-addargument__search-row' ],
				$this->titleInput( $query )
				. $this->button( 'continue', [
					'inputId' => 'wk-addargument-create',
					'flags' => [ 'primary', 'progressive' ],
					// JS disables blocked titles. Without JS this remains usable
					// after editing the title; the server rejects an exact match.
				] ) )
			. Html::element( 'p', [
				'id' => 'wk-addargument-period-notice', 'class' => 'wk-addargument__period-notice',
				'role' => 'status', 'hidden' => !$corrected,
			], $corrected ? $this->msg( EditorialTitle::NOTICE )->text() : '' )
			. Html::element( 'div', [
				'id' => 'wk-addargument-announcement', 'class' => 'wk-addargument__sr-only',
				'role' => 'status', 'aria-atomic' => 'true',
			] )
			. Html::rawElement( 'div', [
				'id' => 'wk-addargument-results', 'class' => 'wk-addargument__results',
				'aria-busy' => 'false',
			], $result === null ? '' : $this->results( $result, $state ) )
			. Html::rawElement( 'div', [ 'class' => 'wk-addargument__actions' ],
				Html::element( 'a', [
					'href' => $parent['title']->getLocalURL(), 'class' => 'wk-addargument__cancel',
				], $this->msg( 'wikidebates-addargument-cancel' )->text() ) );
		$body = $banner . $notice . Html::rawElement( 'form', [
			'id' => 'wk-addargument-form', 'class' => 'wk-addargument__form', 'data-state' => $state,
			'data-period-protected-end' => EditorialTitle::protectedEnd(),
			'method' => 'get', 'action' => $this->getConfig()->get( 'Script' ),
		], $fields );
		// A separate POST form retains CSRF and the selected revision identity.
		// Candidate buttons use its explicit form attribute, not the GET form.
		if ( $this->getUser()->isRegistered() ) {
			$token = ( new CsrfTokenSet( $request ) )->getToken()->toString();
			$body .= Html::rawElement( 'form', [
				'id' => 'wk-addargument-attach', 'method' => 'post', 'action' => $this->getPageTitle()->getLocalURL(),
			], Html::hidden( 'parent', (string)$parentId ) . Html::hidden( 'relation', $type )
				. Html::hidden( 'intent', 'attach' ) . Html::hidden( 'wpEditToken', $token )
				. Html::hidden( 'q', $query ) );
			// The inert template is the same native widget used for server results.
			// JS clones it instead of maintaining a second implementation of OOUI markup.
			$body .= Html::rawElement( 'template', [ 'id' => 'wk-addargument-candidate-button' ],
				$this->button( 'attach', [ 'type' => 'button', 'flags' => [ 'progressive' ] ] ) );
		}
		$out->addHTML( Html::rawElement( 'div', [ 'class' => 'wk-addargument' ], $body ) );
		$out->addModules( 'ext.wikidebates.addArgument' );
	}

	/** Native OOUI input with the associated form label. */
	private function titleInput( string $query ): string {
		$input = new \OOUI\TextInputWidget( [
			'classes' => [ 'wk-addargument__input' ],
			'inputId' => 'wk-addargument-query', 'name' => 'q', 'value' => $query,
			'maxLength' => 255, 'required' => true, 'indicatorElement' => null, 'autocomplete' => false,
			'placeholder' => $this->msg( 'wikidebates-addargument-placeholder' )->text(),
		] );
		return (string)$input;
	}

	/** Native OOUI submit button; preserve attributes on the actual HTML button. */
	private function button( string $message, array $config = [], array $attributes = [] ): string {
		$button = new class( $config + [
			'classes' => [ 'wk-addargument__button' ], 'type' => 'submit',
			'label' => $this->msg( 'wikidebates-addargument-' . $message )->text(),
		], $attributes ) extends \OOUI\ButtonInputWidget {
			public function __construct( array $config, array $attributes ) {
				parent::__construct( $config );
				$this->input->setAttributes( $attributes );
			}
		};
		return (string)$button;
	}

	private function candidateButton( string $selection, string $title, bool $exact ): string {
		return $this->button( 'attach', [
			'name' => 'child', 'value' => $selection,
			'flags' => $exact ? [ 'primary', 'progressive' ] : [ 'progressive' ],
		], [
			'form' => 'wk-addargument-attach',
			'aria-label' => $this->msg( 'wikidebates-addargument-attach-label', $title )->text(),
		] );
	}

	private static function resultState( array $result ): string {
		return match ( $result['status'] ) {
			'exact' => $result['exact'] ? 'exact' : 'self',
			'occupied' => 'occupied',
			'invalid-title' => 'invalid-title',
			default => !$result['searchAvailable'] ? 'search-failed' :
				( $result['similar'] ? 'similar' : 'no-results' )
		};
	}

	/** Keep state names, classes and message keys aligned with addArgument.js. */
	private function results( array $result, string $state ): string {
		$status = Html::element( 'p', [ 'class' => 'wk-addargument__status-title' ],
			$this->msg( 'wikidebates-addargument-' . $state )->text() );
		$html = Html::rawElement( 'div', [ 'class' => 'wk-addargument__status', 'data-state' => $state ], $status );
		$items = $result['exact'] ? [ $result['exact'] ] : $result['similar'];
		$html .= $this->candidateList( $items, $state === 'exact' );
		$additional = $state === 'similar' ? ( $result['additionalSimilar'] ?? [] ) : [];
		if ( $additional ) {
			$html .= Html::rawElement( 'details', [ 'class' => 'wk-addargument__additional' ],
				Html::element( 'summary', [ 'class' => 'wk-addargument__additional-summary' ],
					$this->msg( 'wikidebates-addargument-additional', count( $additional ) )->text() )
				. $this->candidateList( $additional, false ) );
		}
		return $html;
	}

	private function candidateList( array $items, bool $exact ): string {
		if ( !$items ) {
			return '';
		}
		$list = '';
		foreach ( $items as $item ) {
			$link = Html::element( 'a', [
				'href' => $item['url'], 'class' => 'wk-addargument__candidate-title',
				'target' => '_blank', 'rel' => 'noopener',
				'aria-label' => $this->msg( 'wikidebates-addargument-consult-label', $item['title'] )->text(),
				'title' => $this->msg( 'wikidebates-addargument-consult-label', $item['title'] )->text(),
			], $item['title'] );
			if ( $this->getUser()->isRegistered() ) {
				$link .= $this->candidateButton( $item['selection'], $item['title'], $exact );
			}
			$list .= Html::rawElement( 'li', [ 'class' => 'wk-addargument__candidate' ], $link );
		}
		return Html::rawElement( 'ul', [ 'class' => 'wk-addargument__list' ], $list );
	}
}
