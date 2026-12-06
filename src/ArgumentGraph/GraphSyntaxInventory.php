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
 * Lexical inventory, NOT executed parser calls or an exhaustive dependency
 * proof. Deliberately count protected text and unused branches too. Only
 * report fixed reason codes and registered function/variable/tag identifiers,
 * never arbitrary wiki names, function arguments or source text.
 */
final class GraphSyntaxInventory {
	private const MAX_BYTES = 1048576;

	// Reviewed installed-main variants, for THIS lexical diagnostic only.
	// TemplateSyntax adds the escaped table-opener fix; ArgumentMapProjection
	// differs only in the private parse / output inspection paths we do not
	// call. The compact() contract used by GraphLiteralEvidence is unchanged.
	// Unknown versions still refuse; no other witness inherits this exception.
	private const REVIEWED_VARIANTS = [
		'src/TemplateSyntax.php' => 'c102f89c0c0631e68b4c2f117ca80135618124fceb636bdb2b3d84f756e3156f',
		'debatephp/src/ArgumentMapProjection.php' => '1f59f4b142f18def7ffc999fd1c693386d0f3f6567b8b70592726b5b99611f8b',
	];

	/** Detached CLI may use only the same or explicitly reviewed dependencies. */
	public static function bind(): array {
		$root = dirname( __DIR__, 2 );
		$observed = [];
		foreach ( [
			AutoParentLink::class => 'src/AutoParentLink.php',
			TemplateSyntax::class => 'src/TemplateSyntax.php',
			AnonymousCacheSafety::class => 'src/Reading/AnonymousCacheSafety.php',
			ArgumentMapProjection::class => 'debatephp/src/ArgumentMapProjection.php',
			SerializedData::class => 'debatephp/src/SerializedData.php',
		] as $class => $relative ) {
			$actual = ( new \ReflectionClass( $class ) )->getFileName();
			$hash = hash_file( 'sha256', "$root/$relative" );
			$actualHash = is_string( $actual ) ? hash_file( 'sha256', $actual ) : false;
			$variant = self::sourceVariant( $relative, $hash, $actualHash );
			if ( $variant === null ) {
				throw new \RuntimeException( 'Installed runtime differs from inventory checkout: ' . $class );
			}
			$observed[$relative] = [ 'variant' => $variant, 'sha256' => $actualHash ];
		}
		$file = __DIR__ . '/GraphLiteralEvidence.php';
		if ( !class_exists( GraphLiteralEvidence::class, false ) ) {
			require_once $file;
		}
		if ( ( new \ReflectionClass( GraphLiteralEvidence::class ) )->getFileName() !== realpath( $file ) ) {
			throw new \RuntimeException( 'Syntax inventory cannot mix checkouts' );
		}
		return $observed;
	}

	private static function sourceVariant( string $relative, string|false $expected, string|false $actual ): ?string {
		if ( !is_string( $actual ) || !is_string( $expected ) ) {
			return null;
		}
		if ( $actual === $expected ) {
			return 'checkout';
		}
		return ( self::REVIEWED_VARIANTS[$relative] ?? null ) === $actual ? 'reviewed-main' : null;
	}

	/**
	 * Presence, not invocation counts. Colon prefixes may be namespaces;
	 * computed names, comments, substitutions and extension-specific syntax
	 * need separate review. No apparent marker is NOT evidence of absence.
	 */
	private static function markers( string $text, array $synonyms, array $tags,
		callable $lower, callable $variable ): array {
		$found = [];
		$mark = static function ( string $name ) use ( &$found ): void {
			$found[$name] = true;
		};
		foreach ( [ '{{' => 'brace-syntax', '{{{' => 'parameter-or-computed-name',
			'[[' => 'link-syntax', '<' => 'markup-syntax', '__' => 'possible-behavior-switch' ] as $token => $name ) {
			if ( str_contains( $text, $token ) ) {
				$mark( $name );
			}
		}
		// Literal spellings only. The broad markers above retain a signal
		// for syntax missed by this intentionally incomplete recognition.
		$count = preg_match_all( '~(?<!\{)\{\{(?!\{)[ \t\r\n]*([^{}|:\r\n]{1,128})(:|\||\}\})~u',
			$text, $matches, PREG_SET_ORDER );
		if ( $count === false ) {
			throw new \RuntimeException( 'Unable to inspect brace syntax' );
		}
		foreach ( $matches as $match ) {
			$name = trim( $match[1] );
			if ( $match[2] === ':' ) {
				$id = $synonyms[1][$name] ?? $synonyms[0][$lower( $name )] ?? null;
				$mark( is_string( $id ) ? 'function:' . $id :
					( str_starts_with( $name, '#' ) ? 'unclassified-hash-prefix' : 'unclassified-colon-prefix' ) );
			} elseif ( $match[2] === '}}' ) {
				$id = $variable( $name );
				if ( is_string( $id ) ) {
					$mark( 'variable:' . $id );
				}
			}
		}
		$count = preg_match_all( '~<([A-Za-z][A-Za-z0-9:-]{0,63})(?=[\s/>])~', $text, $matches );
		if ( $count === false ) {
			throw new \RuntimeException( 'Unable to inspect tag syntax' );
		}
		foreach ( $matches[1] as $name ) {
			$name = strtolower( $name );
			$mark( isset( $tags[$name] ) ? 'tag:' . $name : 'unclassified-tag' );
		}
		ksort( $found, SORT_STRING );
		return array_keys( $found );
	}

