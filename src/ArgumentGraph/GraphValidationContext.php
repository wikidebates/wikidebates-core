<?php

namespace MediaWiki\Extension\Wikidebates\ArgumentGraph;

use MediaWiki\Extension\DebatePHP\ArgumentMapProjection;
use MediaWiki\Extension\Wikidebates\AutoParentLink;
use MediaWiki\MediaWikiServices;
use Wikimedia\Rdbms\IDatabase;

/**
 * Diagnostic observations of the execution environment, NOT a complete
 * deployment manifest or proof that arbitrary parser/permission hooks
 * are deterministic. No cached authority or runtime reader.
 */
final class GraphValidationContext {
	// Explicit non-secret configuration allowlist. Do not serialize
	// LocalSettings, credentials, service objects or arbitrary callbacks.
	private const SETTINGS = [
		'LanguageCode', 'DefaultLanguageVariant', 'DisableLangConversion', 'DisableTitleConversion',
		'CapitalLinks', 'CapitalLinkOverrides', 'ExtraNamespaces', 'NamespaceAliases',
		'NamespacesWithSubpages', 'NonincludableNamespaces', 'ContentNamespaces',
		'NamespaceContentModels', 'ContentHandlers', 'PageLanguageUseDB', 'UseDatabaseMessages',
		'MetaNamespace', 'MetaNamespaceTalk', 'LocalInterwikis', 'InterwikiMagic',
		'ExtraInterlanguageLinkPrefixes', 'EnableScaryTranscluding', 'Localtimezone', 'LocalTZoffset',
		'MaxArticleSize', 'MaxPPNodeCount', 'MaxTemplateDepth', 'MaxPPExpandDepth',
		'ExpensiveParserFunctionLimit', 'AllowSlowParserFunctions', 'EnableParserLimitReporting',
		'RawHtml', 'ParserEnableUserLanguage', 'PreprocessorCacheThreshold', 'ParserCacheExpireTime',
		'CacheEpoch', 'GroupPermissions', 'RevokePermissions', 'GroupInheritsPermissions',
		'WhitelistRead', 'WhitelistReadRegexp', 'ImplicitGroups', 'ImplicitRights',
		'NamespaceProtection', 'Autopromote',
		'WikidebatesReadingReviewedCookieNames',
	];

