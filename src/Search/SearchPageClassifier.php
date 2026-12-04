<?php

namespace MediaWiki\Extension\Wikidebates\Search;

use MediaWiki\MediaWikiServices;

/** Classification policies for a single grouped search; never shared between requests. */
final class SearchPageClassifier {
	public const MODES = [ 'reference', 'fast', 'fast-memo', 'category', 'category-fallback' ];

	private array $cache = [];
	private array $categories = [];

	public function __construct( private string $mode, private array $config, private ?SearchProfile $profile = null ) {
		if ( !in_array( $mode, self::MODES, true ) ) {
			throw new \InvalidArgumentException( 'Unknown classification policy.' );
		}
	}

	private function usesCategories(): bool {
		return $this->mode === 'category' || $this->mode === 'category-fallback';
	}

	/** One lookup per candidate batch, only for previously unread category keys. */
	public function prepare( array $records ): void {
		if ( !$this->usesCategories() ) {
			return;
		}
		$pending = [];
		foreach ( $records as $record ) {
			$key = SearchCategoryLookup::key( $record );
			if ( !array_key_exists( $key, $this->categories ) ) {
				$pending[$key] = $record;
			}
		}
		if ( !$pending ) {
			return;
		}
		$started = $this->profile?->start();
		try {
			$services = MediaWikiServices::getInstance();
			$lang = $services->getContentLanguage()->getCode();
			$this->profile?->count( 'page.category_requested', count( $pending ) );
			foreach ( SearchCategoryLookup::fetch( $services, $lang, $pending ) as $key => $type ) {
				$this->categories[$key] = $type;
				$this->profile?->count( 'page.category_' . $type );
			}
		} catch ( \Throwable ) {
			// A database failure is not evidence that a page lacks a category.
			foreach ( $pending as $key => $record ) {
				$this->categories[$key] = 'unavailable';
			}
			$this->profile?->count( 'page.category_query_failed' );
		} finally {
			$this->profile?->finish( 'page.category_lookup', $started );
		}
	}

	public function classify( array $record ): ?string {
		$started = $this->profile?->start();
		try {
			$memo = $this->mode === 'fast-memo' || $this->usesCategories();
			$key = SearchCategoryLookup::key( $record );
			if ( $memo && array_key_exists( $key, $this->cache ) ) {
				$this->profile?->count( 'page.classification_cache_hit' );
				return $this->cache[$key];
			}

			$parse = true;
			$type = null;
			if ( $this->usesCategories() ) {
				if ( !array_key_exists( $key, $this->categories ) ) {
					$this->profile?->count( 'page.category_unprepared' );
				}
				$category = $this->categories[$key] ?? 'unavailable';
				if ( $record['content']->getRedirectTarget() !== null ) {
					$parse = false;
				} elseif ( in_array( $category, [ 'debates', 'arguments' ], true ) ) {
					$type = $category;
					$parse = false;
					$this->profile?->count( 'page.category_shortcut' );
				} elseif ( $this->mode === 'category' && $category !== 'unavailable' ) {
					// Pure category policy: missing or contradictory type is not admitted.
					$parse = false;
					$this->profile?->count( 'page.category_rejected' );
				} else {
					$this->profile?->count( 'page.category_fallback' );
				}
			}
			if ( $parse ) {
				$this->profile?->count( 'page.classification_executed' );
				$type = PublicSearchPage::classify( $record, $this->config, null, $this->mode !== 'reference' );
			}
			if ( $memo ) {
				$this->cache[$key] = $type;
			}
			return $type;
		} finally {
			$this->profile?->finish( 'page.classify', $started );
		}
	}
}
