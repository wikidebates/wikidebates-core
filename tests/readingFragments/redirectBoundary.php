<?php

namespace MediaWiki\Context {
	interface IContextSource {}
	class DerivativeContext {
		public function __construct($context) { throw new \ParserFallback(); }
	}
}
namespace MediaWiki\Revision {
	class RevisionRecord {
		public const DELETED_TEXT = 1;
		public function __construct(private string $name) {}
		public function userCan($field, $authority): bool { return $this->name !== $authority->hidden; }
	}
}
namespace MediaWiki\Title {
	class Title {
		public static array $links = [];
		public function __construct(public string $name) {}
		public static function newFromText($name): self { return new self($name); }
		public function canExist(): bool { return true; }
		public function isRedirect(): bool { return isset(self::$links[$this->name]); }
		public function getPrefixedDBkey(): string { return $this->name; }
		public function getInterwiki(): string { return ''; }
	}
}
namespace MediaWiki {
	use MediaWiki\Title\Title;
	use MediaWiki\Revision\RevisionRecord;
	class MediaWikiServices {
		public static array $loaded = [];
		public static function getInstance(): self { return new self; }
		public function getWikiPageFactory(): self { return $this; }
		public function newFromTitle(Title $title): object {
			self::$loaded[] = $title->name;
			return new class($title) {
				public function __construct(private Title $title) {}
				public function getRevisionRecord(): RevisionRecord { return new RevisionRecord($this->title->name); }
				public function getRedirectTarget(): Title { return new Title(Title::$links[$this->title->name]); }
			};
		}
	}
}
namespace {
	use MediaWiki\Context\IContextSource;
	use MediaWiki\Extension\Wikidebates\Reading\FragmentService;
	use MediaWiki\MediaWikiServices;
	use MediaWiki\Title\Title;

	require dirname(__DIR__) . '/bootstrap.php';

	class ParserFallback extends \RuntimeException {}
	class CachePath extends \RuntimeException {}
	class PermissionsError extends \RuntimeException {}

	// Stop at the cache or parser boundary, before either performs I/O.
	// This isolates redirect traversal and authorization from the storage tests.
	foreach ([0, 9, 10, 11, 'cycle', 'denied', 'hidden'] as $case) {
		$hops = is_int($case) ? $case : 10;
		Title::$links = [];
		for ($i = 0; $i < $hops; $i++) {
			Title::$links['P' . $i] = 'P' . ($i + 1);
		}
		if ($case === 'cycle') { Title::$links['P2'] = 'P0'; }
		MediaWikiServices::$loaded = [];
		$context = new class($case) implements IContextSource {
			public array $checked = [];
			public string $hidden;
			public function __construct(private int|string $case) {
				$this->hidden = $case === 'hidden' ? 'P10' : '';
			}
			public function getAuthority(): self { return $this; }
			public function authorizeRead($right, Title $title): bool {
				$this->checked[] = $title->name;
				return $this->case !== 'denied' || $title->name !== 'P10';
			}
			public function getConfig() { throw new CachePath(); }
		};
		$expected = match ($case) {
			11, 'cycle', 'hidden' => ParserFallback::class,
			'denied' => PermissionsError::class,
			default => CachePath::class
		};
		try {
			FragmentService::read($context, 'P0', 'vector');
			throw new \RuntimeException('Expected a traversal boundary');
		} catch (ParserFallback|CachePath|PermissionsError $e) {
			same($expected, get_class($e), 'Expected redirect outcome: ' . $case);
		}
		$last = $case === 'cycle' ? 2 : min($hops, 10);
		$expectedChecks = array_map(static fn($i) => 'P' . $i, range(0, $last));
		if ($case === 'cycle') { $expectedChecks[] = 'P0'; }
		same($expectedChecks, $context->checked, 'Every visited title is authorized: ' . $case);
		$expectedLoads = $expectedChecks;
		if ($case === 'denied') { array_pop($expectedLoads); }
		same($expectedLoads, MediaWikiServices::$loaded, 'No page load before authorization: ' . $case);
	}
	echo "OK: reading redirect boundaries, cycles, authorization and hidden revisions\n";
}
