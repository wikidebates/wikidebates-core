<?php

namespace MediaWiki\Extension\Wikidebates\ArgumentGraph;

use MediaWiki\Content\WikitextContent;
use MediaWiki\Extension\DebatePHP\ArgumentMapProjection;
use MediaWiki\Extension\DebatePHP\SerializedData;
use MediaWiki\Extension\Wikidebates\AutoParentLink;
use MediaWiki\Extension\Wikidebates\Reading\AnonymousCacheSafety;
use MediaWiki\Extension\Wikidebates\TemplateSyntax;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\IDBAccessObject;

/**
 * Independent literal evidence for the actual bilingual relation templates.
 * This is a diagnostic witness about two relation fields, not an evaluator
 * of arbitrary wikitext or a proof that other fields cannot invoke functions.
 * No parsing, semantic reads, schema writes or production renderer caller.
 */
final class GraphLiteralEvidence {
	private static function specs( string $language ): array {
		$config = AutoParentLink::supportedConfig( $language );
		if ( $config === null ) {
			throw new \InvalidArgumentException( 'Unsupported graph language' );
		}
		$specs = [
			$config['argumentTemplate'] => [
				'kind' => 'argument', 'fields' => [ 'justifications' => 'justifications', 'objections' => 'objections' ],
			],
			$config['debateTemplate'] => [
				'kind' => 'debate', 'fields' => [
					'pro-arguments' => $language === 'fr' ? 'arguments-pour' : 'pro-arguments',
					'con-arguments' => $language === 'fr' ? 'arguments-contre' : 'con-arguments',
				],
			],
		];
		foreach ( $config['types'] as $type ) {
			$specs[$type['template']] = [
				'kind' => 'serializer', 'fields' => [
					$config['childPageParam'], $config['childDisplayTitleParam'], $config['childWarningsParam'],
				],
			];
		}
		return $specs;
	}

	private static function includedBody( string $source ): ?string {
		return preg_match(
			'~\A[ \t\r\n]*<noinclude>[^<>]*</noinclude>[ \t\r\n]*<includeonly>([^<>]*)</includeonly>[ \t\r\n]*\z~uD',
			$source, $match
		) ? trim( $match[1] ) : null;
	}

	/**
	 * Recognize the six reviewed template structures, not their revision IDs
	 * or whole-file hashes. Documentation and whitespace can change without
	 * changing the transcluded body. Be deliberately stricter than the MW
	 * parser: hidden tags, redirects, conditionals, extra output and duplicate
	 * forwarding keys are not within this independently understood contract.
	 */
	public static function verifyDefinition( string $language, string $name, string $source ): bool {
		$spec = self::specs( $language )[$name] ?? null;
		$body = self::includedBody( $source );
		if ( $spec === null || $body === null ) {
			return false;
		}
		if ( $spec['kind'] === 'serializer' ) {
			return $body === implode( '⟬', array_map( static fn ( string $field ): string =>
				'{{{' . $field . '|}}}', $spec['fields'] ) ) . '⟭';
		}
		$prefix = '{{#' . $spec['kind'] . ':render';
		if ( !str_starts_with( $body, $prefix ) || !str_ends_with( $body, '}}' ) ) {
			return false;
		}
		$remaining = substr( $body, strlen( $prefix ), -2 );
		$fields = [];
		$offset = 0;
		while ( preg_match(
			'~\G[ \t\r\n]*\|[ \t\r\n]*([a-z][a-z0-9-]*)[ \t\r\n]*=[ \t\r\n]*\{\{\{([\pL\pM\pN-]+)\|\}\}\}~u',
			$remaining, $part, 0, $offset
		) ) {
			$key = $part[1];
			if ( isset( $fields[$key] ) || in_array( $key, [ 'lang', 'language' ], true ) ) {
				return false;
			}
			$fields[$key] = $part[2];
			$offset += strlen( $part[0] );
		}
		if ( trim( substr( $remaining, $offset ) ) !== '' ) {
			return false;
		}
		foreach ( $spec['fields'] as $native => $input ) {
			if ( ( $fields[$native] ?? null ) !== $input ) {
				return false;
			}
		}
		return true;
	}

