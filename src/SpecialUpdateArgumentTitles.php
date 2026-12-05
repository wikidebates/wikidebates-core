<?php

namespace MediaWiki\Extension\Wikidebates;

use MediaWiki\Html\Html;
use MediaWiki\SpecialPage\UnlistedSpecialPage;

final class SpecialUpdateArgumentTitles extends UnlistedSpecialPage {
	public function __construct() {
		parent::__construct( 'UpdateArgumentTitles', 'edit' );
	}

	public function doesWrites() {
		return true;
	}

	public function execute( $subPage ) {
		$this->setHeaders();
		$this->checkPermissions();
		$out = $this->getOutput();
		$out->setRobotPolicy( 'noindex,nofollow' );
		$out->enableClientCache( false );
		ArgumentRename::apply( $this->getContext(), $this->showResult( ... ) );
	}

	/** Called synchronously for invalid/empty proposals, otherwise before output. */
	private function showResult( ?array $result ): void {
		$out = $this->getOutput();
		if ( $result === null ) {
			$out->addHTML( Html::element( 'p', [ 'class' => 'warningbox' ],
				$this->msg( 'wikidebates-rename-title-invalid' )->text() ) );
			return;
		}
		$title = ArgumentCandidates::title( $result['new'] );
		// A successful confirmation (including technical-only edits) has no
		// intermediate result page. Keep the report only if edits were refused.
		if ( $title && $result['skipped'] === 0 ) {
			$out->redirect( $title->getLocalURL(), '303' );
			return;
		}
		$out->addHTML( Html::element( 'p', [],
			$this->msg( 'wikidebates-rename-title-updated', $result['updated'] )->text() ) );
		$selectedSkipped = $result['skipped'] - $result['technicalSkipped'];
		if ( $selectedSkipped ) {
			$out->addHTML( Html::element( 'p', [ 'class' => 'warningbox' ],
				$this->msg( 'wikidebates-rename-title-skipped', $selectedSkipped )->text() ) );
		}
		if ( $result['technicalSkipped'] ) {
			$out->addHTML( Html::element( 'p', [ 'class' => 'warningbox' ],
				$this->msg( 'wikidebates-rename-title-technical-skipped', $result['technicalSkipped'] )->text() ) );
		}
		if ( $title ) {
			$out->addHTML( Html::rawElement( 'p', [], Html::element( 'a', [ 'href' => $title->getLocalURL() ],
				$this->msg( 'wikidebates-rename-title-return' )->text() ) ) );
		}
	}
}
