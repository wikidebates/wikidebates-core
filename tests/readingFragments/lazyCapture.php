<?php

/** Isolated capture-path regression with real disk locks and a counted extractor. */
namespace MediaWiki\Title {
	class Title {
		public static bool $redirect = false;
		public function __construct(private int $namespace = 0) {}
		public static function newFromText($name, $namespace = 0): self { return new self($namespace); }
		public function getNamespace(): int { return $this->namespace; }
		public function getDBkey(): string { return $this->namespace === 14 ? 'Arguments' : 'Argument'; }
		public function canExist(): bool { return true; }
		public function isRedirect(): bool { return self::$redirect; }
		public function getPrefixedDBkey(): string { return 'Argument'; }
		public function getPrefixedText(): string { return 'Argument'; }
		public function getArticleID(): int { return 7; }
	}
}
namespace MediaWiki\Revision {
	class RevisionRecord {
		public const DELETED_TEXT = 1;
		public static bool $visible = true;
		public function userCan($field, $authority): bool { return self::$visible; }
	}
}
namespace MediaWiki\Request {
	class DerivativeRequest {
		public function __construct(private $original, private array $values) {}
		public function getValues(): array { return $this->values; }
		public function __call($name, $args) { return $this->original->$name(...$args); }
	}
}
namespace MediaWiki\Context {
	interface IContextSource {}
	class DerivativeContext implements IContextSource {
		private $request;
		public function __construct(private $original) {}
		public function setRequest($request): void { $this->request = $request; }
		public function getRequest() { return $this->request; }
		public function __call($name, $args) { return $this->original->$name(...$args); }
	}
}
namespace MediaWiki\WikiMap {
	class WikiMap {
		public static function getCurrentWikiId(): string { return 'capture-test'; }
	}
}
namespace MediaWiki {
	class MediaWikiServices {
		public static array $config = [];
		public static int $pageLoads = 0;
		public static function getInstance(): self { return new self(); }
		public function getMainConfig(): self { return $this; }
		public function get($name) { return self::$config[$name] ?? null; }
		public function getWikiPageFactory(): self { return $this; }
		public function newFromTitle($title): self { self::$pageLoads++; return $this; }
		public function getRevisionRecord(): object { return new \MediaWiki\Revision\RevisionRecord(); }
		public function getLatest(): int { return 11; }
		public function getId(): int { return 7; }
		public function getTouched(): string { return '20261130120000'; }
		public function getTalkPageNotificationManager(): self { return $this; }
		public function userHasNewMessages($user): bool { return false; }
	}
}
namespace MediaWiki\Extension\Wikidebates\Reading {
	class AnonymousCacheSafety {
		public static bool $visible = true;
		public static function matchesView($title, $revision, $touched): bool { return self::$visible; }
	}
	class FragmentExtractor {
		public static int $calls = 0;
		public static function canonical(string $html): string {
			self::$calls++;
			return $html === 'invalid' ? '' : 'canonical:' . $html;
		}
	}
}
namespace {
	use MediaWiki\Context\IContextSource;
	use MediaWiki\Extension\Wikidebates\Reading\AnonymousCacheSafety;
	use MediaWiki\Extension\Wikidebates\Reading\FragmentExtractor;
	use MediaWiki\Extension\Wikidebates\Reading\FragmentService;
	use MediaWiki\Extension\Wikidebates\Reading\ReadingHooks;
	use MediaWiki\MediaWikiServices;
	use MediaWiki\Revision\RevisionRecord;
	use MediaWiki\Title\Title;

	require dirname(__DIR__) . '/bootstrap.php';
	require __DIR__ . '/processHarness.php';

	define('NS_MAIN', 0);
	define('NS_CATEGORY', 14);
	define('TS_UNIX', 1);
	function wfTimestamp($format, $value): int { return $value; }

