<?php

/**
 * Disposable experiment, not a production policy or review descriptor.
 * Loaded only by the guarded loopback test router.
 * Deliberately use a finite synthetic UA/language cohort. Never infer that
 * every real browser or extension is equivalent from this experiment.
 */
final class WDGraphHtmlVariantPrototype {
	private const AGENTS = [
		'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 Chrome/130.0.0.0 Safari/537.36' => 'desktop',
		'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:140.0) Gecko/20100101 Firefox/140.0' => 'desktop',
		'Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/130.0 Mobile Safari/537.36' => 'handset',
		'Mozilla/5.0 (iPhone; CPU iPhone OS 17_6 like Mac OS X) AppleWebKit/605.1.15 Version/17.6 Mobile/15E148 Safari/604.1' => 'handset',
	];

	public static function variant( object $context, object $title, string $skin, string $exact ): string {
		try {
			$state = getenv( 'WD_GRAPH_HTTP_STATE' );
			if ( PHP_SAPI !== 'cli-server' || getenv( 'WD_TEST_DISPOSABLE_MARIADB' ) !== '1' ||
				getenv( 'WD_TEST_VARIANT_PROFILE' ) !== '1' || !is_string( $state ) ||
				!preg_match( '~^/tmp/wikidebates-[a-f0-9]{16}/graph-http$~D', $state ) ||
				( $_SERVER['REMOTE_ADDR'] ?? '' ) !== '127.0.0.1' || !is_file( $state . '/variant-profile' ) ||
				$title->getNamespace() !== NS_MAIN ) {
				return $exact;
			}
			$request = $context->getRequest();
			$config = $context->getConfig();
			$language = $config->get( 'LanguageCode' );
			$accept = $request->getHeader( 'Accept-Language' );
			$cohort = self::AGENTS[$request->getHeader( 'User-Agent' )] ?? null;
			$regional = $language === 'fr' ? 'fr-FR,fr;q=0.9,en;q=0.5' : 'en-US,en;q=0.9,fr;q=0.5';
			if ( $cohort === null || !in_array( $language, [ 'fr', 'en' ], true ) ||
				!in_array( $accept, [ $language, $regional ], true ) ||
				$context->getLanguage()->getCode() !== $language || $title->getPageLanguage()->getCode() !== $language ) {
				return $exact;
			}
			// Client hints and custom device headers are outside the studied cohort.
			foreach ( [ 'Sec-CH-UA', 'Sec-CH-UA-Mobile', 'Sec-CH-UA-Platform', 'Sec-CH-UA-Model',
				'X-Subdomain', 'X-Device', 'X-Device-Type', 'X-WAP-Profile' ] as $header ) {
				if ( $request->getHeader( $header ) !== false ) {
					return $exact;
				}
			}
			$services = \MediaWiki\MediaWikiServices::getInstance();
			if ( $services->getLanguageConverterFactory()->getLanguageConverter( $title->getPageLanguage() )->hasVariants() ) {
				return $exact;
			}
			$device = \MobileFrontend\Devices\DeviceDetectorService::factory( $config )
				->detectDeviceProperties( $request, $_SERVER );
			$mobile = $services->getService( 'MobileFrontend.Context' );
			$amc = $services->getService( 'MobileFrontend.AMC.UserMode' )->isEnabled();
			$beta = $mobile->isBetaGroupMember();
			$handset = $cohort === 'handset';
			if ( !$device || $device->isTabletDevice() ||
				(bool)$device->isMobileDevice() !== $handset ||
				(bool)$mobile->isMobileDevice() !== $handset ||
				(bool)$mobile->shouldDisplayMobileView() !== $handset ||
				( $handset ? $skin !== 'minerva' : !in_array( $skin, [ 'vector', 'vector-2022' ], true ) ) ) {
				return $exact;
			}
			$parts = json_decode( $exact, true, 512, JSON_THROW_ON_ERROR );
			if ( !is_array( $parts ) || !array_is_list( $parts ) || count( $parts ) !== 10 ||
				$parts[7] !== $request->getHeader( 'User-Agent' ) || $parts[8] !== $accept ) {
				return $exact;
			}
			// New typed fields are disjoint from all existing raw strings.
			// Preserve every other dimension, including URL/host/protocol/skin.
			$parts[7] = [ 'disposable-profile-v1', $cohort, (bool)$amc, (bool)$beta ];
			$parts[8] = [ 'effective-language', $language ];
			return json_encode( $parts, JSON_THROW_ON_ERROR );
		} catch ( \Throwable $error ) {
			// The experiment must not alter ordinary behavior when a profile
			// cannot be determined. Tests require actual cross-profile HITs.
			return $exact;
		}
	}
}
