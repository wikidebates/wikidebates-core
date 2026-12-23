<?php

namespace MediaWiki\Extension\Wikidebates;

/**
 * Conservative title-only opposition guard for duplicate suggestions (FR/EN).
 * This is not a general entailment classifier. Uncertain constructions keep
 * their previous ranking; literal identity and ordinary search are untouched.
 */
final class ArgumentCandidatePolarity {

	public static function conflicts( string $query, string $title, string $language ): bool {
		$a = self::forms( $query, $language );
		$b = self::forms( $title, $language );
		if ( $a === null || $b === null ) {
			return false;
		}
		// Lexical opposition can exist without a grammatical negation.
		if ( preg_match( '~(?:indépendant|dépend|émerg|independent|depend|emerg)~iu', $query . ' ' . $title ) &&
			self::dependencyConflicts( $query, $title, $language )
		) {
			return true;
		}
		if ( $a['negative'] === $b['negative'] ) {
			return false;
		}
		foreach ( $a['forms'] as $left ) {
			foreach ( $b['forms'] as $right ) {
				if ( $left === $right ) {
					return true;
				}
				// Compare explicit causal claims in both grammatical directions.
				// The concepts must occupy the same roles, not just share words.
				$frame = self::causalFrame( $left, $language );
				if ( $frame !== null && $frame === self::causalFrame( $right, $language ) ) {
					return true;
				}
			}
		}
		return false;
	}

	private static function normalize( string $text ): string {
		$text = mb_strtolower( str_replace( [ '’', 'ʼ', '_' ], [ "'", "'", ' ' ], $text ), 'UTF-8' );
		return rtrim( trim( preg_replace( '/\s+/u', ' ', $text ) ?? $text ), '. ' );
	}

	/** @return array{negative: bool, forms: string[]}|null */
	private static function forms( string $text, string $language ): ?array {
		$text = self::normalize( $text );
		if ( $text === '' || preg_match( '/[?!;:,()]/u', $text ) ) {
			return null;
		}
		return match ( $language ) {
			'fr' => self::frenchForms( $text ),
			'en' => self::englishForms( $text ),
			default => null,
		};
	}

	/** Preserve ambiguous, restrictive, comparative and multiple negations. */
	private static function frenchForms( string $text ): ?array {
		$text = preg_replace( "~(^| )c'est(?= |$)~u", '$1ce est', $text ) ?? $text;
		if ( preg_match( '~(?:^| )(?:sans|ni|aucun|aucune|aucuns|aucunes|mais)(?= |$)~u', $text ) ||
			preg_match( '~(?:^| )pas (?:seulement|uniquement|nécessairement|toujours|que|moins|plus)(?= |$)~u', $text )
		) {
			return null;
		}
		$starts = preg_match_all( "~(?:^| )(?:ne |n')~u", $text );
		$ends = preg_match_all( '~(?:^| )(?:pas|jamais)(?= |$)~u', $text );
		if ( $starts === 0 && $ends === 0 ) {
			return [ 'negative' => false, 'forms' => [ $text ] ];
		}
		if ( $starts !== 1 || $ends > 1 ) {
			return null;
		}
		$pattern = "~(^| )(?:ne |n')([\p{L}\p{N}'-]+(?: [\p{L}\p{N}'-]+){0,3}?) (?:pas|jamais|plus)(?= |$)~u";
		$plain = preg_replace( $pattern, '$1$2', $text, 1, $count );
		// If another marker survives, or the end of the negation cannot be
		// located, its scope is uncertain.
		if ( $count !== 1 || $plain === null ||
			preg_match( '~(?:^| )(?:pas|jamais)(?= |$)~u', $plain )
		) {
			return null;
		}
		return [ 'negative' => true, 'forms' => [ $plain ] ];
	}

