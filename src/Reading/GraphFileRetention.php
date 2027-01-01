<?php

namespace MediaWiki\Extension\Wikidebates\Reading;

use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReadReview;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRenderCache;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;
use MediaWiki\WikiMap\WikiMap;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\ILoadBalancer;

/**
 * An optional, separate admission rule for an existing anonymous file only.
 *
 * The caller must already have checked the stored identity (including touched,
 * generation, epochs and request/profile), expiry, private-store integrity and
 * the original strict publication provenance. This class never certifies a
 * render, renews a lifetime, changes a file, or authorizes ParserCache.
 *
 * A complete closed reverse witness can describe older public relationships.
 * Retain those bytes when the subject is unchanged and the original source
 * revisions remain public. Do not compare the parents' latest revisions,
 * names or current adjacency with the saved editorial witness. The current
 * reviewed contract and live fence remain security/revocation requirements.
 * Opt-in cross-release replay additionally requires an independent original
 * publication security epoch (or explicit V1 source migration approval).
 * Other dependency invalidation and strict publication stay unchanged.
 */
final class GraphFileRetention {
	public const CONFIG = 'WikidebatesNativeGraphParentFileRetention';
	private const MAX_NODES = 2000;

	/**
	 * Called only for a NEW publication, after the store has computed its
	 * final deadline. Fresh publication needs strict provenance; the separately
	 * authenticated RetainedHtmlReadingSource may seal a new derived fragment.
	 * Never renew or re-sign the existing source entry.
	 * An installation without an adequate key stays strict-only.
	 */
	public static function publicationSeal( array $entry, string $kind, string $page,
		string $variant, ?array $sources = null, ?LiteralArgumentFilePublication $classPublication = null ): ?array {
		try {
			$config = MediaWikiServices::getInstance()->getMainConfig();
			$stamp = self::entryStamp( $entry, $kind );
			if ( $config->get( self::CONFIG ) !== true ||
				$config->get( GraphHtmlCache::CONFIG ) !== true || !GraphRenderCache::enabled() ||
				array_key_exists( 'retention', $entry ) ) {
				return null;
			}
			if (array_key_exists('publication_source_expires', $entry) &&
				(!FileReplayPolicy::independentDeadlineEnabled() || $sources === null ||
					(FileReplayPolicy::sourceDeadline($entry) ?? 0) <= time())) {
				return null;
			}
			$review = FileReplayPolicy::forSubject( $config->get( FileReplayPolicy::CONFIG ),
				$page, $entry['identity'] ?? [] );
			$securityEpoch = FileReplayPolicy::epoch( $review );
			// A class proof is a new publication authority only outside the
			// existing pilot/global policy. An unsupported output stays strict.
			if ( $review === false && $classPublication !== null ) {
				$securityEpoch = $classPublication->epochForEntry( $config, $entry, $kind, $page, $sources );
			}
			if ( $review !== false && $securityEpoch === null ) { return null; }
			if ( $securityEpoch !== null && $kind === 'html' &&
				( !defined( \MediaWiki\Extension\MinervaFileCache\Store::class . '::REPLAY_SEAL_VERSION' ) ||
					constant( \MediaWiki\Extension\MinervaFileCache\Store::class . '::REPLAY_SEAL_VERSION' ) !== 2 ) ) {
				return null;
			}
			// New source-bearing seals are separate from v1/v2. Never infer
			// historical template revisions from a current parser or SQL graph.
			if ( $securityEpoch === null || ( $kind === 'html' &&
				( !defined( \MediaWiki\Extension\MinervaFileCache\Store::class . '::SOURCE_SEAL_VERSION' ) ||
					constant( \MediaWiki\Extension\MinervaFileCache\Store::class . '::SOURCE_SEAL_VERSION' ) !== 3 ) ) ) {
				$sources = null;
			}
			// A new independently approved publication must not downgrade
			// incomplete original sources to a cross-release V2 seal.
			// Previously published V1/V2 envelopes keep their reviewed reader.
			if ( $securityEpoch !== null && $sources === null ) { return null; }
			// The older seal versions remain restricted to closed reverse proofs.
			// Neutral HTML and Reading require a new original source witness.
			$neutralReason = $stamp['reason'] ?? null;
			$neutral = $sources !== null && self::neutralStamp( $stamp, $neutralReason ) &&
				( $kind === 'reading' || ( $kind === 'html' && $neutralReason === 'page-view' ) );
			$recent = $sources !== null && self::recentStamp( $stamp, $neutralReason, $sources ) &&
				( $kind === 'reading' || ( $kind === 'html' && $neutralReason === 'page-view' ) );
			if ( ( $stamp['version'] ?? null ) !== GraphRenderCache::REVERSE_PROOF_VERSION && !$neutral && !$recent ) {
				return null;
			}
			if ( $sources !== null && !FileTransclusionWitness::stillPublic( $sources ) ) {
				return null;
			}
			return FilePublicationSeal::create( $entry, $kind, WikiMap::getCurrentWikiId(), $page, $variant,
				$config->get( 'SecretKey' ), $securityEpoch, $sources );
		} catch ( \Throwable $error ) {
			return null;
		}
	}

