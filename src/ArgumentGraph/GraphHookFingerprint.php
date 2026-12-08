<?php

namespace MediaWiki\Extension\Wikidebates\ArgumentGraph;

use Closure;
use MediaWiki\HookContainer\HookContainer;
use MediaWiki\HookContainer\HookRegistry;
use ReflectionClass;
use ReflectionFunction;
use ReflectionProperty;
use ReflectionReference;

/**
 * Read-only, version-bound adapter for MediaWiki 1.43's hook descriptions.
 * Never invoke callbacks or instantiate hook services to obtain a fingerprint.
 * Unknown closure representations or unsafe state make the observation
 * incomplete; they are not silently replaced by a common marker.
 */
final class GraphHookFingerprint {
	public const PROFILE = 'wikidebates-graph-hook-descriptions-v2';
	private const NOOP = '*no-op*';

	private static function isClosureDescription( string $description ): bool {
		return str_starts_with( $description, '*closure#' );
	}

	private static function safeData( mixed $value, int $depth = 0 ): bool {
		if ( $depth > 32 ) {
			return false;
		}
		if ( !is_array( $value ) ) {
			return $value === null || is_scalar( $value );
		}
		foreach ( $value as $key => $entry ) {
			if ( ReflectionReference::fromArrayElement( $value, $key ) !== null ||
				!self::safeData( $entry, $depth + 1 ) ) {
				return false;
			}
		}
		return true;
	}

	private static function source( string $path ): ?string {
		if ( !is_file( $path ) || !is_readable( $path ) ) {
			return null;
		}
		$bytes = @file_get_contents( $path );
		return is_string( $bytes ) ? $bytes : null;
	}

	private static function scope( ?ReflectionClass $class ): ?array {
		if ( $class === null ) {
			return [];
		}
		if ( $class->isInternal() ) {
			return [ $class->getName(), 'internal' ];
		}
		$path = $class->getFileName();
		$source = is_string( $path ) ? self::source( $path ) : null;
		return $source === null ? null : [ $class->getName(), $path, hash( 'sha256', $source ) ];
	}

	private static function closureDigest( Closure $closure, array $args ): ?string {
		$reflection = new ReflectionFunction( $closure );
		// First-class callable adapters, live objects, reference captures and
		// mutable static locals cannot be safely certified by this profile.
		if ( !$reflection->isAnonymous() || $reflection->getClosureThis() !== null ) {
			return null;
		}
		$captures = $reflection->getClosureUsedVariables();
		$statics = $reflection->getStaticVariables();
		if ( !self::safeData( $captures ) || !self::safeData( $statics ) ||
			$statics !== $captures || !self::safeData( $args ) ) {
			return null;
		}
		$path = $reflection->getFileName();
		$source = is_string( $path ) ? self::source( $path ) : null;
		$start = $reflection->getStartLine();
		$end = $reflection->getEndLine();
		if ( $source === null || !is_int( $start ) || !is_int( $end ) ||
			$start < 1 || $end < $start ) {
			return null;
		}
		// Reflection gives a start line, not a source column. Two function
		// declarations beginning on that line are ambiguous. Nested closures
		// starting on a later line do not make the outer identity ambiguous.
		// Refuse rather than attest the wrong implementation.
		$functions = 0;
		foreach ( token_get_all( $source ) as $token ) {
			if ( is_array( $token ) && in_array( $token[0], [ T_FUNCTION, T_FN ], true ) &&
				$token[2] === $start ) {
				$functions++;
			}
		}
		if ( $functions !== 1 ) {
			return null;
		}
		$scope = self::scope( $reflection->getClosureScopeClass() );
		$called = self::scope( $reflection->getClosureCalledClass() );
		if ( $scope === null || $called === null ) {
			return null;
		}
		// Bind the entire defining file, not just the line range: imports,
		// namespace declarations and local helpers can affect behavior.
		// Only the aggregate digest leaves this method; no source or capture
		// values are included in diagnostic output.
		return hash( 'sha256', serialize( [
			'closure-v1', $path, hash( 'sha256', $source ), $start, $end,
			$reflection->isStatic(), $scope, $called, $captures, $args,
		] ) );
	}

