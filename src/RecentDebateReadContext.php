<?php

namespace MediaWiki\Extension\Wikidebates;

/**
 * One render's ordered source sample. Extend the prefix lazily rather than
 * fetching 250 sources for a page that asks only for the 150-source ranking.
 * No object or result is serialized into ParserOutput or a shared cache.
 */
final class RecentDebateReadContext {
	private array $sources = [];
	private array $parents = [];
	private bool $advance = false;

	public function __construct(
		private readonly \Generator $scan,
		private readonly \Closure $loadParents
	) {
	}

	public function parents( int $limit ): array {
		while ( count( $this->sources ) < $limit ) {
			if ( $this->advance ) {
				$this->scan->next();
				$this->advance = false;
			}
			if ( !$this->scan->valid() ) {
				break;
			}
			$this->sources[$this->scan->current()] = [];
			$this->advance = true;
		}
		$prefix = array_slice( $this->sources, 0, $limit, true );
		$missing = array_diff_key( $prefix, $this->parents );
		if ( $missing ) {
			// Include empty relations so they are not looked up repeatedly.
			$this->parents += array_replace( $missing, ( $this->loadParents )( $missing ) );
		}
		return array_replace( $prefix, array_intersect_key( $this->parents, $prefix ) );
	}
}
