<?php

namespace MediaWiki\Extension\Wikidebates\Reading;

/** Private local disk store. A page lock serializes publication and invalidation. */
class FragmentStore {
	public const INDIRECT_GENERATION_VERSION = 1;
	private const INTERLANGUAGE_FORMAT = 'WikidebatesInterlanguageReading-1';
	private string $root;
	private string $wiki;
	private int $ttl;
	private int $maxBytes;

	public function __construct(string $directory, string $wiki, int $ttl, int $maxBytes) {
		$directory = realpath($directory) ?: '';
		if (!is_dir($directory) || !is_writable($directory) || $ttl < 0 || $maxBytes < 512) {
			throw new \RuntimeException('Cache directory or limits are not usable');
		}
		$this->root = rtrim($directory, '/') . '/' . hash('sha256', $wiki);
		$this->wiki = $wiki;
		$this->ttl = $ttl;
		$this->maxBytes = $maxBytes;
	}

	/** A zero TTL leaves cached fragments valid until a page invalidation. */
	private function expiresAt(int $created): int {
		return $this->ttl === 0 || $created >= PHP_INT_MAX - $this->ttl
			? PHP_INT_MAX : $created + $this->ttl;
	}

	private function pageDirectory(string $page, bool $create = true): string {
		$key = hash('sha256', $page);
		$dir = $this->root . '/' . substr($key, 0, 2) . '/' . $key;
		if ($create && !is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
			throw new \RuntimeException('Cannot create a page cache directory');
		}
		return $dir;
	}

	private function lock(string $dir, string $name, int $mode) {
		$handle = @fopen($dir . '/' . $name, 'c');
		if (!$handle || !@flock($handle, $mode)) {
			if ($handle) { fclose($handle); }
			return false;
		}
		return $handle;
	}

	/** Read just the generation, under the same lock as a normal cache snapshot. */
	public function generation(string $page): string {
		return $this->snapshot($page, null, [])['generation'];
	}

	/** @return array{generation:string,entry:?array} */
	public function read(string $page, string $variant, array $identity): array {
		return $this->snapshot($page, $variant, $identity);
	}

	/** @return array{generation:string,entry:?array} */
	private function snapshot(string $page, ?string $variant, array $identity): array {
		$dir = $this->pageDirectory($page);
		$lock = $this->lock($dir, 'page.lock', LOCK_SH);
		if (!$lock) { throw new \RuntimeException('Cannot lock page cache'); }
		try {
			$generation = @file_get_contents($dir . '/generation');
			if (!$generation) {
				// Never upgrade a shared lock in place: concurrent initializers must
				// release it, acquire the writer lock and re-read the generation.
				fclose($lock);
				$lock = $this->lock($dir, 'page.lock', LOCK_EX);
				if (!$lock) { throw new \RuntimeException('Cannot initialize page cache'); }
				$generation = @file_get_contents($dir . '/generation');
				if (!$generation) {
					$generation = bin2hex(random_bytes(16));
					if (@file_put_contents($dir . '/generation', $generation) !== strlen($generation)) {
						throw new \RuntimeException('Cannot initialize cache generation');
					}
				}
				// Initialization is rare; keep this exclusive snapshot through the
				// read. All subsequent reads can share the page lock.
			}
			if ($variant === null) { return ['generation' => $generation, 'entry' => null]; }
			$path = $dir . '/' . hash('sha256', $variant) . '.cache';
			$entry = $this->validatedEntry($path, $generation, $identity);
			return ['generation' => $generation, 'entry' => $entry];
		} finally { if (is_resource($lock)) { fclose($lock); } }
	}

	/** Existing snapshot only: never create a directory, lock or generation. */
	public function readExisting(string $page, string $variant, array $identity, bool $replacement = false): ?array {
		$dir = $this->pageDirectory($page, false);
		$lock = @fopen($dir . '/page.lock', 'r');
		if (!$lock) { return null; }
		try {
			if (!@flock($lock, LOCK_SH)) { return null; }
			$generation = @file_get_contents($dir . '/generation');
			if (!is_string($generation) || !preg_match('/\\A[a-f0-9]{32}\\z/D', $generation)) { return null; }
			return $this->validatedEntry(self::variantPath($dir, $variant, $replacement), $generation, $identity);
		} finally { fclose($lock); }
	}

