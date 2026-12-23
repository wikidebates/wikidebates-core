<?php

namespace MediaWiki\Extension\Wikidebates\Search;

use MediaWiki\Extension\DebatePHP\DatabaseFailure;
use MediaWiki\Html\Html;
use MediaWiki\MediaWikiServices;
use MediaWiki\SpecialPage\SpecialPage;

final class SpecialMetadataResults extends SpecialPage {
	public function __construct() {
		parent::__construct( 'MetadataResults', '', false );
	}

	public function execute( $subPage ) {
		$this->setHeaders();
		$this->checkPermissions();
		$out = $this->getOutput();
		$out->enableClientCache( false );
		$out->setRobotPolicy( 'noindex,nofollow' );
		$lang = MediaWikiServices::getInstance()->getContentLanguage()->getCode();
		try {
			$request = $this->getRequest();
			$params = [];
			foreach ( [ 'type', 'sections', 'keywords', 'authors' ] as $key ) {
				$params[$key] = $request->getText( $key, $key === 'type' ? 'debates' : '' );
			}
			$criteria = SearchCriteria::fromParams( $params, $lang );
			$offset = MetadataSearchRenderer::offset( $request->getText( 'offset', '0' ) );
			$result = MetadataSearchRenderer::read( $this->getContext(), $criteria, 'advanced' );
			$out->addModuleStyles( 'ext.wikidebates.metadataSearch.styles' );
			$out->addHTML( MetadataSearchRenderer::results( $criteria, $result['pages'], $offset ) );
		} catch ( \InvalidArgumentException $e ) {
			$out->addHTML( Html::element( 'div', [ 'class' => 'error' ],
				MetadataSearchRenderer::message( 'invalid', $lang ) ) );
		} catch ( \Throwable $e ) {
			DatabaseFailure::rethrow( $e );
			wfDebugLog( 'Wikidebates', 'Native metadata result page failed: ' . get_class( $e ) );
			$out->addHTML( Html::element( 'div', [ 'class' => 'error' ],
				MetadataSearchRenderer::message( 'unavailable', $lang ) ) );
		}
	}
}
