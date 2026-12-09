<?php

namespace MediaWiki\Extension\Wikidebates\Reading;

use MediaWiki\Config\Config;
use MediaWiki\Context\IContextSource;
use MediaWiki\Extension\MinervaFileCache\Prewarm;
use MediaWiki\MediaWikiServices;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Title\Title;
use MobileFrontend\Devices\DeviceDetectorService;

/**
 * Optional, independently reviewed equivalence classes for anonymous HTML.
 * Approval is administrative evidence, not an automatic equivalence proof.
 * Never infer equivalence from a browser name, regex or language prefix.
 * Unsupported inputs retain the original exact variant.
 */
final class GraphHtmlProfile {
	public const CONFIG = 'WikidebatesNativeGraphHtmlProfileReview';
	private const DOMAIN = 'wikidebates-reviewed-html-profile-v1';
	private const MAX_PAIRS = 256;

	/**
	 * Bounded renderer settings and registered component inventory.
	 * Used in both web and CLI. This is not a deployed-code attestation;
	 * the full extension/configuration/transport review is still required.
	 */
	public static function environmentDigest(Config $config): ?string {
		try {
			$components = [];
			foreach (ExtensionRegistry::getInstance()->getAllThings() as $name => $info) {
				if (!is_string($name) || !is_array($info)) { return null; }
				$version = $info['version'] ?? null;
				$type = $info['type'] ?? null;
				if (($version !== null && !is_string($version)) || ($type !== null && !is_string($type))) {
					return null;
				}
				$components[$name] = [$version, $type];
			}
			ksort($components, SORT_STRING);
			foreach (['MobileFrontend', 'MinervaFileCache', 'Wikidebates'] as $required) {
				if (!isset($components[$required])) { return null; }
			}
			$settings = [];
			foreach (['LanguageCode', 'DefaultSkin', 'DefaultUserOptions', 'PageLanguageUseDB',
				'MFAutodetectMobileView', 'MFMobileHeader', 'MFShowMobileViewToTablets',
				'MFEnableBeta', 'MFAdvancedMobileContributions', 'CSPHeader', 'CSPReportOnlyHeader'] as $name) {
				$settings[$name] = $config->get($name);
			}
			return hash('sha256', json_encode([self::DOMAIN,
				defined('MW_VERSION') ? constant('MW_VERSION') : null, $components, $settings],
				JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
		} catch (\Throwable $error) {
			return null;
		}
	}

	/** Validate the entire independently approved, finite request envelope. */
	private static function review(Config $config, string $contract): ?array {
		$review = $config->get(self::CONFIG);
		$keys = ['version', 'language', 'graph_contract', 'environment_sha256', 'review_sha256', 'cohorts'];
		if (!is_array($review) || count($review) !== count($keys) ||
			array_diff_key(array_fill_keys($keys, true), $review) || $review['version'] !== 1 ||
			!in_array($review['language'], ['fr', 'en'], true) ||
			$review['language'] !== $config->get('LanguageCode') ||
			$review['graph_contract'] !== $contract) {
			return null;
		}
		foreach (['graph_contract', 'environment_sha256', 'review_sha256'] as $key) {
			if (!is_string($review[$key]) || !preg_match('/\A[a-f0-9]{64}\z/D', $review[$key])) {
				return null;
			}
		}
		$cohorts = $review['cohorts'];
		if (!is_array($cohorts) || !$cohorts ||
			array_diff_key($cohorts, ['desktop' => true, 'handset' => true])) {
			return null;
		}
		$seen = [];
		$language = $review['language'];
		foreach ($cohorts as $cohort => $pairs) {
			if (!is_array($pairs) || !array_is_list($pairs) || !$pairs || count($pairs) > self::MAX_PAIRS) {
				return null;
			}
			foreach ($pairs as $pair) {
				if (!is_array($pair) || !array_is_list($pair) || count($pair) !== 2 ||
					!is_string($pair[0]) || !is_string($pair[1]) ||
					!preg_match('/\A[\x20-\x7e]{1,512}\z/D', $pair[0]) ||
					!preg_match('/\A[\x20-\x7e]{1,256}\z/D', $pair[1])) {
					return null;
				}
				$key = json_encode($pair, JSON_THROW_ON_ERROR);
				if (isset($seen[$key])) { return null; }
				$seen[$key] = $cohort;
			}
			// A reviewed cohort must include its exact maintenance requests.
			// Either cohort can be activated independently.
			$canonical = $cohort === 'desktop' ? [VectorCacheEligibility::REVIEWED_DESKTOP_UA] :
				[Prewarm::userAgent('android'), Prewarm::userAgent('iphone')];
			foreach ($canonical as $agent) {
				if (!in_array([$agent, $language], $pairs, true)) { return null; }
			}
		}
		$digest = self::environmentDigest($config);
		return $digest !== null && hash_equals($review['environment_sha256'], $digest) ? $review : null;
	}

	/**
	 * Preserve the exact URL, origin, host, skin, wiki and protocol.
	 * Only canonical main-namespace FR/EN pages without language conversion.
	 */
	private static function candidate(Config $config, Title $title, string $skin,
		string $contract, string $exact): ?array {
		$review = self::review($config, $contract);
		if ($review === null || $title->getNamespace() !== NS_MAIN) { return null; }
		$language = $review['language'];
		if ($title->getPageLanguage()->getCode() !== $language ||
			MediaWikiServices::getInstance()->getLanguageConverterFactory()
				->getLanguageConverter($title->getPageLanguage())->hasVariants()) {
			return null;
		}
		$cohort = $skin === 'minerva' ? 'handset' :
			($skin === $config->get('DefaultSkin') && in_array($skin, ['vector', 'vector-2022'], true)
				? 'desktop' : null);
		if ($cohort === null || !isset($review['cohorts'][$cohort])) { return null; }
		$parts = json_decode($exact, true, 16, JSON_THROW_ON_ERROR);
		if (!is_array($parts) || !array_is_list($parts) || count($parts) !== 10 ||
			!is_string($parts[7]) || !is_string($parts[8]) ||
			!in_array([$parts[7], $parts[8]], $review['cohorts'][$cohort], true)) {
			return null;
		}
		$canonical = GraphHtmlCache::prewarmVariant($title->getFullURL(), (string)$config->get('Server'),
			$language, $skin, $parts[7]);
		if ($canonical === null) { return null; }
		$canonicalParts = json_decode($canonical, true, 16, JSON_THROW_ON_ERROR);
		$canonicalParts[8] = $parts[8];
		if ($canonicalParts !== $parts) { return null; }
		// Typed fields keep this domain disjoint from all old exact strings.
		// A revised approval gets its own files even under the same graph seal.
		$parts[7] = [self::DOMAIN, hash('sha256', json_encode($review, JSON_THROW_ON_ERROR)), $cohort];
		$parts[8] = ['effective-language', $language];
		return ['variant' => json_encode($parts, JSON_THROW_ON_ERROR), 'cohort' => $cohort];
	}

	/** Only after ordinary web eligibility and reader-contract checks. */
	public static function forRequest(IContextSource $context, Title $title, string $skin,
		string $contract, string $exact): ?string {
		try {
			$config = $context->getConfig();
			$candidate = self::candidate($config, $title, $skin, $contract, $exact);
			if ($candidate === null || $context->getLanguage()->getCode() !== $config->get('LanguageCode')) {
				return null;
			}
			$request = $context->getRequest();
			foreach ($_SERVER as $name => $unused) {
				if (str_starts_with($name, 'HTTP_SEC_CH_') || str_starts_with($name, 'AMF_DEVICE_')) {
					return null;
				}
			}
			foreach (['Sec-CH-UA', 'Sec-CH-UA-Mobile', 'Sec-CH-UA-Platform', 'Sec-CH-UA-Model',
				'X-Subdomain', 'X-Device', 'X-Device-Type', 'X-WAP-Profile', 'Profile'] as $header) {
				if ($request->getHeader($header) !== false) { return null; }
			}
			$custom = $config->get('MFMobileHeader');
			if ($custom && (!is_string($custom) || $request->getHeader($custom) !== false)) {
				return null;
			}
			$services = MediaWikiServices::getInstance();
			$device = DeviceDetectorService::factory($config)->detectDeviceProperties($request, $_SERVER);
			$mobile = $services->getService('MobileFrontend.Context');
			$handset = $candidate['cohort'] === 'handset';
			if (!$device || $device->isTabletDevice() ||
				(bool)$device->isMobileDevice() !== $handset ||
				(bool)$mobile->isMobileDevice() !== $handset ||
				(bool)$mobile->shouldDisplayMobileView() !== $handset ||
				$mobile->isBetaGroupMember() ||
				$services->getService('MobileFrontend.AMC.UserMode')->isEnabled()) {
				return null;
			}
			return $candidate['variant'];
		} catch (\Throwable $error) {
			return null;
		}
	}

	/**
	 * Background lookup only, for the explicit canonical stable anonymous
	 * cohort. Do not construct a fake web request. Only an actually published
	 * file can satisfy the caller's independent identity/proof checks.
	 */
	public static function forPrewarm(Config $config, Title $title, string $skin,
		string $contract, string $exact): ?string {
		try {
			$candidate = self::candidate($config, $title, $skin, $contract, $exact);
			return $candidate['variant'] ?? null;
		} catch (\Throwable $error) {
			return null;
		}
	}
}