	private static function dataOnly( mixed $value, int $depth = 0 ): bool {
		if ( $depth > 32 ) {
			return false;
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $entry ) {
				if ( !self::dataOnly( $entry, $depth + 1 ) ) {
					return false;
				}
			}
			return true;
		}
		return $value === null || is_scalar( $value );
	}

	private static function digest( array $value ): string {
		// Preserve types and array order; an order change is conservatively
		// a different observation. Inputs contain only data, not objects.
		return hash( 'sha256', serialize( $value ) );
	}

	private static function fileDigest( string $file ): ?string {
		if ( !is_file( $file ) || !is_readable( $file ) ) {
			return null;
		}
		$hash = @hash_file( 'sha256', $file );
		return $hash === false ? null : $hash;
	}

	/**
	 * Normalize only file lists of existing, purely static Core ResourceLoader
	 * modules. Module names, field presence, dependencies, messages, hooks,
	 * config, autoload and every server-side module definition remain bound.
	 * Unknown fields or nonliteral file entries keep the entire module bound.
	 * Other extensions always retain their exact manifest bytes.
	 */
	public static function staticResourceManifestDigest( string $bytes ): ?string {
		try {
			$manifest = json_decode( $bytes, false, 512, JSON_THROW_ON_ERROR );
			if ( !( $manifest instanceof \stdClass ) || ( $manifest->name ?? null ) !== 'Wikidebates' ||
				!( ( $manifest->ResourceModules ?? null ) instanceof \stdClass ) ) {
				return null;
			}
			$fileFields = [ 'scripts', 'styles', 'packageFiles' ];
			$otherFields = [ 'dependencies', 'messages', 'targets', 'position' ];
			foreach ( $manifest->ResourceModules as $module ) {
				if ( !( $module instanceof \stdClass ) ||
					array_diff( array_keys( get_object_vars( $module ) ), [ ...$fileFields, ...$otherFields ] ) ) {
					continue;
				}
				$static = true;
				foreach ( get_object_vars( $module ) as $field => $value ) {
					$values = is_string( $value ) ? [ $value ] : $value;
					if ( !is_array( $values ) || !array_is_list( $values ) ) {
						$static = false;
						break;
					}
					foreach ( $values as $entry ) {
						if ( !is_string( $entry ) || $entry === '' ||
							( in_array( $field, $fileFields, true ) &&
								( !preg_match( '~^[A-Za-z0-9_./-]+\.(?:js|css|less)$~D', $entry ) ||
									str_starts_with( $entry, '/' ) || in_array( '..', explode( '/', $entry ), true ) ) ) ) {
							$static = false;
							break 2;
						}
					}
				}
				if ( $static ) {
					foreach ( $fileFields as $field ) {
						if ( property_exists( $module, $field ) ) {
							// Preserve the distinction between string/list and
							// retain the field itself, but not static file paths.
							$module->$field = is_string( $module->$field ) ? 'static-file' : [ 'static-file-list' ];
						}
					}
				}
			}
			return hash( 'sha256', json_encode( $manifest, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION ) );
		} catch ( \JsonException $error ) {
			return null;
		}
	}

	/**
	 * Versioned maintenance compatibility profile. Ignore ordinary cache
	 * epoch rotation and only the patch number of canonical stable PHP 8.4
	 * releases >= 8.4.29. Exact runtime evidence still records PHP_VERSION.
	 * This policy must be explicitly reviewed once before it can renew a
	 * seal; a legacy approval cannot authorize it. A PHP minor/major change,
	 * prerelease or vendor-suffixed build is never implicitly equivalent.
	 * Keep other settings, all PHP source/hooks, MediaWiki version, language
	 * and projection format bound. Verified repair uses fresh parsing and
	 * storage evidence, not ParserCache. The optional static-resource
	 * observation is checked against the exact manifest bytes.
	 */
	public static function maintenanceCompatibility( array $settings, array $parts, array $versions,
		?array $components = null, ?string $coreManifest = null ): ?string {
		// Check the explicit version tuple against the exact observed digest
		// before deriving a different compatibility identity.
		if ( !array_is_list( $versions ) || count( $versions ) !== 4 ||
			array_filter( $versions, static fn ( $value ) => !is_string( $value ) || $value === '' ) ||
			( $parts['versions_sha256'] ?? null ) !== self::digest( $versions ) ) {
			return null;
		}
		if ( preg_match( '/\A8\.4\.(?:0|[1-9][0-9]*)\z/D', $versions[1] ) &&
			version_compare( $versions[1], '8.4.29', '>=' ) ) {
			$versions[1] = [ 'policy' => 'php84-stable-patch', 'minimum' => '8.4.29' ];
		}
		$parts['versions_sha256'] = self::digest( $versions );
		if ( !is_string( $settings['CacheEpoch'] ?? null ) ||
			!preg_match( '/^[0-9]{14}$/D', $settings['CacheEpoch'] ) ||
			( $parts['settings_sha256'] ?? null ) !== self::digest( $settings ) ) {
			return null;
		}
		unset( $settings['CacheEpoch'] );
		$parts['settings_sha256'] = self::digest( $settings );
		if ( $components === null && $coreManifest === null ) {
			return self::digest( [ 'wikidebates-graph-maintenance-compatibility-v4-php84-patch-no-manifest', $parts ] );
		}
		if ( $components === null || $coreManifest === null ||
			( $parts['components_sha256'] ?? null ) !== self::digest( $components ) ||
			( $components['Wikidebates'][1] ?? null ) !== hash( 'sha256', $coreManifest ) ) {
			return null;
		}
		$staticManifest = self::staticResourceManifestDigest( $coreManifest );
		if ( $staticManifest === null ) {
			return null;
		}
		$components['Wikidebates'][1] = $staticManifest;
		$parts['components_sha256'] = self::digest( $components );
		return self::digest( [ 'wikidebates-graph-maintenance-compatibility-v4-php84-patch', $parts ] );
	}

	/** Read-only observation of selected settings, registrations and on-disk files. */
	public static function runtime(): array {
		$services = MediaWikiServices::getInstance();
		$config = $services->getMainConfig();
		$settings = $missingSettings = [];
		foreach ( self::SETTINGS as $name ) {
			if ( !$config->has( $name ) ) {
				$missingSettings[] = $name;
				continue;
			}
			$value = $config->get( $name );
			if ( !self::dataOnly( $value ) ) {
				$missingSettings[] = $name;
				continue;
			}
			$settings[$name] = $value;
		}
		$components = [];
		$coreManifest = null;
		$unavailableManifests = 0;
		foreach ( \ExtensionRegistry::getInstance()->getAllThings() as $name => $info ) {
			$path = $info['path'] ?? null;
			$manifest = is_string( $path ) ? self::fileDigest( $path ) : null;
			if ( $name === 'Wikidebates' && $manifest !== null ) {
				$bytes = @file_get_contents( $path );
				if ( is_string( $bytes ) && hash( 'sha256', $bytes ) === $manifest ) {
					$coreManifest = $bytes;
				} else {
					$manifest = null;
				}
			}
			if ( $manifest === null ) {
				$unavailableManifests++;
			}
			$version = $info['version'] ?? null;
			$components[$name] = [ is_string( $version ) ? $version : null, $manifest ];
		}
		// Preserve registration order: initialization order may affect hooks.
		$hooks = $services->getHookContainer();
		$names = $hooks->getHookNames();
		sort( $names, SORT_STRING );
		$handlers = [];
		$unavailableHooks = 0;
		foreach ( $names as $name ) {
			$descriptions = $hooks->getHandlerDescriptions( $name );
			$handlers[$name] = GraphHookFingerprint::stableForHook( $hooks, $name, $descriptions );
			if ( $handlers[$name] === null ) {
				$unavailableHooks++;
			}
		}

		// Hash the actual Wikidebates graph, parser and supporting PHP
		// source trees on disk, not a supplied git revision string. This
		// does not prove which bytes an old PHP/OPcache process executes.
		$root = dirname( __DIR__, 2 );
		$files = [];
		$unavailableFiles = 0;
		foreach ( [ 'src', 'debatephp/src' ] as $directory ) {
			$iterator = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( "$root/$directory", \FilesystemIterator::SKIP_DOTS )
			);
			foreach ( $iterator as $file ) {
				if ( !$file->isFile() || $file->getExtension() !== 'php' ) {
					continue;
				}
				$path = $file->getPathname();
				$hash = self::fileDigest( $path );
				if ( $hash === null ) {
					$unavailableFiles++;
				}
				$files[substr( $path, strlen( $root ) + 1 )] = $hash;
			}
		}
		ksort( $files, SORT_STRING );
		$language = $services->getContentLanguage()->getCode();
		$native = AutoParentLink::supportedConfig( $language );
		$complete = !$missingSettings && !$unavailableManifests && !$unavailableFiles && !$unavailableHooks &&
			isset( $files['src/ArgumentGraph/GraphValidationContext.php'], $files['debatephp/src/ArgumentMapProjection.php'] ) &&
			isset( $components['Wikidebates'] ) && $native !== null && self::dataOnly( $native );
		$versions = [ MW_VERSION, PHP_VERSION, $language, ArgumentMapProjection::DATA_KEY ];
		$parts = [
			'settings_sha256' => self::digest( $settings ),
			'components_sha256' => self::digest( $components ),
			'hook_descriptions_sha256' => !$unavailableHooks ?
				self::digest( [ GraphHookFingerprint::PROFILE, $handlers ] ) : null,
			'wikidebates_source_sha256' => self::digest( $files ),
			'versions_sha256' => self::digest( $versions ),
			'native_config_sha256' => $native !== null && self::dataOnly( $native ) ? self::digest( $native ) : null,
		];
		return [
			'status' => $complete ? 'runtime-observed' : 'runtime-incomplete',
			'runtime_sha256' => $complete ? self::digest( $parts ) : null,
			'maintenance_compatibility_sha256' => $complete ?
				self::maintenanceCompatibility( $settings, $parts, $versions, $components, $coreManifest ) : null,
			'missing_or_unsupported_settings' => $missingSettings,
			'unavailable_manifests' => $unavailableManifests, 'unavailable_files' => $unavailableFiles,
			'settings_observed' => count( $settings ), 'components_observed' => count( $components ),
			'hooks_observed' => count( $handlers ), 'php_files_observed' => count( $files ),
			'hook_fingerprint_profile' => GraphHookFingerprint::PROFILE,
			'unavailable_hook_descriptions' => $unavailableHooks,
			'parts' => $parts, 'contract_certified' => false,
		];
	}

	public static function inspect( IDatabase $db ): array {
		$runtime = self::runtime();
		$capture = GraphSqlCapture::inspect( $db );
		$observed = $runtime['status'] === 'runtime-observed' && $capture['status'] === 'metadata-match';
		return [
			'status' => $observed ? 'context-observed' : 'context-unavailable',
			'context_sha256' => $observed ?
				self::digest( [ $runtime['runtime_sha256'], $capture['metadata_sha256'] ] ) : null,
			'runtime' => $runtime, 'capture' => $capture, 'contract_certified' => false,
		];
	}
}
