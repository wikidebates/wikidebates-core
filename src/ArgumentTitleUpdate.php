<?php

namespace MediaWiki\Extension\Wikidebates;

/** Byte-preserving, literal-only update of argument targets and explicit labels. */
final class ArgumentTitleUpdate {

	/** Page names can contain sequences with a different meaning in wikitext. */
	public static function safeLabel( string $label ): bool {
		return $label !== '' && trim( $label ) === $label &&
			strpbrk( $label, '{}[]|<>#' ) === false &&
			!preg_match( '/[\x00-\x1f\x7f]|\'\'|__|~{3}|&(?:#[0-9]+|#x[0-9a-f]+|[a-z][a-z0-9]+);/i', $label );
	}

	/**
	 * Independently canonicalize a literal resolved page and optionally change
	 * an explicit label equal to the old title. Never infer a missing target.
	 * Ambiguous duplicate parameters remain untouched. An absent/empty label
	 * stays absent/empty (the renderer naturally falls back to the page name).
	 * Interactive proposals opt in to counting those effective label changes.
	 *
	 * @return array{text:string,changed:int,customized:int,roles:list<string>,labelsChanged:int,targetsChanged:int}
	 */
	public static function plan(
		string $text, string $old, string $new, array $config, callable $isTarget,
		bool $rewriteTarget = false, bool $rewriteLabel = true, bool $includeAutomatic = false
	): array {
		if ( $old === $new || !self::safeLabel( $old ) || !self::safeLabel( $new ) ) {
			return self::emptyPlan( $text );
		}
		return self::rewrite( $text, $config, static function ( string $page, string $label ) use (
			$old, $new, $isTarget, $rewriteTarget, $rewriteLabel, $includeAutomatic
		): ?array {
			if ( !$isTarget( $page ) ) {
				return null;
			}
			return [
				'page' => $rewriteTarget ? $new : $page,
				'label' => $rewriteLabel && $label === $old ? $new : $label,
				'customized' => $label !== '' && $label !== $old,
				// An automatic title changes through page=, not an explicit label.
				'effectiveLabelChanged' => $includeAutomatic && $rewriteTarget && $rewriteLabel &&
					$label === '' && $page !== $new,
			];
		} );
	}

	/**
	 * Maintenance only: replace any explicitly resolved redirect target,
	 * preserving the actual local display (pin the old literal page when no
	 * explicit label exists). One parse per parent,
	 * even when several different arguments have been renamed.
	 * The resolver returns a verified canonical title or null.
	 */
	public static function canonicalTargets( string $text, array $config, callable $resolve ): array {
		return self::rewrite( $text, $config, static function ( string $page, string $label ) use ( $resolve ): ?array {
			$target = $resolve( $page );
			return is_string( $target ) && self::safeLabel( $target ) && $target !== $page ?
				[ 'page' => $target, 'label' => $label === '' ? $page : $label, 'customized' => false ] : null;
		} );
	}

	/** Explicit migration preview. The resolver must prove an existing public,
	 * direct canonical Argument; never infer a target or rewrite a link.
	 */
	public static function redundantDisplayedTitles( string $text, array $config, callable $resolve ): array {
		return self::rewrite( $text, $config, static function ( string $page, string $label ) use ( $resolve ): ?array {
			return ArgumentDisplayedTitlePolicy::isRedundantLiteral( $page, $label, $page ) &&
				$resolve( $page ) === $page ?
				[ 'page' => $page, 'label' => $label, 'customized' => false ] : null;
		}, true );
	}

	private static function emptyPlan( string $text ): array {
		return [ 'text' => $text, 'changed' => 0, 'customized' => 0, 'roles' => [],
			'labelsChanged' => 0, 'targetsChanged' => 0 ];
	}