	/** Candidate lookup only; no source read, SQL, or hit authorization. */
	public static function mayReplayCandidate($config, string $page, array $identity): bool {
		return $config->get(self::CONFIG) === true &&
			(FileReplayPolicy::epoch(FileReplayPolicy::forSubject($config->get(FileReplayPolicy::CONFIG),
				$page, $identity)) !== null || LiteralFileReplayReview::readBase($config) !== null);
	}

	/** Authenticate once, then choose the independently approved original epoch. */
	private static function authenticatedReview($config, array $entry, Title $title, array $identity,
		string $kind, string $variant): ?array {
		$page = $title->getPrefixedDBkey();
		if (!FilePublicationSeal::verifies($entry, $kind, WikiMap::getCurrentWikiId(),
			$page, $variant, $config->get('SecretKey'))) { return null; }
		$class = LiteralFileReplayReview::forAuthenticatedEntry($config, $entry, $kind, $title->getNamespace());
		if ($class !== null) { return ['review' => $class, 'class' => true]; }
		$configured = $config->get(FileReplayPolicy::CONFIG);
		return FileReplayPolicy::acceptsSubjectSeal($configured, $entry, $kind, $page, $identity)
			? ['review' => FileReplayPolicy::forSubject($configured, $page, $identity), 'class' => false] : null;
	}

	/** The seal is in the atomic entry, never in the parser proof itself. */
	private static function entryStamp( array $entry, string $kind ): mixed {
		if ( $kind === 'html' ) {
			return $entry['reviewed_proof']['stamp'] ?? null;
		}
		if ( $kind === 'reading' && is_array( $entry['metadata'] ?? null ) ) {
			$direct = $entry['metadata']['_graph_cache'] ?? null;
			$derived = $entry['metadata']['_graph_html'] ?? null;
			return $derived === null ? $direct : ( $direct === null ? ( $derived['stamp'] ?? null ) : null );
		}
		return null;
	}

	/**
	 * The store has already validated identity, generation, TTL and variant.
	 * Legacy unsealed files can only use the original strict admission.
	 * A present but invalid seal is never treated as an unsealed legacy file.
	 *
	 * An actual HTML consumer may supply the synchronous output callback.
	 * Keep the existing security fence held through that callback, not just
	 * through the admission predicate. Observation/derivation callers omit
	 * it and retain the original boolean contract. This is not a new
	 * authorization for any source or mutation outside the existing fence.
	 * Callback exceptions must propagate, never turn partially emitted
	 * output into a cache miss followed by a second response.
	 */
	public static function fileAdmitted( array $entry, mixed $stamp, Title $title, array $identity,
		string $reason, string $kind, string $variant, bool $retain = true,
		?callable $consume = null ): bool {
		$fence = false;
		try {
			try {
				$services = MediaWikiServices::getInstance();
				$config = $services->getMainConfig();
				$fence = FileSecurityFence::acquireForConfig($config);
				if ($fence === false || !self::checkAdmission($entry, $stamp, $title, $identity,
					$reason, $kind, $variant, $retain, $services, $config)) {
					return false;
				}
			} catch ( \Throwable $error ) {
				return false;
			}
			if ($consume !== null) {
				$consume();
			}
			return true;
		} finally { FileSecurityFence::release($fence); }
	}

