<?php

/**
 * Test-only comparison with the frozen standalone renderer contract.
 * Keep actual effects free of retired fields. The literal fixture inputs
 * below are the independently retained historical test cases, not a
 * production compatibility writer.
 */
function frozenSectionEffects( array $effects, array $case, string $language ): array {
	$retired = [ 'Rubrique' => true, 'Section' => true ];
	foreach ( $effects['set'] as &$properties ) {
		if ( array_intersect_key( $properties, $retired ) !== [] ) {
			throw new LogicException( 'Renderer emits retired semantic section' );
		}
		if ( ( $case['module'] ?? 'Argument' ) !== 'Argument' ) {
			continue;
		}
		$former = match ( $case['args']['sections'] ?? null ) {
			null, false, '', ' ' => [],
			'Sciences, Politique' => [ 'Sciences', 'Politique' ],
			'[[Injection]],Normal,{{Template}},Valide' => [ 'Normal', 'Valide' ],
			'Science,Test' => [ 'Science', 'Test' ],
			'Science,Politique' => [ 'Science', 'Politique' ],
			default => throw new LogicException( 'Unknown frozen section fixture' ),
		};
		if ( $former ) {
			$properties[$language === 'fr' ? 'Rubrique' : 'Section'] = $former;
		}
	}
	unset( $properties );
	foreach ( $effects['ask'] as $query ) {
		if ( preg_match( '/(?:\[\[|\?)\s*(?:Rubrique|Section)\s*(?:::|=|\||$)/mu', implode( "\n", $query ) ) ) {
			throw new LogicException( 'Renderer queries retired semantic section' );
		}
	}
	return $effects;
}
