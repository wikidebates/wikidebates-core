<?php

namespace MediaWiki {
	class MediaWikiServices {
		public static array $settings = [];
		public static ?object $page = null;
		public static bool $public = true;
		public static function getInstance(): self { return new self; }
		public function getConnectionProvider(): object {
			return new class {
				public function getPrimaryDatabase(): object {
					return new class {
						public function selectRow(...$unused): ?object { return MediaWikiServices::$page; }
					};
				}
			};
		}
		public function getPermissionManager(): object {
			return new class {
				public function userCan(...$unused): bool { return MediaWikiServices::$public; }
			};
		}
		public function getUserFactory(): object {
			return new class {
				public function newAnonymous(): object { return new \stdClass(); }
			};
		}
		public function getMainConfig(): object {
			return new class {
				public function get( string $name ): mixed {
					return MediaWikiServices::$settings[$name] ?? null;
				}
			};
		}
	}
}
namespace MediaWiki\Revision {
	class RevisionRecord {
		public const DELETED_TEXT = 1;
	}
}
namespace MediaWiki\Title {
	class Title {
		public function __construct(private int $id = 10) {}
		public function canExist(): bool { return true; }
		public function getNamespace(): int { return 0; }
		public function getDBkey(): string { return 'A'; }
		public function getPrefixedDBkey(): string { return 'A'; }
		public function getArticleID(): int { return $this->id; }
		public static function newFromPageIdentity($page): self { return new self($page->getId()); }
		public static function newFromRow($row): self { return new self((int)$row->page_id); }
	}
}
namespace MediaWiki\WikiMap {
	class WikiMap {
		public static function getCurrentWikiId(): string { return 'isolated-cache-invalidation'; }
	}
}
namespace MediaWiki\Logger {
	class LoggerFactory {
		public static array $warnings = [];
		public static function getInstance( string $channel ): object {
			return new class {
				public function warning( string $message, array $context ): void {
					LoggerFactory::$warnings[] = $context;
				}
			};
		}
	}
}
namespace {
	use MediaWiki\Extension\Wikidebates\Reading\FragmentService;
	use MediaWiki\Extension\Wikidebates\Reading\FragmentStore;
	use MediaWiki\Extension\Wikidebates\Reading\ReadingHooks;
	use MediaWiki\Logger\LoggerFactory;
	use MediaWiki\MediaWikiServices;
	use MediaWiki\WikiMap\WikiMap;