	/** The caller owns the live fence throughout admission and consumption. */
	private static function checkAdmission( array $entry, mixed $stamp, Title $title, array $identity,
		string $reason, string $kind, string $variant, bool $retain, $services, $config ): bool {
		try {
			$original = $entry['identity'] ?? null;
			if ( !is_int( $entry['expires'] ?? null ) || $entry['expires'] <= time() ||
				!is_array( $original ) || self::entryStamp( $entry, $kind ) !== $stamp ) {
				return false;
			}
			$sealed = array_key_exists( 'retention', $entry );
			$authorization = $sealed ? self::authenticatedReview($config, $entry, $title, $identity, $kind, $variant) : null;
			if ($sealed && $authorization === null) { return false; }
			$review = $authorization['review'] ?? false;
			$class = $authorization['class'] ?? false;
			$sources = null;
			if ( $sealed && ( $entry['retention']['version'] ?? null ) === 3 ) {
				$sources = $entry['retention']['transclusions'] ?? null;
				if ( !FileTransclusionWitness::valid( $sources ) ) { return false; }
			}
			$publicationContract = null;
			$comparison = self::replayComparison($entry, $title, $original, $identity, $kind, $authorization);
			$publicationRevision = ($comparison['revision'] ?? null) !== ($identity['revision'] ?? null)
				? $comparison['revision'] : null;
			if ( $original !== $identity ) {
				if ( !$sealed || !$retain || $config->get( self::CONFIG ) !== true ||
					!FileReplayPolicy::permitsIdentityChange( $review, $original, $comparison, $kind,
						!$class && ( $entry['retention']['version'] ?? null ) === 3 && FileReplayPolicy::indirectEnabled() ) ) {
					return false;
				}
				$field = $kind === 'html' ? 'contract' : 'graphContract';
				$publicationContract = $original[$field];
				$current = GraphReadReview::configuredContract( $services->getContentLanguage()->getCode() );
				if ( $current === null || $identity[$field] !== $current ||
					( $stamp['contract'] ?? null ) !== $publicationContract ) {
					return false;
				}
			}
			$id = (int)$identity['pageid'];
			$revision = (int)$identity['revision'];
			$touched = (string)$identity['touched'];
			// A sealed, opted-in file is a separate cache policy, not a
			// failed ParserCache validation followed by a second validation.
			// Never fall back after a retained-file safety refusal.
			$direct = $sealed && $retain &&
				MediaWikiServices::getInstance()->getMainConfig()->get( self::CONFIG ) === true;
			$neutral = ( $entry['retention']['version'] ?? null ) === 3 &&
				self::neutralStamp( $stamp, $reason ) &&
				( $kind === 'reading' || ( $kind === 'html' && $reason === 'page-view' ) );
			$recent = ( $entry['retention']['version'] ?? null ) === 3 &&
				self::recentStamp( $stamp, $reason, $entry['retention']['transclusions'] ?? null ) &&
				( $kind === 'reading' || ( $kind === 'html' && $reason === 'page-view' ) );
			// Only the explicitly reviewed global, source-bearing policy can
			// replay historical graph bytes independently of editorial repair.
			// Scoped pilot and legacy readers keep their existing fences.
			$durable = $direct && !$class && $sources !== null &&
				FileReplayPolicy::indirectEnabled();
			if (array_key_exists('publication_source_expires', $entry)) {
				$sourceDeadline = FileReplayPolicy::sourceDeadline($entry);
				if ($sourceDeadline === null || !$sealed || ($entry['retention']['version'] ?? null) !== 3 ||
					(!$durable && $sourceDeadline <= time())) {
					return false;
				}
			}
			$admitted = !$direct ?
				( ( $sources === null || FileTransclusionWitness::stillPublic( $sources ) ) &&
					GraphRenderCache::admits( $stamp, $title, $id, $revision, $touched, $reason ) ) :
				( $neutral || $recent ? self::admitsSourceSubject( $stamp, $title, $id, $revision, $touched,
					$reason, $publicationContract, $recent ? $stamp['epoch'] : null, $sources, $durable, $publicationRevision ) :
					self::admitsStamp( $stamp, $title, $id, $revision, $touched, $reason, $publicationContract,
						$sources, $durable, $publicationRevision ) );
			return $admitted && $entry['expires'] > time() &&
				($publicationRevision === null || ProtectionRevision::matches($title, $original, $identity));
		} catch ( \Throwable $error ) {
			return false;
		}
	}

