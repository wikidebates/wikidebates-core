<?php

namespace MediaWiki\Extension\DebatePHP;

/**
 * Immutable navigation data for a single argument/render. This is a
 * value object, NOT a certification or permission decision.
 */
final readonly class ParentNavigation {
	public function __construct(
		public array $proDebates,
		public array $conDebates,
		public array $justificationParents,
		public array $objectionParents,
		public array $breadcrumbChains,
		public array $breadcrumbDebates
	) {
		foreach ( get_object_vars( $this ) as $list ) {
			if ( !array_is_list( $list ) ) {
				throw new \InvalidArgumentException( 'Expected ordered navigation list' );
			}
			foreach ( $list as $value ) {
				if ( !is_string( $value ) || $value === '' ) {
					throw new \InvalidArgumentException( 'Invalid navigation entry' );
				}
			}
		}
		if ( count( $breadcrumbChains ) !== count( $breadcrumbDebates ) ) {
			throw new \InvalidArgumentException( 'Expected one selected chain per debate' );
		}
	}

	/** Copy only navigation data; rendered-card caches remain per render. */
	public function populate( ParentRelations $cache ): void {
		$cache->proDebates = $this->proDebates;
		$cache->conDebates = $this->conDebates;
		$cache->justificationParents = $this->justificationParents;
		$cache->objectionParents = $this->objectionParents;
		$cache->breadcrumbChains = $this->breadcrumbChains;
		$cache->breadcrumbDebates = $this->breadcrumbDebates;
	}
}