	/**
	 * Non-mutating lookup of an ORIGINAL sealed reviewed snapshot.
	 * This returns a candidate, not an authorized hit. The caller must
	 * authenticate its MAC and prove the current subject, request/profile,
	 * security compatibility and source visibility before serving it.
	 * Never use a candidate as proof for a new publication.
	 */
	public function readSealedCandidate(string $page, string $variant, bool $allowIndirect = false,
		bool $replacement = false): ?array {
		$dir = $this->pageDirectory($page, false);
		$lock = @fopen($dir . '/page.lock', 'r');
		if (!$lock) { return null; }
		try {
			if (!@flock($lock, LOCK_SH)) { return null; }
			$generation = @file_get_contents($dir . '/generation');
			if (!is_string($generation) || !preg_match('/\A[a-f0-9]{32}\z/D', $generation)) { return null; }
			$entry = $this->decode(self::variantPath($dir, $variant, $replacement));
			return $this->validatedSealedCandidate($entry, $generation,
				$allowIndirect ? $this->retainedGeneration($dir, $generation) : null);
		} finally { fclose($lock); }
	}

	private static function supportedSeal(mixed $seal): bool {
		return is_array($seal) && is_string($seal['mac'] ?? null) &&
			preg_match('/\A[a-f0-9]{64}\z/D', $seal['mac']) &&
			(($seal['version'] ?? null) === 1 && count($seal) === 2 ||
				in_array($seal['version'] ?? null, [2, 3], true) &&
				count($seal) === (($seal['version'] ?? null) === 2 ? 3 : 4) &&
				(($seal['version'] ?? null) === 2 || is_array($seal['transclusions'] ?? null)) &&
				is_string($seal['security_epoch'] ?? null) && preg_match('/\A[a-f0-9]{64}\z/D', $seal['security_epoch']));
	}

	/** Shared with the pinned, non-blocking passive coverage reader. */
	private function validatedSealedCandidate(?array $entry, string $generation, ?string $retainedGeneration = null): ?array {
		$identity = $entry['identity'] ?? null;
		$seal = $entry['retention'] ?? null;
		$metadata = $entry['metadata'] ?? null;
		if (!is_array($identity) || ($identity['format'] ?? null) !== 5 ||
			!is_string($identity['graphContract'] ?? null) ||
			!self::supportedSeal($seal) ||
			!is_array($metadata)) {
			return null;
		}
		$direct = $metadata['_graph_cache'] ?? null;
		$derived = $metadata['_graph_html'] ?? null;
		$stamp = $derived === null ? $direct : ($direct === null ? ($derived['stamp'] ?? null) : null);
		// Only the Core reader can authenticate and admit an original
		// V3 source-bearing neutral or recent proof.
		$neutral = is_array($stamp) && ($stamp['version'] ?? null) === 2 &&
			($seal['version'] ?? null) === 3 && count($stamp) === 10 &&
			array_key_exists('epoch', $stamp) && $stamp['epoch'] === null &&
			array_key_exists('valid_until', $stamp) && $stamp['valid_until'] === null &&
			array_key_exists('recent_sample', $stamp) && $stamp['recent_sample'] === null &&
			($stamp['nodes'] ?? null) === [] &&
			($stamp['reason'] ?? null) === ($derived === null ? 'wikidebates-current-api-parse' : 'page-view');
		$recent = is_array($stamp) && ($stamp['version'] ?? null) === 2 &&
			($seal['version'] ?? null) === 3 && count($stamp) === 10 &&
			is_int($stamp['epoch'] ?? null) && $stamp['epoch'] > 0 &&
			is_int($stamp['valid_until'] ?? null) && $stamp['valid_until'] > 0 &&
			is_string($stamp['recent_sample'] ?? null) && preg_match('/\A[a-f0-9]{64}\z/D', $stamp['recent_sample']) &&
			is_array($stamp['nodes'] ?? null) && array_is_list($stamp['nodes']) &&
			($stamp['reason'] ?? null) === ($derived === null ? 'wikidebates-current-api-parse' : 'page-view');
		if (!is_array($stamp) || (($stamp['version'] ?? null) !== 3 && !$neutral && !$recent) ||
			!is_int($entry['created'] ?? null) || $entry['created'] < 1 ||
			!is_int($entry['expires'] ?? null) || $entry['expires'] <= max(time(), $entry['created'])) {
			return null;
		}
		// Exact readers keep the current write generation. Only a source-bearing
		// candidate may cross an indirect purge, and its original MAC and live
		// dependencies must still be verified by the caller.
		if ($retainedGeneration !== null && ($seal['version'] ?? null) === 3 &&
			($entry['retained_generation'] ?? $entry['generation'] ?? null) === $retainedGeneration &&
			is_string($entry['generation'] ?? null) && preg_match('/\A[a-f0-9]{32}\z/D', $entry['generation'])) {
			$generation = $entry['generation'];
		}
		return $this->validatedDecodedEntry($entry, $generation, $identity);
	}

