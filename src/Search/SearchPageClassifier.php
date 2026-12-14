<?php

namespace MediaWiki\Extension\Wikidebates\Search;

/** Classification policies for a single grouped search; never shared between requests. */
final class SearchPageClassifier {
	public const MODES = [ 'reference', 'fast', 'fast-memo' ];

	private array $cache = [];

	public function __construct( private string $mode, private array $config, private ?SearchProfile $profile = null ) {
		if ( !in_array( $mode, self::MODES, true ) ) {
			throw new \InvalidArgumentException( 'Unknown classification policy.' );
		}
	}

	public function classify( array $record ): ?string {
		$started = $this->profile?->start();
		try {
			if ( $this->mode === 'fast-memo' ) {
				// Only records already read and authorized within this request.
				// The revision is part of the key; null classifications are cached too.
				$key = $record['id'] . ':' . $record['revision'];
				if ( array_key_exists( $key, $this->cache ) ) {
					$this->profile?->count( 'page.classification_cache_hit' );
					return $this->cache[$key];
				}
			}
			$this->profile?->count( 'page.classification_executed' );
			$type = PublicSearchPage::classify( $record, $this->config, null, $this->mode !== 'reference' );
			if ( $this->mode === 'fast-memo' ) {
				$this->cache[$key] = $type;
			}
			return $type;
		} finally {
			$this->profile?->finish( 'page.classify', $started );
		}
	}
}
