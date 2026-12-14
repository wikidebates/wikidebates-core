<?php

namespace MediaWiki\Extension\Wikidebates\Reading;

use MediaWiki\Config\Config;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReadReview;
use MediaWiki\Context\IContextSource;
use MediaWiki\Extension\MinervaFileCache\MobileProfile;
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
	public const STANDARD_VECTOR_CONFIG = 'WikidebatesNativeGraphStandardVectorProfile';
	public const TRANSITION_CONFIG = 'WikidebatesNativeGraphStandardProfileTransition';
	private const STANDARD_VECTOR_DOMAIN = 'wikidebates-standard-vector-v1';
	private const DOMAIN = 'wikidebates-reviewed-html-profile-v1';
	private const DURABLE_DOMAIN = 'wikidebates-reviewed-html-profile-v2';
	private const MAX_PAIRS = 256;
	private const MAX_PILOT_PAGES = 256;

	/** The Farm extension owns the standard mobile key and context. */
	public static function standardMobileEnabled($config): bool {
		return class_exists(MobileProfile::class) && MobileProfile::enabled($config);
	}

	/** Explicit opt-in; never an automatic production equivalence approval. */
	public static function standardVectorEnabled($config): bool {
		return $config->get(self::STANDARD_VECTOR_CONFIG) === true;
	}

	public static function standardRequired($config, string $skin): bool {
		return $skin === 'minerva' ? self::standardMobileEnabled($config) :
			(in_array($skin, ['vector', 'vector-2022'], true) && self::standardVectorEnabled($config));
	}

	/**
	 * Preserve the exact canonical URL, origin, effective wiki/page language,
	 * and actual default Vector skin. Only the two browser preference fields
	 * are replaced. This is a key, not a publication or replay proof.
	 */
	private static function standardVectorCandidate(Config $config, Title $title, string $skin,
		string $exact, bool $prewarm = false): ?array {
		$lang = $config->get('LanguageCode');
		if (!in_array($skin, ['vector', 'vector-2022'], true) ||
			$skin !== $config->get('DefaultSkin') || !in_array($lang, ['fr', 'en'], true) ||
			!$title->canExist() || $title->isExternal() ||
			$title->getPageLanguage()->getCode() !== $lang ||
			MediaWikiServices::getInstance()->getLanguageConverterFactory()
				->getLanguageConverter($title->getPageLanguage())->hasVariants()) {
			return null;
		}
		$parts = json_decode($exact, true, 16, JSON_THROW_ON_ERROR);
		if (!is_array($parts) || !array_is_list($parts) || count($parts) !== 10 ||
			!is_string($parts[7]) || !preg_match('/\A[\x20-\x7e]{1,512}\z/D', $parts[7]) ||
			(!is_string($parts[8]) && $parts[8] !== false) ||
			($prewarm && ($parts[7] !== VectorCacheEligibility::REVIEWED_DESKTOP_UA || $parts[8] !== $lang))) {
			return null;
		}
		$canonical = GraphHtmlCache::prewarmVariant($title->getFullURL(), (string)$config->get('Server'),
			$lang, $skin, $parts[7]);
		if ($canonical === null) { return null; }
		$expected = json_decode($canonical, true, 16, JSON_THROW_ON_ERROR);
		$expected[8] = $parts[8];
		if ($expected !== $parts) { return null; }
		$parts[7] = [self::STANDARD_VECTOR_DOMAIN];
		$parts[8] = ['effective-language', $lang];
		return ['variant' => json_encode($parts, JSON_THROW_ON_ERROR), 'cohort' => 'desktop'];
	}

	/**
	 * Explicit, separately reviewed equivalence of original canonical exact
	 * publications and the standard profile. Never discover arbitrary old
	 * variants or approve a source by inspecting its current page content.
	 * The ordinary V3 seal/identity/live-source checks remain mandatory.
	 */
	public static function transitionApproval(Config $config, Title $title, string $skin,
		string $contract, ?string $profile, array $identity): ?array {
		try {
			if ($profile === null || !self::standardRequired($config, $skin) ||
				$config->get(GraphFileRetention::CONFIG) !== true) { return null; }
			$review = $config->get(self::TRANSITION_CONFIG);
			$base = $config->get(FileReplayPolicy::CONFIG);
			$page = $title->getPrefixedDBkey();
			$epoch = FileReplayPolicy::epoch(FileReplayPolicy::forSubject($base, $page, $identity));
			if ($epoch === null || !is_array($review) ||
				($review['security_epoch'] ?? null) !== $epoch || !is_array($review['sources'] ?? null) ||
				$review['sources'] === [] ||
				array_diff_key($review['sources'], ['vector' => true, 'vector-2022' => true, 'minerva' => true])) {
				return null;
			}
			// A legacy transition inherits the bounded pilot only. Removing
			// that pilot scope must not silently broaden historical aliases.
			$explicitScope = array_key_exists('scope', $review);
			$scope = $review['scope'] ?? null;
			if (count($review) !== ($explicitScope ? 3 : 2) ||
				($explicitScope && (!is_array($scope) || !self::validScope($scope))) ||
				(!$explicitScope && FileReplayPolicy::epoch($base) !== null)) {
				return null;
			}
			foreach ($review['sources'] as $sources) {
				if (!is_array($sources) || !array_is_list($sources) || !$sources || count($sources) > 128) {
					return null;
				}
				foreach ($sources as $source) {
					if (!is_string($source) || !preg_match('/\A[a-f0-9]{64}\z/D', $source)) { return null; }
				}
				if (count(array_unique($sources)) !== count($sources)) { return null; }
			}
			if (!isset($review['sources'][$skin])) { return null; }
			$ua = $skin === 'minerva' ? Prewarm::userAgent('android') : VectorCacheEligibility::REVIEWED_DESKTOP_UA;
			$exact = GraphHtmlCache::prewarmVariant($title->getFullURL(), (string)$config->get('Server'),
				$config->get('LanguageCode'), $skin, $ua);
			if ($exact === null || $exact === $profile ||
				self::forPrewarm($config, $title, $skin, $contract, $exact, $identity) !== $profile) {
				return null;
			}
			$approval = ['variant' => $exact, 'skin' => $skin, 'security_epoch' => $epoch,
				'sources' => $review['sources'][$skin]];
			return $explicitScope ? $approval + ['scope' => $scope, 'page' => $page] : $approval;
		} catch (\Throwable $error) {
			return null;
		}
	}

	/** Structural selection only. Authenticate the original variant, never the new key. */
	public static function transitionMatches(array $approval, ?array $entry): bool {
		if (($entry['variant'] ?? null) !== $approval['variant'] ||
			($entry['retention']['version'] ?? null) !== 3 ||
			($entry['retention']['security_epoch'] ?? null) !== $approval['security_epoch'] ||
			!is_array($entry['identity'] ?? null) || ($entry['identity']['skin'] ?? null) !== $approval['skin']) {
			return false;
		}
		if (array_key_exists('scope', $approval)) {
			// Compare the original identity, not current page_touched. A
			// reviewed indirect touch must not require rewriting the original.
			$digest = is_string($approval['page'] ?? null) ?
				FileReplayPolicy::scopeDigest($approval['page'], $entry['identity']) : null;
			if ($digest === null || !is_array($approval['scope']) ||
				!in_array($digest, $approval['scope'], true)) { return false; }
		}
		$source = FileReplayPolicy::legacySource($entry['identity'], 'html');
		return $source !== null && in_array($source, $approval['sources'], true);
	}

	public static function mobileDevices($config, array $devices): array {
		return self::standardMobileEnabled($config) ? ['android'] : $devices;
	}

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

	/**
	 * Pilot scope binds the exact title and page identity, not merely an ID.
	 * A move, edit or touch requires new evidence before profile reuse.
	 * Ordinary graph and public-visibility proof admission remains mandatory.
	 */
	public static function pageDigest(Title $title, int $id, int $revision, string $touched): ?string {
		if ($title->getNamespace() !== NS_MAIN || $id < 1 || $revision < 1 ||
			!preg_match('/\A[0-9]{14}\z/D', $touched)) {
			return null;
		}
		return hash('sha256', json_encode([self::DOMAIN . '-page', $title->getDBkey(),
			$id, $revision, $touched], JSON_THROW_ON_ERROR));
	}

	/**
	 * Version 2 scope explicitly approves the exact subject revision across
	 * indirect touches. It does not certify fresh parser or graph output.
	 */
	public static function durablePageDigest(Title $title, int $id, int $revision): ?string {
		if ($title->getNamespace() !== NS_MAIN || $id < 1 || $revision < 1) { return null; }
		return hash('sha256', json_encode([self::DURABLE_DOMAIN . '-page', $title->getDBkey(),
			$id, $revision], JSON_THROW_ON_ERROR));
	}

	private static function validScope(mixed $scope): bool {
		if ($scope === 'main') { return true; }
		if (!is_array($scope) || !array_is_list($scope) || !$scope || count($scope) > self::MAX_PILOT_PAGES) {
			return false;
		}
		foreach ($scope as $digest) {
			if (!is_string($digest) || !preg_match('/\A[a-f0-9]{64}\z/D', $digest)) { return false; }
		}
		return count(array_unique($scope)) === count($scope);
	}

	/** Validate the entire independently approved, finite request envelope. */
	private static function review(Config $config, string $contract): ?array {
		$review = $config->get(self::CONFIG);
		$keys = ['version', 'language', 'graph_contract', 'environment_sha256', 'review_sha256', 'cohorts', 'scope'];
		if (!is_array($review) || !in_array($review['version'] ?? null, [1, 2], true)) { return null; }
		if ($review['version'] === 2) {
			$keys = [...$keys, 'profile_epoch', 'file_security_epoch'];
			$epoch = FileReplayPolicy::epoch($config->get(FileReplayPolicy::CONFIG));
			if ($epoch === null || ($review['file_security_epoch'] ?? null) !== $epoch ||
				$config->get(GraphFileRetention::CONFIG) !== true ||
				!is_string($review['profile_epoch'] ?? null) ||
				!preg_match('/\A[a-f0-9]{64}\z/D', $review['profile_epoch'])) {
				return null;
			}
		}
		if (count($review) !== count($keys) ||
			array_diff_key(array_fill_keys($keys, true), $review) ||
			!in_array($review['language'], ['fr', 'en'], true) ||
			$review['language'] !== $config->get('LanguageCode') ||
			$review['graph_contract'] !== $contract || !self::validScope($review['scope'])) {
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
		string $contract, string $exact, array $identity): ?array {
		$review = self::review($config, $contract);
		if ($review === null || $title->getNamespace() !== NS_MAIN) { return null; }
		if ($review['scope'] !== 'main') {
			$digest = $review['version'] === 2
				? self::durablePageDigest($title, (int)$identity['pageid'], (int)$identity['revision'])
				: self::pageDigest($title, (int)$identity['pageid'], (int)$identity['revision'], (string)$identity['touched']);
			if (!in_array($digest, $review['scope'], true)) { return null; }
		}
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
		// Both versions require the current independent renderer review.
		// V1 keeps its exact approval key. V2 explicitly preserves the
		// equivalence domain across approved software/evidence changes.
		// Changing the security/profile epoch or exact cohort members
		// changes the key, even if the current graph contract is unchanged.
		$domain = $review['version'] === 2 ? self::DURABLE_DOMAIN : self::DOMAIN;
		$keyReview = $review['version'] === 2
			? [$domain, $language, $review['file_security_epoch'], $review['profile_epoch'],
				$cohort, $review['cohorts'][$cohort]]
			: $review;
		$parts[7] = [$domain, hash('sha256', json_encode($keyReview, JSON_THROW_ON_ERROR)), $cohort];
		$parts[8] = ['effective-language', $language];
		return ['variant' => json_encode($parts, JSON_THROW_ON_ERROR), 'cohort' => $cohort];
	}

	/** Only after ordinary web eligibility and reader-contract checks. */
	public static function forRequest(IContextSource $context, Title $title, string $skin,
		string $contract, string $exact, array $identity): ?string {
		try {
			$config = $context->getConfig();
			if ($skin === 'minerva' && self::standardMobileEnabled($config)) {
				return MobileProfile::forRequest($context, $exact);
			}
			$standard = self::standardRequired($config, $skin);
			$candidate = $standard ? self::standardVectorCandidate($config, $title, $skin, $exact) :
				self::candidate($config, $title, $skin, $contract, $exact, $identity);
			if ($candidate === null || $context->getLanguage()->getCode() !== $config->get('LanguageCode')) {
				return null;
			}
			$request = $context->getRequest();
			foreach ($_SERVER as $name => $unused) {
				if ((!$standard && str_starts_with($name, 'HTTP_SEC_CH_')) || str_starts_with($name, 'AMF_DEVICE_')) {
					return null;
				}
			}
			$headers = ['X-Subdomain', 'X-Device', 'X-Device-Type', 'X-WAP-Profile', 'Profile'];
			if (!$standard) {
				$headers = [...$headers, 'Sec-CH-UA', 'Sec-CH-UA-Mobile', 'Sec-CH-UA-Platform', 'Sec-CH-UA-Model'];
			} elseif (!in_array($request->getHeader('Sec-CH-UA-Mobile'), [false, '?0'], true)) {
				return null;
			}
			foreach ($headers as $header) {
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
	 * A derived Reading fragment must not outlive the specific shared HTML
	 * approval that authorized its source. No source-file lookup, request
	 * spoofing or new render: reconstruct the canonical typed key only.
	 */
	public static function admitsReadingSource(Title $title, array $identity, mixed $profile): bool {
		try {
			if (!is_array($profile) || count($profile) !== 2 ||
				!is_string($profile['skin'] ?? null) ||
				!is_string($profile['variant_sha256'] ?? null) ||
				!preg_match('/\A[a-f0-9]{64}\z/D', $profile['variant_sha256'])) {
				return false;
			}
			$config = MediaWikiServices::getInstance()->getMainConfig();
			$skin = $profile['skin'];
			$language = $config->get('LanguageCode');
			$contract = GraphReadReview::configuredContract($language);
			if (!$config->get('UseFileCache') || $contract === null ||
				($identity['graphContract'] ?? null) !== $contract ||
				($skin === 'minerva' && !$config->get('MinervaFileCacheEnabled')) ||
				($skin !== 'minerva' && $skin !== $config->get('DefaultSkin'))) {
				return false;
			}
			$ua = $skin === 'minerva' ? Prewarm::userAgent('android') : VectorCacheEligibility::REVIEWED_DESKTOP_UA;
			$exact = GraphHtmlCache::prewarmVariant($title->getFullURL(), (string)$config->get('Server'),
				$language, $skin, $ua);
			$variant = $exact === null ? null : self::forPrewarm($config, $title, $skin, $contract, $exact, $identity);
			return $variant !== null && hash_equals($profile['variant_sha256'], hash('sha256', $variant));
		} catch (\Throwable $error) {
			return false;
		}
	}

	/**
	 * Background lookup only, for the explicit canonical stable anonymous
	 * cohort. Do not construct a fake web request. Only an actually published
	 * file can satisfy the caller's independent identity/proof checks.
	 */
	public static function forPrewarm(Config $config, Title $title, string $skin,
		string $contract, string $exact, array $identity): ?string {
		try {
			if ($skin === 'minerva' && self::standardMobileEnabled($config)) {
				$language = $title->getPageLanguage();
				if ($language->getCode() !== $config->get('LanguageCode') ||
					MediaWikiServices::getInstance()->getLanguageConverterFactory()
						->getLanguageConverter($language)->hasVariants()) {
					return null;
				}
				return MobileProfile::forPrewarm($config, $exact);
			}
			$candidate = self::standardRequired($config, $skin) ?
				self::standardVectorCandidate($config, $title, $skin, $exact, true) :
				self::candidate($config, $title, $skin, $contract, $exact, $identity);
			return $candidate['variant'] ?? null;
		} catch (\Throwable $error) {
			return null;
		}
	}
}