	private static function englishForms( string $text ): ?array {
		$text = str_replace( [ "can't", "cannot", "won't", "shan't" ],
			[ 'can not', 'can not', 'will not', 'shall not' ], $text );
		$text = preg_replace(
			"~\b(is|are|was|were|has|have|had|do|does|did|could|would|should|must|need|might|may|ought|dare)n't\b~u",
			'$1 not', $text
		) ?? $text;
		if ( preg_match( '~(?:^| )(?:no|neither|nor|without|but)(?= |$)~u', $text ) ||
			preg_match( '~(?:^| )not (?:only|just|merely|necessarily|always|less|more|so)(?= |$)~u', $text )
		) {
			return null;
		}
		$count = preg_match_all( '~(?:^| )(?:not|never)(?= |$)~u', $text );
		if ( $count === 0 ) {
			return [ 'negative' => false, 'forms' => [ $text ] ];
		}
		if ( $count !== 1 ) {
			return null;
		}
		$plain = preg_replace( '~(^| )(?:not|never)(?= |$)~u', '$1', $text, 1 );
		if ( $plain === null ) {
			return null;
		}
		$forms = [ trim( preg_replace( '/ +/u', ' ', $plain ) ?? $plain ) ];
		// English do-support: only the verb immediately after the auxiliary
		// changes inflection. Do not stem unrelated words in either title.
		if ( preg_match( '~^(.*?)(?:\b)(do|does|did) not ([a-z]+)(.*)$~D', $text, $match ) ) {
			$verb = $match[3];
			if ( $match[2] === 'does' ) {
				$verb = self::thirdPerson( $verb );
			} elseif ( $match[2] === 'did' ) {
				// Irregular past tense is deliberately not guessed.
				return [ 'negative' => true, 'forms' => $forms ];
			}
			$forms[] = $match[1] . $verb . $match[4];
		}
		return [ 'negative' => true, 'forms' => $forms ];
	}

	private static function thirdPerson( string $verb ): string {
		return match ( $verb ) {
			'have' => 'has',
			'be' => 'is',
			default => preg_match( '/[^aeiou]y$/D', $verb ) ? substr( $verb, 0, -1 ) . 'ies'
				: $verb . ( preg_match( '/(?:s|sh|ch|x|z|o)$/D', $verb ) ? 'es' : 's' ),
		};
	}

	/**
	 * Narrow title-only heuristic for explicit dependence/independence and
	 * emergent properties. Do not equate mere dependence with production:
	 * "X depends on Y" is compatible with "Y does not produce X".
	 */
	private static function dependencyConflicts( string $query, string $title, string $language ): bool {
		$opposed = [
			'independent' => [ 'dependent', 'origin', 'emergence' ],
			'no-origin' => [ 'emergence' ],
		];
		foreach ( self::dependencyClaims( $query, $language ) as [ $left, $source, $effect ] ) {
			foreach ( self::dependencyClaims( $title, $language ) as [ $right, $otherSource, $otherEffect ] ) {
				if ( $source === $otherSource && $effect === $otherEffect &&
					( in_array( $right, $opposed[$left] ?? [], true ) ||
						in_array( $left, $opposed[$right] ?? [], true ) )
				) {
					return true;
				}
			}
		}
		return false;
	}

	/** @return array<array{string,string,string}> Predicate, source, effect. */
	private static function dependencyClaims( string $text, string $language ): array {
		$text = self::normalize( $text );
		// This extension intentionally abstains on modals, restrictions,
		// temporal/partial independence, conjunctions and reported opinions.
		$qualifiers = $language === 'fr'
			? "~(?:^| )(?:et|ou|si|selon|d'après|peu|peut|peuvent|pourrait|pourraient|devrait|doit|seul(?:e?s?)|seulement|uniquement|nécessairement|toujours|partiellement|relativement|presque|parfois|ensuite|après|avant|désormais|devenu(?:e?s?)|probablement|apparemment)(?= |$)~u"
			: '~(?:^| )(?:and|or|if|according|few|may|might|can|could|would|should|must|only|merely|necessarily|always|partly|partially|relatively|almost|sometimes|after|before|then|later|now|once|probably|apparently)(?= |$)~u';
		if ( preg_match( $qualifiers, $text ) || preg_match( '~["«»]~u', $text ) ) {
			return [];
		}
		// Accept only a narrow, affirmative evidential assertion. A denial
		// of proof, a quotation or an opinion is not the embedded assertion.
		$wrapper = $language === 'fr'
			? '~^(.+?) (?:prouve(?:nt)?|démontre(?:nt)?) que (.+)$~uD'
			: '~^(.+?) (?:proves?|demonstrates?) that (.+)$~uD';
		$subordinate = $language === 'fr' ? '~(?:^| )que(?= |$)~u' : '~(?:^| )that(?= |$)~u';
		if ( preg_match( $wrapper, $text, $match ) ) {
			$subject = self::forms( $match[1], $language );
			if ( $subject === null || $subject['negative'] || preg_match( $subordinate, $match[1] ) ) {
				return [];
			}
			$text = $match[2];
		}
		if ( preg_match( $subordinate, $text ) || preg_match( '~["«»]~u', $text ) ) {
			return [];
		}
		$forms = self::forms( $text, $language );
		if ( $forms === null ) {
			return [];
		}
		$claims = [];
		foreach ( $forms['forms'] as $plain ) {
			$frame = self::dependencyFrame( $plain, $language );
			if ( $frame !== null ) {
				// Do not turn "not independent" or "not emergent" into a
				// positive origin claim; these are not equivalent assertions.
				if ( $forms['negative'] ) {
					if ( $frame[0] !== 'dependent' ) {
						continue;
					}
					$frame[0] = 'independent';
				}
				$claims[] = $frame;
				continue;
			}
			// Use the existing causal frame for explicit source/effect
			// predicates, but not a mere assertion of explanatory power.
			if ( preg_match( '~(?:expliqu|explain)~u', $plain ) ) {
				continue;
			}
			$causal = self::causalFrame( $plain, $language );
			if ( $causal !== null ) {
				$claims[] = [ $forms['negative'] ? 'no-origin' : 'origin', ...$causal ];
			}
		}
		return $claims;
	}

