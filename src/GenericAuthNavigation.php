<?php

namespace MediaWiki\Extension\Wikidebates;

use MediaWiki\Output\OutputPage;
use MediaWiki\Skin\SkinComponentUtils;
use MediaWiki\SpecialPage\SpecialPage;
use Skin;
use SkinTemplate;

/**
 * Publish stable anonymous navigation links on ordinary article views.
 * Restore the native return URL on activation, never on a prefetch or render.
 */
final class GenericAuthNavigation {

	private const CLASS_PREFIX = 'wd-auth-return-';

	public static function allowsQuery( array $values ): bool {
		foreach ( $values as $key => $value ) {
			if ( !is_string( $value ) ) {
				return false;
			}
			if ( $key === 'title' ) {
				continue;
			}
			if ( $key === 'useskin' && in_array( $value, [ 'vector', 'vector-2022', 'minerva' ], true ) ) {
				continue;
			}
			if ( $key === 'useformat' && in_array( $value, [ 'desktop', 'mobile' ], true ) ) {
				continue;
			}
			return false;
		}
		return true;
	}

	private static function isLocal( string $url ): bool {
		return str_starts_with( $url, '/' ) && !str_starts_with( $url, '//' )
			&& !preg_match( '/[\x00-\x20\x7f\\\\#]/', $url );
	}

	/** Keep the return query separate from the published href. */
	public static function target( string $generic, string $original ): ?array {
		if ( !self::isLocal( $generic ) || !self::isLocal( $original ) || $generic === $original ) {
			return null;
		}
		parse_str( explode( '?', $generic, 2 )[1] ?? '', $genericParams );
		if ( array_key_exists( 'returnto', $genericParams ) || array_key_exists( 'returntoquery', $genericParams ) ) {
			return null;
		}
		$parts = explode( '?', $original, 2 );
		if ( count( $parts ) !== 2 ) {
			return null;
		}
		parse_str( $parts[1], $params );
		if ( !is_string( $params['returnto'] ?? null ) || $params['returnto'] === '' ) {
			return null;
		}
		return [ 'href' => $generic, 'path' => $parts[0], 'query' => $parts[1], 'original' => $original ];
	}

	/** Preserve the simple FormEdit GET continuation without copying unrelated query data. */
	public static function formReturnParams( string $title, array $values ): ?array {
		if ( $title === '' ) {
			return null;
		}
		$query = [];
		foreach ( $values as $key => $value ) {
			if ( !is_string( $value ) ) {
				return null;
			}
			if ( $key === 'title' ) {
				continue;
			}
			if ( $key === 'action' && ( $value === '' || $value === 'view' ) ) {
				continue;
			}
			if ( !in_array( $key, [ 'form', 'target', 'useskin', 'useformat' ], true ) ) {
				return null;
			}
			if ( in_array( $key, [ 'useskin', 'useformat' ], true )
				&& !self::allowsQuery( [ $key => $value ] )
			) {
				return null;
			}
			$query[$key] = $value;
		}
		$params = [ 'returnto' => $title ];
		if ( $query !== [] ) {
			$params['returntoquery'] = http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
		}
		return $params;
	}

	/** Optional Page Forms warning hook; the original message remains responsible for its text. */
	public static function onPageFormsAnonEditWarning( OutputPage $out, array &$links, string &$class ): void {
		$config = $out->getContext()->getConfig();
		$title = $out->getTitle();
		if ( !$config->get( 'WikidebatesGenericFormAuthNavigation' )
			|| !$out->getUser()->isAnon() || $out->getRequest()->getMethod() !== 'GET'
			|| !$title || !$title->isSpecial( 'FormEdit' )
		) {
			return;
		}
		$params = self::formReturnParams( $title->getPrefixedText(), $out->getRequest()->getValues() );
		if ( $params === null ) {
			return;
		}
		$targets = [];
		$genericLinks = [];
		foreach ( [ 'login' => null, 'signup' => 'signup' ] as $id => $subpage ) {
			$destination = SpecialPage::getTitleFor( 'Userlogin', $subpage );
			$target = self::target( $destination->getLocalURL(), $destination->getLocalURL( $params ) );
			if ( $target === null ) {
				return;
			}
			// The message uses external-link syntax, so retain a full URL in
			// the rendered href. The restored continuation is still local.
			$target['href'] = $destination->getFullURL();
			$genericLinks[] = $target['href'];
			$targets[$id] = $target;
		}
		$links = $genericLinks;
		$class .= ' ' . self::CLASS_PREFIX . 'login ' . self::CLASS_PREFIX . 'signup';
		self::registerTargets( $out, $targets );
	}

