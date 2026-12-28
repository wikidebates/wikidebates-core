<?php

namespace MediaWiki\Extension\Wikidebates;

/**
 * Decide only on actual, literal, editable relation parameters. No database or
 * form dependencies here. The caller must pass a verified target resolver.
 */
final class ArgumentDisplayedTitlePolicy {
	public const MARKER = '_wdAutomaticTitle';
	private const WS = " \t\r\n\v\f";

	private static function literal( string $value ): bool {
		return ArgumentTitleUpdate::safeLabel( $value ) && preg_match( '//u', $value ) === 1 &&
			!preg_match( '/[\p{C}\x{27EC}\x{27ED}]/u', $value );
	}

	/** Shared conservative policy for verified canonical literal labels. */
	public static function isRedundantLiteral( string $page, string $label, string $canonical ): bool {
		return $page === $label && $page === $canonical && self::literal( $page );
	}

	private static function automatic( array $submitted, string $page, string $label ): bool {
		$raw = $submitted[self::MARKER] ?? null;
		if ( !is_string( $raw ) || strlen( $raw ) > 4096 ) {
			return false;
		}
		$marker = json_decode( $raw, true, 4 );
		return is_array( $marker ) && ( $marker['page'] ?? null ) === $page &&
			( $marker['label'] ?? null ) === $label;
	}

	/**
	 * @param array $params Actual serialized values, with original indexes.
	 * Each element is ['name' => string, 'value' => mixed].
	 * @param array $editable Field name => list of enabled input types.
	 * @param callable $resolve Returns ['status' => direct|missing|redirect|unknown,
	 * 'canonical' => string] or null; no resolution of custom labels is needed.
	 * @return array{status:string,omit:int|string|null}
	 */
	public static function plan( string $template, array $params, array $editable,
		array $submitted, array $config, callable $resolve ): array {
		$keep = [ 'status' => 'keep', 'omit' => null ];
		if ( !isset( $config['types'][$template] ) ) {
			return $keep;
		}
		$p = $config['childPageParam'];
		$l = $config['childDisplayTitleParam'];
		if ( ( $editable[$p] ?? null ) !== [ 'tokens' ] ||
			!in_array( $editable[$l] ?? null, [ [ 'textarea' ], [ 'text' ] ], true ) ) {
			return $keep;
		}
		// The actual parameter list, after Page Forms' own conversion, is the
		// authority. Do not equate Select2 labels, tokens or normalized DB keys.
		$fields = [];
		foreach ( $params as $index => $param ) {
			$name = $param['name'];
			if ( !is_string( $name ) || isset( $fields[$name] ) ||
				!in_array( $name, [ $p, $l, $config['childWarningsParam'] ], true ) ) {
				return $keep;
			}
			$fields[$name] = [ 'index' => $index, 'value' => $param['value'] ];
		}
		$pageValue = $fields[$p]['value'] ?? null;
		$labelValue = $fields[$l]['value'] ?? null;
		if ( $labelValue === null || $labelValue === '' ) {
			// PF already omits blank label parameters. No page inference.
			return $keep;
		}
		if ( !is_string( $labelValue ) || ( $pageValue !== null && !is_string( $pageValue ) ) ) {
			return $keep;
		}
		$page = trim( $pageValue ?? '', self::WS );
		$label = trim( $labelValue, self::WS );
		if ( $page === '' && $label === '' ) {
			return $keep;
		}
		if ( $page === '' ) {
			// An ordinary editable form requires a page. Otherwise PF would
			// omit page=, silently turning an explicit empty target into a
			// legacy label-only target. Reject instead of inferring a target.
			return [ 'status' => 'missing-page', 'omit' => null ];
		}
		if ( !self::literal( $page ) ) {
			return $keep;
		}
		$remove = [ 'status' => 'omit', 'omit' => $fields[$l]['index'] ];
		if ( $label === '' ) {
			return $remove;
		}
		if ( !self::literal( $label ) ) {
			return $keep;
		}
		$automatic = self::automatic( $submitted, $page, $label );
		// An exact literal automatic label renders identically without a parameter,
		// including a redirect or missing page. No destination lookup is needed.
		if ( $automatic && $label === $page ) {
			return $remove;
		}
		if ( $label !== $page && !$automatic ) {
			return $keep;
		}
		$info = $resolve( $page );
		if ( !is_array( $info ) || !is_string( $info['canonical'] ?? null ) ) {
			return $keep;
		}
		$canonical = $info['canonical'];
		if ( in_array( $info['status'] ?? null, [ 'direct', 'missing' ], true ) &&
			self::isRedundantLiteral( $page, $label, $canonical ) ) {
			return $remove;
		}
		// Explicit legacy aliases remain explicit, even when the label equals
		// the canonical title today. A marker indicates an automatic field,
		// but never authorizes deleting a label unrelated to the verified title.
		if ( ( $info['status'] ?? null ) === 'redirect' && $automatic &&
			self::literal( $canonical ) && ( $label === $page || $label === $canonical ) ) {
			return $remove;
		}
		return $keep;
	}
}
