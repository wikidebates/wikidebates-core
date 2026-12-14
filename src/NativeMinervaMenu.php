<?php

namespace MediaWiki\Extension\Wikidebates;

use MediaWiki\Extension\DebatePHP\MessageCatalog;
use MediaWiki\MediaWikiServices;
use MediaWiki\Registration\ExtensionRegistry;
use Skin;

/**
 * Assemble Wikidebates' existing Minerva menu from final skin template data.
 * No changes to the shared sidebar cache, parser output or stored content.
 */
final class NativeMinervaMenu {

	private const ITEMS = [
		'pt-about' => [ 'about', 'about-url' ],
		'pt-contact' => [ 'contact', 'contact-url' ],
		'pt-debates' => [ 'all-debates', 'all-debates-page' ],
		'pt-contributions' => [ 'contributions-portal', 'contributions-url' ],
		'pt-bistro' => [ 'bistro', 'bistro-url' ],
	];

	public static function forSkin( array $menu, Skin $skin ): array {
		$menu = GenericAuthNavigation::forMinervaMenu( $menu, $skin );
		$services = MediaWikiServices::getInstance();
		// Match MobileFrontend's OutputPageBodyAttributes hook, not just
		// the presence of the expanded-menu option (which can vary separately).
		$interactionEnabled = true;
		if ( ExtensionRegistry::getInstance()->isLoaded( 'MobileFrontend' ) ) {
			$interactionEnabled = !$services->getService( 'MobileFrontend.Context' )->shouldDisplayMobileView()
				|| $services->getService( 'MobileFrontend.AMC.UserMode' )->isEnabled();
		}
		$nameKeys = [ 'wk-menu-random-category' ];
		$labelKeys = [ 'wk-menu-random-debate' ];
		foreach ( self::ITEMS as [ $label, $name ] ) {
			$nameKeys[] = 'wk-menu-' . $name;
			$labelKeys[] = 'wk-menu-' . $label;
		}
		$names = MessageCatalog::siteNames( $services->getContentLanguage()->getCode(), $nameKeys );
		$language = $skin->getLanguage()->getCode();
		if ( preg_match( '/^(fr|en)-/i', $language, $match ) ) {
			$language = strtolower( $match[1] );
		}
		$labels = [];
		foreach ( $labelKeys as $key ) {
			$message = $skin->msg( $key )->inLanguage( $language );
			if ( !$message->exists() ) {
				return $menu;
			}
			$labels[$key] = $message->text();
		}
		return self::build( $menu, $names, $labels, $interactionEnabled );
	}

	private static function entry( string $id, string $label, string $href ): array {
		return [
			'name' => $id,
			'wk-id' => $id,
			'components' => [ [
				'tag-name' => 'a',
				'label' => $label,
				'array-attributes' => [
					[ 'key' => 'href', 'value' => $href ],
					[ 'key' => 'data-mw', 'value' => 'interface' ],
				],
				'classes' => 'menu__item--' . $id,
			] ],
		];
	}