	private static function targets( Skin $skin ): array {
		if ( !$skin->getConfig()->get( 'WikidebatesGenericAuthNavigation' )
			|| !in_array( $skin->getSkinName(), [ 'vector', 'vector-2022', 'minerva' ], true )
			|| !$skin->getUser()->isAnon() || !$skin->getOutput()->isArticle()
			|| $skin->getRequest()->getMethod() !== 'GET'
			|| $skin->getContext()->getActionName() !== 'view'
			|| !$skin->getAuthority()->isAllowed( 'read' )
			|| !self::allowsQuery( $skin->getRequest()->getValues() )
		) {
			return [];
		}
		$title = $skin->getTitle();
		if ( !$title || $title->isSpecialPage() ) {
			return [];
		}
		$params = SkinComponentUtils::getReturnToParam( $title, $skin->getRequest(), $skin->getAuthority() );
		$targets = [];
		foreach ( [ 'login' => 'Userlogin', 'signup' => 'CreateAccount' ] as $id => $name ) {
			$targets[$id] = self::target( SkinComponentUtils::makeSpecialUrl( $name ),
				SkinComponentUtils::makeSpecialUrl( $name, $params ) );
		}
		if ( $skin->getSkinName() === 'minerva' ) {
			$login = SpecialPage::getTitleFor( 'Userlogin' );
			$minervaParams = [ 'returnto' => $title->getPrefixedText() ];
			if ( isset( $params['returntoquery'] ) ) {
				$minervaParams['returntoquery'] = $params['returntoquery'];
			}
			$targets['minerva-login'] = self::target( $login->getLocalURL(), $login->getLocalURL( $minervaParams ) );
			// Match Minerva ToolbarBuilder's anonymous watchstar fallback exactly.
			$targets['watch'] = self::target( $login->getLocalURL(),
				$login->getLocalURL( [ 'returnto' => $title ] ) );
			$options = SpecialPage::getTitleFor( 'MobileOptions' );
			$targets['mobile'] = self::target( $options->getLocalURL(),
				$options->getLocalURL( [ 'returnto' => $title->getPrefixedText() ] ) );
		}
		return array_filter( $targets );
	}

	public static function onSkinTemplateNavigation( SkinTemplate $skin, array &$navigation ): void {
		$navigation = self::rewriteNavigation( $navigation, self::targets( $skin ) );
	}

	public static function onBeforePageDisplay( OutputPage $out, Skin $skin ): void {
		$targets = self::targets( $skin );
		self::registerTargets( $out, $targets );
	}

	private static function registerTargets( OutputPage $out, array $targets ): void {
		if ( $targets === [] ) {
			return;
		}
		foreach ( $targets as &$target ) {
			unset( $target['original'] );
		}
		unset( $target );
		$out->addJsConfigVars( 'wgWikidebatesAuthNavigationTargets', $targets );
		$out->addModules( 'ext.wikidebates.authNavigation' );
	}

	public static function rewriteNavigation( array $navigation, array $targets ): array {
		foreach ( [ 'login' => 'login', 'createaccount' => 'signup' ] as $key => $id ) {
			if ( !isset( $targets[$id], $navigation['user-menu'][$key] ) ) {
				continue;
			}
			$item = &$navigation['user-menu'][$key];
			$classes = $item['class'] ?? '';
			if ( ( $item['href'] ?? null ) === $targets[$id]['original'] && !isset( $item['html'] )
				&& ( is_string( $classes ) || is_array( $classes ) ) ) {
				$item['href'] = $targets[$id]['href'];
				if ( is_array( $classes ) ) {
					$classes[] = self::CLASS_PREFIX . $id;
					$item['class'] = $classes;
				} else {
					$item['class'] = trim( $classes . ' ' . self::CLASS_PREFIX . $id );
				}
			}
			unset( $item );
		}
		return $navigation;
	}