	/** Recognize only one direct native wrapper with unique named fields. */
	private static function directFields( string $text, string $language ): ?array {
		$config = AutoParentLink::supportedConfig( $language );
		if ( $config === null ) {
			throw new \InvalidArgumentException( 'Unsupported inventory language' );
		}
		$roots = TemplateSyntax::templates( $text );
		if ( count( $roots ) !== 1 ) {
			return null;
		}
		$root = $roots[0];
		$name = str_replace( '_', ' ', $root['name'] );
		if ( trim( substr( $text, 0, $root['start'] ) ) !== '' ||
			trim( substr( $text, $root['end'] ) ) !== '' ||
			!in_array( $name, [ $config['argumentTemplate'], $config['debateTemplate'] ], true ) ) {
			return null;
		}
		$relationNames = [];
		foreach ( $config['types'] as $type ) {
			if ( $type['parentTemplate'] === $name ) {
				$relationNames[$type['parameter']] = true;
			}
		}
		$fields = [];
		foreach ( array_slice( $root['parts'], 1 ) as $part ) {
			$equal = TemplateSyntax::equalsOffset( $part );
			if ( $equal === null ) {
				return null;
			}
			$key = trim( substr( $part, 0, $equal ) );
			if ( !preg_match( '/\A[\pL\pM\pN-]+\z/uD', $key ) || array_key_exists( $key, $fields ) ) {
				return null;
			}
			$fields[$key] = [
				'scope' => isset( $relationNames[$key] ) ? 'relations' : 'other-fields',
				'value' => substr( $part, $equal + 1 ),
			];
		}
		return $fields;
	}

	/** No registry modification, evaluation, source retention or SQL access. */
	public static function inspect( string $text, string $language, bool $main, array $synonyms,
		array $tags, callable $lower, callable $variable ): array {
		if ( strlen( $text ) > self::MAX_BYTES ) {
			return [ 'status' => 'source-budget' ];
		}
		if ( preg_match( '//u', $text ) !== 1 ) {
			return [ 'status' => 'invalid-utf8' ];
		}
		$scan = static fn ( string $value ): array => self::markers( $value, $synonyms, $tags, $lower, $variable );
		$scopes = [ 'all' => $scan( $text ) ];
		$shape = 'template-source';
		if ( $main ) {
			$shape = 'unclassified-root';
			$fields = self::directFields( $text, $language );
			if ( $fields !== null ) {
				$shape = GraphLiteralEvidence::project( $text, $language ) !== null ?
					'literal-relation-shape' : 'unwitnessed-relation-shape';
				$byScope = [ 'relations' => [], 'other-fields' => [] ];
				foreach ( $fields as $field ) {
					foreach ( $scan( $field['value'] ) as $marker ) {
						$byScope[$field['scope']][$marker] = true;
					}
				}
				foreach ( $byScope as $scope => $markers ) {
					ksort( $markers, SORT_STRING );
					$scopes[$scope] = array_keys( $markers );
				}
			}
		}
		return [ 'status' => 'inspected', 'shape' => $shape, 'scopes' => $scopes ];
	}

	private static function read( array $identity, bool $main, string $language, array $synonyms, array $tags,
		callable $lower, callable $variable ): array {
		$record = MediaWikiServices::getInstance()->getRevisionLookup()->getRevisionById(
			$identity['revisionId'], IDBAccessObject::READ_LATEST
		);
		if ( !$record || $record->getPageId() !== $identity['pageId'] ||
			$record->getId() !== $identity['revisionId'] || $record->getVisibility() !== 0 ||
			$record->getSlotRoles() !== [ SlotRecord::MAIN ] ) {
			return [ 'status' => 'unavailable-revision' ];
		}
		$content = $record->getContent( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC );
		if ( !$content instanceof WikitextContent ) {
			return [ 'status' => 'unsupported-content' ];
		}
		if ( $content->isRedirect() ) {
			return [ 'status' => 'redirect' ];
		}
		return self::inspect( $content->getText(), $language, $main, $synonyms, $tags, $lower, $variable );
	}