	private static function rewrite( string $text, array $config, callable $transform, bool $omitDisplayedTitle = false ): array {
		$result = self::emptyPlan( $text );
		if ( $omitDisplayedTitle ) {
			$result['audit'] = [ 'root' => 'unparsed', 'ambiguousFields' => 0,
				'ambiguousRelations' => 0, 'unverifiedEqual' => 0, 'distinctOrAbsent' => 0 ];
		}
		$root = TemplateSyntax::parse( $text );
		if ( $root === null || $root['start'] !== 0 ) {
			return $result;
		}
		if ( $omitDisplayedTitle && !in_array( $root['name'],
			[ $config['argumentTemplate'], $config['debateTemplate'] ], true ) ) {
			$result['audit']['root'] = 'outside';
			return $result;
		}
		$parts = $root['parts'];
		$fields = self::fields( $parts );
		if ( $fields === null ) {
			if ( $omitDisplayedTitle ) {
				$result['audit']['root'] = 'ambiguous';
			}
			return $result;
		}
		if ( $omitDisplayedTitle ) {
			$result['audit']['root'] = 'inspected';
		}
		foreach ( $config['types'] as $role => $map ) {
			$indexes = $fields[$map['parameter']] ?? [];
			if ( $root['name'] !== $map['parentTemplate'] || count( $indexes ) !== 1 ) {
				if ( $omitDisplayedTitle && $root['name'] === $map['parentTemplate'] && count( $indexes ) > 1 ) {
					$result['audit']['ambiguousFields']++;
				}
				continue;
			}
			$index = array_key_first( $indexes );
			$part = $parts[$index];
			$eq = $indexes[$index];
			$value = substr( $part, $eq + 1 );
			$children = TemplateSyntax::literalTemplates( $value );
			if ( $children === null ) {
				if ( $omitDisplayedTitle ) {
					$result['audit']['ambiguousFields']++;
				}
				continue;
			}
			$changedBefore = $result['changed'];
			// Assemble only changed slices of the original field, once and in
			// source order. The original offsets stay valid for every child.
			$pieces = [];
			$cursor = 0;
			foreach ( $children as $child ) {
				if ( $child['name'] !== $map['template'] ) {
					if ( $omitDisplayedTitle ) {
						$result['audit']['ambiguousRelations']++;
					}
					continue;
				}
				$childParts = $child['parts'];
				$childFields = self::fields( $childParts );
				if ( $childFields === null || ( $omitDisplayedTitle &&
					( array_diff( array_keys( $childFields ),
						[ $config['childPageParam'], $config['childDisplayTitleParam'], $config['childWarningsParam'] ] ) ||
						array_filter( $childFields, static fn ( array $values ): bool => count( $values ) !== 1 ) ) ) ) {
					if ( $omitDisplayedTitle ) {
						$result['audit']['ambiguousRelations']++;
					}
					continue;
				}
				$pages = $childFields[$config['childPageParam']] ?? [];
				$labels = $childFields[$config['childDisplayTitleParam']] ?? [];
				if ( count( $pages ) !== 1 || count( $labels ) > 1 ) {
					if ( $omitDisplayedTitle ) {
						$result['audit']['ambiguousRelations']++;
					}
					continue;
				}
				$pageIndex = array_key_first( $pages );
				$rawPage = substr( $childParts[$pageIndex], $pages[$pageIndex] + 1 );
				$page = $omitDisplayedTitle ? trim( $rawPage, " \t\r\n" ) : trim( $rawPage );
				if ( $page === '' || !self::safeLabel( $page ) ) {
					if ( $omitDisplayedTitle ) {
						$result['audit']['ambiguousRelations']++;
					}
					continue;
				}
				$labelIndex = array_key_first( $labels );
				$rawLabel = $labelIndex === null ? '' : substr( $childParts[$labelIndex], $labels[$labelIndex] + 1 );
				$label = $omitDisplayedTitle ? trim( $rawLabel, " \t\r\n" ) : trim( $rawLabel );
				if ( $omitDisplayedTitle && ( $labelIndex === null || $label !== $page ) ) {
					$result['audit']['distinctOrAbsent']++;
					continue;
				}
				$replacement = $transform( $page, $label );
				if ( $replacement === null ) {
					if ( $omitDisplayedTitle ) {
						$result['audit']['unverifiedEqual']++;
					}
					continue;
				}
				$result['customized'] += (int)$replacement['customized'];
				$changeLabel = $omitDisplayedTitle ? $labelIndex !== null : $replacement['label'] !== $label;
				$changeTarget = $replacement['page'] !== $page;
				if ( !$changeLabel && !$changeTarget ) {
					continue;
				}
				if ( $changeLabel ) {
					if ( $omitDisplayedTitle ) {
						unset( $childParts[$labelIndex] );
					} elseif ( $labelIndex !== null ) {
						$childParts[$labelIndex] = self::replaceValue( $childParts[$labelIndex], $labels[$labelIndex], $replacement['label'] );
					}
				}
				if ( $changeLabel || !empty( $replacement['effectiveLabelChanged'] ) ) {
					$result['labelsChanged']++;
				}
				if ( $changeTarget ) {
					$childParts[$pageIndex] = self::replaceValue( $childParts[$pageIndex], $pages[$pageIndex], $replacement['page'] );
					$result['targetsChanged']++;
				}
				if ( $changeLabel && !$omitDisplayedTitle && $labelIndex === null ) {
					$spacing = substr( $rawPage, strlen( rtrim( $rawPage ) ) );
					array_splice( $childParts, $pageIndex + 1, 0, [
						$config['childDisplayTitleParam'] . '=' . $replacement['label'] . $spacing,
					] );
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

	private static function replaceValue( string $part, int $eq, string $new ): string {
		$raw = substr( $part, $eq + 1 );
		if ( trim( $raw ) === '' ) {
			return substr( $part, 0, $eq + 1 ) . $new . $raw;
		}
		$leading = strlen( $raw ) - strlen( ltrim( $raw ) );
		$trailing = strlen( $raw ) - strlen( rtrim( $raw ) );
		return substr( $part, 0, $eq + 1 + $leading ) . $new . ( $trailing ? substr( $raw, -$trailing ) : '' );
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