	/**
	 * Preserve the original description list and ordering; replace a closure
	 * only when its exact live identity matches the raw registration.
	 * Raw and already-normalized MediaWiki registrations produce the same
	 * fingerprint, including supported legacy extra arguments.
	 */
	public static function stableDescriptions( array $descriptions, array $rawHandlers,
		bool $normalized ): ?array {
		$closures = [];
		foreach ( $rawHandlers as $raw ) {
			$callback = null;
			$args = [];
			if ( $normalized ) {
				if ( !is_array( $raw ) ) {
					return null;
				}
				$callback = $raw['callback'] ?? null;
				$args = $raw['args'] ?? [];
				if ( ( $raw['functionName'] ?? null ) === self::NOOP ) {
					if ( $args !== [] ) {
						return null;
					}
					continue;
				}
			} elseif ( $raw instanceof Closure ) {
				$callback = $raw;
			} elseif ( is_array( $raw ) && ( $raw[0] ?? null ) instanceof Closure ) {
				$callback = array_shift( $raw );
				$args = $raw;
			} elseif ( is_array( $raw ) && ( $raw['callback'] ?? null ) instanceof Closure ) {
				// Unknown raw registration shape.
				return null;
			}
			if ( !( $callback instanceof Closure ) ) {
				continue;
			}
			$token = '*closure#' . spl_object_hash( $callback ) . '*';
			if ( !is_array( $args ) ||
				( $normalized && ( $raw['functionName'] ?? null ) !== $token ) ) {
				return null;
			}
			$digest = self::closureDigest( $callback, $args );
			if ( $digest === null ) {
				return null;
			}
			$closures[] = [ $token, $digest ];
		}
		$index = 0;
		foreach ( $descriptions as $key => $description ) {
			if ( !is_string( $description ) ) {
				return null;
			}
			if ( self::isClosureDescription( $description ) ) {
				$entry = $closures[$index++] ?? null;
				if ( $entry === null || $entry[0] !== $description ) {
					return null;
				}
				$descriptions[$key] = [ 'closure-v1', $entry[1] ];
			}
		}
		return $index === count( $closures ) ? $descriptions : null;
	}

	public static function stableForHook( HookContainer $hooks, string $hook, array $descriptions ): ?array {
		$hasClosure = false;
		foreach ( $descriptions as $description ) {
			if ( !is_string( $description ) ) {
				return null;
			}
			$hasClosure = $hasClosure || self::isClosureDescription( $description );
		}
		if ( !$hasClosure ) {
			return $descriptions;
		}
		// There is no non-instantiating public raw-handler API in 1.43.
		// Read the exact state used by getHandlerDescriptions(), and refuse
		// a different MediaWiki series or an unexpected representation.
		if ( !defined( 'MW_VERSION' ) || !preg_match( '/^1\.43(?:\.|$)/D', MW_VERSION ) ||
			HookContainer::NOOP !== self::NOOP ) {
			return null;
		}
		try {
			$handlers = ( new ReflectionProperty( HookContainer::class, 'handlers' ) )->getValue( $hooks );
			$extra = ( new ReflectionProperty( HookContainer::class, 'extraHandlers' ) )->getValue( $hooks );
			$registry = ( new ReflectionProperty( HookContainer::class, 'registry' ) )->getValue( $hooks );
			if ( !is_array( $handlers ) || !is_array( $extra ) || !( $registry instanceof HookRegistry ) ) {
				return null;
			}
			$normalized = isset( $handlers[$hook] );
			$raw = $normalized ? $handlers[$hook] : array_merge(
				$registry->getGlobalHooks()[$hook] ?? [],
				$registry->getExtensionHooks()[$hook] ?? [],
				$extra[$hook] ?? []
			);
			return is_array( $raw ) ? self::stableDescriptions( $descriptions, $raw, $normalized ) : null;
		} catch ( \Throwable $error ) {
			// Do not expose private configuration or exception contents.
			return null;
		}
	}
}
