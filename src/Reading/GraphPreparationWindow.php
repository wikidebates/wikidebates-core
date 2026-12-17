<?php

namespace MediaWiki\Extension\Wikidebates\Reading;

use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReadReview;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRenderCache;
use MediaWiki\MediaWikiServices;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\ILoadBalancer;

/**
 * Scheduling hint for background preparation only, never read authority.
 * Do not start a batch of expensive renders while the graph is unsealed.
 * Every real cache read and publication still validates its own proof.
 */
final class GraphPreparationWindow {
	/** Bind the exact clean generation at the supervisor or page boundary. */
	public static function open(?array $expected = null, bool $rollGeneration = false): ?\Closure {
		try {
			if (!GraphReadReview::enabled()) {
				return $expected === null ? static fn(): bool => true : null;
			}
			$fence = self::capture();
			if (!self::matchesExpected($fence, $expected, $rollGeneration)) {
				return null;
			}
			return static fn(): bool => GraphReadReview::currentEpochMatches(
				$fence['contract'], $fence['epoch'], PHP_INT_MAX);
		} catch (\Throwable $error) {
			return null;
		}
	}

	/** A rolling reconstruction pins the contract, but each page pins a fresh exact generation. */
	public static function matchesExpected(?array $fence, ?array $expected, bool $rollGeneration): bool {
		return $fence !== null && ($expected === null || ($rollGeneration
			? $fence['contract'] === $expected['contract'] : $fence === $expected));
	}

	/**
	 * A scheduling snapshot, not a render proof. Pin the contract and
	 * generation, not the renewable lease deadline.
	 *
	 * @return array{contract:string,epoch:int}|null
	 */
	public static function capture(): ?array {
		try {
			if (!GraphReadReview::enabled()) { return null; }
			$services = MediaWikiServices::getInstance();
			if (!GraphRenderCache::enabled() ||
				$services->getMainConfig()->get(GraphHtmlCache::CONFIG) !== true) {
				return null;
			}
			$contract = GraphReadReview::configuredContract($services->getContentLanguage()->getCode());
			if ($contract === null) {
				return null;
			}
			$db = $services->getDBLoadBalancer()->getConnection(
				ILoadBalancer::DB_PRIMARY, [], false, ILoadBalancer::CONN_TRX_AUTOCOMMIT);
			if ($db->getType() !== 'mysql' || $db->getReferenceRole() !== ILoadBalancer::DB_PRIMARY ||
				$db->trxLevel() || $db->getFlag(IDatabase::DBO_TRX)) {
				return null;
			}
			// Leave a small margin before starting a new page. A normal
			// renewal of the same generation can extend the active window.
			$epoch = (int)$db->newSelectQueryBuilder()->select('wagc_generation')
				->from(GraphChangeJournal::TABLE)->where([
					'wagc_namespace' => -1, 'wagc_title' => '', 'wagc_page' => 0,
					GraphChangeJournal::fencePredicate($db, $contract, time() + 15),
				])->caller(__METHOD__)->fetchField();
			if ($epoch < 1 || $db->trxLevel()) {
				return null;
			}
			return ['contract' => $contract, 'epoch' => $epoch];
		} catch (\Throwable $error) {
			return null;
		}
	}
}