	/**
	 * Protect a same-subject, still-approved original against a replacement
	 * caused only by a failed live admission. This is NOT a read authorization.
	 * The store has already validated generation, variant and original expiry.
	 * No graph/source query for an exact subject: temporary unavailability
	 * and permission refusals must not destroy the authenticated original.
	 * A differing revision requires the narrow native protection proof.
	 */
	public static function preservesOriginal(?array $entry, Title $title, array $identity,
		string $kind, string $variant): bool {
		try {
			$config = MediaWikiServices::getInstance()->getMainConfig();
			if ($entry === null || !self::mayReplayCandidate($config, $title->getPrefixedDBkey(), $identity) ||
				!is_int($entry['expires'] ?? null) || $entry['expires'] <= time() ||
				!is_array($entry['identity'] ?? null)) {
				return false;
			}
			$authorization = self::authenticatedReview($config, $entry, $title, $identity, $kind, $variant);
			return $authorization !== null &&
				FileReplayPolicy::permitsIdentityChange($authorization['review'], $entry['identity'],
					self::replayComparison($entry, $title, $entry['identity'], $identity, $kind, $authorization), $kind,
					!$authorization['class'] && ($entry['retention']['version'] ?? null) === 3 &&
					FileReplayPolicy::indirectEnabled());
		} catch ( \Throwable $error ) {
			return false;
		}
	}

	/**
	 * Normalize only the candidate comparison after authenticating the
	 * original global V3 seal. The original MAC, stamp and current public
	 * identity are never rewritten. Strict, scoped and literal files remain exact.
	 */
	private static function replayComparison(array $entry, Title $title, array $original, array $identity,
		string $kind, ?array $authorization): array {
		if (($original['revision'] ?? null) !== ($identity['revision'] ?? null) &&
			$authorization !== null && !$authorization['class'] &&
			($entry['retention']['version'] ?? null) === 3 && FileReplayPolicy::indirectEnabled() &&
			FileReplayIdentity::sameSubject($identity, $identity, $kind) &&
			FileReplayIdentity::sameSubject($original, array_replace($identity, ['revision' => $original['revision']]), $kind) &&
			ProtectionRevision::matches($title, $original, $identity)) {
			return array_replace($identity, ['revision' => $original['revision']]);
		}
		return $identity;
	}

	/** A complete original graph-independent proof, never an empty graph-dependent witness. */
	private static function neutralStamp( mixed $stamp, mixed $reason ): bool {
		return is_array( $stamp ) && count( $stamp ) === 10 &&
			( $stamp['version'] ?? null ) === GraphRenderCache::PROOF_VERSION &&
			array_key_exists( 'epoch', $stamp ) && $stamp['epoch'] === null &&
			array_key_exists( 'valid_until', $stamp ) && $stamp['valid_until'] === null &&
			array_key_exists( 'recent_sample', $stamp ) && $stamp['recent_sample'] === null &&
			( $stamp['nodes'] ?? null ) === [] &&
			in_array( $reason, [ 'page-view', GraphRenderCache::API_REASON ], true ) &&
			( $stamp['reason'] ?? null ) === $reason;
	}