	/** All reviewed API proof formats and derived HTML retain source expiry. */
	private static function sourceBound(array $metadata): bool {
		// Strict reviewed entries retain their original source deadline.
		// Preserve legacy v1/unreviewed TTL semantics; future reviewed proof
		// versions must not silently lose their independent source deadline.
		$version = is_array($metadata['_graph_cache'] ?? null) ? ($metadata['_graph_cache']['version'] ?? null) : null;
		return isset($metadata['_graph_html']) || (is_int($version) && $version >= 2);
	}

	/** A separate original deadline is structural only; Core authenticates it. */
	private static function validSourceDeadline(array $entry): bool {
		if (!array_key_exists('publication_source_expires', $entry)) { return true; }
		$source = $entry['publication_source_expires'];
		return self::hasPublicationDeadline($entry) && ($entry['retention']['version'] ?? null) === 3 &&
			is_int($source) && is_int($entry['created'] ?? null) && is_int($entry['expires'] ?? null) &&
			$entry['created'] < $source && $source < $entry['expires'] &&
			(!isset($entry['metadata']['_graph_html']) || $entry['metadata']['_graph_html']['expires'] === $source);
	}

	/** Structural disk classification only; FragmentService authenticates the seal. */
	private static function hasPublicationDeadline(?array $entry): bool {
		$seal = $entry['retention'] ?? null;
		return ($entry['identity']['format'] ?? null) === 5 &&
			is_string($entry['identity']['graphContract'] ?? null) &&
			is_array($entry['metadata'] ?? null) && self::sourceBound($entry['metadata']) &&
			self::supportedSeal($seal) && in_array($seal['version'], [2, 3], true);
	}

	private function validatedEntry(string $path, string $generation, array $identity): ?array {
		return $this->validatedDecodedEntry($this->decode($path), $generation, $identity);
	}

	private function validatedDecodedEntry(?array $entry, string $generation, array $identity): ?array {
		if (!$entry || ($entry['identity']['format'] ?? null) === self::INTERLANGUAGE_FORMAT ||
			array_key_exists('_interlanguage_html', (array)($entry['metadata'] ?? [])) ||
			!self::validSourceDeadline($entry) || ($entry['generation'] ?? null) !== $generation ||
			($entry['identity'] ?? null) !== $identity ||
			(!is_int($entry['expires'] ?? null) || !is_int($entry['created'] ?? null) ||
				(!self::hasPublicationDeadline($entry) && $this->ttl > 0 && $this->expiresAt($entry['created']) <= time())) ||
			!is_string($entry['body'] ?? null) || !is_array($entry['metadata'] ?? null)) {
			$entry = null;
		}
		if ($entry && self::sourceBound($entry['metadata']) && $entry['expires'] <= time()) {
			$entry = null;
		}
		return $entry;
	}

	private function decode(string $path): ?array {
		clearstatcache(true, $path);
		if (!is_file($path) || filesize($path) > $this->maxBytes * 2) { return null; }
		$compressed = @file_get_contents($path);
		$data = $compressed === false ? false : @gzdecode($compressed, $this->maxBytes * 2);
		$entry = $data === false ? null : json_decode($data, true);
		return is_array($entry) ? $entry : null;
	}

	/** Only one request per page may fill a cache. Other requests render normally. */
	public function startFill(string $page) {
		return $this->lock($this->pageDirectory($page), 'fill.lock', LOCK_EX | LOCK_NB);
	}

