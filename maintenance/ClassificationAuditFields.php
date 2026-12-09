<?php

namespace MediaWiki\Extension\Wikidebates\Maintenance;

use MediaWiki\Extension\Wikidebates\Bibliography\ReferenceExtractor;
use MediaWiki\Extension\Wikidebates\TemplateSyntax;

/** Literal observation only: no expansion, inferred classification or edits. */
final class ClassificationAuditFields {
	private static function stripComments( string $text ): string {
		return preg_replace( '/<!--.*?-->/s', '', $text ) ?? $text;
	}

	private static function trimText( string $text ): string {
		return preg_replace( '/^[\s\p{Z}\x{FEFF}]+|[\s\p{Z}\x{FEFF}]+$/u', '', $text ) ?? $text;
	}

	private static function field( array $occurrences, string $language, ?array $allowed ): array {
		if ( !$occurrences ) {
			return [ 'state' => 'absent', 'values' => [] ];
		}
		if ( count( $occurrences ) !== 1 ) {
			return [ 'state' => 'review', 'values' => [], 'reason' => 'duplicate-parameter' ];
		}
		$value = self::trimText( html_entity_decode(
			self::stripComments( $occurrences[0] ), ENT_QUOTES | ENT_HTML5, 'UTF-8'
		) );
		if ( !mb_check_encoding( $value, 'UTF-8' ) ||
			preg_match( '/[{}\[\]<>|\p{Cc}]/u', str_replace( [ "\r", "\n", "\t" ], '', $value ) ) ||
			str_contains( $value, "''" ) || str_contains( $value, '~~~' ) ||
			str_contains( $value, '⟬' ) || str_contains( $value, '⟭' ) ) {
			return [ 'state' => 'review', 'values' => [], 'reason' => 'nonliteral-value' ];
		}
		$placeholders = $language === 'fr' ? [ 'aucun', 'aucune', 'néant', 'sans objet' ] :
			[ 'none', 'not applicable' ];
		$placeholders = array_merge( $placeholders, [ '-', '–', '—', 'n/a' ] );
		$values = [];
		$placeholder = false;
		foreach ( explode( ',', $value ) as $part ) {
			$part = self::trimText( $part );
			if ( $part === '' ) {
				continue;
			}
			if ( in_array( mb_strtolower( $part, 'UTF-8' ), $placeholders, true ) ) {
				$placeholder = true;
				continue;
			}
			$values[] = $part;
		}
		if ( !$values ) {
			return [ 'state' => $placeholder ? 'placeholder' : 'empty', 'values' => [] ];
		}
		foreach ( $values as $part ) {
			if ( ( $allowed !== null && !in_array( $part, $allowed, true ) ) ||
				!preg_match( '/[\p{L}\p{N}]/u', $part ) ) {
				return [ 'state' => 'review', 'values' => $values, 'reason' => 'unrecognized-value' ];
			}
		}
		if ( $placeholder ) {
			return [ 'state' => 'review', 'values' => $values, 'reason' => 'mixed-placeholder' ];
		}
		return [ 'state' => 'present', 'values' => $values ];
	}

	public static function inspect( string $text, string $language, array $sections ): array {
		if ( !in_array( $language, [ 'fr', 'en' ], true ) ) {
			throw new \InvalidArgumentException( 'Unsupported classification language' );
		}
		$names = $language === 'fr' ? [ 'débat' => 'debate', 'argument' => 'argument' ] :
			[ 'debate' => 'debate', 'argument' => 'argument' ];
		$keys = $language === 'fr' ? [ 'keywords' => 'mots-clés', 'sections' => 'rubriques' ] :
			[ 'keywords' => 'keywords', 'sections' => 'sections' ];
		$templates = TemplateSyntax::templates( $text );
		$roots = array_values( array_filter( $templates, static fn ( array $template ): bool =>
			isset( $names[ReferenceExtractor::name( $template['name'] )] )
		) );
		if ( !$roots ) {
			// A malformed potential canonical page remains a review case, never a
			// certified omission or an ordinary non-content page.
			$potential = !$templates && preg_match(
				'/\{\{\s*(?:(?:template|modèle)\s*:\s*)?(?:argument|débat|debate)\s*(?:[|}]|$)/iu',
				self::stripComments( $text )
			);
			return [ 'status' => $potential ? 'review' : 'not-canonical', 'kind' => null,
				'issues' => $potential ? [ 'unparsed-root' ] : [], 'fields' => [] ];
		}
		if ( count( $roots ) !== 1 ) {
			return [ 'status' => 'review', 'kind' => null,
				'issues' => [ 'multiple-canonical-roots' ], 'fields' => [] ];
		}
		$root = $roots[0];
		$kind = $names[ReferenceExtractor::name( $root['name'] )];
		$issues = [];
		$outside = substr( $text, 0, $root['start'] ) . substr( $text, $root['end'] );
		if ( self::trimText( self::stripComments( $outside ) ) !== '' ) {
			$issues[] = 'additional-root-content';
		}
		$occurrences = array_fill_keys( array_values( $keys ), [] );
		foreach ( array_slice( $root['parts'], 1 ) as $part ) {
			$equals = TemplateSyntax::equalsOffset( $part );
			if ( $equals === null ) {
				// Positional parameters are not classification fields.
				continue;
			}
			$key = trim( self::stripComments( substr( $part, 0, $equals ) ) );
			if ( preg_match( '/[{}<>\[\]]/u', $key ) ) {
				$issues[] = 'dynamic-parameter-name';
			}
			if ( array_key_exists( $key, $occurrences ) ) {
				$occurrences[$key][] = substr( $part, $equals + 1 );
			}
		}
		$fields = [];
		$missing = false;
		foreach ( $keys as $field => $key ) {
			$fields[$field] = self::field( $occurrences[$key], $language, $field === 'sections' ? $sections : null );
			$state = $fields[$field]['state'];
			$missing = $missing || in_array( $state, [ 'absent', 'empty', 'placeholder' ], true );
			if ( $state === 'review' ) {
				$issues[] = $field . ':' . $fields[$field]['reason'];
			}
		}
		return [ 'status' => $issues ? 'review' : ( $missing ? 'missing' : 'present' ),
			'kind' => $kind, 'issues' => array_values( array_unique( $issues ) ), 'fields' => $fields ];
	}
}