	/** A recent proof is eligible only with its original complete signed sources.
	 * Do not turn arbitrary graph-dependent V2 or an incomplete mixed proof
	 * into a durable file. Every graph node must be present in the manifest.
	 */
	private static function recentStamp( mixed $stamp, mixed $reason, mixed $sources ): bool {
		if ( !is_array( $stamp ) || count( $stamp ) !== 10 ||
			( $stamp['version'] ?? null ) !== GraphRenderCache::PROOF_VERSION ||
			!in_array( $reason, [ 'page-view', GraphRenderCache::API_REASON ], true ) ||
			( $stamp['reason'] ?? null ) !== $reason ||
			!is_int( $stamp['epoch'] ?? null ) || $stamp['epoch'] < 1 ||
			!is_int( $stamp['valid_until'] ?? null ) || $stamp['valid_until'] < 1 ||
			!is_string( $stamp['recent_sample'] ?? null ) ||
			!preg_match( '/\A[a-f0-9]{64}\z/D', $stamp['recent_sample'] ) ||
			!FileTransclusionWitness::valid( $sources ) ) {
			return false;
		}
		$nodes = ($stamp['nodes'] ?? null) === [] ? [] : self::nodes( $stamp['nodes'] ?? null );
		if ( $nodes === null ) { return false; }
		$original = array_column( $sources, null, 'revision' );
		foreach ( $nodes as $node ) {
			$source = $original[$node['revision']] ?? null;
			if ( $source === null || $source['pageid'] !== $node['id'] ||
				$source['namespace'] !== NS_MAIN || $source['title'] !== $node['title'] ) {
				return false;
			}
		}
		return true;
	}

	/** Only called after authenticating the original V3 seal.
	 * Neutral outputs do not need a graph fence. Recent outputs need a
	 * current clean certified fence, but not a recomputation of the ranking.
	 */
	private static function admitsSourceSubject( array $stamp, Title $title, int $id, int $revision,
		string $touched, string $reason, ?string $publicationContract, ?int $minimumEpoch, array $sources,
		bool $durable = false, ?int $publicationRevision = null ): bool {
		$services = MediaWikiServices::getInstance();
		$language = $services->getContentLanguage()->getCode();
		$contract = GraphReadReview::configuredContract( $language );
		if ( !GraphRenderCache::enabled() || $contract === null ||
			( $stamp['contract'] ?? null ) !== ( $publicationContract ?? $contract ) ||
			( $minimumEpoch === null && !self::neutralStamp( $stamp, $reason ) ) ||
			!$title->canExist() || $title->isExternal() || $id < 1 || $revision < 1 ||
			!preg_match( '/\A[0-9]{14}\z/D', $touched ) ||
			( $stamp['namespace'] ?? null ) !== $title->getNamespace() ||
			( $stamp['title'] ?? null ) !== $title->getDBkey() ||
			( $stamp['revision'] ?? null ) !== ($publicationRevision ?? $revision) ) {
			return false;
		}
		return FileTransclusionWitness::admitsFile( $sources, $title, $id, $revision, $touched,
			$contract, $minimumEpoch, [], $durable, $publicationRevision ) &&
			GraphReadReview::configuredContract( $language ) === $contract;
	}