	public function publish(string $page, string $variant, array $identity, string $generation,
		string $body, array $metadata, int $expires, ?callable $sealRetention = null, bool $independentDeadline = false,
		bool $replacement = false): bool {
		if (($identity['format'] ?? null) === self::INTERLANGUAGE_FORMAT || array_key_exists('_interlanguage_html', $metadata)) {
			return false;
		}
		$created = time();
		if (strlen($body) > $this->maxBytes || $expires <= $created) { return false; }
		$fileExpires = $this->expiresAt($created);
		$sourceBound = self::sourceBound($metadata);
		$deadline = $sourceBound ? min($expires, $fileExpires) : $fileExpires;
		$separate = $sourceBound && $independentDeadline && $sealRetention !== null && $fileExpires > $expires;
		$entry = ['generation' => $generation, 'identity' => $identity, 'created' => $created,
			'expires' => $separate ? $fileExpires : $deadline, 'body' => $body, 'metadata' => $metadata];
		if ($separate) { $entry['publication_source_expires'] = $expires; }
		$dir = $this->pageDirectory($page);
		$retainedGeneration = $this->retainedGeneration($dir, $generation);
		if ($sealRetention !== null) {
			if ($retainedGeneration !== $generation) {
				$entry['retained_generation'] = $retainedGeneration;
			}
			// Bind both actual original deadlines. No second signature.
			$seal = $sealRetention($entry);
			if ($seal !== null) {
				if (!is_array($seal) || !self::sourceBound($metadata)) { return false; }
				$entry['retention'] = $seal;
			} elseif ($separate) {
				unset($entry['publication_source_expires']);
				$entry['expires'] = $deadline;
			}
		}
		if (!self::validSourceDeadline($entry) || ($replacement &&
			(!self::supportedSeal($entry['retention'] ?? null) || ($entry['retention']['version'] ?? null) !== 3))) {
			return false;
		}
		// Serialization, compression and the private temporary write must not
		// block readers. Recheck generation and expiry under the publication lock.
		$json = json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		if ($json === false || strlen($json) > $this->maxBytes * 2) { return false; }
		$payload = gzencode($json, 3);
		if ($payload === false) { return false; }
		$temp = null;
		$lock = false;
		try {
			$temp = @tempnam($dir, '.write-');
			if (!$temp || dirname($temp) !== $dir || @file_put_contents($temp, $payload) !== strlen($payload)) { return false; }
			if (!@chmod($temp, 0600)) { return false; }
			// Only a pruning hint. Reads always validate the payload and identity.
			if (($this->ttl > 0 || self::sourceBound($metadata)) && $entry['expires'] !== PHP_INT_MAX) {
				@touch($temp, $entry['expires']);
			}
			$lock = $this->lock($dir, 'page.lock', LOCK_EX);
			if (!$lock || @file_get_contents($dir . '/generation') !== $generation ||
				$this->retainedGeneration($dir, $generation) !== $retainedGeneration || $entry['expires'] <= time() ||
				($sourceBound && $expires <= time())) { return false; }
			$path = self::variantPath($dir, $variant, $replacement);
			if ($replacement) {
				// The second slot cannot initialize or replace an original. Its
				// own living sealed bytes are immutable even if replay refuses.
				$original = $this->decode(self::variantPath($dir, $variant));
				$second = $this->decode($path);
				if ($this->validatedSealedCandidate($original, $generation, $retainedGeneration) === null ||
					(self::supportedSeal($second['retention'] ?? null) &&
						is_int($second['expires'] ?? null) && $second['expires'] > time())) {
					return false;
				}
			}
			$published = @rename($temp, $path);
			if ($published) { @touch($dir . '/known'); }
			return $published;
		} finally {
			if ($temp && is_file($temp)) { @unlink($temp); }
			if (is_resource($lock)) { fclose($lock); }
		}
	}

	/** A bounded ordinary second slot, never the independent pair representation. */
	private static function variantPath(string $dir, string $variant, bool $replacement = false): string {
		return $dir . '/' . hash('sha256', $variant) . ($replacement ? '.replacement.cache' : '.cache');
	}

	/** Distinct suffix, but the same page lock and invalidation domain. */
	private static function interlanguagePath(string $dir, string $variant): string {
		return $dir . '/' . hash('sha256', $variant) . '.interlanguage.cache';
	}

