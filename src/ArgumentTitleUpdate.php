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
	 * Missing, empty or duplicate page fields are never inferred. Only explicit,
	 * unambiguous title/name fields matching the old title are changed.
	 *
	 * @return array{text:string,changed:int,customized:int,roles:list<string>}
	 */
	public static function plan(
		string $text, string $old, string $new, array $config, callable $isTarget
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
			$index = $indexes[0];
			$part = $parts[$index];
			$eq = TemplateSyntax::equalsOffset( $part );
			$value = substr( $part, $eq + 1 );
			$children = TemplateSyntax::literalTemplates( $value );
			if ( $children === null ) {
				continue;
			}
			$changedBefore = $result['changed'];
			// Work backwards so offsets of earlier templates remain valid.
			foreach ( array_reverse( $children ) as $child ) {
				if ( $child['name'] !== $map['template'] ) {
					continue;
				}
				$childParts = $child['parts'];
				$childFields = self::fields( $childParts );
				$pages = $childFields[$config['childPageParam']] ?? [];
				$labels = [];
				foreach ( [ $config['childDisplayTitleParam'], $config['nameParam'] ] as $field ) {
					$indexes = $childFields[$field] ?? [];
					if ( count( $indexes ) > 1 ) {
						continue 2;
					}
					if ( $indexes ) {
						$labels[] = $indexes[0];
					}
				}
				if ( count( $pages ) !== 1 || !$labels ) {
					continue;
				}
				$page = trim( substr( $childParts[$pages[0]],
					TemplateSyntax::equalsOffset( $childParts[$pages[0]] ) + 1 ) );
				if ( $page === '' || !self::safeLabel( $page ) || !$isTarget( $page ) ) {
					continue;
				}
				$changed = false;
				foreach ( $labels as $labelIndex ) {
					$partBefore = $childParts[$labelIndex];
					$replacement = self::replaceLabel( $partBefore, $old, $new );
					if ( $replacement !== null ) {
						$childParts[$labelIndex] = $replacement;
						$changed = true;
					} elseif ( trim( substr( $partBefore, TemplateSyntax::equalsOffset( $partBefore ) + 1 ) ) !== '' ) {
						$result['customized']++;
					}
				}
				if ( !$changed ) {
					continue;
				}
				$value = substr( $value, 0, $child['start'] ) .
					implode( '|', $childParts ) . '}}' . substr( $value, $child['end'] );
				$result['changed']++;
			}
			if ( $result['changed'] > $changedBefore ) {
				$result['roles'][] = $role;
			}
			$parts[$index] = substr( $part, 0, $eq + 1 ) . $value;
		}
		if ( $result['changed'] ) {
			$result['text'] = implode( '|', $parts ) . '}}' . substr( $text, $root['end'] );
		}
		return $result;
	}

	/** Update the explicit name field of the renamed argument itself. Never
	 * create a missing field or touch the distinct established-name field.
	 *
	 * @return array{text:string,changed:int,customized:int,roles:list<string>}
	 */
	public static function planName( string $text, string $old, string $new, array $config ): array {
		$result = [ 'text' => $text, 'changed' => 0, 'customized' => 0, 'roles' => [] ];
		if ( $old === $new || !self::safeLabel( $old ) || !self::safeLabel( $new ) ) {
			return $result;
		}
		$root = TemplateSyntax::parse( $text );
		if ( !$root || $root['start'] !== 0 || $root['name'] !== $config['argumentTemplate'] ) {
			return $result;
		}
		$parts = $root['parts'];
		$fields = self::fields( $parts );
		$indexes = $fields[$config['nameParam']] ?? [];
		if ( count( $indexes ) !== 1 ) {
			return $result;
		}
		$index = $indexes[0];
		$replacement = self::replaceLabel( $parts[$index], $old, $new );
		if ( $replacement !== null ) {
			$parts[$index] = $replacement;
			$result['text'] = implode( '|', $parts ) . '}}' . substr( $text, $root['end'] );
			$result['changed'] = 1;
		}
		return $result;
	}

	/** Preserve the original spacing and parameter spelling byte for byte. */
	private static function replaceLabel( string $part, string $old, string $new ): ?string {
		$eq = TemplateSyntax::equalsOffset( $part );
		$raw = substr( $part, $eq + 1 );
		if ( trim( $raw ) !== $old ) {
			return null;
		}
		$leading = strlen( $raw ) - strlen( ltrim( $raw ) );
		$trailing = strlen( $raw ) - strlen( rtrim( $raw ) );
		return substr( $part, 0, $eq + 1 + $leading ) . $new .
			( $trailing ? substr( $raw, -$trailing ) : '' );
	}

	/** Refuse dynamic or positional parameter names rather than guessing. */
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
			$fields[$name][] = $index;
		}
		return $fields;
	}
}