	/**
	 * Already authenticated interlanguage V3 only, with the fresh positive
	 * foreign pair and both visibility fences checked by its caller.
	 * Reuse the ordinary historical source/subject predicates, without
	 * passing the distinct foreign envelope through ordinary admission.
	 * No recent samples, deployment/contract migration or new signing.
	 */
	public static function admitsAuthenticatedInterlanguage(array $entry, Title $title, array $identity): bool {
		try {
			$config = MediaWikiServices::getInstance()->getMainConfig();
			$original = $entry['identity'] ?? null;
			$stamp = $entry['reviewed_proof']['stamp'] ?? null;
			$sources = $entry['retention']['transclusions'] ?? null;
			$deadline = FileReplayPolicy::sourceDeadline($entry);
			if (!InterlanguageHtmlReplay::durableEnabled($config) ||
				!InterlanguageHtmlReplay::currentContract($config, $identity) ||
				!InterlanguageHtmlEnvelope::durable($entry) ||
				!InterlanguageHtmlEnvelope::identityMatches($original, $identity, true) ||
				($entry['retention']['version'] ?? null) !== 3 ||
				!FileTransclusionWitness::valid($sources) || !is_array($stamp) ||
				$deadline === null || $deadline <= $entry['created'] || $entry['expires'] <= time()) {
				return false;
			}
			return self::admitsInterlanguageHistory($stamp, $title, $identity, $sources, $deadline);
		} catch (\Throwable $error) {
			return false;
		}
	}

	/** Already authenticated Reading descriptor, not a reconstructed HTML envelope. */
	public static function admitsAuthenticatedInterlanguageReading(array $entry, Title $title, array $identity,
		array $sourceCurrent): bool {
		try {
			$config = MediaWikiServices::getInstance()->getMainConfig();
			$descriptor = $entry['metadata']['_interlanguage_html'] ?? null;
			$sources = $entry['retention']['transclusions'] ?? null;
			if (!InterlanguageReadingReplay::enabled($config) ||
				!InterlanguageHtmlReplay::currentContract($config, $sourceCurrent) ||
				!InterlanguageReadingEnvelope::validIdentity($identity) ||
				!is_array($descriptor) ||
				!InterlanguageHtmlEnvelope::identityMatches($descriptor['identity'] ?? null, $sourceCurrent, true) ||
				InterlanguageReadingEnvelope::originalIdentity($identity, $descriptor['identity']) !== $entry['identity'] ||
				($entry['retention']['version'] ?? null) !== 3 || !FileTransclusionWitness::valid($sources) ||
				!is_array($descriptor['stamp'] ?? null) || !is_int($descriptor['source_expires'] ?? null) ||
				$descriptor['source_expires'] <= $descriptor['created'] ||
				$entry['expires'] > $descriptor['file_expires'] || $entry['expires'] <= time()) {
				return false;
			}
			return self::admitsInterlanguageHistory($descriptor['stamp'], $title, $sourceCurrent, $sources,
				$descriptor['source_expires']);
		} catch (\Throwable $error) { return false; }
	}

	/** Same historical predicates for the two already authenticated representations. */
	private static function admitsInterlanguageHistory(array $stamp, Title $title, array $identity,
		array $sources, int $deadline): bool {
		$id = $identity['pageid'];
		$revision = $identity['revision'];
		$touched = $identity['touched'];
		if (self::neutralStamp($stamp, 'page-view')) {
			return self::admitsSourceSubject($stamp, $title, $id, $revision, $touched,
				'page-view', null, null, $sources, true);
		}
		// The strict publication already checked this closed reverse
		// witness while the original source deadline was live.
		return ($stamp['version'] ?? null) === GraphRenderCache::REVERSE_PROOF_VERSION &&
			is_int($stamp['valid_until'] ?? null) && $deadline <= $stamp['valid_until'] &&
			self::admitsStamp($stamp, $title, $id, $revision, $touched,
				'page-view', null, $sources, true);
	}

