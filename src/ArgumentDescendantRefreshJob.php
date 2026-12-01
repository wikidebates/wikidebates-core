<?php

namespace MediaWiki\Extension\Wikidebates;

use MediaWiki\Context\RequestContext;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\DebatePHP\NativeSemanticApi;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\IDBAccessObject;

/**
 * Refresh a literal, verified argument subtree after explicit attachment.
 * This job only recomputes existing derived data. It never writes wikitext.
 * Plan in the queue, not in the foreground edit; execute in short batches.
 */
final class ArgumentDescendantRefreshJob extends \Job {
	public const TYPE = 'wikidebatesArgumentDescendants';
	private const MAX_NODES = 250;
	private const MAX_EDGES = 1500;
	private const BATCH_SIZE = 5;
	private const MAX_RESTARTS = 2;

	public function __construct( $title, array $params = [] ) {
		parent::__construct( self::TYPE, $title, $params );
		// Native JobRunner supports jobs managing their own transaction rounds.
		// Each parent's semantic write must commit before its child is parsed.
		// Never call run() as part of an article edit's transaction.
		$this->executionFlags |= self::JOB_NO_EXPLICIT_TRX_ROUND;
	}

	/** Null means an unverified source, not a proven leaf. */
	private static function targets( string $text, array $config ): ?array {
		$targets = [];
		foreach ( $config['types'] as $type => $map ) {
			if ( $map['order'] !== 'argument' ) {
				continue;
			}
			$values = AutoParentLink::relationTargets( $text, $type, $config );
			if ( $values === null ) {
				return null;
			}
			array_push( $targets, ...$values );
		}
		return $targets;
	}

	public static function enqueueAfterRefresh( Title $root, RevisionRecord $revision, array $config ): void {
		$content = $revision->getContent( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC );
		if ( $content instanceof WikitextContent && self::targets( $content->getText(), $config ) === [] ) {
			return; // A verified leaf needs no additional work or job.
		}
		$params = [ 'rootId' => (int)$revision->getPageId(), 'rootRevision' => (int)$revision->getId() ];
		// Parent/child PRESEND writes have their own DB round. Do not allow
		// another worker to see this job before the child semantics commit.
		DeferredUpdates::addCallableUpdate( static function () use ( $root, $params ): void {
			MediaWikiServices::getInstance()->getJobQueueGroup()->push( new self( $root, $params ) );
		}, DeferredUpdates::POSTSEND, MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase() );
	}

	private static function identity( array $record ): array {
		return [
			'id' => (int)$record['revision']->getPageId(),
			'revision' => (int)$record['revision']->getId(),
			'key' => $record['title']->getDBkey(),
		];
	}

	/**
	 * Resolve local aliases with the same bounded public-reader contract as
	 * native attachment. Topologically order the complete reachable graph;
	 * in a diamond the shared descendant is processed only once, after both
	 * ancestors. Missing pages are leaves; ambiguous sources fail closed.
	 */
	private static function plan( RequestContext $context, array $root, array $config ): array {
		$rootId = (int)$root['revision']->getPageId();
		$nodes = [ $rootId => self::identity( $root ) ];
		$records = [ $root ];
		$edges = [];
		$incoming = [ $rootId => 0 ];
		$resolved = [ $root['title']->getDBkey() => $root ];
		$edgeCount = 0;
		for ( $cursor = 0; $cursor < count( $records ); $cursor++ ) {
			$record = $records[$cursor];
			$id = (int)$record['revision']->getPageId();
			$targets = self::targets( $record['content']->getText(), $config );
			if ( $targets === null ) {
				throw new \DomainException( 'Cannot verify literal descendant relations' );
			}
			foreach ( $targets as $name ) {
				$title = ArgumentCandidates::title( $name );
				if ( !$title || ++$edgeCount > self::MAX_EDGES ) {
					throw new \DomainException( 'Invalid descendant title or edge budget exceeded' );
				}
				$key = $title->getDBkey();
				if ( !isset( $resolved[$key] ) ) {
					if ( count( $resolved ) >= self::MAX_EDGES ) {
						throw new \DomainException( 'Descendant resolution budget exceeded' );
					}
					$resolved[$key] = ArgumentCandidates::resolveArgument(
						$context, $title, $config, IDBAccessObject::READ_LATEST
					);
				}
				$child = $resolved[$key];
				if ( $child['status'] === 'missing' ) {
					continue;
				}
				if ( $child['status'] !== 'argument' ) {
					throw new \DomainException( 'Descendant is not a verified readable argument' );
				}
				$childId = (int)$child['revision']->getPageId();
				if ( !isset( $nodes[$childId] ) ) {
					if ( count( $nodes ) >= self::MAX_NODES ) {
						throw new \DomainException( 'Descendant page budget exceeded' );
					}
					$nodes[$childId] = self::identity( $child );
					$incoming[$childId] = 0;
					$records[] = $child;
				}
				if ( !isset( $edges[$id][$childId] ) ) {
					$edges[$id][$childId] = true;
					$incoming[$childId]++;
				}
			}
		}

		$ready = [];
		foreach ( $incoming as $id => $count ) {
			if ( $count === 0 ) {
				$ready[] = $id;
			}
		}
		$ordered = [];
		for ( $cursor = 0; $cursor < count( $ready ); $cursor++ ) {
			$id = $ready[$cursor];
			$ordered[] = $nodes[$id];
			foreach ( $edges[$id] ?? [] as $childId => $unused ) {
				if ( --$incoming[$childId] === 0 ) {
					$ready[] = $childId;
				}
			}
		}
		if ( count( $ordered ) !== count( $nodes ) || $ordered[0]['id'] !== $rootId ) {
			throw new \DomainException( 'Circular descendant graph' );
		}
		return $ordered;
	}