	/** @return array{string,string,string}|null */
	private static function dependencyFrame( string $text, string $language ): ?array {
		$patterns = $language === 'fr' ? [
			'independent' => "~^(.+?) (?:est|sont) indépendant(?:e?s?) (de |du |d')(.+)$~uD",
			'dependent' => "~^(.+?) (?:dépend(?:ent)?|(?:est|sont) dépendant(?:e?s?)) (de |du |d')(.+)$~uD",
			'emergence' => "~^(.+?) (?:émerge(?:nt)?|(?:est|sont) (?:une propriété émergente|des propriétés émergentes)) (de |du |d')(.+)$~uD",
		] : [
			'independent' => '~^(.+?) (?:is|are) independent (of |from )(.+)$~uD',
			'dependent' => '~^(.+?) (?:depends?|(?:is|are) dependent) (on |upon )(.+)$~uD',
			'emergence' => '~^(.+?) (?:emerges?|is an emergent property|are emergent properties) (of |from )(.+)$~uD',
		];
		foreach ( $patterns as $kind => $pattern ) {
			if ( preg_match( $pattern, $text, $match ) ) {
				$source = $match[3];
				if ( $language === 'fr' && $match[2] === 'du ' ) {
					$source = 'le ' . $source;
				}
				return [ $kind, $source, $match[1] ];
			}
		}
		return null;
	}

	/** @return array{string,string}|null The causal source, then the effect. */
	private static function causalFrame( string $text, string $language ): ?array {
		// Do not collapse qualifiers, conjunctions or different causal roles.
		if ( preg_match( '~(?:^| )(?:et|ou|si|and|or|if|seulement|uniquement|nécessairement|toujours|only|merely|necessarily|always)(?= |$)~u', $text ) ) {
			return null;
		}
		$active = $language === 'fr'
			? '~^(.+?) (?:crée|créent|produit|produisent|génère|génèrent|cause|causent|engendre|engendrent|explique|expliquent) (.+)$~uD'
			: '~^(.+?) (?:creates?|produces?|generates?|causes?|explains?) (.+)$~uD';
		$passive = $language === 'fr'
			? "~^(.+?) (?:(?:(?:est|sont|peut être|peuvent être) (?:créé|produit|généré|causé|engendré|expliqué)e?s?)|(?:s'explique(?:nt)?)|(?:(?:peut|peuvent) s'expliquer)) par (.+)$~uD"
			: '~^(.+?) (?:is|are|can be) (?:created|produced|generated|caused|explained) by (.+)$~uD';
		if ( preg_match( $passive, $text, $match ) ) {
			return [ $match[2], $match[1] ];
		}
		// Two additional explicit causal predicates, not general synonyms.
		// Recover the article lost in French de/à contractions. Keep des
		// ambiguous (definite plural or partitive) rather than guessing.
		if ( $language === 'fr' && preg_match(
			"~^(.+?) (?:résulte(?:nt)? (de |du |d')|(?:est|sont) (?:dû|due|dus|dues) (à |au |aux ))(.+)$~uD",
			$text, $match
		) ) {
			$source = match ( $match[2] !== '' ? $match[2] : $match[3] ) {
				'du ', 'au ' => 'le ' . $match[4],
				'aux ' => 'les ' . $match[4],
				default => $match[4],
			};
			return [ $source, $match[1] ];
		}
		if ( $language === 'en' &&
			preg_match( '~^(.+?) (?:results? from|(?:is|are) due to) (.+)$~uD', $text, $match )
		) {
			return [ $match[2], $match[1] ];
		}
		if ( preg_match( $active, $text, $match ) ) {
			return [ $match[1], $match[2] ];
		}
		return null;
	}
}
