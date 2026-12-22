<?php

namespace MediaWiki\Extension\DebatePHP;

use MediaWiki\Parser\Parser;

/**
 * Display labels belong to the parent source. In particular a redirect
 * changes the destination of a link, never its displayed text.
 */
final class MediaWikiDisplayedTitles {
	public static function resolve( Parser $parser, array $columns ): array {
		// Native projection already applies the explicit-label / literal-page
		// fallback. No database lookup, graph read or cache dependency.
		return $columns;
	}
}
