<?php

/**
 * Private CLI cursor compatibility. Not part of the graph or parser
 * runtime digest: changing orchestration must not invalidate observations.
 */
final class ArgumentGraphRuntimeBinding {
	/** Record a fully initialized, stable runtime without hiding settings. */
	public static function observe( callable $runtime, callable $inspectModels, callable $commit ): array {
		$before = $runtime();
		$models = $inspectModels();
		$commit();
		$initialized = $runtime();
		if ( $before['status'] !== 'runtime-observed' || $initialized['status'] !== 'runtime-observed' ||
			$models['status'] !== 'compatible-models' ) {
			throw new RuntimeException( 'Runtime or model contract unavailable; no installation attempted' );
		}
		$commit();
		if ( $runtime()['runtime_sha256'] !== $initialized['runtime_sha256'] ) {
			throw new RuntimeException( 'Initialized runtime did not stabilize' );
		}
		$commit();
		return $initialized + [
			'before_models_sha256' => $before['runtime_sha256'],
			'initialization_changed_parts' => array_keys( array_diff_assoc( $initialized['parts'], $before['parts'] ) ),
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
		if ( ( $state['runtime_sha256'] ?? null ) !== $cold ||
			( $runtime['before_models_sha256'] ?? null ) !== $cold ||
			( $runtime['initialization_changed_parts'] ?? null ) !== [ 'settings_sha256' ] ) {
			throw new RuntimeException( 'Cold/initialized runtime transition differs from reviewed settings-only change' );
		}
		$state['runtime_sha256'] = $warm;
		$state['initialized_from_runtime_sha256'] = $cold;
		return $state;
	}
}
