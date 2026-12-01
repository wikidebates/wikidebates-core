<?php

/** Only a fresh, explicitly marked temporary HTTP lab may load these settings. */
$wdArgumentLab = getenv( 'WD_ARGUMENT_HTTP_ROOT' );
$wdArgumentInstall = realpath( getenv( 'MW_INSTALL_PATH' ) ?: '' );
if ( !$wdArgumentLab || !str_starts_with( basename( $wdArgumentLab ), 'wd-argument-http-' ) ||
	@file_get_contents( $wdArgumentLab . '/.disposable' ) !== 'argument-http' ||
	!$wdArgumentInstall || !is_file( $wdArgumentInstall . '/includes/Setup.php' ) ||
	is_file( $wdArgumentInstall . '/LocalSettings.php' ) ||
	!in_array( getenv( 'WD_ARGUMENT_HTTP_LANGUAGE' ), [ 'fr', 'en' ], true ) ) {
	throw new RuntimeException( 'Only a disposable MediaWiki HTTP lab without site settings is supported' );
}

define( 'MW_CONFIG_CALLBACK', 'wdArgumentHttpSettings' );
function wdArgumentHttpSettings( $settings ): void {
	$root = getenv( 'WD_ARGUMENT_HTTP_ROOT' );
	$semantic = getenv( 'WD_ARGUMENT_HTTP_SEMANTIC' ) === '1';
	$settings->overrideConfigValues( [
		'Server' => 'http://127.0.0.1:8080',
		'ScriptPath' => '',
		'ArticlePath' => '/index.php?title=$1',
		'Sitename' => 'Disposable AddArgument lab',
		'LanguageCode' => getenv( 'WD_ARGUMENT_HTTP_LANGUAGE' ),
		'DBtype' => 'sqlite',
		'DBname' => 'wd_argument_http',
		'DBserver' => '',
		'SQLiteDataDir' => $root,
		'SecretKey' => 'disposable-addargument-test-only',
		'CacheDirectory' => $root,
		// During semantic fixture setup, do not cache positive job-queue hints.
		// Real HTTP requests still use the persistent SQL-backed main cache.
		'MainCacheType' => $semantic && PHP_SAPI === 'cli' ? CACHE_NONE : CACHE_DB,
		'SessionCacheType' => CACHE_DB,
		'MessageCacheType' => CACHE_NONE,
		'ParserCacheType' => $semantic ? CACHE_DB : CACHE_NONE,
		'DefaultSkin' => 'vector-2022',
		'JobRunRate' => 0,
		'ShowExceptionDetails' => true,
		'DebugLogGroups' => [
			'exception' => $root . '/exceptions.log',
			'error' => $root . '/exceptions.log',
		],
		'WikidebatesReadingFragments' => false,
		'WikidebatesReadingCacheDirectory' => false,
		'WikidebatesCachePreparationDirectory' => false,
	] );
	wfLoadSkin( 'Vector' );
	wfLoadSkin( 'MinervaNeue' );
	wfLoadExtension( 'MobileFrontend' );
	wfLoadExtension( 'PageFormsWikidebates' );
	if ( $semantic ) {
		$GLOBALS['smwgConfigFileDir'] = $root;
		$GLOBALS['smwgEnabledDeferredUpdate'] = true;
		$GLOBALS['smwgEnableUpdateJobs'] = true;
		wfLoadExtension( 'SemanticMediaWiki' );
	}
	wfLoadExtension( 'Wikidebates', dirname( __DIR__, 2 ) . '/extension.json' );

	// Reject only the automatic parent save, after the new child passed every
	// preflight. The explicit recovery POST must still be able to attach it.
	if ( PHP_SAPI === 'cli-server' ) {
		$GLOBALS['wgHooks']['MultiContentSave'][] = static function ( $rendered, $user, $summary, $flags, $status ): bool {
			$title = \MediaWiki\Title\Title::castFromLinkTarget( $rendered->getRevision()->getPageAsLinkTarget() );
			$request = \MediaWiki\Context\RequestContext::getMain()->getRequest();
			if ( $title && $title->getText() === 'WD HTTP failed link parent' &&
				$request->getText( 'wkaddargument' ) === '1' ) {
				$status->fatal( 'wikidebates-addargument-edit-refused' );
				return false;
			}
			return true;
		};
	}

	// Only the disposable lab may intentionally leave an atomic section open.
	// Inject the fault in the real edit path, after the rename has succeeded.
	if ( PHP_SAPI === 'cli-server' && !$semantic ) {
		$GLOBALS['wgHooks']['EditFilterMergedContent'][] = static function ( $context ): bool {
			if ( $context->getTitle()->getText() !== 'WD HTTP rename fault parent' ) {
				return true;
			}
			$db = \MediaWiki\MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase();
			$db->startAtomic( 'WD disposable rename failure' );
			throw new RuntimeException( 'WD_ORIGINAL_RENAME_TRANSACTION_FAILURE' );
		};
	}
}