	private static function publicSource( int $page, int $revision ): ?string {
		$record = MediaWikiServices::getInstance()->getRevisionLookup()->getRevisionById(
			$revision, IDBAccessObject::READ_LATEST
		);
		if ( !$record || $record->getPageId() !== $page || $record->getVisibility() !== 0 ) {
			return null;
		}
		$content = $record->getContent( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC );
		return $content instanceof WikitextContent && !$content->isRedirect() ? $content->getText() : null;
	}

	/** Read and verify the actual current public model definitions on primary. */
	public static function inspectModels( string $language ): array {
		$titles = [];
		foreach ( self::specs( $language ) as $name => $spec ) {
			$titles[$name] = Title::makeTitle( NS_TEMPLATE, str_replace( ' ', '_', $name ) );
		}
		$before = AnonymousCacheSafety::forTitles( $titles );
		$models = [];
		$compatible = true;
		foreach ( $titles as $name => $title ) {
			$identity = $before[$name]['identity'] ?? null;
			$source = $identity === null ? null : self::publicSource( $identity['pageId'], $identity['revisionId'] );
			$status = $source !== null && self::verifyDefinition( $language, $name, $source ) ?
				'compatible' : ( $source === null ? 'unavailable' : 'different-definition' );
			$models[$name] = [
				'status' => $status, 'identity' => $identity,
				'sha256' => $source === null ? null : hash( 'sha256', $source ),
			];
			$compatible = $compatible && $status === 'compatible';
		}
		$stable = AnonymousCacheSafety::forTitles( $titles ) === $before;
		return [
			'status' => !$stable ? 'changed-observation' : ( $compatible ? 'compatible-models' : 'unavailable-models' ),
			'language' => $language, 'models' => $models, 'coverage_certified' => false,
		];
	}

	private static function namedFields( array $template ): ?array {
		$fields = [];
		foreach ( array_slice( $template['parts'], 1 ) as $part ) {
			$equal = TemplateSyntax::equalsOffset( $part );
			if ( $equal === null ) {
				return null;
			}
			$key = trim( substr( $part, 0, $equal ) );
			if ( !preg_match( '/\A[\pL\pM\pN-]+\z/uD', $key ) || array_key_exists( $key, $fields ) ) {
				return null;
			}
			$fields[$key] = trim( substr( $part, $equal + 1 ) );
		}
		return $fields;
	}

	private static function items( string $value, string $name, array $fields, bool $argument ): ?array {
		if ( $value === '' ) {
			return [];
		}
		// Literal serialized lists remain supported. Never interpret nonempty
		// unrecognized text as a verified empty relation field.
		if ( strpbrk( $value, '<>' ) !== false ) {
			return null;
		}
		if ( !str_contains( $value, '{{' ) ) {
			if ( strpbrk( $value, '{}[]' ) !== false ||
				( !str_contains( $value, '⟭' ) && ( $argument || !str_contains( $value, '⟬' ) ) ) ) {
				return null;
			}
			return SerializedData::argumentItems( $value, $argument, true );
		}
		$children = TemplateSyntax::literalTemplates( $value );
		if ( !$children ) {
			return null;
		}
		$expanded = '';
		foreach ( $children as $child ) {
			if ( str_replace( '_', ' ', $child['name'] ) !== $name ) {
				return null;
			}
			$args = self::namedFields( $child );
			if ( $args === null || array_diff( array_keys( $args ), $fields ) ) {
				return null;
			}
			foreach ( $args as $field ) {
				if ( strpbrk( $field, '{}<>[]' ) !== false || str_contains( $field, '⟬' ) ||
					str_contains( $field, '⟭' ) ) {
					return null;
				}
			}
			$expanded .= implode( '⟬', array_map( static fn ( string $field ): string =>
				$args[$field] ?? '', $fields ) ) . '⟭';
		}
		// This deliberately uses the native list decoder: an empty page
		// field is NOT a link to the displayed label. Keep occurrences/order.
		return SerializedData::argumentItems( $expanded, $argument, true );
	}

