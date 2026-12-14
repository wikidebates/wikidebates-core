<?php

use MediaWiki\MainConfigNames;
use MediaWiki\MediaWikiServices;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\WikiMap\WikiMap;

require_once ( getenv( 'MW_INSTALL_PATH' ) ?: dirname( __DIR__, 3 ) ) . '/maintenance/Maintenance.php';

/** Read-only snapshot of the effective search configuration in a CLI context. */
class AuditNativeSearch extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Identify the configured native search engine without changing settings.' );
	}

	public function execute() {
		$services = MediaWikiServices::getInstance();
		$config = $services->getMainConfig();
		$search = $services->getSearchEngineConfig();
		$engine = $services->getSearchEngineFactory()->create();
		$extensions = ExtensionRegistry::getInstance();
		$loaded = [];
		foreach ( [ 'CirrusSearch', 'Elastica', 'AdvancedSearch', 'MobileFrontend', 'Wikidebates' ] as $name ) {
			$loaded[$name] = $extensions->isLoaded( $name );
		}
		$report = [
			'wiki' => WikiMap::getCurrentWikiId(),
			'language' => $services->getContentLanguage()->getCode(),
			'php' => PHP_VERSION,
			'configured_search_type' => $search->getSearchType(),
			'effective_search_class' => get_class( $engine ),
			'search_types' => $search->getSearchTypes(),
			'default_namespaces' => $search->defaultNamespaces(),
			'search_suggest_cache_expiry' => $config->get( MainConfigNames::SearchSuggestCacheExpiry ),
			'extensions_loaded' => $loaded,
		];
		$this->output( json_encode( $report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES ) . "\n" );
	}
}

$maintClass = AuditNativeSearch::class;
require_once RUN_MAINTENANCE_IF_MAIN;