	public static function forMinervaMenu( array $menu, Skin $skin ): array {
		return self::rewriteMinervaMenu( $menu, self::targets( $skin ) );
	}

	/** The toolbar is generated separately from the main and user menus. */
	public static function forMinervaPageActions( array $menu, Skin $skin ): array {
		if ( $skin->getSkinName() !== 'minerva' ) {
			return $menu;
		}
		return self::rewriteMinervaPageActions( $menu, self::targets( $skin ) );
	}

	public static function rewriteMinervaPageActions( array $menu, array $targets ): array {
		$target = $targets['watch'] ?? null;
		if ( $target === null || !is_array( $menu['toolbar'] ?? null ) ) {
			return $menu;
		}
		foreach ( $menu['toolbar'] as &$item ) {
			if ( ( $item['name'] ?? '' ) !== 'page-actions-watch' || !is_array( $item['components'] ?? null ) ) {
				continue;
			}
			foreach ( $item['components'] as &$component ) {
				if ( ( $component['tag-name'] ?? '' ) !== 'a' || !is_string( $component['classes'] ?? null )
					|| !is_array( $component['array-attributes'] ?? null ) ) {
					continue;
				}
				$attrs = array_column( $component['array-attributes'], 'value', 'key' );
				// The native fallback is not a real watch/unwatch action. In
				// particular, never attach the core watchstar interface handler.
				if ( count( $attrs ) !== count( $component['array-attributes'] )
					|| ( $attrs['id'] ?? null ) !== 'ca-watch'
					|| ( $attrs['data-event-name'] ?? null ) !== 'menu.watch'
					|| array_key_exists( 'data-mw', $attrs )
					|| ( $attrs['href'] ?? null ) !== $target['original'] ) {
					continue;
				}
				foreach ( $component['array-attributes'] as &$attr ) {
					if ( $attr['key'] === 'href' ) {
						$attr['value'] = $target['href'];
						$component['classes'] .= ' ' . self::CLASS_PREFIX . 'watch';
						break;
					}
				}
				unset( $attr );
			}
			unset( $component );
		}
		unset( $item );
		return $menu;
	}

	public static function rewriteMinervaMenu( array $menu, array $targets ): array {
		if ( $targets === [] || !is_array( $menu['groups'] ?? null ) ) {
			return $menu;
		}
		foreach ( $menu['groups'] as &$group ) {
			if ( !in_array( $group['id'] ?? '', [ 'p-personal', 'pt-preferences' ], true )
				|| !is_array( $group['entries'] ?? null ) ) {
				continue;
			}
			foreach ( $group['entries'] as &$entry ) {
				$ids = match ( $entry['name'] ?? '' ) {
					'login', 'auth' => [ 'login', 'minerva-login' ],
					'createaccount' => [ 'signup' ],
					'settings' => [ 'mobile' ],
					default => [],
				};
				if ( $ids === [] || !is_array( $entry['components'] ?? null ) ) {
					continue;
				}
				foreach ( $entry['components'] as &$component ) {
					if ( ( $component['tag-name'] ?? '' ) !== 'a'
						|| !is_string( $component['classes'] ?? null )
						|| !is_array( $component['array-attributes'] ?? null ) ) {
						continue;
					}
					foreach ( $component['array-attributes'] as &$attr ) {
						if ( ( $attr['key'] ?? '' ) !== 'href' ) {
							continue;
						}
						foreach ( $ids as $id ) {
							if ( isset( $targets[$id] ) && ( $attr['value'] ?? null ) === $targets[$id]['original'] ) {
								$attr['value'] = $targets[$id]['href'];
								$component['classes'] .= ' ' . self::CLASS_PREFIX . $id;
								break;
							}
						}
					}
					unset( $attr );
				}
				unset( $component );
			}
			unset( $entry );
		}
		unset( $group );
		return $menu;
	}
}
