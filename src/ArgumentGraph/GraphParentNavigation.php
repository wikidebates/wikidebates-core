<?php

namespace MediaWiki\Extension\Wikidebates\ArgumentGraph;

use MediaWiki\Extension\DebatePHP\ParentNavigation;
use Wikimedia\Rdbms\IDatabase;

/**
 * Convert a single indexed reverse traversal into the renderer's six
 * navigation lists. Diagnostic only: this class cannot authorize a
 * renderer read or prove that a missing parent really does not exist.
 */
final class GraphParentNavigation {
	private static function unavailable( string $reason ): array {
		return [ 'status' => 'unavailable', 'reason' => $reason, 'authoritative' => false ];
	}

	public static function observe( IDatabase $db, int $id, string $language, int $maxRows = 100000,
		?string $contract = null, ?int $now = null ): array {
		if ( !in_array( $language, [ 'fr', 'en' ], true ) ) {
			throw new \InvalidArgumentException( 'Unsupported navigation language' );
		}
		$walk = GraphTraversal::walk( $db, $id, 'up', $maxRows, $contract, $now );
		if ( $walk['status'] !== 'candidate' ) {
			return $walk;
		}
		if ( $walk['nodes'][$id]['kind'] !== RelationRows::ARGUMENT ) {
			return self::unavailable( 'not-argument' );
		}
		$titles = [];
		foreach ( $walk['nodes'] as $page => $node ) {
			$title = str_replace( '_', ' ', $node['title'] );
			// A DB key is not a custom display label or an SMW-formatted
			// string. Do not HTML-decode it, or split a literal delimiter.
			if ( $node['language'] !== $language || $title === '' ||
				str_contains( $title, '⟭' ) || strpbrk( $title, "[]{}|<>\x00\r\n" ) !== false ) {
				return self::unavailable( 'unsupported-navigation-title-or-language' );
			}
			$titles[$page] = $title;
		}
		$parents = [];
		foreach ( $walk['direct'] as $role => $ids ) {
			$parents[$role] = array_map( static fn ( int $page ): string => $titles[$page], $ids );
		}
		$chains = $debates = [];
		foreach ( $walk['selected_paths'] as $root => $path ) {
			$debates[] = $titles[$root];
			$chains[] = implode( '⟭', array_map( static fn ( int $page ): string => $titles[$page], $path ) );
		}
		return [
			'status' => 'candidate', 'authoritative' => false,
			'navigation' => new ParentNavigation( $parents[RelationRows::PRO], $parents[RelationRows::CON],
				$parents[RelationRows::JUSTIFICATION], $parents[RelationRows::OBJECTION], $chains, $debates ),
			'cycle_member' => $walk['cycle_member'],
			'roots' => $walk['roots'],
		] + ( isset( $walk['fence_matched'] ) ? [ 'fence_matched' => $walk['fence_matched'] ] : [] );
	}
}
