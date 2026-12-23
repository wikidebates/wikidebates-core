<?php

use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\Wikidebates\ArgumentTargetMaintenance;
use MediaWiki\MediaWikiServices;
use MediaWiki\WikiMap\WikiMap;

require_once ( getenv( 'MW_INSTALL_PATH' ) ?: dirname( __DIR__, 3 ) ) . '/maintenance/Maintenance.php';

class PreviewRedundantDisplayedTitles extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->requireExtension( 'Wikidebates' );
		$this->addDescription( 'Preview a reviewed relation display-title batch without editing pages.' );
		$this->addOption( 'actor', 'Registered Wikirobot with bot right.', true, true );
		$this->addOption( 'expected-wiki', 'Exact WikiMap wiki ID.', true, true );
		$this->addOption( 'after', 'Page ID cursor (default 0).', false, true );
		$this->addOption( 'limit', 'Scanned pages (1-25, default 25).', false, true );
	}

	public function execute() {
		$wiki = WikiMap::getCurrentWikiId();
		if ( $wiki !== $this->getOption( 'expected-wiki' ) ) {
			$this->fatalError( 'Wrong wiki; preview refused.' );
		}
		$actor = MediaWikiServices::getInstance()->getUserFactory()->newFromName( $this->getOption( 'actor' ) );
		$after = filter_var( $this->getOption( 'after', 0 ), FILTER_VALIDATE_INT,
			[ 'options' => [ 'min_range' => 0, 'max_range' => 4294967295 ] ] );
		$limit = filter_var( $this->getOption( 'limit', 25 ), FILTER_VALIDATE_INT,
			[ 'options' => [ 'min_range' => 1, 'max_range' => 25 ] ] );
		if ( !$actor || !$actor->isRegistered() || $after === false || $limit === false ||
			realpath( dirname( ( new ReflectionClass( ArgumentTargetMaintenance::class ) )->getFileName(), 2 ) ) !==
				realpath( dirname( __DIR__ ) ) ) {
			$this->fatalError( 'Invalid actor, range or installed code; preview refused.' );
		}
		$context = new RequestContext();
		$context->setUser( $actor );
		$runner = new ArgumentTargetMaintenance( $context, false, true );
		$review = $runner->previewDisplayedTitleBatch( $wiki, $after, $limit );
		$this->output( json_encode( [
			'read_only' => true,
			'authorization' => false,
			'review' => $review,
		], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ) . "\n" );
	}
}

$maintClass = PreviewRedundantDisplayedTitles::class;
require_once RUN_MAINTENANCE_IF_MAIN;