	/**
	 * Main and template namespace inventory, including nonarguments.
	 * No staging tables, no wikitext expansion. Use short primary
	 * transactions and compare public identities around each batch.
	 * A finished range is not a stable whole-wiki snapshot.
	 */
	public static function run( string $language, int $after, ?int $through, int $limit,
		int $pauseMs, ?callable $progress = null ): array {
		if ( $after < 0 || $limit < 1 || $limit > 100000 || $pauseMs < 0 || $pauseMs > 60000 ||
			AutoParentLink::supportedConfig( $language ) === null ) {
			throw new \InvalidArgumentException( 'Invalid syntax inventory bounds or language' );
		}
		$services = MediaWikiServices::getInstance();
		$db = $services->getConnectionProvider()->getPrimaryDatabase();
		if ( $db->trxLevel() || $services->getContentLanguage()->getCode() !== $language ) {
			throw new \LogicException( 'Expected a dedicated supported wiki maintenance process' );
		}
		$commit = static fn () => $services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
		$namespaces = [ NS_MAIN, NS_TEMPLATE ];
		$through ??= (int)$db->newSelectQueryBuilder()->select( 'page_id' )->from( 'page' )
			->where( [ 'page_namespace' => $namespaces ] )->orderBy( 'page_id', 'DESC' )->limit( 1 )
			->caller( __METHOD__ )->fetchField();
		if ( $through < $after ) {
			throw new \InvalidArgumentException( 'Invalid syntax inventory range' );
		}
		// The MW 1.43 constructor registers core and extension callbacks.
		// Read the actual localized aliases; do not invoke those callbacks.
		$parser = $services->getParserFactory()->create();
		$synonyms = $parser->getFunctionSynonyms();
		$tags = array_fill_keys( $parser->getTags(), true );
		$factory = $services->getMagicWordFactory();
		$variables = $factory->newArray( $factory->getVariableIDs() );
		$lower = static fn ( string $name ): string => $services->getContentLanguage()->lc( $name );
		$variable = static fn ( string $name ) => $variables->matchStartToEnd( $name );
		$commit();
		$start = $after;
		$totals = [ 'scanned' => 0, 'status' => [], 'shapes' => [], 'marker_pages' => [] ];
		$next = static function ( int $after, int $size ) use ( $db, $through, $namespaces ): iterable {
			return $db->newSelectQueryBuilder()->select( [ 'page_id', 'page_namespace', 'page_title' ] )
				->from( 'page' )->where( [ 'page_namespace' => $namespaces, $db->expr( 'page_id', '>', $after ),
					$db->expr( 'page_id', '<=', $through ) ] )->orderBy( 'page_id' )->limit( $size )
				->caller( __METHOD__ )->fetchResultSet();
		};
		$exhausted = false;
		while ( $totals['scanned'] < $limit ) {
			$titles = [];
			foreach ( $next( $after, min( 100, $limit - $totals['scanned'] ) ) as $row ) {
				$titles[(int)$row->page_id] = Title::makeTitle( (int)$row->page_namespace, $row->page_title );
			}
			if ( !$titles ) {
				$exhausted = true;
				break;
			}
			$before = AnonymousCacheSafety::forTitles( $titles );
			$profiles = [];
			foreach ( $titles as $id => $title ) {
				$identity = $before[$id]['identity'] ?? null;
				$profiles[$id] = $identity !== null && $identity['pageId'] === $id ?
					self::read( $identity, $title->getNamespace() === NS_MAIN, $language,
						$synonyms, $tags, $lower, $variable ) : [ 'status' => 'unavailable-public-source' ];
			}
			$current = AnonymousCacheSafety::forTitles( $titles );
			foreach ( $titles as $id => $title ) {
				$bucket = $title->getNamespace() === NS_MAIN ? 'main' : 'template';
				$profile = $profiles[$id];
				$status = $before[$id] === $current[$id] ? $profile['status'] : 'changed-observation';
				$totals['status'][$bucket][$status] = ( $totals['status'][$bucket][$status] ?? 0 ) + 1;
				if ( $status === 'inspected' ) {
					$shape = $profile['shape'];
					$totals['shapes'][$bucket][$shape] = ( $totals['shapes'][$bucket][$shape] ?? 0 ) + 1;
					foreach ( $profile['scopes'] as $scope => $markers ) {
						foreach ( $markers as $marker ) {
							$totals['marker_pages'][$bucket][$scope][$marker] =
								( $totals['marker_pages'][$bucket][$scope][$marker] ?? 0 ) + 1;
						}
					}
				}
				$totals['scanned']++;
				$after = $id;
			}
			$commit();
			if ( $progress !== null ) {
				$progress( [ 'resume_after' => $after, 'scanned' => $totals['scanned'] ] );
			}
			if ( $pauseMs > 0 ) {
				usleep( $pauseMs * 1000 );
			}
		}
		if ( !$exhausted ) {
			$exhausted = true;
			foreach ( $next( $after, 1 ) as $unused ) {
				$exhausted = false;
				break;
			}
		}
		$commit();
		return [
			'format' => 'wikidebates-graph-syntax-inventory-v1', 'language' => $language,
			'start_after' => $start, 'resume_after' => $after, 'through' => $through,
			'exhausted_bound' => $exhausted, 'coverage_certified' => false, 'authoritative' => false,
		] + $totals;
	}
}