	private static function validGeneration(mixed $generation): bool {
		return is_string($generation) && preg_match('/\A[a-f0-9]{32}\z/D', $generation) === 1;
	}

	private function validInterlanguageEntry(?array $entry, string $page, string $variant): bool {
		return $entry !== null && ($entry['identity']['format'] ?? null) === self::INTERLANGUAGE_FORMAT &&
			self::supportedSeal($entry['retention'] ?? null) && $entry['retention']['version'] === 3 &&
			InterlanguageReadingEnvelope::validStorageShape($entry, $this->wiki, $page, $variant);
	}

	/**
	 * Original candidate only, never a HIT. Read no HTML source, create
	 * nothing, and capture the live write generation under the page lock.
	 * The caller still owes authentication, live pair/profile/permissions
	 * and final generation checks under both visibility leases.
	 */
	public function readInterlanguageSnapshot(string $page, string $variant, array $identity): ?array {
		if (!InterlanguageReadingEnvelope::validIdentity($identity) || $variant === '') { return null; }
		$dir = $this->pageDirectory($page, false);
		$lock = @fopen($dir . '/page.lock', 'r');
		if (!$lock) { return null; }
		try {
			if (!@flock($lock, LOCK_SH | LOCK_NB)) { return null; }
			$generation = @file_get_contents($dir . '/generation');
			if (!self::validGeneration($generation)) { return null; }
			$entry = $this->decode(self::interlanguagePath($dir, $variant));
			if (!$this->validInterlanguageEntry($entry, $page, $variant) ||
				array_replace($entry['identity'], ['touched' => $identity['touched']]) !== $identity ||
				$entry['retained_generation'] !== $this->retainedGeneration($dir, $generation)) {
				return null;
			}
			return ['entry' => $entry, 'generation' => $generation];
		} finally { fclose($lock); }
	}

	/**
	 * Final short handoff, after all live checks, while the caller retains
	 * both visibility leases. No SQL, DOM, transport or other Store lock
	 * in the callback. Its exception propagates, never authorizes fallback.
	 */
	public function withInterlanguageGeneration(string $page, string $generation, string $retained,
		callable $handoff): bool {
		if (!self::validGeneration($generation) || !self::validGeneration($retained)) { return false; }
		$dir = $this->pageDirectory($page, false);
		$lock = @fopen($dir . '/page.lock', 'r');
		if (!$lock) { return false; }
		try {
			if (!@flock($lock, LOCK_SH | LOCK_NB) ||
				@file_get_contents($dir . '/generation') !== $generation ||
				$this->retainedGeneration($dir, $generation) !== $retained) { return false; }
			return $handoff() === true;
		} finally { fclose($lock); }
	}