	require dirname( __DIR__ ) . '/bootstrap.php';
	$root = sys_get_temp_dir() . '/wikidebates-invalidation-test-' . bin2hex( random_bytes( 8 ) );
	mkdir( $root, 0700 );
	define( 'MW_INSTALL_PATH', $root . '/isolated-installation' );
	define( 'NS_MAIN', 0 );
	$temporary = sys_get_temp_dir() . '/wikidebates-reading-' . hash( 'sha256', MW_INSTALL_PATH . WikiMap::getCurrentWikiId() );
	$title = new \MediaWiki\Title\Title();
	MediaWikiServices::$settings = [ 'WikidebatesReadingCacheTTL' => 300, 'WikidebatesReadingFragments' => false ];
	$urls = [];
	check(ReadingHooks::onlyVisibilityRestored([25 => ['oldBits' => 3, 'newBits' => 1]]),
		'Partial reveal adds no hidden bit');
	check(ReadingHooks::onlyVisibilityRestored([25 => ['oldBits' => 15, 'newBits' => 0],
		26 => ['oldBits' => 2, 'newBits' => 0]]), 'Multiple pure restorations are safe');
	check(!ReadingHooks::onlyVisibilityRestored([25 => ['oldBits' => 1, 'newBits' => 2]]),
		'Swapping hidden fields is not a pure restoration');
	check(!ReadingHooks::onlyVisibilityRestored([25 => ['oldBits' => 1, 'newBits' => 0],
		26 => ['oldBits' => 0, 'newBits' => 4]]), 'A mixed restoration and hide stays hard');
	check(!ReadingHooks::onlyVisibilityRestored([]) &&
		!ReadingHooks::onlyVisibilityRestored([25 => ['oldBits' => '1', 'newBits' => 0]]),
		'Missing or malformed native evidence stays hard');
	check(!ReadingHooks::importSubjectUnchanged($title, null) &&
		!ReadingHooks::importSubjectUnchanged($title, [0, 0]),
		'Missing or new-page import observations cannot retain a cache');
	MediaWikiServices::$page = (object)['page_id' => 10, 'page_namespace' => 0,
		'page_title' => 'A', 'page_latest' => 25, 'page_touched' => '20261201000000',
		'page_is_redirect' => 0, 'rev_deleted' => 0];
	check(ReadingHooks::visibilityMayRetain($title, [22 => ['oldBits' => 0, 'newBits' => 1]]),
		'Historical text-only hide can preserve unrelated authenticated sources');
	check(!ReadingHooks::visibilityMayRetain($title, [25 => ['oldBits' => 0, 'newBits' => 1]]),
		'Current revision text hide remains hard');
	foreach ([2, 4, 8, 3, 5, 9] as $bits) {
		check(!ReadingHooks::visibilityMayRetain($title, [22 => ['oldBits' => 0, 'newBits' => $bits]]),
			'New historical metadata or suppression bit stays hard');
	}
	check(ReadingHooks::importSubjectUnchanged($title, [10, 25]), 'Historical import retains current subject');
	check(!ReadingHooks::importSubjectUnchanged($title, [10, 24]) &&
		!ReadingHooks::importSubjectUnchanged($title, [9, 25]), 'Changed current revision or page identity refreshes');
	$page = new class {
		public function getId(): int { return 10; }
	};
	$restored = static fn(int $id, int $pageId = 10) => new class($id, $pageId) {
		public function __construct(private int $id, private int $pageId) {}
		public function getId(): int { return $this->id; }
		public function getPageId(): int { return $this->pageId; }
	};
	check(!ReadingHooks::restoredCurrentSubject($page, $restored(22), false),
		'Restoration of older history does not queue a fresh generation');
	check(ReadingHooks::restoredCurrentSubject($page, $restored(25), false) &&
		ReadingHooks::restoredCurrentSubject($page, $restored(22), true) &&
		ReadingHooks::restoredCurrentSubject($page, $restored(22, 9), false) &&
		ReadingHooks::restoredCurrentSubject($page, $restored(0), false),
		'Current or recreated page, mismatched and uncertain observations refresh');
	MediaWikiServices::$public = false;
	check(!ReadingHooks::visibilityMayRetain($title, [22 => ['oldBits' => 0, 'newBits' => 1]]),
		'Uncertain public subject cannot retain historical masks');
	check(!ReadingHooks::importSubjectUnchanged($title, [10, 25]) &&
		ReadingHooks::restoredCurrentSubject($page, $restored(22), false),
		'Non-public subject remains conservative');
	MediaWikiServices::$public = true;
	MediaWikiServices::$page = null;
	try {
		ReadingHooks::onTitleSquidURLs( $title, $urls );
		check( !is_dir( $temporary ), 'A disabled, never-used temporary cache is not initialized by a purge' );
		MediaWikiServices::$settings['WikidebatesReadingFragments'] = true;
		ReadingHooks::onTitleSquidURLs( $title, $urls );
		check( !is_dir( $temporary ), 'Purging an enabled but unused cache does not create it either' );
		MediaWikiServices::$settings['WikidebatesReadingCacheDirectory'] = $root . '/nonexistent';
		ReadingHooks::onTitleSquidURLs( $title, $urls );
		check( !is_dir( $root . '/nonexistent' ), 'A configured missing directory is left alone by invalidation' );
		MediaWikiServices::$settings['WikidebatesReadingCacheDirectory'] = $root;
		$store = FragmentService::store();
		check( !$store->known( 'Never cached' ), 'Unknown pages are not known' );
		$store->invalidate( 'Never cached' );
		same( [], glob( $root . '/*' ), 'Lookup and purge create no wiki or page directories' );

		$identity = [ 'revision' => 1, 'touched' => '20261121000000' ];
		$snapshot = $store->read( 'A', 'variant', $identity );
		$fill = $store->startFill( 'A' );
		check( is_resource( $fill ), 'A fill is active before invalidation' );
		check( $store->publish( 'A', 'variant', $identity, $snapshot['generation'], 'old', [], time() + 300 ), 'Initial entry published' );
		$lockFile = glob( $root . '/*/*/*/page.lock' )[0];
		$inode = fileinode( $lockFile );
		MediaWikiServices::$settings['WikidebatesReadingFragments'] = false;
		ReadingHooks::onTitleSquidURLs( $title, $urls );
		check( !$store->publish( 'A', 'variant', $identity, $snapshot['generation'], 'stale', [], time() + 300 ),
			'An in-flight writer cannot republish after a disabled-cache purge' );
		check( $store->startFill( 'A' ) === false, 'Invalidation keeps the active fill lock domain' );
		fclose( $fill );
		clearstatcache( true, $lockFile );
		same( $inode, fileinode( $lockFile ), 'Invalidation does not replace the page lock file' );
		MediaWikiServices::$settings['WikidebatesReadingFragments'] = true;
		same( null, $store->read( 'A', 'variant', $identity )['entry'], 'Re-enabling cannot revive the purged entry' );
		$new = $store->read( 'A', 'variant', $identity );
		check( $new['generation'] !== $snapshot['generation'], 'Purge advances the generation' );
		check( $store->publish( 'A', 'variant', $identity, $new['generation'], 'fresh', [], time() + 300 ), 'A fresh fill can publish' );
		check( $store->known( 'A' ), 'A published page remains known' );
		same( 'fresh', $store->read( 'A', 'variant', $identity )['entry']['body'], 'Normal reads remain unchanged' );

		// Creation won the race with invalidation, but no generation was read yet.
		$pendingFill = $store->startFill( 'New page' );
		$store->invalidate( 'New page' );
		$afterPurge = $store->read( 'New page', 'variant', $identity );
		check( $store->publish( 'New page', 'variant', $identity, $afterPurge['generation'], 'new', [], time() + 300 ),
			'A fill taking its snapshot after invalidation can publish' );
		fclose( $pendingFill );
		same( [], LoggerFactory::$warnings, 'Missing optional caches do not generate error logs' );
		echo "OK: non-creating invalidation, disabled/re-enabled cache and in-flight generation guards\n";
	} finally {
		foreach ( [ $root, $temporary ] as $dir ) {
			if ( !is_dir( $dir ) ) { continue; }
			$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
			foreach ( $iterator as $path ) {
				$path->isDir() ? rmdir( $path->getPathname() ) : unlink( $path->getPathname() );
			}
			rmdir( $dir );
		}
	}
}
