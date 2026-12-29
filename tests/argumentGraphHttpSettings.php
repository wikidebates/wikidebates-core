<?php

/** Shared settings for the guarded, disposable HTTP and CLI fixtures. */
function wdGraphHttpSettings( $settings ): void {
	global $state, $cfg;
	// Each matched comparison case/skin uses a new private application
	// cache namespace and disk directory. It does not purge the SQL
	// database, production caches or the ordinary lab's cache entries.
	$matched = $cfg['fixture_matched_http_cache'] ?? null;
	$matchedFpm = PHP_SAPI === 'fpm-fcgi' && $matched !== null && getenv( 'WD_GRAPH_MATCHED_FPM' ) === '1';
	$matchedHttp = PHP_SAPI === 'cli-server' || $matchedFpm;
	if ( $matched !== null && ( !$matchedHttp ||
		getenv( 'WD_TEST_HISTORICAL_SMW_HTTP' ) !== '1' || getenv( 'CI' ) !== 'true' ||
		getenv( 'GITHUB_ACTIONS' ) !== 'true' || !is_string( $matched ) ||
		!preg_match( '/^(single|transitive|stress|public)-(vector|minerva)-(none-sql|redis)$/D', $matched ) ||
		!preg_match( '/^wd_isolated_[a-f0-9]{16}$/D', $cfg['database'] ) ||
		!is_dir( $state . '/cache-matched-' . $matched ) ) ) {
		throw new RuntimeException( 'Fresh matched cache settings are isolated CI-only' );
	}
	$matchedSuffix = $matched === null ? '' : '-matched-' . $matched;
	$cacheDir = $state . '/cache' . $matchedSuffix;
	// Reuse the private UNIX Redis pattern already used by the map performance
	// lab. Only matched HTTP measurements change cache backend; ordinary
	// correctness/maintenance fixtures retain their previous configuration.
	$redis = getenv( 'WD_PARENT_NAV_REDIS_SOCKET' );
	$matchedCaches = [];
	if ( $matched !== null && str_ends_with( $matched, '-redis' ) ) {
		if ( $redis === false || !preg_match( '~^/tmp/wd-parent-redis-[a-zA-Z0-9]{8}/redis\.sock$~D', $redis ) ||
			is_link( $redis ) || filetype( $redis ) !== 'socket' || !class_exists( \Redis::class ) ) {
			throw new RuntimeException( 'Matched comparison requires isolated Redis Unix socket' );
		}
		$matchedCaches = [
			'MainCacheType' => 'wd-parent-perf', 'MessageCacheType' => 'wd-parent-perf',
			'ParserCacheType' => 'wd-parent-perf', 'SessionCacheType' => 'wd-parent-perf',
			'ObjectCaches' => \MediaWiki\MainConfigSchema::ObjectCaches['default'] + [
				'wd-parent-perf' => [ 'class' => \Wikimedia\ObjectCache\RedisBagOStuff::class,
					'servers' => [ $redis ], 'persistent' => false, 'automaticFailover' => false ],
			],
		];
	}

	if ( isset( $cfg['fixture_historical_core'] ) ) {
		$core = $cfg['fixture_historical_core'];
		if ( !$matchedHttp || getenv( 'WD_TEST_HISTORICAL_SMW_HTTP' ) !== '1' ||
			getenv( 'CI' ) !== 'true' || getenv( 'GITHUB_ACTIONS' ) !== 'true' ||
			$core !== realpath( getenv( 'GITHUB_WORKSPACE' ) . '/.historical-parent-core' ) ||
			!is_file( $core . '/extension.json' ) || !preg_match( '/^wd_isolated_[a-f0-9]{16}$/D', $cfg['database'] ) ) {
			throw new RuntimeException( 'Historical SMW HTTP comparison is CI-only' );
		}
		$settings->overrideConfigValues( [
			'Server' => $cfg['origin'], 'ScriptPath' => '', 'ArticlePath' => '/index.php?title=$1',
			'Sitename' => $cfg['sitename'], 'LanguageCode' => $cfg['language'],
			'MetaNamespace' => $cfg['meta_namespace'], 'MetaNamespaceTalk' => $cfg['meta_namespace_talk'],
			'DBtype' => 'mysql', 'DBserver' => 'localhost:' . $cfg['socket'], 'DBuser' => 'root',
			'DBpassword' => '', 'DBname' => $cfg['database'], 'SecretKey' => 'isolated-historical-comparison',
			'CacheDirectory' => $cacheDir, 'MainCacheType' => CACHE_NONE, 'MessageCacheType' => CACHE_DB,
			'ParserCacheType' => CACHE_DB, 'SessionCacheType' => CACHE_DB, 'CachePrefix' => 'wd-graph-http-' . $cfg['database'] . $matchedSuffix,
			'UseFileCache' => false, 'UseGzip' => false, 'DisableOutputCompression' => true, 'DefaultSkin' => 'vector',
			'CacheEpoch' => '20200101000000', 'JobRunRate' => 0, 'UseDatabaseMessages' => true,
			'ShowExceptionDetails' => true,
			...$matchedCaches,
		] );
		$GLOBALS['smwgConfigFileDir'] = dirname( $state );
		$GLOBALS['smwgEnabledDeferredUpdate'] = true;
		$GLOBALS['smwgEnableUpdateJobs'] = true;
		wfLoadSkin( 'Vector' );
		wfLoadSkin( 'MinervaNeue' );
		wfLoadExtension( 'MobileFrontend' );
		wfLoadExtension( 'SemanticMediaWiki' );
		wfLoadExtension( 'Wikidebates', $core . '/extension.json' );
		return;
	}
	$sourceGeneration = $cfg['fixture_native_cache_generation'] ?? null;
	if ($sourceGeneration !== null && (getenv('WD_TEST_DURABLE_PUBLIC_SCOPE') !== '1' ||
		getenv('GITHUB_ACTIONS') !== 'true' || getenv('CI') !== 'true' ||
		!in_array($sourceGeneration, ['before', 'after'], true))) {
		throw new RuntimeException('Invalid disposable native cache generation');
	}
	$scoped = $cfg['fixture_scoped_contract'] ?? null;
	if ( $scoped !== null && ( getenv( 'WD_TEST_SCOPED_HTTP' ) !== '1' ||
		!is_string( $scoped ) || !preg_match( '/^[0-9a-f]{64}$/D', $scoped ) ) ) {
		throw new RuntimeException( 'Invalid disposable scoped reader contract' );
	}

	$identityUser = getenv( 'WD_TEST_GRAPH_IDENTITY_USER' );
	$identityReview = getenv( 'WD_TEST_GRAPH_IDENTITY_REVIEW' );
	if ( $identityUser !== false || $identityReview !== false ) {
		if ( $scoped === null || getenv( 'WD_TEST_DISPOSABLE_MARIADB' ) !== '1' ||
			!preg_match( '/^wd_isolated_[0-9a-f]{16}$/D', $cfg['database'] ) ||
			$identityUser !== 'wd_graph_' . substr( $cfg['database'], -16 ) ||
			!is_string( $identityReview ) || !preg_match( '/^[0-9a-f]{64}$/D', $identityReview ) ) {
			throw new RuntimeException( 'Invalid restricted identity HTTP fixture' );
		}
	}
	$settings->overrideConfigValues( [
		'Server' => $cfg['origin'], 'ScriptPath' => '', 'ArticlePath' => '/index.php?title=$1',
		'Sitename' => $cfg['fixture_render_sitename'] ?? $cfg['sitename'], 'LanguageCode' => $cfg['language'],
		'MetaNamespace' => $cfg['meta_namespace'], 'MetaNamespaceTalk' => $cfg['meta_namespace_talk'],
		'DBtype' => 'mysql', 'DBserver' => 'localhost:' . $cfg['socket'],
		'DBuser' => $identityUser === false ? 'root' : $identityUser, 'DBpassword' => '', 'DBname' => $cfg['database'],
		'SecretKey' => getenv( 'WD_TEST_PARENT_FILE_RETENTION' ) === '1' ?
			'disposable-parent-file-retention-http-fixture-key-only' : 'disposable-reviewed-graph-http-only',
		'CacheDirectory' => $cacheDir,
		...(getenv('WD_TEST_DURABLE_PUBLIC_SCOPE') === '1' && ($cfg['fixture_source_uploads'] ?? false) === true ?
			['UploadDirectory' => $state . '/source-uploads', 'DeletedDirectory' => $state . '/source-uploads/deleted',
				'UploadPath' => '/fixture-source-uploads', 'EnableUploads' => true] : []),
		...(getenv('WD_TEST_INDEPENDENT_FILE_DEADLINE') === '1' &&
			isset($cfg['fixture_short_parser_ttl']) ? ['ParserCacheExpireTime' => $cfg['fixture_short_parser_ttl']] : []),
		'MainCacheType' => $sourceGeneration === null ? CACHE_NONE : CACHE_DB,
		'MessageCacheType' => CACHE_DB, 'ParserCacheType' => CACHE_DB,
		...($sourceGeneration !== null ? ['EnableSidebarCache' => true] : []),
		'SessionCacheType' => CACHE_DB, 'CachePrefix' => 'wd-graph-http-' . $cfg['database'] . $matchedSuffix .
			( is_file( $state . '/chronology-cold' ) ? '-chronology-cold' : '' ) .
			(isset($cfg['fixture_short_parser_ttl']) ? '-short-source' : '') .
			($sourceGeneration === null ? '' : '-native-source-' . $sourceGeneration),
		// Request-local non-SQL stash only for this single-primary diagnostic.
		// It exercises native cookie emission, not cross-request replication consistency.
		'MicroStashType' => is_file( $state . '/chronology-cold' ) ? CACHE_HASH : CACHE_ANYTHING,
		// A configured but unused external cluster must close the exception.
		'ExternalServers' => is_file( $state . '/chronology-external-cluster' ) ? [
			'wd_fixture_external' => [ [
				'host' => 'localhost:' . $cfg['socket'], 'dbname' => $cfg['database'],
				'user' => 'root', 'password' => '', 'type' => 'mysql', 'load' => 0,
			] ],
		] : [],
		'UseFileCache' => true, 'FileCacheDirectory' => $state . '/legacy', 'FileCacheDepth' => 0,
		'UseGzip' => false, 'DisableOutputCompression' => true, 'DefaultSkin' => 'vector',
		'CacheEpoch' => $cfg['fixture_replay_cache_epoch'] ?? '20200101000000', 'JobRunRate' => 0,
		// Opt-in config fixture uses an explicit epoch, never the wrapper mtime.
		...(isset($cfg['fixture_parser_config_test']) ? ['InvalidateCacheOnLocalSettingsChange' => false] : []),
		// MW intentionally marks responses as substitutes if database messages
		// are disabled. The baseline must exercise normal cacheable rendering.
		'UseDatabaseMessages' => !is_file( $state . '/veto-messages' ),
		'ShowExceptionDetails' => $cfg['fixture_show_exception_details'] ?? true,
		...$matchedCaches,
		'DebugLogGroups' => [
			'WikidebatesReading' => $state . '/reading-debug.log',
			'exception' => $state . '/exception-debug.log',
			'WikidebatesGraphMove' => $state . '/move-readiness.log',
		],
		'WikidebatesNativeGraphReadReview' => $cfg['review'],
		'WikidebatesNativeGraphScopedReadContract' => is_file( $state . '/production-relation-profile' ) ? false : ( $scoped ?? false ),
		'WikidebatesNativeGraphDependencyIdentityReview' => $identityReview === false ? false : $identityReview,
		'WikidebatesNativeGraphFileReplayReview' => $cfg['fixture_file_replay'] ?? false,
		'WikidebatesNativeGraphLiteralFileClassReview' => $cfg['fixture_literal_class'] ?? false,
		'WikidebatesNativeGraphIndirectFileRetention' => $cfg['fixture_indirect_file_retention'] ?? false,
		'WikidebatesNativeGraphIndependentFileDeadline' => getenv('WD_TEST_INDEPENDENT_FILE_DEADLINE') === '1' ?
			($cfg['fixture_independent_file_deadline'] ?? false) : false,
		'WikidebatesNativeGraphCacheReuse' => true,
		'WikidebatesNativeGraphSemanticCacheReuse' => is_file( $state . '/semantic-cache' ) &&
			!is_file( $state . '/production-relation-profile' ),
		'WikidebatesNativeGraphParentFileRetention' => is_file( $state . '/production-relation-profile' ) ||
			( is_file( $state . '/editorial-links' ) ?
			is_file( $state . '/editorial-links-retention' ) : getenv( 'WD_TEST_PARENT_FILE_RETENTION' ) === '1' ),
		'WikidebatesNativeGraphHtmlCacheReuse' => !is_file( $state . '/disable-html' ),
		'WikidebatesNativeGraphReviewedReplacement' => getenv('WD_TEST_REVIEWED_REPLACEMENT') === '1' &&
			is_file($state . '/reviewed-replacement-enabled'),
		'WikidebatesNativeGraphStandardProfileTransition' => getenv('WD_TEST_STANDARD_PROFILE_TRANSITION') === '1' ?
			($cfg['fixture_standard_profile_transition'] ?? false) : false,
		'WikidebatesNativeGraphStandardVectorProfile' => getenv('WD_TEST_STANDARD_VECTOR_PROFILE') === '1' &&
			is_file($state . '/standard-vector-profile'),
		'WikidebatesNativeGraphHtmlProfileReview' => is_file( $state . '/profile-review.json' ) ?
			json_decode( file_get_contents( $state . '/profile-review.json' ), true, 32, JSON_THROW_ON_ERROR ) : false,
		'WikidebatesReadingFragments' => true, 'WikidebatesReadingPrewarm' => true,
		'WikidebatesReadingSharedFragments' => is_file( $state . '/shared-reading' ),
		'WikidebatesReadingCacheDirectory' => $state . '/reading',
		...((getenv('WD_TEST_READING_PARSER_DEADLINE') === '1' || getenv('WD_TEST_READING_RETAINED_HTML') === '1') ?
			['WikidebatesReadingCacheTTL' => (int)($cfg['fixture_reading_file_ttl'] ?? 0)] : []),
		'WikidebatesCachePreparationDirectory' => dirname( $state ),
		'WikidebatesCachePreparationFarmDirectory' => ($cfg['dual_wiki'] ?? false) === true ?
			dirname($state) . (($cfg['fixture_peer'] ?? false) && is_file($state . '/peer-gate-mismatch') ?
				'/farm-gate-peer-mismatch' : '/farm-gate') : false,
		'WikidebatesReadingReviewedCookieNames' => is_file( $state . '/allow-reading-cookies' )
			? [ 'cf_clearance', '_ga', '_ga_TEST123' ] : [],
		'CacheVaryCookies' => is_file( $state . '/vary-reading-cookie' ) ? [ '_ga' ] :
			( is_file( $state . '/vary-chronology-cookie' ) ? [ 'cpPosIndex' ] : [] ),
		'MinervaFileCacheEnabled' => true, 'MinervaFileCacheDirectory' => $state . '/html',
		'MinervaFileCacheSharedMobileProfile' => getenv('WD_TEST_STANDARD_MOBILE_PROFILE') === '1' &&
			is_file($state . '/standard-mobile-profile'),
		'MinervaFileCacheEpoch' => is_file( $state . '/rotate-domain' ) ? '2' : '1',
		'MinervaFileCacheTTL' => getenv('WD_TEST_READING_RETAINED_HTML') === '1' ?
			(int)($cfg['fixture_html_file_ttl'] ?? 0) : 0, 'MinervaFileCacheDebugHeaders' => true,
		'Hooks' => [
			// Observe one actual editorial API save before the private
			// fixture publishes its scope. These hooks are disposable only.
			...( getenv( 'WD_TEST_SCOPED_HTTP' ) === '1' ? [
				'PageSaveComplete' => [ static function ( $page, $user, $summary, $flags, $revision ) use ( $state ): void {
					$neutralTarget = $state . '/observe-neutral-commit';
					if ( is_file( $neutralTarget ) && $page->getTitle()->getDBkey() === file_get_contents( $neutralTarget ) ) {
						$services = \MediaWiki\MediaWikiServices::getInstance();
						$language = $services->getContentLanguage()->getCode();
						$contract = \MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReadReview::configuredContract( $language );
						$db = $services->getDBLoadBalancer()->getConnection(
							\Wikimedia\Rdbms\ILoadBalancer::DB_PRIMARY, [], false,
							\Wikimedia\Rdbms\ILoadBalancer::CONN_TRX_AUTOCOMMIT );
						$id = (int)$revision->getPageId();
						$graphRevision = (int)$db->newSelectQueryBuilder()->select( 'wagp_revision' )
							->from( \MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore::PAGES )
							->where( [ 'wagp_page' => $id ] )->caller( __METHOD__ )->fetchField();
						$pending = \MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal::pending( $db );
						$journalRows = [];
						foreach ( $db->newSelectQueryBuilder()->select( [
							'wagc_namespace', 'wagc_title', 'wagc_page', 'wagc_checkpoint', 'wagc_contract',
							'wagc_token',
						] )->from( \MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal::TABLE )
							->where( 'wagc_namespace<>-1' )->caller( __METHOD__ )->fetchResultSet() as $row ) {
							$journalRows[] = [
								'namespace' => (int)$row->wagc_namespace, 'title' => $row->wagc_title,
								'page' => (int)$row->wagc_page,
								'marked_revision' => (int)$row->wagc_checkpoint,
								'marked' => $row->wagc_contract !== null,
							];
						}
						$detail = $db->newSelectQueryBuilder()->select( [
							'p.page_latest', 'p.page_namespace', 'p.page_title', 'p.page_is_redirect', 'p.page_content_model',
							'g.wagp_revision', 'g.wagp_title', 'g.wagp_status', 'g.wagp_edges_hash',
							'j.wagc_checkpoint', 'j.wagc_generation', 'j.wagc_contract', 'j.wagc_token',
							'matches_identity' => \MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal::sourceIdentityPredicate(
								$db, $contract, true ),
						] )->from( 'page', 'p' )->join(
							\MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore::PAGES, 'g', 'g.wagp_page=p.page_id' )
							->join( \MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal::TABLE, 'j',
								'j.wagc_page=p.page_id AND j.wagc_namespace=p.page_namespace AND j.wagc_title=p.page_title' )
							->where( [ 'p.page_id' => $id ] )->caller( __METHOD__ )->fetchRow();
						$control = $db->newSelectQueryBuilder()->select( [
							'wagc_checkpoint', 'wagc_generation', 'wagc_contract', 'wagc_valid_until',
						] )->from( \MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal::TABLE )
							->where( [ 'wagc_namespace' => -1, 'wagc_title' => '', 'wagc_page' => 0 ] )
							->caller( __METHOD__ )->fetchRow();
						$marker = $detail ? [
							'latest' => (int)$detail->page_latest, 'kind' => $detail->page_content_model,
							'title_match' => $detail->page_title === $detail->wagp_title,
							'status' => $detail->wagp_status, 'generation' => (int)$detail->wagc_generation,
							'hash_match_php' => $detail->wagc_contract === hash( 'sha256', $contract . ':' .
								strtoupper( bin2hex( $db->decodeBlob( $detail->wagc_token ) ) ) . ':' . $detail->wagp_revision . ':' . $detail->wagp_edges_hash ),
							'identity_match_sql' => (bool)$detail->matches_identity,
						] : null;
						$navigation = \MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphParentNavigation::observeCurrentOnPrimary(
							$db, $id, $page->getTitle()->getDBkey(), (int)$revision->getId(), $language, $contract );
						file_put_contents( $state . '/neutral-commit.json', json_encode( [
							'revision' => (int)$revision->getId(), 'graph_revision' => $graphRevision,
							'pending' => in_array( $id, array_column( $pending, 'page' ), true ),
							'journal_rows' => $journalRows, 'navigation_reason' => $navigation['reason'] ?? null,
							'marker' => $marker, 'control_valid' => $control &&
								(int)$control->wagc_generation === (int)$control->wagc_checkpoint &&
								$control->wagc_contract === $contract && (int)$control->wagc_valid_until > time(),
							'semantic_enabled' => \MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRenderCache::semanticEnabled(),
							'fence' => \MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal::matchesFence( $db, $contract, time() ),
							'navigation' => $navigation['status'],
						], JSON_THROW_ON_ERROR ), LOCK_EX );
					}
					$target = $state . '/observe-committed-projection';
					if ( !is_file( $target ) || $page->getTitle()->getDBkey() !== file_get_contents( $target ) ) {
						return;
					}
					file_put_contents( $state . '/committed-projection.log', json_encode( [
						'event' => 'save', 'revision' => $revision->getId(),
					], JSON_THROW_ON_ERROR ) . "\n", FILE_APPEND | LOCK_EX );
				} ],
				'ParserCacheSaveComplete' => [ static function ( $cache, $output, $title, $options, $revision ) use ( $state ): void {
					$target = $state . '/observe-committed-projection';
					if ( !is_file( $target ) || $title->getDBkey() !== file_get_contents( $target ) ) {
						return;
					}
					file_put_contents( $state . '/committed-projection.log', json_encode( [
						'event' => 'parser-cache-save', 'revision' => $revision,
					], JSON_THROW_ON_ERROR ) . "\n", FILE_APPEND | LOCK_EX );
				} ],
				'RevisionDataUpdates' => [ static function ( $title, $rendered, &$updates ) use ( $state ): void {
					$target = $state . '/observe-committed-projection';
					if ( !is_file( $target ) || $title->getDBkey() !== file_get_contents( $target ) ) {
						return;
					}
					$links = array_values( array_filter( $updates, static fn ( $update ): bool =>
						$update instanceof \MediaWiki\Deferred\LinksUpdate\LinksUpdate ) );
					if ( count( $links ) !== 1 ) {
						return;
					}
					$output = $links[0]->getParserOutput();
					$projection = \MediaWiki\Extension\DebatePHP\ArgumentMapProjection::inspectOutput( $output );
					file_put_contents( $state . '/committed-projection.log', json_encode( [
						'event' => 'native-output', 'revision' => $rendered->getRevision()->getId(),
						'cache_revision' => $output->getCacheRevisionId(), 'cacheable' => $output->isCacheable(),
						'projection' => $projection['status'], 'same_output' =>
							$output === $rendered->getRevisionParserOutput( [ 'generate-html' => false ] ),
					], JSON_THROW_ON_ERROR ) . "\n", FILE_APPEND | LOCK_EX );
				} ],
			] : []),
			...(is_file( $state . '/reading-private-transform' ) ? [
				'ParserOutputPostCacheTransform' => [ static function ( $po, &$text, &$options ): void {
					$user = \MediaWiki\Context\RequestContext::getMain()->getUser();
					if ( $user->isRegistered() ) {
						$text = preg_replace( '/WD graph readable summary/', 'WD graph readable summary PRIVATE_FIXTURE_MARKER',
							$text, 1 );
					}
				} ],
			] : []),
			'ParserAfterParse' => [ static function ( $parser, &$text, $stripState ) use ( $state ) {
				// Include the independent maintenance process for this fixture.
				// Otherwise the CLI no-parse assertion only observes web parsings.
				$readingCli = PHP_SAPI === 'cli' && getenv('CI') === 'true' &&
					getenv('GITHUB_ACTIONS') === 'true' && getenv('WD_TEST_READING_RETAINED_HTML') === '1' &&
					getenv('WD_TEST_DISPOSABLE_MARIADB') === '1';
				if ( ( PHP_SAPI === 'cli-server' || $readingCli ) && is_file( $state . '/shared-reading' ) &&
					$parser->getTitle()?->getPrefixedDBkey() === file_get_contents( $state . '/shared-reading' ) ) {
					file_put_contents( $state . '/reading-parses.log', "parse\n", FILE_APPEND | LOCK_EX );
				}
			} ],
			// Actual output-stage dependencies in the disposable class fixture.
			'LanguageLinks' => [ static function ($title, &$links, &$flags) use ($state) {
				if (getenv('WD_TEST_DURABLE_PUBLIC_SCOPE') === '1' &&
					is_file($state . '/durable-language-target') &&
					$title->getPrefixedDBkey() === file_get_contents($state . '/durable-language-target')) {
					$links[] = 'en:WD supplemental durable fixture';
				}
				if (getenv('WD_TEST_LITERAL_FILE_CLASS') === '1' &&
					$title->getPrefixedDBkey() === 'WD_literal_class_language') {
					$links[] = 'en:WD supplemental fixture';
				}
			} ],
			// A test-only probe records the result of the same admission used by
			// maintenance, before the independent ordinary HTTP cache path runs.
			'BeforeInitialize' => [ static function ( $title, $unused, $out, $user, $request ) use ( $state, $cfg ) {
				// Native cache observation and eviction on a guarded, disposable
				// Special:Blankpage request; it cannot rewarm the subject.
				$readingParser = $request->getHeader( 'X-WD-Test-Reading-Parser' );
				if ( $readingParser ) {
					if ( getenv( 'CI' ) !== 'true' || getenv( 'GITHUB_ACTIONS' ) !== 'true' ||
						!is_file( $state . '/shared-reading' ) || !$title->isSpecial( 'Blankpage' ) ||
						!in_array( $readingParser, [ 'inspect', 'evict' ], true ) ) {
						throw new RuntimeException( 'Invalid disposable Reading ParserCache probe' );
					}
					$services = \MediaWiki\MediaWikiServices::getInstance();
					$subject = \MediaWiki\Title\Title::newFromText( file_get_contents( $state . '/shared-reading' ) );
					if ( !$subject || $subject->getNamespace() !== NS_MAIN || !$subject->exists() ) {
						throw new RuntimeException( 'Invalid disposable Reading subject' );
					}
					$page = $services->getWikiPageFactory()->newFromTitle( $subject );
					$options = $page->makeParserOptions( 'canonical' );
					$options->setRenderReason( 'page-view' );
					$cache = $services->getParserCache();
					$before = $cache->get( $page, $options );
					$facts = [ 'hit' => (bool)$before ];
					if ( $before ) {
						$facts += [ 'revision' => $before->getCacheRevisionId(),
							'sha256' => hash( 'sha256', $before->getRawText() ),
							'expires' => (int)wfTimestamp( TS_UNIX, $before->getCacheTime() ) + $before->getCacheExpiry() ];
						$hooks = $services->getHookContainer();
						$sources = \MediaWiki\Extension\Wikidebates\Reading\FileTransclusionWitness::capture( $before );
						$diagnostic = [
							'post_cache' => $hooks->getHandlerDescriptions( 'ParserOutputPostCacheTransform' ),
							'before_html' => $hooks->getHandlerDescriptions( 'OutputPageBeforeHTML' ),
							'parser_options' => $hooks->getHandlerDescriptions( 'ArticleParserOptions' ),
							'mobile_provider' => $hooks->isRegistered( 'MobileFrontendContentProvider' ),
							'pipeline_stages' => count( $services->getMainConfig()->get( 'OutputPipelineStages' ) ),
							'source_count' => $sources === null ? null : count( $sources ),
							'sources_public' => $sources !== null &&
								\MediaWiki\Extension\Wikidebates\Reading\FileTransclusionWitness::stillPublic( $sources )
						];
						file_put_contents( $state . '/reading-parser-diagnostic.json', json_encode( $diagnostic, JSON_THROW_ON_ERROR ) );
					}
					if ( $readingParser === 'evict' ) {
						$cache->deleteOptionsKey( $page );
						$facts['after'] = (bool)$cache->get( $page, $options );
					}
					file_put_contents( $state . '/reading-parser-probe.json', json_encode( $facts, JSON_THROW_ON_ERROR ) );
					return;
				}
				// Exercise the real MovePage hook in an actual web response.
				// This route exists only on the guarded loopback disposable
				// fixture above; no production test action or authorization.
				if ( $request->getHeader( 'X-WD-Test-Move' ) === 'run' ) {
					// The canonical internal special page name is Blankpage
					// (not its English alias BlankPage). Check it explicitly
					// so an alias mismatch cannot become a silent no-op.
					if ( !$request->wasPosted() || !$title->isSpecial( 'Blankpage' ) ||
						!is_file( $state . '/move-request.json' ) ) {
						throw new RuntimeException( 'Invalid disposable HTTP move request' );
					}
					file_put_contents( $state . '/move-fixture.log', "move-request-received\n", FILE_APPEND );
					$move = json_decode( file_get_contents( $state . '/move-request.json' ),
						true, 512, JSON_THROW_ON_ERROR );
					unlink( $state . '/move-request.json' );
					$services = \MediaWiki\MediaWikiServices::getInstance();
					$actor = $services->getUserFactory()->newFromId( $move['actor'] );
					$from = \MediaWiki\Title\Title::newFromText( $move['from'] );
					$to = \MediaWiki\Title\Title::newFromText( $move['to'] );
					if ( !$actor->getId() || !$from || !$to ||
						!$services->getMovePageFactory()->newMovePage( $from, $to )
							->move( $actor, 'HTTP fixture capitalization move', true )->isOK() ) {
						throw new RuntimeException( 'Disposable HTTP move failed' );
					}
					file_put_contents( $state . '/move-fixture.log', "move-returned-success\n", FILE_APPEND );
				}
				if ( $request->getHeader( 'X-WD-Test-Profile-Environment' ) === 'yes' ) {
					$digest = \MediaWiki\Extension\Wikidebates\Reading\GraphHtmlProfile::environmentDigest(
						\MediaWiki\MediaWikiServices::getInstance()->getMainConfig()
					);
					file_put_contents( $state . '/profile-environment.json', json_encode( $digest, JSON_THROW_ON_ERROR ) );
				}
				$reading = $request->getHeader( 'X-WD-Test-Reading-Probe' );
				if ( $reading === 'prepare' || $reading === 'read' ) {
					$context = new \MediaWiki\Context\RequestContext();
					$context->setTitle( $title );
					$services = \MediaWiki\MediaWikiServices::getInstance();
					$context->setUser( $services->getUserFactory()->newAnonymous() );
					$context->setLanguage( $services->getContentLanguage() );
					$context->setRequest( new class( [ 'action' => 'wikidebatesreading' ] ) extends \MediaWiki\Request\FauxRequest {
						public function getProtocol() {
							return parse_url( \MediaWiki\MediaWikiServices::getInstance()->getMainConfig()->get( 'Server' ),
								PHP_URL_SCHEME ) ?: 'http';
						}
					} );
					$preparation = [];
					\MediaWiki\Extension\Wikidebates\Reading\ReadingHooks::$warming = $reading === 'prepare';
					try {
						$source = null;
						if ($reading === 'prepare' && (is_file($state . '/profile-review.json') ||
							(getenv('WD_TEST_INDEPENDENT_FILE_DEADLINE') === '1' && isset($cfg['fixture_independent_file_deadline'])))) {
							$identity = \MediaWiki\Extension\Wikidebates\Reading\AnonymousCacheSafety::forTitle( $title );
							if ( $identity !== null ) {
								$entry = \MediaWiki\Extension\Wikidebates\Reading\GraphHtmlCache::readingSource(
									$context, $title, $identity['pageId'], $identity['revisionId'], $identity['touched']
								);
								$source = $entry['_graph_html']['source_sha256'] ?? null;
							}
						}
						$result = \MediaWiki\Extension\Wikidebates\Reading\FragmentService::read(
							$context, $title->getPrefixedText(), 'vector', null, $preparation, $reading === 'read'
						);
						file_put_contents( $state . '/reading-probe.json', json_encode(
							[ 'preparation' => $preparation, 'result' => $result, 'profile_source_sha256' => $source ], JSON_THROW_ON_ERROR
						) );
					} finally { \MediaWiki\Extension\Wikidebates\Reading\ReadingHooks::$warming = false; }
				}
				$skin = $request->getHeader( 'X-WD-Test-Local-Probe' );
				if ( !in_array( $skin, [ 'vector', 'minerva' ], true ) ) { return; }
				$identity = \MediaWiki\Extension\Wikidebates\Reading\AnonymousCacheSafety::forTitle( $title );
				$hit = $identity !== null && \MediaWiki\Extension\Wikidebates\Reading\GraphHtmlCache::prewarmLocalHit(
					$title, $identity['pageId'], $identity['revisionId'], $identity['touched'], $skin,
					$title->getFullURL(), (string)$request->getHeader( 'User-Agent' )
				);
				file_put_contents( $state . '/local-probe.json', json_encode( $hit, JSON_THROW_ON_ERROR ) );
			} ],
			'getUserPermissionsErrors' => [ static function ( $title, $user, $action, &$result ) use ( $state, $cfg ) {
				if ( $action === 'read' && !$user->isRegistered() && $title->getNamespace() === NS_MAIN &&
					( ( $title->getDBkey() === $cfg['denied'] && is_file( $state . '/deny-parent' ) ) ||
						( getenv( 'WD_TEST_PARENT_FILE_RETENTION' ) === '1' &&
							is_file( $state . '/deny-retention-title' ) &&
							$title->getDBkey() === file_get_contents( $state . '/deny-retention-title' ) ) ) ) {
					$result = 'badaccess-group0';
					return false;
				}
			} ],
			'OutputPageParserOutput' => [ static function ( $out, $po ) use ( $state ) {
				$proof = $po->getExtensionData( 'wikidebates-graph-render-cache-v1' );
				file_put_contents( $state . '/proof-debug.log', json_encode( [
					'revision' => $po->getCacheRevisionId(), 'expiry' => $po->getCacheExpiry(),
					'cacheable' => $po->isCacheable(), 'proof' => $proof,
					...( getenv( 'WD_TEST_SCOPED_HTTP' ) === '1' ? [
						'scope_marker' => $po->getExtensionData(
							\MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphNavigationCache::DATA_KEY
						)['status'] ?? null,
					] : [] ),
					'candidate' => \MediaWiki\Extension\Wikidebates\Reading\GraphHtmlCache::candidate( $out ),
					...((getenv('WD_TEST_LITERAL_FILE_CLASS') === '1' ||
						getenv('WD_TEST_DURABLE_PUBLIC_SCOPE') === '1') ? [
						'title' => $out->getTitle()?->getPrefixedDBkey(),
						'modules' => $po->getModules(), 'styles' => $po->getModuleStyles(),
						'sources' => \MediaWiki\Extension\Wikidebates\Reading\FileTransclusionWitness::capture($po),
						'language_links' => $out->getLanguageLinks(),
						'media_count' => count($po->getLinkList(\MediaWiki\Parser\ParserOutputLinkTypes::MEDIA)),
						'template_sources' => array_map(static fn($item) => [
							'pageid' => $item['pageid'] ?? null, 'revision' => $item['revid'] ?? null,
							'namespace' => $item['link']->getNamespace(), 'title' => $item['link']->getDBkey(),
						], $po->getLinkList(\MediaWiki\Parser\ParserOutputLinkTypes::TEMPLATE)),
					] : []),
				], JSON_THROW_ON_ERROR ) . "\n", FILE_APPEND );
			} ],
			'IsFileCacheable' => [ static function ( $article ) use ( $state ) {
				return is_file( $state . '/veto-eligibility' ) ? false : null;
			} ],
			'BeforePageDisplay' => [ static function ( $out, $skin ) use ( $state ) {
				// Inject a deadline that elapsed after observing a cacheable
				// ParserOutput. Only the disposable HTTP fixture can do this;
				// no changes to the actual ParserCache record or clock.
				if ( is_file( $state . '/elapsed-parser-deadline' ) ) {
					if ( PHP_SAPI !== 'cli-server' || getenv('CI') !== 'true' ||
						getenv('GITHUB_ACTIONS') !== 'true' ) {
						throw new RuntimeException('Disposable parser deadline HTTP fixture only');
					}
					$property = new ReflectionProperty(
						\MediaWiki\Extension\Wikidebates\Reading\GraphHtmlCache::class, 'candidates');
					$candidates = $property->getValue();
					$candidate = $candidates instanceof WeakMap ? ($candidates[$out] ?? null) : null;
					if ($candidate === null || !$candidate->seen || $candidate->blocked !== null ||
						$candidate->expires <= time()) {
						throw new RuntimeException('Expected an otherwise cacheable HTTP candidate with a live deadline');
					}
					$candidate->expires = time() - 1;
				}
				if (getenv('WD_TEST_DURABLE_PUBLIC_SCOPE') === '1' &&
					is_file($state . '/durable-message-target') &&
					$out->getTitle()?->getPrefixedDBkey() === file_get_contents($state . '/durable-message-target')) {
					$out->addHTML('<div class="wd-durable-interface-source">' .
						htmlspecialchars(wfMessage('wd-durable-source-fixture')->inContentLanguage()->plain(),
							ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</div>');
				}
				if (getenv('WD_TEST_DURABLE_PUBLIC_SCOPE') === '1' &&
					is_file($state . '/durable-late-language-target') &&
					$out->getTitle()?->getPrefixedDBkey() === file_get_contents($state . '/durable-late-language-target')) {
					$out->addLanguageLinks(['en:WD late durable fixture']);
				}
				if (getenv('WD_TEST_LITERAL_FILE_CLASS') === '1' &&
					$out->getTitle()?->getPrefixedDBkey() === 'WD_literal_class_late') {
					$out->addLanguageLinks(['en:WD late fixture']);
				}

				// One actual anonymous HTTP render is held at a deterministic
				// barrier while the independent fixture parent commits an edit.
				// This hook is loaded only by the guarded disposable lab.
				$target = $state . '/parallel-render-target';
				$entered = $state . '/parallel-render-entered';
				$release = $state . '/parallel-render-release';
				if (PHP_SAPI === 'cli-server' && is_file($target) &&
					$out->getTitle()?->getPrefixedDBkey() === file_get_contents($target) &&
					!is_file($release)) {
					$marker = @fopen($entered, 'x');
					if ($marker) {
						fclose($marker);
						$deadline = hrtime(true) + 20000000000;
						do {
							clearstatcache(true, $release);
							if (is_file($release)) { break; }
							usleep(20000);
						} while (hrtime(true) < $deadline);
						if (!is_file($release)) {
							throw new RuntimeException('Disposable parallel render barrier timed out');
						}
					}
				}
				if (getenv('WD_TEST_STANDARD_VECTOR_PROFILE') === '1' &&
					is_file($state . '/late-vector-profile-device')) {
					$_SERVER['AMF_DEVICE_TEST'] = 'fixture';
				}
				// Simulate a late, unsupported request dimension appearing after
				// profile admission. This flag exists only in the fixture.
				if ( is_file( $state . '/late-profile-hint' ) ) {
					$_SERVER['HTTP_SEC_CH_UA_MODEL'] = '"WD Late Fixture"';
				}
				if ( is_file( $state . '/veto-output' ) ) {
					$out->disableClientCache();
				}
				if ( is_file( $state . '/chronology-extra-cookie' ) ) {
					setcookie( 'wd_fixture_other', 'fixture', time() + 10 );
				}
				if ( is_file( $state . '/chronology-fake-cookie' ) ) {
					setcookie( 'cpPosIndex', '1@' . time() . '#' . str_repeat( 'a', 32 ), time() + 10 );
				}
				if ( is_file( $state . '/chronology-body-marker' ) ) {
					$marker = \MediaWiki\MediaWikiServices::getInstance()->getChronologyProtector()->getClientId();
					$out->addHTML( '<span>' . htmlspecialchars( $marker ) . '</span>' );
				}
				file_put_contents( $state . '/renders.log', $skin->getSkinName() . "\n", FILE_APPEND );
			} ],
		],
	] );
	if (($cfg['fixture_peer'] ?? false) === true) {
		// The guarded bootstrap permits peer status and empty queue-only
		// work only; keep all peer caches separate from the HTTP fixture.
		$settings->overrideConfigValues([
			'CacheDirectory' => dirname($state) . '/peer-cache',
			'FileCacheDirectory' => dirname($state) . '/peer-legacy',
			'MinervaFileCacheDirectory' => dirname($state) . '/peer-html',
			'WikidebatesReadingCacheDirectory' => dirname($state) . '/peer-reading',
			'WikidebatesNativeGraphCacheReuse' => false,
			'WikidebatesNativeGraphHtmlCacheReuse' => false,
			'WikidebatesNativeGraphHtmlProfileReview' => false,
			'WikidebatesNativeGraphStandardVectorProfile' => false,
			'WikidebatesNativeGraphStandardProfileTransition' => false,
		]);
	}
	wfLoadSkin( 'Vector' );
	wfLoadSkin( 'MinervaNeue' );
	wfLoadExtension( 'MobileFrontend' );
	wfLoadExtension( 'MinervaFileCache' );
	// Only the dedicated final editorial scenario loads the production
	// PageForms fork. All earlier graph/cache scenarios keep their setup.
	if ( is_file( $state . '/editorial-links' ) ) {
		wfLoadExtension( 'PageFormsWikidebates' );
	}
	wfLoadExtension( 'Wikidebates', dirname( __DIR__ ) . '/extension.json' );
}
