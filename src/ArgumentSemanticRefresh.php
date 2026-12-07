<?php

namespace MediaWiki\Extension\Wikidebates;

use MediaWiki\Title\Title;
use SMW\MediaWiki\Jobs\UpdateJob;
use SMW\Services\ServicesFactory;

/** Targeted SMW refreshes on the write path, never on ordinary page views. */
final class ArgumentSemanticRefresh {

	public static function update( Title $title ): void {
		$factory = ServicesFactory::getInstance();
		$factory->getStore()->clear();
		$job = $factory->newJobFactory()->newUpdateJob( $title, [
			UpdateJob::FORCED_UPDATE => true,
			'origin' => __METHOD__,
		] );
		if ( !$job->run() ) {
			throw new \RuntimeException( 'Semantic refresh failed: ' . $title->getPrefixedText() );
		}
	}

	/** Compatibility entry point; invalidation itself is MediaWiki-native. */
	public static function invalidate( Title $title ): void {
		ArgumentRelationRefresh::invalidate( $title );
	}

	/** Compatibility entry point for older maintenance callers. */
	public static function afterRename( Title $child, int $childId, array $sources ): void {
		ArgumentRelationRefresh::afterRename( $child, $childId, $sources );
	}
}