	/**
	 * New derivative only. The trusted producer owns the fill lock,
	 * authenticates its durable HTML source, and retains both visibility
	 * leases throughout extraction, sealing and this call. commitScope
	 * must synchronously recheck the source admission and invoke the
	 * supplied one-shot commit under the source Store generation fence.
	 * Lock order is HTML then Reading; the commit takes a nonblocking
	 * Reading page lock and performs no SQL, DOM, compression or transport.
	 * Never call with a historical fragment or a synthetic HTML proof.
	 */
	public function publishInterlanguageCandidate(string $page, string $variant, array $identity,
		string $generation, string $body, array $metadata, callable $sealRetention,
		callable $commitScope): bool {
		$created = time();
		$sourceDeadline = $metadata['_interlanguage_html']['file_expires'] ?? null;
		if (!InterlanguageReadingEnvelope::validIdentity($identity) || !self::validGeneration($generation) ||
			$variant === '' || $body === '' || strlen($body) > $this->maxBytes ||
			!is_int($sourceDeadline) || $sourceDeadline <= $created) { return false; }
		$dir = $this->pageDirectory($page, false);
		// Generation is initialized explicitly by the trusted fill caller.
		$readLock = @fopen($dir . '/page.lock', 'r');
		if (!$readLock) { return false; }
		try {
			if (!@flock($readLock, LOCK_SH | LOCK_NB) ||
				@file_get_contents($dir . '/generation') !== $generation) { return false; }
			$retained = $this->retainedGeneration($dir, $generation);
		} finally { fclose($readLock); }
		$entry = ['generation' => $generation, 'retained_generation' => $retained,
			'identity' => $identity, 'created' => $created,
			'expires' => min($sourceDeadline, $this->expiresAt($created)),
			'variant' => $variant, 'body' => $body, 'metadata' => $metadata];
		if (!InterlanguageReadingEnvelope::validStorageShape($entry, $this->wiki, $page, $variant)) { return false; }
		$entry['retention'] = $sealRetention($entry);
		if (!$this->validInterlanguageEntry($entry, $page, $variant)) { return false; }
		$json = json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		if ($json === false || strlen($json) > $this->maxBytes * 2) { return false; }
		$payload = gzencode($json, 3);
		if ($payload === false) { return false; }
		$temp = @tempnam($dir, '.write-');
		if (!$temp || dirname($temp) !== $dir) {
			if ($temp) { @unlink($temp); }
			return false;
		}
		$active = true;
		$used = false;
		$published = false;
		try {
			if (@file_put_contents($temp, $payload) !== strlen($payload) || !@chmod($temp, 0600)) { return false; }
			if ($entry['expires'] !== PHP_INT_MAX) { @touch($temp, $entry['expires']); }
			$commit = function () use ($dir, $page, $variant, $generation, $retained, $entry, $temp,
				&$active, &$used, &$published): bool {
				if (!$active || $used) { return false; }
				$used = true;
				$lock = @fopen($dir . '/page.lock', 'r');
				if (!$lock) { return false; }
				try {
					if (!@flock($lock, LOCK_EX | LOCK_NB) ||
						@file_get_contents($dir . '/generation') !== $generation ||
						$this->retainedGeneration($dir, $generation) !== $retained ||
						$entry['expires'] <= time()) { return false; }
					$published = @rename($temp, self::interlanguagePath($dir, $variant));
					if ($published) { @touch($dir . '/known'); }
					return $published;
				} finally { fclose($lock); }
			};
			$commitScope($commit);
			return $published;
		} finally {
			$active = false;
			if (is_file($temp)) { @unlink($temp); }
		}
	}

	public function known(string $page): bool {
		return is_file($this->pageDirectory($page, false) . '/known');
	}

	/** The retained generation is scoped to the current write generation. */
	private function retainedGeneration(string $dir, string $generation): string {
		$record = @file_get_contents($dir . '/retained-generation');
		if (is_string($record) && preg_match('/\A([a-f0-9]{32}):([a-f0-9]{32})\z/D', $record, $parts) &&
			$parts[1] === $generation) {
			return $parts[2];
		}
		return $generation;
	}

	/**
	 * Fence every in-flight publication, without modifying a payload.
	 * Only a reviewed caller with complete source visibility and explicit
	 * hard event handlers may choose this operation instead of invalidate().
	 */
	public function invalidateIndirect(string $page): void {
		$dir = $this->pageDirectory($page, false);
		clearstatcache(true, $dir);
		if (!is_dir($dir)) { return; }
		$lock = $this->lock($dir, 'page.lock', LOCK_EX);
		if (!$lock) { throw new \RuntimeException('Cannot lock indirect invalidation'); }
		try {
			$current = @file_get_contents($dir . '/generation');
			$next = bin2hex(random_bytes(16));
			$retained = is_string($current) && preg_match('/\A[a-f0-9]{32}\z/D', $current)
				? $this->retainedGeneration($dir, $current) : $next;
			$record = $next . ':' . $retained;
			if (@file_put_contents($dir . '/retained-generation', $record) !== strlen($record) ||
				@file_put_contents($dir . '/generation', $next) !== strlen($next)) {
				throw new \RuntimeException('Cannot fence indirect invalidation');
			}
		} finally { fclose($lock); }
	}

	public function invalidate(string $page): void {
		$dir = $this->pageDirectory($page, false);
		// A writer creates this directory before taking its generation snapshot.
		// Never remove directories/lock files: existing writers share this lock.
		clearstatcache(true, $dir);
		if (!is_dir($dir)) { return; }
		$lock = $this->lock($dir, 'page.lock', LOCK_EX);
		if (!$lock) { throw new \RuntimeException('Cannot lock page invalidation'); }
		try {
			// Keep lock files: unlinking an active lock would create two lock domains.
			$next = bin2hex(random_bytes(16));
			if (@file_put_contents($dir . '/generation', $next) !== strlen($next)) {
				throw new \RuntimeException('Cannot advance cache generation');
			}
			foreach (glob($dir . '/*.cache') as $path) { @unlink($path); }
		} finally { fclose($lock); }
	}

