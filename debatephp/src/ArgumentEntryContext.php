<?php

namespace MediaWiki\Extension\DebatePHP;

/** Optional native destination for the add-argument navigation buttons. */
interface ArgumentEntryContext {
	public function argumentEntryUrl( string $form, array $query ): ?string;
}
