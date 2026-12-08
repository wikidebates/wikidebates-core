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

$wdArgumentDb = getenv( 'WD_ARGUMENT_HTTP_DB' ) ?: 'sqlite';
if ( !in_array( $wdArgumentDb, [ 'sqlite', 'mariadb' ], true ) ||
	( $wdArgumentDb === 'mariadb' && getenv( 'WD_ARGUMENT_HTTP_SEMANTIC' ) !== '1' ) ) {
	throw new RuntimeException( 'Only SQLite or the isolated semantic MariaDB service is supported' );
}

define( 'MW_CONFIG_CALLBACK', 'wdArgumentHttpSettings' );
function wdArgumentHttpSettings( $settings ): void {
	$root = getenv( 'WD_ARGUMENT_HTTP_ROOT' );
	$semantic = getenv( 'WD_ARGUMENT_HTTP_SEMANTIC' ) === '1';
	$maria = getenv( 'WD_ARGUMENT_HTTP_DB' ) === 'mariadb';
	$settings->overrideConfigValues( [
		'Server' => 'http://127.0.0.1:8080',
		'ScriptPath' => '',
		'ArticlePath' => '/index.php?title=$1',
		'Sitename' => 'Disposable AddArgument lab',
		'LanguageCode' => getenv( 'WD_ARGUMENT_HTTP_LANGUAGE' ),
		'DBtype' => $maria ? 'mysql' : 'sqlite',
		'DBname' => 'wd_argument_http',
		'DBserver' => $maria ? '127.0.0.1:3307' : '',
		'DBuser' => $maria ? 'wd_argument_http' : '',
		'DBpassword' => $maria ? 'disposable-argument-http' : '',
		'DBTableOptions' => 'ENGINE=InnoDB, DEFAULT CHARSET=binary',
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
		'WikidebatesReadingFragments' => $semantic,
		'WikidebatesNetEditSummaries' => getenv( 'WD_NET_SUMMARY_BROWSER' ) === '1',
		'WikidebatesReadingCacheDirectory' => $root . '/reading-cache',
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

	// Probe the actual transaction after PageUpdater has inserted the source
	// revision, but before MediaWiki commits it. A second connection must not
	// acquire the consulted target row; an unrelated row stays available.
	if ( PHP_SAPI === 'cli-server' && $semantic && $maria ) {
		$GLOBALS['wgHooks']['RevisionFromEditComplete'][] = static function (
			$page, $revision, $baseRevision, $user, $tags
		) use ( $root ): void {
			if ( $page->getTitle()->getText() !== 'WD HTTP cycle lock source' ) {
				return;
			}
			$content = $revision->getContent( \MediaWiki\Revision\SlotRecord::MAIN );
			if ( !$content instanceof \MediaWiki\Content\WikitextContent ||
				!str_contains( $content->getText(), '|page=WD HTTP cycle lock target' ) ) {
				return;
			}
			$probe = new PDO( 'mysql:host=127.0.0.1;port=3307;dbname=wd_argument_http',
				'wd_argument_http', 'disposable-argument-http', [ PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION ] );
			$results = [];
			foreach ( [ 'target', 'control' ] as $suffix ) {
				$probe->beginTransaction();
				try {
					$query = $probe->prepare( 'SELECT page_id FROM page WHERE page_namespace = 0 AND page_title = ? FOR UPDATE NOWAIT' );
					$query->execute( [ 'WD_HTTP_cycle_lock_' . $suffix ] );
					if ( !$query->fetchColumn() ) {
						throw new RuntimeException( 'Missing graph lock fixture' );
					}
					$results[$suffix] = 'available';
				} catch ( PDOException $e ) {
					if ( (int)( $e->errorInfo[1] ?? 0 ) !== 1205 ) {
						throw $e;
					}
					$results[$suffix] = 'locked';
				} finally {
					if ( $probe->inTransaction() ) {
						$probe->rollBack();
					}
				}
			}
			// A missing title also participates in the proof. In REPEATABLE
			// READ, a locking read of its unique key must prevent a new
			// page from occupying the key until the native edit commits.
			// Only the disposable lab attempts this raw row insert, always
			// rolling it back; it is not a wiki page creation mechanism.
			$probe->exec( 'SET SESSION innodb_lock_wait_timeout = 1' );
			$probe->beginTransaction();
			try {
				$insert = $probe->prepare( 'INSERT INTO page (page_namespace, page_title, page_random, page_touched, page_latest, page_len) VALUES (0, ?, 0.5, ?, 0, 0)' );
				$insert->execute( [ 'WD_HTTP_cycle_lock_missing', gmdate( 'YmdHis' ) ] );
				$results['missing'] = 'available';
			} catch ( PDOException $e ) {
				if ( (int)( $e->errorInfo[1] ?? 0 ) !== 1205 ) {
					throw $e;
				}
				$results['missing'] = 'locked';
			} finally {
				if ( $probe->inTransaction() ) {
					$probe->rollBack();
				}
			}
			$results['native_transaction'] = \MediaWiki\MediaWikiServices::getInstance()
				->getConnectionProvider()->getPrimaryDatabase()->trxLevel() > 0;
			file_put_contents( $root . '/graph-lock-probe.json', json_encode( $results, JSON_THROW_ON_ERROR ) );
		};
	}

	// Real MariaDB race: a second committed connection changes page_touched
	// after the native edit has established a repeatable-read snapshot and
	// before PageUpdater locks the page row. No exception is fabricated.
	if ( PHP_SAPI === 'cli-server' && $semantic && $maria ) {
		$GLOBALS['wgHooks']['EditPage::attemptSave'][] = static function ( $editPage ) use ( $root ): bool {
			$title = $editPage->getTitle();
			$name = $title->getText();
			$transient = $name === 'WD actual rename race b transient';
			$persistent = $name === 'WD actual rename race c persistent';
			if ( !$transient && !$persistent ) {
				return true;
			}
			static $attempts = [];
			$attempts[$name] = ( $attempts[$name] ?? 0 ) + 1;
			file_put_contents( $root . '/actual-rename-attempts.log', $name . "\n", FILE_APPEND );
			if ( $transient && $attempts[$name] > 1 ) {
				return true;
			}
			$db = \MediaWiki\MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase();
			// Limit strict snapshot isolation to the deliberate race, not
			// fixture creation and unrelated native MediaWiki transactions.
			$db->query( 'SET SESSION innodb_snapshot_isolation = ON', __METHOD__ );
			$old = $db->newSelectQueryBuilder()->select( [ 'page_id', 'page_touched' ] )->from( 'page' )
				->where( [ 'page_namespace' => NS_MAIN, 'page_title' => $title->getDBkey() ] )
				->caller( __METHOD__ )->fetchRow();
			if ( !$old || !$db->trxLevel() ) {
				throw new RuntimeException( 'MariaDB race requires an active native transaction and snapshot' );
			}
			$writer = new PDO( 'mysql:host=127.0.0.1;port=3307;dbname=wd_argument_http',
				'wd_argument_http', 'disposable-argument-http', [ PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION ] );
			$writer->exec( 'SET SESSION innodb_lock_wait_timeout = 3' );
			$next = DateTimeImmutable::createFromFormat( '!YmdHis', $old->page_touched, new DateTimeZone( 'UTC' ) )
				->modify( '+1 second' )->format( 'YmdHis' );
			$update = $writer->prepare( 'UPDATE page SET page_touched = ? WHERE page_id = ? AND page_touched = ?' );
			$update->execute( [ $next, $old->page_id, $old->page_touched ] );
			if ( $update->rowCount() !== 1 ) {
				throw new RuntimeException( 'MariaDB race writer did not update exactly one page row' );
			}
			// PDO autocommit is enabled. The edit must now encounter a genuine
			// snapshot-isolation conflict when acquiring its native write lock.
			return true;
		};
	}

	// Only the disposable lab may intentionally leave an atomic section open.
	// Inject the fault in the real edit path, after the rename has succeeded.
	if ( PHP_SAPI === 'cli-server' && !$semantic ) {
		$GLOBALS['wgHooks']['EditFilterMergedContent'][] = static function ( $context ) use ( $root ): bool {
			$title = $context->getTitle()->getText();
			if ( $title === 'WD HTTP rename fault parent' ) {
				$db = \MediaWiki\MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase();
				$db->startAtomic( 'WD disposable rename failure' );
				throw new RuntimeException( 'WD_ORIGINAL_RENAME_TRANSACTION_FAILURE' );
			}
			$transient = in_array( $title, [ 'WD HTTP rename success parent', 'WD HTTP rename retry b transient' ], true );
			$persistent = $title === 'WD HTTP rename retry c persistent';
			if ( !$transient && !$persistent ) {
				return true;
			}
			static $attempts = [];
			$attempts[$title] = ( $attempts[$title] ?? 0 ) + 1;
			file_put_contents( $root . '/rename-attempts.log', $title . "\n", FILE_APPEND );
			if ( $persistent || $attempts[$title] === 1 ) {
				$db = \MediaWiki\MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase();
				$db->startAtomic( 'WD disposable snapshot conflict' );
				throw new \Wikimedia\Rdbms\DBQueryError( $db,
					'WD_DISPOSABLE_RECORD_CHANGED', 1020, 'SELECT page_latest FOR UPDATE', 'WikiPage::lockAndGetLatest' );
			}
			return true;
		};
	}
}