	/** Check the identities of the whole planned graph in one primary read. */
	private static function matches( array $nodes ): bool {
		$expected = array_column( $nodes, null, 'id' );
		$db = MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase();
		$rows = $db->newSelectQueryBuilder()
			->select( [ 'page_id', 'page_namespace', 'page_title', 'page_latest' ] )
			->from( 'page' )->where( [ 'page_id' => array_keys( $expected ) ] )
			->caller( __METHOD__ )->fetchResultSet();
		$matched = 0;
		foreach ( $rows as $row ) {
			$node = $expected[(int)$row->page_id] ?? null;
			if ( !$node || (int)$row->page_namespace !== NS_MAIN ||
				$row->page_title !== $node['key'] || (int)$row->page_latest !== $node['revision'] ) {
				return false;
			}
			$matched++;
		}
		return $matched === count( $expected );
	}

	private function push( Title $root, array $params ): void {
		MediaWikiServices::getInstance()->getJobQueueGroup()->push( new self( $root, $params ) );
	}

	private function restart( Title $root, int $rootId, int $attempt ): bool {
		if ( $attempt >= self::MAX_RESTARTS ) {
			$this->setLastError( 'Descendant graph changed repeatedly; recheck attachment manually' );
			return false;
		}
		$this->push( $root, [
			'rootId' => $rootId, 'rootRevision' => 0, 'attempt' => $attempt + 1,
		] );
		return true;
	}

	private static function refresh( Title $title ): void {
		$services = MediaWikiServices::getInstance();
		$lbFactory = $services->getDBLoadBalancerFactory();
		$limit = $services->getMainConfig()->get( 'MaxJobDBWriteDuration' );
		ArgumentSemanticRefresh::update( $title );
		$lbFactory->commitPrimaryChanges( __METHOD__, $limit );
		ArgumentSemanticRefresh::invalidate( $title );
		$lbFactory->commitPrimaryChanges( __METHOD__, $limit );
	}

	public function run(): bool {
		$services = MediaWikiServices::getInstance();
		$config = AutoParentLink::supportedConfig( $services->getContentLanguage()->getCode() );
		if ( $config === null || !NativeSemanticApi::available() ) {
			return true;
		}
		$rootId = (int)( $this->params['rootId'] ?? 0 );
		$attempt = (int)( $this->params['attempt'] ?? 0 );
		$page = $rootId > 0 ? $services->getWikiPageFactory()->newFromID( $rootId, IDBAccessObject::READ_LATEST ) : null;
		if ( !$page || $page->getTitle()->getNamespace() !== NS_MAIN ) {
			return true; // Deleted or moved outside the argument namespace.
		}
		$rootTitle = $page->getTitle();
		$context = new RequestContext();
		$context->setUser( $services->getUserFactory()->newAnonymous() );
		$context->setTitle( $rootTitle );
		$root = ArgumentCandidates::resolveArgument( $context, $rootTitle, $config, IDBAccessObject::READ_LATEST );
		if ( $root['status'] !== 'argument' || (int)$root['revision']->getPageId() !== $rootId ) {
			$this->setLastError( 'Root is no longer a verified readable argument' );
			return false;
		}

		$nodes = $this->params['nodes'] ?? null;
		$offset = (int)( $this->params['offset'] ?? 1 );
		if ( $nodes === null ) {
			try {
				$nodes = self::plan( $context, $root, $config );
			} catch ( \DomainException $e ) {
				$this->setLastError( $e->getMessage() );
				return false;
			}
			$offset = 1;
			if ( !self::matches( $nodes ) ) {
				return $this->restart( $rootTitle, $rootId, $attempt );
			}
			if ( $nodes[0]['revision'] !== (int)( $this->params['rootRevision'] ?? 0 ) ) {
				// The root was edited after the original PRESEND refresh.
				self::refresh( $rootTitle );
			}
		}
		if ( !is_array( $nodes ) || count( $nodes ) < 1 || count( $nodes ) > self::MAX_NODES ||
			$offset < 1 || $offset > count( $nodes ) || $nodes[0]['id'] !== $rootId ) {
			$this->setLastError( 'Invalid descendant continuation' );
			return false;
		}
		if ( !self::matches( $nodes ) ) {
			return $this->restart( $rootTitle, $rootId, $attempt );
		}

		$end = min( count( $nodes ), $offset + self::BATCH_SIZE );
		for ( ; $offset < $end; $offset++ ) {
			$node = $nodes[$offset];
			$title = Title::makeTitle( NS_MAIN, $node['key'] );
			$current = ArgumentCandidates::resolveArgument( $context, $title, $config, IDBAccessObject::READ_LATEST );
			if ( $current['status'] !== 'argument' || self::identity( $current ) !== $node ) {
				return $this->restart( $rootTitle, $rootId, $attempt );
			}
			// Fresh SMW data, never a stored old ParserOutput or old revision.
			self::refresh( $title );
		}
		if ( !self::matches( $nodes ) ) {
			return $this->restart( $rootTitle, $rootId, $attempt );
		}
		if ( $offset < count( $nodes ) ) {
			$this->push( $rootTitle, [
				'rootId' => $rootId, 'rootRevision' => $nodes[0]['revision'],
				'nodes' => $nodes, 'offset' => $offset, 'attempt' => $attempt,
			] );
		}
		return true;
	}
}