	/**
	 * Shared structural boundary for the canonical root wrapper. Only
	 * its relation fields define the source's outgoing graph edges.
	 */
	private static function rootRelations( string $source, string $language ): ?array {
		$config = AutoParentLink::supportedConfig( $language );
		if ( $config === null ) {
			return null;
		}
		$source = str_replace( [ "\r\n", "\r" ], "\n", $source );
		$roots = TemplateSyntax::templates( $source );
		if ( count( $roots ) !== 1 ) {
			return null;
		}
		$root = $roots[0];
		$name = str_replace( '_', ' ', $root['name'] );
		// The exact trailing indexing directive cannot introduce relation
		// calls. Keep arbitrary trailing text/templates outside the witness.
		if ( trim( substr( $source, 0, $root['start'] ) ) !== '' ||
			!in_array( trim( substr( $source, $root['end'] ) ), [ '', '__NOINDEX__' ], true ) ||
			!in_array( $name, [ $config['argumentTemplate'], $config['debateTemplate'] ], true ) ) {
			return null;
		}
		$fields = self::namedFields( $root );
		if ( $fields === null || array_key_exists( 'lang', $fields ) || array_key_exists( 'language', $fields ) ) {
			return null;
		}
		$argument = $name === $config['argumentTemplate'];
		// MediaWikiContext also merges caller parameters. An explicitly
		// supplied native field can collide with a localized wrapper field.
		if ( !$argument && $language === 'fr' &&
			( isset( $fields['pro-arguments'] ) || isset( $fields['con-arguments'] ) ) ) {
			return null;
		}
		$types = array_values( array_filter( $config['types'], static fn ( array $type ): bool =>
			$type['parentTemplate'] === $name ) );
		return [ 'name' => $name, 'argument' => $argument, 'fields' => $fields, 'types' => $types, 'config' => $config ];
	}

	/**
	 * Canonical input for the graph alone: the root wrapper and its two
	 * relation fields. Editorial values are not evaluated to certify the
	 * graph. Callers must verify the live relational model definitions
	 * before using this input. Unknown root shapes retain the native path.
	 */
	public static function relationSource( string $source, string $language ): ?string {
		$root = self::rootRelations( $source, $language );
		if ( $root === null || self::project( $source, $language ) === null ) {
			return null;
		}
		$result = '{{' . $root['name'];
		foreach ( $root['types'] as $type ) {
			$key = $type['parameter'];
			if ( isset( $root['fields'][$key] ) ) {
				$result .= '|' . $key . '=' . $root['fields'][$key];
			}
		}
		return $result . '}}';
	}

	public static function project( string $source, string $language ): ?array {
		$root = self::rootRelations( $source, $language );
		if ( $root === null ) {
			return null;
		}
		[ 'argument' => $argument, 'fields' => $fields, 'types' => $types, 'config' => $config ] = $root;
		$children = [ $config['childPageParam'], $config['childDisplayTitleParam'], $config['childWarningsParam'] ];
		$lists = [];
		foreach ( $types as $type ) {
			$list = self::items( $fields[$type['parameter']] ?? '', $type['template'], $children, $argument );
			if ( $list === null ) {
				return null;
			}
			$lists[] = $list;
		}
		return ArgumentMapProjection::compact( $argument ? 'argument' : 'debate', $language, $lists[0], $lists[1] );
	}

	/** The parent graph depends on typed page targets, never their displayed labels. */
	public static function sameRelations( ?array $before, ?array $after ): bool {
		if ( $before === null || $after === null ||
			$before['kind'] !== $after['kind'] || $before['language'] !== $after['language'] ) {
			return false;
		}
		foreach ( [ 'left', 'right' ] as $side ) {
			if ( array_column( $before[$side], 'page' ) !== array_column( $after[$side], 'page' ) ) {
				return false;
			}
		}
		return true;
	}

	private static function plainText( string $text ): bool {
		return strpbrk( $text, '{}<>' ) === false && !str_contains( $text, '__' ) &&
			!str_contains( $text, '&' );
	}

	/**
	 * An editorial template may serialize literal parameters, for example
	 * a quote or a reference. Only plain text and empty-default parameter
	 * slots are understood here, not nested calls, parser functions or tags.
	 * The caller separately verifies all actual old/current model bytes.
	 */
	public static function verifyStaticDefinition( string $language, string $name, string $source ): bool {
		if ( isset( self::specs( $language )[$name] ) ) {
			return self::verifyDefinition( $language, $name, $source );
		}
		$body = self::includedBody( $source ) ?? $source;
		$text = preg_replace( '~\{\{\{[\pL\pM\pN-]+\|\}\}\}~u', '', $body );
		return $text !== null && self::plainText( $text );
	}