	$root = cacheTestDirectory();
	MediaWikiServices::$config = [
		'WikidebatesNativeGraphReadReview' => false,
		'WikidebatesReadingFragments' => true, 'WikidebatesReadingCacheDirectory' => $root,
		'WikidebatesReadingCacheTTL' => 300, 'WikidebatesReadingCacheEpoch' => '1',
		'CacheEpoch' => '20200101000000', 'Server' => 'https://wiki.test',
		'UseFileCache' => true, 'WikidebatesReadingArgumentCategory' => 'Arguments'
	];
	$context = new class implements IContextSource {
		public bool $cookie = false;
		public function getConfig(): MediaWikiServices { return MediaWikiServices::getInstance(); }
		public function getTitle(): Title { return new Title(); }
		public function getAuthority(): self { return $this; }
		public function authorizeRead($right, $title): bool { return true; }
		public function getUser(): self { return $this; }
		public function isRegistered(): bool { return false; }
		public function getRequest(): self { return $this; }
		public function getMethod(): string { return 'GET'; }
		public function getValues(): array { return ['title' => 'Argument']; }
		public function getVal($name, $default) { return $default; }
		public function getSession(): self { return $this; }
		public function isPersistent(): bool { return false; }
		public function getHeader($name): string|false { return $name === 'Cookie' && $this->cookie ? 'private=1' : false; }
		public function getProtocol(): string { return 'https'; }
		public function getLanguage(): self { return $this; }
		public function getCode(): string { return 'en'; }
	};
	$identity = ['pageid' => 7, 'revision' => 11, 'touched' => '20261130120000',
		'epoch' => '1', 'coreEpoch' => '20200101000000', 'format' => 5, 'sourceEpoch' => null];
	$variant = json_encode(['en', 'https://wiki.test', 'https', 'wiki.test', '']);
	try {
		$store = FragmentService::store();
		$snapshot = $store->read('Argument', $variant, $identity);
		$capture = static function(string $html, string $generation, int $revision = 11, string $touched = '20261130120000', ?int $expires = null) use ($context): void {
			FragmentService::capture($context, $html, $expires ?? time() + 300, $revision, $touched, $generation);
		};
		$capture('first', $snapshot['generation']);
		same(1, FragmentExtractor::$calls, 'A cold capture extracts exactly once');
		$hit = $store->read('Argument', $variant, $identity)['entry'];
		same('canonical:first', $hit['body'], 'Cold capture publishes canonical content');
		// In transition, even a malformed enabled descriptor must veto
		// publication. The real default is false, not the mock's null.
		MediaWikiServices::$config['WikidebatesNativeGraphReadReview'] = [];
		$capture('closed graph', $snapshot['generation']);
		same(1, FragmentExtractor::$calls, 'Reviewed transition refuses capture');
		MediaWikiServices::$config['WikidebatesNativeGraphReadReview'] = false;
		check(!isset($hit['metadata']['rawHtml']), 'Raw full HTML never enters metadata');

		$capture('second', $snapshot['generation']);
		same(1, FragmentExtractor::$calls, 'Warm capture avoids DOM extraction');

		$store->invalidate('Argument');
		$fresh = $store->read('Argument', $variant, $identity)['generation'];
		$capture('stale', $snapshot['generation']);
		$capture('wrong revision', $fresh, 10);
		$capture('wrong touched', $fresh, 11, '20261130110000');
		$capture('expired', $fresh, 11, '20261130120000', time() - 1);
		$context->cookie = true;
		$capture('private', $fresh);
		$context->cookie = false;
		AnonymousCacheSafety::$visible = false;
		$capture('hidden primary revision', $fresh);
		AnonymousCacheSafety::$visible = true;
		RevisionRecord::$visible = false;
		$capture('hidden loaded revision', $fresh);
		RevisionRecord::$visible = true;
		Title::$redirect = true;
		$capture('redirect', $fresh);
		Title::$redirect = false;
		$fill = $store->startFill('Argument');
		try {
			check(is_resource($fill), 'Concurrent fill holds lock');
			$capture('busy', $fresh);
		} finally {
			fclose($fill);
		}
		same(1, FragmentExtractor::$calls, 'Rejected or busy captures do not extract');
		same(null, $store->read('Argument', $variant, $identity)['entry'], 'No rejected capture publishes');

		$capture('invalid', $fresh);
		same(2, FragmentExtractor::$calls, 'Only a cold valid candidate needs extraction');
		same(null, $store->read('Argument', $variant, $identity)['entry'], 'Empty extraction is not published');
		$capture('final', $fresh);
		same(3, FragmentExtractor::$calls, 'A failed extraction releases the fill lock');
		same('canonical:final', $store->read('Argument', $variant, $identity)['entry']['body'], 'Subsequent capture can publish');
		// A normal debate/nonargument response must not load page metadata or HTML.
		$output = new class($context) {
			public int $htmlReads = 0;
			public function __construct(private $context) {}
			public function getContext() { return $this->context; }
			public function getTitle(): Title { return $this->context->getTitle(); }
			public function getHTML(): string { $this->htmlReads++; return 'output'; }
		};
		$candidate = static function (array $categories, bool $cacheable = true): object {
			return new class($categories, $cacheable) {
				public function __construct(private array $categories, private bool $cacheable) {}
				public function isCacheable(): bool { return $this->cacheable; }
				public function getCategoryNames(): array { return $this->categories; }
				public function getCacheRevisionId(): int { return 11; }
				public function expired($touched): bool { return false; }
				public function getCacheTime(): int { return time(); }
				public function getCacheExpiry(): int { return 300; }
			};
		};
		MediaWikiServices::$pageLoads = 0;
		ReadingHooks::onBeforePageDisplay($output, null);
		ReadingHooks::onOutputPageParserOutput($output, $candidate(['Debates']));
		ReadingHooks::onOutputPageParserOutput($output, $candidate(['Arguments'], false));
		ReadingHooks::onBeforePageDisplay($output, null);
		same(0, MediaWikiServices::$pageLoads, 'Absent, nonargument and uncacheable candidates need no page lookup');
		same(0, $output->htmlReads, 'Rejected candidates never fetch HTML');
		ReadingHooks::onOutputPageParserOutput($output, $candidate(['Arguments']));
		ReadingHooks::onOutputPageParserOutput($output, $candidate(['Arguments']));
		ReadingHooks::onBeforePageDisplay($output, null);
		same(1, MediaWikiServices::$pageLoads, 'A valid candidate loads page metadata once');
		same(1, $output->htmlReads, 'A valid candidate snapshots HTML once');
		$pending = (new ReflectionProperty(ReadingHooks::class, 'pending'))->getValue();
		check($pending instanceof WeakMap && count($pending) === 1, 'Pending capture is scoped to the output object');
		unset($output);
		same(0, count($pending), 'Abandoned output cannot retain pending HTML');
		echo "OK: lazy reading capture, warm hits, stale/private/busy/invalid candidates and output-scoped bookkeeping\n";
	} finally {
		cacheTestCleanup($root);
	}
}