	/** Existing file replay ONLY; not valid as a new render/source proof. */
	private static function admitsStamp( mixed $stamp, Title $title, int $id, int $revision,
		string $touched, string $reason, ?string $publicationContract = null, ?array $sources = null,
		bool $durable = false, ?int $publicationRevision = null ): bool {
		try {
			$services = MediaWikiServices::getInstance();
			$config = $services->getMainConfig();
			if ( $config->get( self::CONFIG ) !== true ||
				$config->get( GraphHtmlCache::CONFIG ) !== true || !GraphRenderCache::enabled() ||
				!is_array( $stamp ) || count( $stamp ) !== 11 ||
				!$title->canExist() || $title->isExternal() || $title->getNamespace() !== NS_MAIN ||
				$id < 1 || $revision < 1 || !preg_match( '/\A[0-9]{14}\z/D', $touched ) ||
				!in_array( $reason, [ 'page-view', GraphRenderCache::API_REASON ], true ) ||
				( $stamp['version'] ?? null ) !== GraphRenderCache::REVERSE_PROOF_VERSION ||
				( $stamp['namespace'] ?? null ) !== NS_MAIN ||
				( $stamp['title'] ?? null ) !== $title->getDBkey() ||
				( $stamp['revision'] ?? null ) !== ($publicationRevision ?? $revision) ||
				( $stamp['reason'] ?? null ) !== $reason ||
				!is_int( $stamp['epoch'] ?? null ) || $stamp['epoch'] < 1 ||
				!is_int( $stamp['valid_until'] ?? null ) || $stamp['valid_until'] < 1 ||
				!array_key_exists( 'recent_sample', $stamp ) || $stamp['recent_sample'] !== null ||
				!is_string( $stamp['reverse_sha256'] ?? null ) ||
				!preg_match( '/\A[a-f0-9]{64}\z/D', $stamp['reverse_sha256'] ) ||
				( $nodes = self::nodes( $stamp['nodes'] ?? null ) ) === null ) {
				return false;
			}
			$subject = $nodes[$id] ?? null;
			if ( $subject === null || $subject['title'] !== $title->getDBkey() ||
				$subject['revision'] !== ($publicationRevision ?? $revision) ) {
				return false;
			}
			$language = $services->getContentLanguage()->getCode();
			$contract = GraphReadReview::configuredContract( $language );
			if ( $contract === null || ( $stamp['contract'] ?? null ) !== ( $publicationContract ?? $contract ) ) {
				return false;
			}
			if ( $sources !== null ) {
				return FileTransclusionWitness::admitsFile( $sources, $title, $id, $revision, $touched,
					$contract, $stamp['epoch'], $nodes, $durable, $publicationRevision ) &&
					GraphReadReview::configuredContract( $language ) === $contract;
			}
			$db = $services->getDBLoadBalancer()->getConnection(
				ILoadBalancer::DB_PRIMARY, [], false, ILoadBalancer::CONN_TRX_AUTOCOMMIT );
			if ( $db->getType() !== 'mysql' || $db->getReferenceRole() !== ILoadBalancer::DB_PRIMARY ||
				$db->trxLevel() || $db->getFlag( IDatabase::DBO_TRX ) ) {
				return false;
			}
			$before = self::observe( $db, $nodes, $id, $revision, $touched, $contract, $stamp['epoch'] );
			if ( $before === null ) {
				return false;
			}
			$anonymous = $services->getUserFactory()->newAnonymous();
			$permissions = $services->getPermissionManager();
			foreach ( $before['rows'] as $nodeId => [ $name ] ) {
				// Stable page IDs survive ordinary parent renames. Check
				// permission at both original and current public titles.
				foreach ( array_unique( [ $name, $nodes[$nodeId]['title'] ] ) as $sourceName ) {
					$source = Title::makeTitleSafe( NS_MAIN, $sourceName );
					if ( !$source || $source->getDBkey() !== $sourceName ||
						!$permissions->userCan( 'read', $anonymous, $source ) ) {
						return false;
					}
				}
			}
			// Detect races during this read, not ordinary editorial changes
			// since publication. Lease extension is not a change.
			$after = self::observe( $db, $nodes, $id, $revision, $touched, $contract, $stamp['epoch'] );
			return $after !== null && $after['rows'] === $before['rows'] &&
				$after['epoch'] === $before['epoch'] && $after['until'] > time() &&
				GraphReadReview::configuredContract( $language ) === $contract &&
				!$db->trxLevel() && !$db->getFlag( IDatabase::DBO_TRX );
		} catch ( \Throwable $error ) {
			return false;
		}
	}

