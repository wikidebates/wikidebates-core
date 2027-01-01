<?php

namespace MediaWiki\Extension\Wikidebates\Bibliography;

use MediaWiki\Extension\Wikidebates\TemplateSyntax;

/** Lazy literal syntax for one source, shared only by the two projections. */
final class ReferenceSource {
	private ?array $templates = null;
	private array $lists = [];
	private array $rootParameters = [];

	public function __construct( public readonly string $text ) {
	}

	public function templates(): array {
		return $this->templates ??= TemplateSyntax::templates( $this->text );
	}

	/** Root offsets are unique within this exact source. */
	public function rootParameters( array $root ): array {
		return $this->rootParameters[$root['start']] ??= ReferenceExtractor::parameters( $root );
	}

	public function literalTemplates( string $text ): ?array {
		if ( !array_key_exists( $text, $this->lists ) ) {
			$this->lists[$text] = TemplateSyntax::literalTemplates( $text );
		}
		return $this->lists[$text];
	}
}
