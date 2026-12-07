<?php

namespace MediaWiki\Extension\DebatePHP;

/**
 * Optional renderer boundary. Null means use the existing SMW reader.
 * A non-null result, including empty lists, requires a complete current
 * permission-safe observation, together with the caller's cache contract.
 *
 * The MediaWikiContext implementation requires a separately reviewed,
 * explicitly configured production pilot. A staged GraphTraversal result
 * or matching experimental fence is NOT sufficient.
 */
interface NativeParentNavigationContext {
	public function readParentNavigation( string $title, string $language ): ?ParentNavigation;
}
