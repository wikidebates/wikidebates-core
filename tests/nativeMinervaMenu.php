<?php

require_once __DIR__ . '/bootstrap.php';

use MediaWiki\Extension\DebatePHP\MessageCatalog;
use MediaWiki\Extension\Wikidebates\NativeMinervaMenu;

$entry = static function ( string $name, string $href = '/original' ): array {
	return [
		'name' => $name,
		'components' => [ [
			'label' => $name,
			'classes' => 'other menu__item--' . $name,
			'array-attributes' => [
				[ 'key' => 'href', 'value' => $href ],
				[ 'key' => 'data-event-name', 'value' => 'menu.' . $name ],
			],
			'data-icon' => [ 'icon' => $name ],
		] ],
	];
};
$group = static fn ( string $id, array $entries ): array => [ 'id' => $id, 'entries' => $entries ];
$menu = [
	'groups' => [
		$group( 'p-navigation', [ $entry( 'home' ), $entry( 'random' ), $entry( 'nearby' ) ] ),
		$group( 'p-interaction', [ $entry( 'recentchanges' ), $entry( 'specialPages' ), $entry( 'speechBubbles' ), $entry( 'other' ) ] ),
		$group( 'p-personal', [ $entry( 'login' ) ] ),
		$group( 'pt-preferences', [ $entry( 'settings' ) ] ),
		$group( 'p-donation', [ $entry( 'donate' ) ] ),
	],
	'sitelinks' => [ $entry( 'about' ) ],
];
foreach ( [ 'fr', 'en' ] as $site ) {
	foreach ( [ 'fr', 'en' ] as $ui ) {
		$names = MessageCatalog::siteNames( $site );
		$labels = MessageCatalog::json( 'i18n/' . $ui . '.json' );
		foreach ( [ false, true ] as $amc ) {
			$result = NativeMinervaMenu::build( $menu, $names, $labels, $amc );
			check( $result['wk-native-menu'], 'Native marker present' );
			same( [ 'p-navigation', 'p-interaction', 'p-personal', 'pt-preferences', 'pt-wikidebates', 'p-donation' ],
				array_column( $result['groups'], 'id' ), 'Group priority' );
			$nav = $result['groups'][0]['entries'];
			same( [ 'home', 'random', 'nearby', 'pt-debates' ], array_column( $nav, 'name' ), 'Navigation order' );
			same( $menu['groups'][0]['entries'][0], $nav[0], 'Home unchanged' );
			same( $menu['groups'][0]['entries'][2], $nav[2], 'Nearby unchanged' );
			same( $labels['wk-menu-random-debate'], $nav[1]['components'][0]['label'], 'Interface language' );
			same( '/wiki/Special:RandomInCategory/' . rawurlencode( $names['wk-menu-random-category'] ),
				$nav[1]['components'][0]['array-attributes'][0]['value'], 'Content-language category' );
			same( $menu['groups'][0]['entries'][1]['components'][0]['data-icon'],
				$nav[1]['components'][0]['data-icon'], 'Random icon preserved' );
			same( '/wiki/' . rawurlencode( $names['wk-menu-all-debates-page'] ),
				$nav[3]['components'][0]['array-attributes'][0]['value'], 'Debate list destination' );
			same( $amc ? [ 'recentchanges', 'pt-contributions', 'pt-bistro', 'other' ]
				: [ 'recentchanges', 'specialPages', 'speechBubbles', 'other' ],
				array_column( $result['groups'][1]['entries'], 'name' ), 'AMC interaction order' );
			$about = $result['groups'][4]['entries'];
			same( [ 'pt-about', 'pt-contact' ], array_column( $about, 'wk-id' ), 'Preserved HTML IDs' );
			same( $labels['wk-menu-about'], $about[0]['components'][0]['label'], 'About translated' );
			same( $names['wk-menu-contact-url'], $about[1]['components'][0]['array-attributes'][0]['value'], 'Contact target' );
			same( $result, NativeMinervaMenu::build( $result, $names, $labels, $amc ), 'Idempotence' );
		}
	}
}
$names = MessageCatalog::siteNames( 'fr' );
$labels = MessageCatalog::json( 'i18n/fr.json' );
$compact = [ 'groups' => [ $menu['groups'][0], $menu['groups'][4] ], 'sitelinks' => [] ];
same( [ 'p-navigation', 'pt-wikidebates', 'p-donation' ],
	array_column( NativeMinervaMenu::build( $compact, $names, $labels, false )['groups'], 'id' ),
	'Anonymous compact menu group order' );
$invalid = [ 'groups' => [], 'sitelinks' => [] ];
same( $invalid, NativeMinervaMenu::build( $invalid, $names, $labels, true ), 'Unknown shape remains legacy' );
$names['wk-menu-about-url'] = '//other.example/';
same( $menu, NativeMinervaMenu::build( $menu, $names, $labels, true ), 'Unsupported destination stays legacy' );
echo "OK: native Minerva menu FR/EN, mixed language, AMC, order, metadata and fallback\n";
