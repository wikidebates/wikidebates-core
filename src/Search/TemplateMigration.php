<?php

namespace MediaWiki\Extension\Wikidebates\Search;

use MediaWiki\Extension\DebatePHP\MessageCatalog;

/** Strict, byte-preserving migration of only the five audited FR wrappers. */
final class TemplateMigration {
	public static function manifest(): array {
		return MessageCatalog::json( 'resources/search-template-migration-fr.json' );
	}

	public static function adapter( string $mode ): string {
		if ( $mode === 'section-bar' ) {
			return '{{#wksearch:section-bar}}';
		}
		if ( $mode === 'keyword-tree' ) {
			return "{{#wksearch:keyword-tree\n\t|type={{{type|}}}\n\t|keywords={{{mots-clés|}}}\n}}";
		}
		if ( !in_array( $mode, [ 'advanced', 'keywords', 'cloud' ], true ) ) {
			throw new \InvalidArgumentException( 'Unknown template migration mode' );
		}
		return "{{#wksearch:$mode\n\t|type={{{type|Débats}}}\n\t|sections={{{rubriques|}}}" .
			"\n\t|keywords={{{mots-clés|}}}\n\t|authors={{{auteurs|}}}" .
			( $mode === 'advanced' ? '' : "\n\t|section-bar={{{barre-rubriques|}}}" ) . "\n}}";
	}

	/** Preserve every byte outside the unique includeonly body. Do not parse
	 * or rewrite documentation, redirects, categories or interlanguage links. */
	public static function replaceBody( string $source, string $adapter ): string {
		if ( preg_match_all( '~<includeonly\s*>~i', $source ) !== 1 ||
			preg_match_all( '~</includeonly\s*>~i', $source ) !== 1 ) {
			throw new \RuntimeException( 'Expected exactly one includeonly block' );
		}
		$replacement = preg_replace_callback(
			'~(<includeonly\s*>).*?(</includeonly\s*>)~is',
			static fn ( array $match ): string => $match[1] . $adapter . $match[2],
			$source,
			1,
			$count
		);
		if ( $count !== 1 || $replacement === null ) {
			throw new \RuntimeException( 'Cannot locate the exact includeonly body' );
		}
		return $replacement;
	}

	public static function inspect( array $expected, int $pageId, int $revisionId, string $source ): array {
		if ( $pageId !== $expected['page_id'] ) {
			throw new \RuntimeException( 'Page identity changed since audit' );
		}
		$replacement = self::replaceBody( $source, self::adapter( $expected['mode'] ) );
		$sha = hash( 'sha256', $source );
		if ( $source === $replacement ) {
			$status = 'already_migrated';
		} elseif ( $revisionId === $expected['revision_id'] &&
			hash_equals( $expected['sha256'], $sha ) ) {
			$status = 'ready';
		} else {
			throw new \RuntimeException( 'Revision or source changed since audit; manual review required' );
		}
		return [
			'page_id' => $pageId,
			'revision_id' => $revisionId,
			'status' => $status,
			'old_sha256' => $sha,
			'new_sha256' => hash( 'sha256', $replacement ),
			'old_source' => $source,
			'new_source' => $replacement,
		];
	}
}
