<?php

namespace MediaWiki\Extension\Wikidebates;

use MediaWiki\Html\Html;
use MediaWiki\Parser\Parser;
use MediaWiki\Parser\PPFrame;
use MediaWiki\Registration\ExtensionRegistry;

/**
 * Lightweight, source-compatible replacement of SMW #info for FR/EN.
 * Returns normal wikitext with a fixed, safe wrapper; MediaWiki still parses
 * and sanitizes the message, including links, formatting and templates.
 * No database access, independent parser, cache expiry change or SMW module.
 */
final class NativeFormHelp {
	public static function register( Parser $parser ): void {
		$parser->setFunctionHook( 'wkinfo', [ self::class, 'render' ], Parser::SFH_OBJECT_ARGS );
		// During the migration #wkinfo is available next to SMW's own #info.
		// After SMW is disabled, existing #info/#infos calls keep working.
		if ( !ExtensionRegistry::getInstance()->isLoaded( 'SemanticMediaWiki' ) ) {
			$parser->setFunctionHook( 'info', [ self::class, 'render' ], Parser::SFH_OBJECT_ARGS );
		}
	}

	public static function render( Parser $parser, PPFrame $frame, array $args ): string {
		$parameters = [];
		$position = 0;
		foreach ( $args as $arg ) {
			// Only recognized option names are treated as named arguments.
			// An '=' in help text or a link URL is otherwise ordinary text.
			$value = trim( (string)$frame->expand( $arg ) );
			if ( preg_match( '/^(message|icon|max-width|theme)\s*=(.*)$/siD', $value, $match ) ) {
				$parameters[strtolower( $match[1] )] = trim( $match[2] );
			} elseif ( $position < 2 ) {
				$parameters[[ 'message', 'icon' ][$position++]] = $value;
			}
		}
		$message = $parameters['message'] ?? '';
		if ( $message === '' ) {
			return '';
		}
		$icon = strtolower( $parameters['icon'] ?? 'info' );
		if ( !in_array( $icon, [ 'info', 'note', 'warning', 'error' ], true ) ) {
			$icon = 'info';
		}
		$theme = strtolower( $parameters['theme'] ?? '' );
		$class = 'wk-help-tooltip wk-help-icon wk-info-help wk-info-' . $icon;
		if ( in_array( $theme, [ 'square-border', 'square-border-light' ], true ) ) {
			$class .= ' wk-info-' . $theme;
		}
		$panel = [ 'class' => 'wk-help-content' ];
		// SMW's old max-width parameter was a number of pixels or a CSS
		// length. Admit only finite positive lengths, never arbitrary CSS.
		$width = trim( $parameters['max-width'] ?? '' );
		if ( preg_match( '/^([0-9]{1,4}(?:\.[0-9]{1,2})?)(px|em|rem|%)?$/iD', $width, $parts ) &&
			(float)$parts[1] > 0 ) {
			$unit = strtolower( $parts[2] ?? 'px' );
			$panel['style'] = 'max-width: min(' . $parts[1] . $unit . ', calc(100vw - 16px));';
		}

		// Not isHTML/noparse: keep the original message in the normal
		// parser pipeline. The existing final-output enhancer supplies the
		// real button and native popover, including unique target IDs.
		return Html::openElement( 'span', [ 'class' => $class ] ) .
			Html::openElement( 'span', $panel ) . $message . '</span></span>';
	}
}