	private static function hasClass( array $entry, string $class ): bool {
		foreach ( $entry['components'] ?? [] as $component ) {
			if ( in_array( $class, preg_split( '/\s+/', $component['classes'] ?? '' ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Pure transformation of final menu data. Unsupported/missing shape keeps
	 * the old menu and does not advertise readiness to the legacy client.
	 */
	public static function build( array $menu, array $names, array $labels, bool $interactionEnabled ): array {
		if ( !empty( $menu['wk-native-menu'] ) ) {
			return $menu;
		}
		if ( !isset( $menu['groups'], $menu['sitelinks'] ) || !is_array( $menu['groups'] ) ) {
			return $menu;
		}
		$items = [];
		foreach ( self::ITEMS as $id => [ $label, $name ] ) {
			$value = $names['wk-menu-' . $name] ?? null;
			$text = $labels['wk-menu-' . $label] ?? null;
			if ( !is_string( $value ) || $value === '' || !is_string( $text ) ) {
				return $menu;
			}
			$href = $id === 'pt-debates' ? '/wiki/' . rawurlencode( $value ) : $value;
			// The catalog supports administrator overrides. Let the legacy
			// implementation handle an unexpected destination rather than
			// introduce a new native executable or protocol-relative link.
			if ( !preg_match( '~^/(?![/\\\\])|^https?://~i', $href ) || preg_match( '/[\x00-\x20\x7f]/', $href ) ) {
				return $menu;
			}
			$items[$id] = self::entry( $id, $text, $href );
		}
		$randomCategory = $names['wk-menu-random-category'] ?? null;
		$randomLabel = $labels['wk-menu-random-debate'] ?? null;
		if ( !is_string( $randomCategory ) || $randomCategory === '' || !is_string( $randomLabel ) ) {
			return $menu;
		}

		$groups = $menu['groups'];
		$indices = [];
		foreach ( $groups as $i => $group ) {
			if ( !isset( $group['id'], $group['entries'] ) || !is_array( $group['entries'] )
				|| isset( $indices[$group['id']] ) ) {
				return $menu;
			}
			$indices[$group['id']] = $i;
			foreach ( $group['entries'] as $entry ) {
				// Do not introduce duplicate IDs when a customized skin
				// already provides these entries.
				if ( isset( $items[$entry['wk-id'] ?? ''] ) ) {
					return $menu;
				}
				foreach ( $entry['components'] ?? [] as $component ) {
					foreach ( $component['array-attributes'] ?? [] as $attr ) {
						if ( $attr['key'] === 'id' && isset( $items[$attr['value']] ) ) {
							return $menu;
						}
					}
				}
			}
		}
		if ( !isset( $indices['p-navigation'] ) || isset( $indices['pt-wikidebates'] ) ) {
			return $menu;
		}
		$navigation = &$groups[$indices['p-navigation']]['entries'];
		foreach ( $navigation as &$entry ) {
			foreach ( $entry['components'] as &$component ) {
				if ( !in_array( 'menu__item--random', preg_split( '/\s+/', $component['classes'] ?? '' ), true ) ) {
					continue;
				}
				$component['label'] = $randomLabel;
				foreach ( $component['array-attributes'] as &$attr ) {
					if ( $attr['key'] === 'href' ) {
						$attr['value'] = '/wiki/Special:RandomInCategory/' . rawurlencode( $randomCategory );
					}
				}
				unset( $attr );
				break 2;
			}
			unset( $component );
		}
		unset( $component, $entry );
		$navigation[] = $items['pt-debates'];
		unset( $navigation );

		if ( $interactionEnabled && isset( $indices['p-interaction'] ) ) {
			$interaction = [];
			$inserted = false;
			foreach ( $groups[$indices['p-interaction']]['entries'] as $entry ) {
				if ( self::hasClass( $entry, 'menu__item--specialPages' )
					|| self::hasClass( $entry, 'menu__item--speechBubbles' ) ) {
					continue;
				}
				$interaction[] = $entry;
				if ( !$inserted && self::hasClass( $entry, 'menu__item--recentchanges' ) ) {
					$interaction[] = $items['pt-contributions'];
					$interaction[] = $items['pt-bistro'];
					$inserted = true;
				}
			}
			$groups[$indices['p-interaction']]['entries'] = $interaction;
		}

		// Legacy anchor priority is semantic, not the last group in order:
		// in particular the donation group must remain after About/Contact.
		foreach ( [ 'pt-preferences', 'p-personal', 'p-interaction', 'p-navigation' ] as $id ) {
			if ( isset( $indices[$id] ) ) {
				array_splice( $groups, $indices[$id] + 1, 0, [ [
					'id' => 'pt-wikidebates',
					'entries' => [ $items['pt-about'], $items['pt-contact'] ],
				] ] );
				break;
			}
		}
		$menu['groups'] = $groups;
		$menu['wk-native-menu'] = true;
		// Mustache omits the original footer entirely, not an empty <ul>.
		return $menu;
	}
}