	/** Stream the private cache tree without building an unbounded glob array. */
	private function cachedPageDirectories(): \Generator {
		if (!is_dir($this->root)) { return; }
		foreach (new \FilesystemIterator($this->root, \FilesystemIterator::SKIP_DOTS) as $prefix) {
			if (!$prefix->isDir() || $prefix->isLink()) { continue; }
			foreach (new \FilesystemIterator($prefix->getPathname(), \FilesystemIterator::SKIP_DOTS) as $page) {
				if ($page->isDir() && !$page->isLink() && is_file($page->getPathname() . '/generation')) {
					yield $page->getPathname();
				}
			}
		}
	}

	public function prune(bool $reviewedWhenUnlimited = false): int {
		// Preserve the legacy unlimited-TTL no-op by default. An explicit
		// reviewed cleanup checks proof-bearing fragments even at TTL=0.
		if ($this->ttl === 0 && !$reviewedWhenUnlimited) { return 0; }
		$count = 0;
		$now = time();
		foreach ($this->cachedPageDirectories() as $dir) {
			$lock = $this->lock($dir, 'page.lock', LOCK_EX | LOCK_NB);
			if (!$lock) { continue; }
			try {
				foreach (new \FilesystemIterator($dir, \FilesystemIterator::SKIP_DOTS) as $file) {
					if (!$file->isFile() || $file->isLink() || $file->getExtension() !== 'cache') { continue; }
					$path = $file->getPathname();
					// The separate representation keeps its original deadline
					// even when the ordinary TTL changes. Never migrate its mtime.
					if (str_ends_with($path, '.interlanguage.cache')) {
						$pairEntry = $this->decode($path);
						$title = $pairEntry['metadata']['title'] ?? null;
						$variant = $pairEntry['variant'] ?? null;
						if (!is_string($title) || !is_string($variant) ||
							$this->pageDirectory(str_replace(' ', '_', $title), false) !== $dir ||
							self::interlanguagePath($dir, $variant) !== $path ||
							!$this->validInterlanguageEntry($pairEntry, str_replace(' ', '_', $title), $variant)) {
							$count += (int)@unlink($path);
						}
						continue;
					}
					clearstatcache(true, $path);
					$modified = @filemtime($path);
					if (!$reviewedWhenUnlimited && $modified !== false && $modified > $now &&
						$modified <= $this->expiresAt($now)) {
						continue;
					}
					$entry = $this->decode($path);
					$derived = isset($entry['metadata']['_graph_html']);
					$sourceBound = is_array($entry['metadata'] ?? null) && self::sourceBound($entry['metadata']);
					if ($this->ttl === 0 && !$sourceBound) {
						// Do not classify legacy or unreadable data as source-bound.
						continue;
					}
					$expires = is_int($entry['expires'] ?? null) && is_int($entry['created'] ?? null)
						? $this->expiresAt($entry['created']) : 0;
					if ($sourceBound) {
						$expires = is_int($entry['expires'] ?? null) && $expires !== 0
							? (self::hasPublicationDeadline($entry) ? $entry['expires'] : min($expires, $entry['expires'])) : 0;
					}
					if (is_array($entry) && !self::validSourceDeadline($entry)) {
						$expires = 0;
					} elseif ($derived && !isset($entry['publication_source_expires'])) {
						$sourceExpiry = $entry['metadata']['_graph_html']['expires'] ?? null;
						$expires = is_int($sourceExpiry) && is_int($entry['expires'] ?? null)
							? min($expires, $sourceExpiry, $entry['expires']) : 0;
					}
					if ($expires <= $now) {
						$count += (int)@unlink($path);
					} elseif (!$sourceBound && $expires !== PHP_INT_MAX && $modified !== $expires) {
						// Keep the legacy mtime migration, never touch a reviewed payload.
						@touch($path, $expires);
					}
				}
			} finally { fclose($lock); }
		}
		return $count;
	}
}
