<?php

require_once __DIR__ . '/bootstrap.php';

use MediaWiki\Extension\Wikidebates\GenericAuthNavigation as Nav;

( static function (): void {
	foreach ( [ [], [ 'title' => 'Topic' ], [ 'useskin' => 'minerva', 'useformat' => 'mobile' ] ] as $query ) {
		check( Nav::allowsQuery( $query ), 'Ordinary view query accepted' );
	}
	foreach ( [ [ 'action' => 'edit' ], [ 'returnto' => 'Topic' ], [ 'returntoquery' => 'x=1' ],
		[ 'oldid' => '123' ], [ 'title' => [ 'Topic' ] ], [ 'useskin' => 'unknown' ], [ 'diff' => '5' ] ] as $query ) {
		check( !Nav::allowsQuery( $query ), 'Noncanonical view query preserved' );
	}
	$login = '/wiki/Sp%C3%A9cial:Connexion';
	$signup = '/wiki/Sp%C3%A9cial:Cr%C3%A9er_un_compte';
	$mobile = '/wiki/Special:MobileOptions';
	$original = '/w/index.php?title=Sp%C3%A9cial:Connexion&returnto=Portail%3AD%C3%A9bats&returntoquery=useskin%3Dminerva';
	$targets = [
		'login' => Nav::target( $login, $original ),
		'signup' => Nav::target( $signup, $signup . '?returnto=Topic' ),
		'mobile' => Nav::target( $mobile, $mobile . '?returnto=Topic' ),
		'minerva-login' => Nav::target( $login, $login . '?returnto=Topic' ),
	];
	check( $targets['login'] !== null, 'Localized native route accepted' );
	same( '/w/index.php', $targets['login']['path'], 'Native script path retained' );
	same( $original, $targets['login']['path'] . '?' . $targets['login']['query'], 'Exact original URL can be restored' );
	foreach ( [ [ '//example.org/x', $original ], [ $login, '/\\example.org/x?returnto=Topic' ],
		[ $login, $login ], [ $login, $login . '?x=1' ], [ $login . '?returnto=Old', $original ],
		[ $login, $login . '?returnto%5B%5D=Topic' ], [ $login, $login . '?returnto=Topic#fragment' ] ] as [ $generic, $full ] ) {
		same( null, Nav::target( $generic, $full ), 'Unexpected target not rewritten' );
	}
	$nav = [ 'user-menu' => [
		'login' => [ 'href' => $original, 'class' => 'existing', 'text' => 'Login' ],
		'createaccount' => [ 'href' => $targets['signup']['original'], 'class' => [ 'existing' ] ],
		'login-private' => [ 'href' => $original ],
		'logout' => [ 'href' => '/wiki/Special:UserLogout' ],
	], 'actions' => [ 'login' => [ 'href' => $original ] ] ];
	$r = Nav::rewriteNavigation( $nav, $targets );
	same( [ 'href' => $login, 'class' => 'existing wd-auth-return-login', 'text' => 'Login' ], $r['user-menu']['login'], 'Login href and marker' );
	same( [ 'existing', 'wd-auth-return-signup' ], $r['user-menu']['createaccount']['class'], 'Existing class list retained' );
	same( $signup, $r['user-menu']['createaccount']['href'], 'Signup href' );
	same( $nav['user-menu']['login-private'], $r['user-menu']['login-private'], 'Private login unchanged' );
	same( $nav['user-menu']['logout'], $r['user-menu']['logout'], 'Logout unchanged' );
	same( $nav['actions'], $r['actions'], 'Explicit authentication action unchanged' );
	same( $r, Nav::rewriteNavigation( $r, $targets ), 'Idempotence' );
	same( $nav, Nav::rewriteNavigation( $nav, [] ), 'Disabled feature unchanged' );
	$custom = $nav;
	$custom['user-menu']['login']['href'] .= '&custom=1';
	$custom['user-menu']['createaccount']['html'] = '<span>custom</span>';
	same( $custom, Nav::rewriteNavigation( $custom, $targets ), 'Unknown link and custom HTML preserved' );
	$component = static fn ( string $href ): array => [
		'tag-name' => 'a', 'classes' => 'existing', 'label' => 'Label',
		'array-attributes' => [ [ 'key' => 'href', 'value' => $href ], [ 'key' => 'data-mw', 'value' => 'interface' ] ],
	];
	$menu = [ 'groups' => [
		[ 'id' => 'p-personal', 'entries' => [ [ 'name' => 'auth', 'components' => [ $component( $targets['minerva-login']['original'] ), $component( '/profile' ) ] ] ] ],
		[ 'id' => 'pt-preferences', 'entries' => [ [ 'name' => 'settings', 'components' => [ $component( $targets['mobile']['original'] ) ] ] ] ],
		[ 'id' => 'p-navigation', 'entries' => [ [ 'name' => 'login', 'components' => [ $component( $original ) ] ] ] ],
	], 'sitelinks' => [] ];
	$m = Nav::rewriteMinervaMenu( $menu, $targets );
	$auth = $m['groups'][0]['entries'][0]['components'];
	same( $login, $auth[0]['array-attributes'][0]['value'], 'Independent Minerva auth href' );
	same( 'existing wd-auth-return-minerva-login', $auth[0]['classes'], 'Independent Minerva marker' );
	same( $menu['groups'][0]['entries'][0]['components'][1], $auth[1], 'Profile link unchanged' );
	same( $mobile, $m['groups'][1]['entries'][0]['components'][0]['array-attributes'][0]['value'], 'Mobile options href' );
	same( $menu['groups'][2], $m['groups'][2], 'Unrelated menu group unchanged' );
	same( $m, Nav::rewriteMinervaMenu( $m, $targets ), 'Minerva idempotence' );
	same( $menu, Nav::rewriteMinervaMenu( $menu, [] ), 'Disabled Minerva unchanged' );
	// Exact independent Minerva toolbar URL observed on FR.
	$watchOriginal = '/w/index.php?title=Sp%C3%A9cial:Connexion&returnto=Portail%3AD%C3%A9bats';
	$watchTargets = [ 'watch' => Nav::target( $login, $watchOriginal ) ];
	$watch = [
		'tag-name' => 'a', 'label' => 'Watch', 'classes' => 'menu__item--page-actions-watch',
		'data-icon' => [ 'icon' => 'star' ],
		'array-attributes' => [
			[ 'key' => 'id', 'value' => 'ca-watch' ],
			[ 'key' => 'href', 'value' => $watchOriginal ],
			[ 'key' => 'data-event-name', 'value' => 'menu.watch' ],
		],
	];
	$toolbar = [ 'toolbar' => [
		[ 'name' => 'page-actions-watch', 'components' => [ $watch ] ],
		[ 'name' => 'page-actions-edit', 'components' => [ $watch ] ],
	], 'overflowMenu' => [ 'items' => [ $watch ] ] ];
	$updated = Nav::rewriteMinervaPageActions( $toolbar, $watchTargets );
	$expected = $toolbar;
	$expected['toolbar'][0]['components'][0]['array-attributes'][1]['value'] = $login;
	$expected['toolbar'][0]['components'][0]['classes'] .= ' wd-auth-return-watch';
	same( $expected, $updated, 'Only the native anonymous watch fallback changes' );
	same( $updated, Nav::rewriteMinervaPageActions( $updated, $watchTargets ), 'Watch idempotence' );
	same( $toolbar, Nav::rewriteMinervaPageActions( $toolbar, [] ), 'Disabled watch fallback unchanged' );
	foreach ( [ '/w/index.php?title=Topic&action=watch', '/w/index.php?title=Topic&action=unwatch',
		$watchOriginal . '&returntoquery=other', 'https://other.invalid/?returnto=Topic' ] as $href ) {
		$custom = $toolbar;
		$custom['toolbar'][0]['components'][0]['array-attributes'][1]['value'] = $href;
		same( $custom, Nav::rewriteMinervaPageActions( $custom, $watchTargets ), 'Nonfallback URL unchanged' );
	}
	foreach ( [ [ 'key' => 'data-mw', 'value' => 'interface' ], [ 'key' => 'href', 'value' => $watchOriginal ],
		[ 'key' => 'id', 'value' => 'other' ] ] as $attribute ) {
		$custom = $toolbar;
		$custom['toolbar'][0]['components'][0]['array-attributes'][] = $attribute;
		same( $custom, Nav::rewriteMinervaPageActions( $custom, $watchTargets ), 'Unknown interface or ambiguous attribute unchanged' );
	}
	$custom = $toolbar;
	$custom['toolbar'][0]['components'][0]['array-attributes'][2]['value'] = 'menu.unwatch';
	same( $custom, Nav::rewriteMinervaPageActions( $custom, $watchTargets ), 'Unwatch tracking unchanged' );
	// Form warnings must preserve the simple form/target continuation,
	// without copying unrelated or potentially sensitive query parameters.
	$formTitle = 'Special:FormEdit/Example/Topic';
	same( [ 'returnto' => $formTitle ], Nav::formReturnParams( $formTitle, [] ), 'Short form route retained' );
	same( [ 'returnto' => 'Special:FormEdit', 'returntoquery' => 'form=Example&target=Topic%20A' ],
		Nav::formReturnParams( 'Special:FormEdit', [ 'title' => 'Special:FormEdit', 'form' => 'Example', 'target' => 'Topic A' ] ),
		'Explicit form and target query retained' );
	same( [ 'returnto' => $formTitle, 'returntoquery' => 'useskin=minerva' ],
		Nav::formReturnParams( $formTitle, [ 'action' => 'view', 'useskin' => 'minerva' ] ), 'Known presentation parameter retained' );
	foreach ( [ [ 'wpEditToken' => 'secret' ], [ 'target' => [ 'Topic' ] ], [ 'action' => 'submit' ],
		[ 'alt_form' => [ 'Example' ] ], [ 'useskin' => 'unknown' ] ] as $query ) {
		same( null, Nav::formReturnParams( $formTitle, $query ), 'Unexpected form query keeps native warning' );
	}
	same( null, Nav::formReturnParams( '', [] ), 'Missing title keeps native warning' );
	echo "Generic auth navigation: OK\n";
} )();