	/**
	 * Narrow whole-source witness for reusing a previously reviewed literal
	 * projection. Non-relation fields may contain literal links and simple
	 * editorial template calls with literal arguments; their definitions and
	 * exact dependency list must be verified by the caller. Arbitrary
	 * expressions, magic words, parser functions and nested calls stay unknown.
	 */
	public static function staticModels( string $source, string $language ): ?array {
		if ( self::project( $source, $language ) === null ) {
			return null;
		}
		$source = str_replace( [ "\r\n", "\r" ], "\n", $source );
		$root = TemplateSyntax::templates( $source )[0];
		$name = str_replace( '_', ' ', $root['name'] );
		$config = AutoParentLink::supportedConfig( $language );
		$types = array_filter( $config['types'], static fn ( array $type ): bool =>
			$type['parentTemplate'] === $name );
		$relations = array_column( $types, 'template', 'parameter' );
		$models = [ $name => true ];
		$editorialNames = [];
		foreach ( self::namedFields( $root ) as $key => $value ) {
			if ( isset( $relations[$key] ) ) {
				foreach ( TemplateSyntax::templates( $value ) as $child ) {
					$models[str_replace( '_', ' ', $child['name'] )] = true;
				}
			} elseif ( !self::plainText( $value ) ) {
				$offset = 0;
				foreach ( TemplateSyntax::templates( $value ) as $template ) {
					// MW recognizes variables only without arguments, and
					// parser functions use a colon. An unqualified literal
					// name with arguments is therefore a template title.
					$call = $template['name'];
					$qualified = str_contains( $call, ':' );
					$args = array_slice( $template['parts'], 1 );
					$title = Title::newFromText( $call, $qualified || !$args ? NS_MAIN : NS_TEMPLATE );
					if ( !self::plainText( $call ) || str_contains( $call, '/' ) || ( $qualified && $args ) ||
						!self::plainText( substr( $value, $offset, $template['start'] - $offset ) ) ||
						!$title || !$title->inNamespace( NS_TEMPLATE ) || $title->isExternal() ||
						$title->getFragment() !== '' || !$title->canExist() ) {
						return null;
					}
					foreach ( $args as $arg ) {
						if ( !self::plainText( $arg ) ) {
							return null;
						}
					}
					$model = str_replace( '_', ' ', $title->getDBkey() );
					// Do not let a second spelling hide an unobserved call
					// behind a dependency introduced by the first spelling.
					if ( isset( self::specs( $language )[$model] ) ||
						( isset( $editorialNames[$model] ) && $editorialNames[$model] !== $call ) ) {
						return null;
					}
					$editorialNames[$model] = $call;
					$models[$model] = true;
					$offset = $template['end'];
				}
				if ( !self::plainText( substr( $value, $offset ) ) ) {
					return null;
				}
			}
		}
		return array_keys( $models );
	}

	/** Compare only the literal ordered relation witness, not target resolution. */
	public static function agrees( array $projection, int $kind, array $edges, callable $normalize ): bool {
		$expectedKind = $projection['kind'] === 'argument' ? RelationRows::ARGUMENT : RelationRows::DEBATE;
		if ( $kind !== $expectedKind ) {
			return false;
		}
		$expected = [];
		foreach ( [ 'left', 'right' ] as $side => $column ) {
			foreach ( $projection[$column] as $i => $item ) {
				$expected[] = [
					'wage_type' => ( $kind === RelationRows::ARGUMENT ? RelationRows::JUSTIFICATION : RelationRows::PRO ) + $side,
					'wage_position' => $i + 1, 'wage_target_raw' => $item['page'],
					'wage_target_title' => $normalize( $item['page'] ),
				];
			}
		}
		$actual = array_map( static fn ( array $edge ): array => array_intersect_key( $edge, [
			'wage_type' => true, 'wage_position' => true, 'wage_target_raw' => true, 'wage_target_title' => true,
		] ), $edges );
		return $actual === $expected;
	}

	/** Read a current source revision for an independent stored-state audit. */
	public static function compareStored( object $state, array $edges, string $language ): string {
		$source = self::publicSource( (int)$state->wagp_page, (int)$state->wagp_revision );
		if ( $source === null ) {
			return 'source-unavailable';
		}
		$projection = self::project( $source, $language );
		if ( $projection === null ) {
			return 'nonliteral-or-unknown';
		}
		return self::agrees( $projection, (int)$state->wagp_kind, $edges, [ GraphCandidate::class, 'normalize' ] ) ?
			'agrees' : 'different';
	}
}