	private static function nodes( mixed $nodes ): ?array {
		if ( !is_array( $nodes ) || !array_is_list( $nodes ) || $nodes === [] ||
			count( $nodes ) > self::MAX_NODES ) {
			return null;
		}
		$result = [];
		foreach ( $nodes as $node ) {
			if ( !is_array( $node ) || count( $node ) !== 3 ||
				!is_int( $node['id'] ?? null ) || $node['id'] < 1 || $node['id'] > 4294967295 ||
				!is_int( $node['revision'] ?? null ) || $node['revision'] < 1 ||
				!is_string( $node['title'] ?? null ) || $node['title'] === '' ||
				strlen( $node['title'] ) > 255 || isset( $result[$node['id']] ) ) {
				return null;
			}
			$result[$node['id']] = $node;
		}
		ksort( $result, SORT_NUMERIC );
		return $result;
	}

	/** Read source visibility and live approval in the same statement. */
	private static function observe( IDatabase $db, array $nodes, int $id, int $revision,
		string $touched, string $contract, int $minimumEpoch ): ?array {
		$seen = [];
		$epoch = null;
		$until = PHP_INT_MAX;
		foreach ( array_chunk( $nodes, 250, true ) as $chunk ) {
			$rows = $db->newSelectQueryBuilder()->select( [
				'p.page_id', 'p.page_title', 'p.page_latest', 'p.page_touched', 'r_old.rev_id',
				'c.wagc_generation', 'c.wagc_valid_until',
			] )->from( 'page', 'p' )
				->join( 'revision', 'r_live', 'r_live.rev_id=p.page_latest AND r_live.rev_page=p.page_id' )
				->join( 'revision', 'r_old', 'r_old.rev_page=p.page_id' )
				->join( GraphChangeJournal::TABLE, 'c',
					"c.wagc_namespace=-1 AND c.wagc_title='' AND c.wagc_page=0" )
				->where( [
					'p.page_id' => array_keys( $chunk ), 'p.page_namespace' => NS_MAIN,
					'p.page_is_redirect' => 0, 'p.page_content_model' => 'wikitext',
					'r_live.rev_deleted' => 0, 'r_old.rev_deleted' => 0,
					'r_old.rev_id' => array_column( $chunk, 'revision' ),
					GraphChangeJournal::fencePredicate( $db, $contract, time(), $epoch ),
				] )->caller( __METHOD__ )->fetchResultSet();
			foreach ( $rows as $row ) {
				$nodeId = (int)$row->page_id;
				$node = $chunk[$nodeId] ?? null;
				$currentEpoch = (int)$row->wagc_generation;
				$currentUntil = (int)$row->wagc_valid_until;
				if ( !$node || isset( $seen[$nodeId] ) ||
					$node['revision'] !== (int)$row->rev_id ||
					$currentEpoch < $minimumEpoch || ( $epoch !== null && $epoch !== $currentEpoch ) ||
					$currentUntil <= time() ||
					( $nodeId === $id && ( $node['title'] !== $row->page_title ||
						(int)$row->page_latest !== $revision || (string)$row->page_touched !== $touched ) ) ) {
					return null;
				}
				$epoch = $currentEpoch;
				$until = min( $until, $currentUntil );
				$seen[$nodeId] = [ $row->page_title, (int)$row->page_latest, (string)$row->page_touched ];
			}
		}
		ksort( $seen, SORT_NUMERIC );
		return count( $seen ) === count( $nodes ) && $epoch !== null && $until > time() ?
			[ 'rows' => $seen, 'epoch' => $epoch, 'until' => $until ] : null;
	}
}
