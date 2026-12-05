<?php

namespace MediaWiki\Extension\Wikidebates;

/** Byte-preserving, literal-only update of explicit argument labels. */
final class ArgumentTitleUpdate {

	/** Page names can contain sequences with a different meaning in wikitext. */
	public static function safeLabel( string $label ): bool {
		return $label !== '' && trim( $label ) === $label &&
			strpbrk( $label, '{}[]|<>#' ) === false &&
			!preg_match( '/[\x00-\x1f\x7f]|\'\'|__|~{3}|&(?:#[0-9]+|#x[0-9a-f]+|[a-z][a-z0-9]+);/i', $label );
	}

	/**
	 * Change only explicit labels equal to the old title, in literal child
	 * templates in their corresponding parent relation fields.
	 *
	 * The caller resolves the explicit page parameter to the renamed page ID.
	 * Missing, empty or duplicate page/label fields are never inferred.
	 *
	 * @return array{text:string,changed:int,customized:int,roles:list<string>}
	 */
	public static function plan(
		string $text, string $old, string $new, array $config, callable $isTarget, bool $rewriteTarget = false
	): array {
		$result = [ 'text' => $text, 'changed' => 0, 'customized' => 0, 'roles' => [] ];
		if ( $old === $new || !self::safeLabel( $old ) || !self::safeLabel( $new ) ) {
			return $result;
		}
		$root = TemplateSyntax::parse( $text );
		if ( $root === null || $root['start'] !== 0 ) {
			return $result;
		}
		$parts = $root['parts'];
		$fields = self::fields( $parts );
		if ( $fields === null ) {
			return $result;
		}
		foreach ( $config['types'] as $role => $map ) {
			$indexes = $fields[$map['parameter']] ?? [];
			if ( $root['name'] !== $map['parentTemplate'] || count( $indexes ) !== 1 ) {
				continue;
			}
			$index = array_key_first( $indexes );
			$part = $parts[$index];
			$eq = $indexes[$index];
			$value = substr( $part, $eq + 1 );
			$children = TemplateSyntax::literalTemplates( $value );
			if ( $children === null ) {
				continue;
			}
			$changedBefore = $result['changed'];
			// Assemble only changed slices of the original field, once and in
			// source order. The original offsets stay valid for every child.
			$pieces = [];
			$cursor = 0;
			foreach ( $children as $child ) {
				if ( $child['name'] !== $map['template'] ) {
					continue;
				}
				$childParts = $child['parts'];
				$childFields = self::fields( $childParts );
				$pages = $childFields[$config['childPageParam']] ?? [];
				$labels = $childFields[$config['childDisplayTitleParam']] ?? [];
				if ( count( $pages ) !== 1 || count( $labels ) !== 1 ) {
					continue;
				}
				$pageIndex = array_key_first( $pages );
				$page = trim( substr( $childParts[$pageIndex], $pages[$pageIndex] + 1 ) );
				if ( $page === '' || !self::safeLabel( $page ) || !$isTarget( $page ) ) {
					continue;
				}
				$labelIndex = array_key_first( $labels );
				$labelPart = $childParts[$labelIndex];
				$labelEq = $labels[$labelIndex];
				$rawLabel = substr( $labelPart, $labelEq + 1 );
				$label = trim( $rawLabel );
				if ( $label !== $old ) {
					if ( $label !== '' ) {
						$result['customized']++;
					}
					continue;
				}
				$leading = strlen( $rawLabel ) - strlen( ltrim( $rawLabel ) );
				$trailing = strlen( $rawLabel ) - strlen( rtrim( $rawLabel ) );
				$childParts[$labelIndex] = substr( $labelPart, 0, $labelEq + 1 + $leading ) .
					$new . ( $trailing ? substr( $rawLabel, -$trailing ) : '' );
				// Experimental combined update: change the resolved target in the
				// very same child block, retaining whitespace and unrelated bytes.
				if ( $rewriteTarget && $page !== $new ) {
					$pagePart = $childParts[$pageIndex];
					$pageEq = $pages[$pageIndex];
					$rawPage = substr( $pagePart, $pageEq + 1 );
					$leadingPage = strlen( $rawPage ) - strlen( ltrim( $rawPage ) );
					$trailingPage = strlen( $rawPage ) - strlen( rtrim( $rawPage ) );
					$childParts[$pageIndex] = substr( $pagePart, 0, $pageEq + 1 + $leadingPage ) .
						$new . ( $trailingPage ? substr( $rawPage, -$trailingPage ) : '' );
				}
				$pieces[] = substr( $value, $cursor, $child['start'] - $cursor );
				$pieces[] = implode( '|', $childParts ) . '}}';
				$cursor = $child['end'];
				$result['changed']++;
			}
			if ( $result['changed'] > $changedBefore ) {
				$result['roles'][] = $role;
				$pieces[] = substr( $value, $cursor );
				$parts[$index] = substr( $part, 0, $eq + 1 ) . implode( '', $pieces );
			}
		}
		if ( $result['changed'] ) {
			$result['text'] = implode( '|', $parts ) . '}}' . substr( $text, $root['end'] );
		}
		return $result;
	}

	/**
	 * Refuse dynamic or positional names. Keep the validated equals offsets
	 * so the caller need not scan any parameter value a second time.
	 *
	 * @return array<string,array<int,int>>|null
	 */
	private static function fields( array $parts ): ?array {
		$fields = [];
		foreach ( array_slice( $parts, 1, null, true ) as $index => $part ) {
			$eq = TemplateSyntax::equalsOffset( $part );
			if ( $eq === null ) {
				return null;
			}
			$name = trim( substr( $part, 0, $eq ) );
			if ( $name === '' || strpbrk( $name, '{}[]<>|' ) !== false ) {
				return null;
			}
			$fields[$name][$index] = $eq;
		}
		return $fields;
	}
}
