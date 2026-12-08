<?php

/**
 * Private CLI cursor compatibility. Not part of the graph or parser
 * runtime digest: changing orchestration must not invalidate observations.
 */
final class ArgumentGraphRuntimeBinding {
	private static function unavailableHooks( array ...$observations ): string {
		$count = 0;
		foreach ( $observations as $observation ) {
			$count = max( $count, (int)( $observation['unavailable_hook_descriptions'] ?? 0 ) );
		}
		return $count > 0 ? '; unsupported hook descriptions=' . $count : '';
	}

	/** Record a fully initialized, stable runtime without hiding settings. */
	public static function observe( callable $runtime, callable $inspectModels, callable $commit,
		callable $initializeParser ): array {
		$before = $runtime();
		$models = $inspectModels();
		$commit();
		$afterModels = $runtime();
		if ( $before['status'] !== 'runtime-observed' || $afterModels['status'] !== 'runtime-observed' ||
			$models['status'] !== 'compatible-models' ) {
			throw new RuntimeException( 'Runtime or model contract unavailable; no installation attempted' .
				self::unavailableHooks( $before, $afterModels ) );
		}
		// MW 1.43 fires ParserFirstCallInit in the constructor. Some
		// extensions register process-wide hooks on that first invocation.
		// Construct a private parser, never parse or save wiki content.
		$initializeParser();
		$commit();
		$initialized = $runtime();
		$initializeParser();
		$commit();
		$stable = $runtime();
		if ( $initialized['status'] !== 'runtime-observed' || $stable['status'] !== 'runtime-observed' ||
			$stable['runtime_sha256'] !== $initialized['runtime_sha256'] ) {
			throw new RuntimeException( 'Initialized runtime did not stabilize' .
				self::unavailableHooks( $initialized, $stable ) );
		}
		$commit();
		return $initialized + [
			'before_models_sha256' => $before['runtime_sha256'],
			'before_parser_sha256' => $afterModels['runtime_sha256'],
			'initialization_changed_parts' => array_keys( array_diff_assoc( $initialized['parts'], $before['parts'] ) ),
			'parser_initialization_changed_parts' => array_keys( array_diff_assoc( $initialized['parts'], $afterModels['parts'] ) ),
		];
	}

	/**
	 * Preserve a completed verified migration only for an explicitly reviewed
	 * cold-to-initialized runtime pair. No other installation field can change.
	 * The caller must hold the existing campaign lock and persist atomically.
	 */
	public static function resumeInitialized( array $state, array $binding, array $runtime, string $pair ): array {
		if ( !preg_match( '/\A([0-9a-f]{64}):([0-9a-f]{64})\z/D', $pair, $match ) || $match[1] === $match[2] ) {
			throw new RuntimeException( 'Expected distinct reviewed cold and initialized runtime digests' );
		}
		[ , $cold, $warm ] = $match;
		foreach ( array_diff_key( $binding, [ 'runtime_sha256' => true ] ) as $key => $value ) {
			if ( ( $state[$key] ?? null ) !== $value ) {
				throw new RuntimeException( 'Initialized migration installation binding differs' );
			}
		}
		if ( ( $state['migration'] ?? null ) !== 'verified-refresh-v1' ||
			( $state['scan_complete'] ?? null ) !== true ||
			!is_int( $state['through'] ?? null ) || $state['through'] < 0 ||
			( $state['after'] ?? null ) !== $state['through'] ||
			( $runtime['status'] ?? null ) !== 'runtime-observed' ||
			( $runtime['runtime_sha256'] ?? null ) !== $warm || $binding['runtime_sha256'] !== $warm ) {
			throw new RuntimeException( 'Initialized migration resume requires the reviewed runtime and completed cursor' );
		}
		// Idempotent if an earlier invocation already saved this exact bridge.
		if ( ( $state['runtime_sha256'] ?? null ) === $warm &&
			( $state['initialized_from_runtime_sha256'] ?? null ) === $cold ) {
			return $state;
		}
		$namespaceInitialization = ( $runtime['before_models_sha256'] ?? null ) === $cold &&
			( $runtime['initialization_changed_parts'] ?? null ) === [ 'settings_sha256' ] &&
			( $runtime['parser_initialization_changed_parts'] ?? null ) === [];
		$parserInitialization = ( $runtime['before_parser_sha256'] ?? null ) === $cold &&
			( $runtime['parser_initialization_changed_parts'] ?? null ) === [ 'hook_descriptions_sha256' ];
		if ( ( $state['runtime_sha256'] ?? null ) !== $cold ||
			!( $namespaceInitialization || $parserInitialization ) ) {
			throw new RuntimeException( 'Runtime transition differs from the reviewed namespace or parser initialization' );
		}
		// Retain earlier explicitly reviewed initialization bridges.
		if ( isset( $state['initialized_from_runtime_sha256'] ) ) {
			$state['prior_initialization_runtime_sha256'] = $state['initialized_from_runtime_sha256'];
		}
		$state['runtime_sha256'] = $warm;
		$state['initialized_from_runtime_sha256'] = $cold;
		return $state;
	}
}
