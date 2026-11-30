<?php

use MediaWiki\Content\TextContent;
use MediaWiki\Extension\DebatePHP\ArgumentMapMarkup;
use MediaWiki\Extension\DebatePHP\ArgumentMapProjection;
use MediaWiki\Extension\DebatePHP\SerializedData;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Title\Title;
use SMW\DataItems\WikiPage;
use SMW\Services\ServicesFactory;

require_once (getenv('MW_INSTALL_PATH') ?: dirname(__DIR__, 3)) . '/maintenance/Maintenance.php';
require_once dirname(__DIR__) . '/tests/argumentMapStorageStudy.php';

/** Temporary inventory. Default mode is lexical; opt-in projection runs a private parser without saving output. */
class AuditArgumentMapStorage extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->addDescription('Inventory stored argument-map HTML, reconstruction parity and literal source consumers.');
		$this->requireExtension('Wikidebates');
		$this->requireExtension('SemanticMediaWiki');
		$this->addOption('after', 'Resume after page ID (default 0)', false, true);
		$this->addOption('limit', 'Maximum current pages (default 200)', false, true);
		$this->addOption('sources-only', 'Scan public current source slots without reading stored SMW data');
		$this->addOption('native-projection', 'Compare the actual candidate parser projection; other parser functions may execute');
		$this->addOption('consumer-details', 'Include direct transclusion counts and matching source lines');
		$this->addOption('difference-details', 'Explain every differing map/list field, with bounded text snippets');
		$this->addOption('fresh-producer', 'Historical producer comparison (only useful before retirement); prefer an isolated staging wiki');
	}

	private function emit(array $row): void {
		$this->output(json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES |
			JSON_THROW_ON_ERROR) . "\n");
	}

	/** Explicitly load the archived candidate in this CLI process, never modify installed files. */
	private function loadCandidate(): void {
		foreach ([ArgumentMapProjection::class, ArgumentMapMarkup::class] as $class) {
			$short = substr($class, strrpos($class, '\\') + 1);
			$file = dirname(__DIR__) . '/debatephp/src/' . $short . '.php';
			if (!is_file($file)) {
				$this->fatalError('Missing candidate file: ' . $short);
			}
			if (!class_exists($class, false)) {
				require_once $file;
			}
			$loaded = (new ReflectionClass($class))->getFileName();
			if (!$loaded || hash_file('sha256', $loaded) !== hash_file('sha256', $file)) {
				$this->fatalError('Different candidate already loaded: ' . $short);
			}
		}
	}

	private function nativeProjection(string $source, Title $title, int $revision): array {
		$options = ParserOptions::newFromAnon();
		$options->setRenderReason('wikidebates-argument-map');
		$output = ArgumentMapProjection::parse($source, $title, $revision, $options);
		$result = ArgumentMapProjection::fromOutput($output);
		if ($result['status'] !== 'candidate') {
			return $result;
		}
		$data = $result['data'];
		$separator = $data['kind'] === 'debate' ? ' -;- ' : '⟭';
		$serialize = static fn(array $items): string => implode($separator, array_map(
			static fn(array $item): string => SerializedData::mapItem($item['page'], $item['title']), $items));
		return ['status' => 'candidate', 'kind' => $data['kind'], 'language' => $data['language'],
			'left' => $serialize($data['left']), 'right' => $serialize($data['right']),
			'map' => ArgumentMapMarkup::full($data)];
	}

	/** Independently observe the installed full producer, without saving its parser output. */
	private function freshProducer(string $source, Title $title, int $revision, array $properties, array $native, array $row): array {
		try {
			$parser = MediaWikiServices::getInstance()->getParserFactory()->create();
			$options = ParserOptions::newFromAnon();
			$options->setRenderReason('wikidebates-argument-map');
			$output = $parser->parse($source, $title, $options, true, true, $revision);
			$data = $output->getExtensionData(\SMW\ParserData::DATA_ID);
			if (!$data instanceof \SMW\SemanticData) {
				return ['status' => 'no-fresh-semantic-data'];
			}
			$fresh = ArgumentMapStorageStudy::snapshot($data);
			$matching = array_values(array_filter(ArgumentMapStorageStudy::inspect($fresh),
				static fn(array $item): bool => $item['language'] === $row['language'] && $item['kind'] === $row['kind']));
			if (count($matching) !== 1) {
				return ['status' => 'no-matching-fresh-observation'];
			}
			$sortedValues = static function(array $values): array {
				ksort($values);
				foreach ($values as &$items) {
					sort($items);
				}
				unset($items);
				return $values;
			};
			return ['status' => 'observed', 'same_stored_snapshot' => $sortedValues($fresh) === $sortedValues($properties),
				'storage_consistency' => $matching[0]['status'],
				'native_against_fresh' => ArgumentMapStorageStudy::compareNative($fresh, $native, $matching[0]),
				'fields_against_fresh' => ArgumentMapStorageStudy::differences($fresh, $native, $matching[0])];
		} catch (\Throwable $error) {
			return ['status' => 'exception', 'exception' => get_class($error)];
		}
	}

	private function consumerDetails($db, Title $title, string $source): array {
		$direct = (int)$db->newSelectQueryBuilder()->select('COUNT(*)')->from('templatelinks', 'tl')
			->join('linktarget', 'lt', 'tl_target_id = lt_id')
			->where(['lt_namespace' => $title->getNamespace(), 'lt_title' => $title->getDBkey()])
			->caller(__METHOD__)->fetchField();
		$lines = [];
		$matches = 0;
		foreach (explode("\n", $source) as $index => $line) {
			$signals = ArgumentMapStorageStudy::sourceSignals($line);
			if ($signals === []) {
				continue;
			}
			$matches++;
			if (count($lines) < 12) {
				$lines[] = ['line' => $index + 1, 'signals' => $signals,
					'text' => mb_substr($line, 0, 1000), 'truncated' => mb_strlen($line) > 1000];
			}
		}
		return ['direct_transclusions' => $direct, 'matching_lines' => $matches, 'lines' => $lines];
	}

	public function execute() {
		$after = (int)$this->getOption('after', 0);
		$limit = (int)$this->getOption('limit', 200);
		$sourcesOnly = $this->hasOption('sources-only');
		$nativeProjection = $this->hasOption('native-projection');
		$consumerDetails = $this->hasOption('consumer-details');
		$freshProducer = $this->hasOption('fresh-producer');
		$differenceDetails = $this->hasOption('difference-details') || $freshProducer;
		if ($differenceDetails && !$nativeProjection) {
			$this->fatalError('Difference diagnostics require --native-projection');
		}
		if ($sourcesOnly && $nativeProjection) {
			$this->fatalError('Native comparison requires stored SMW data');
		}
		if ($nativeProjection) {
			$this->loadCandidate();
		}
		if ($after < 0 || $limit < 1) {
			$this->fatalError('Invalid after or limit');
		}
		$services = MediaWikiServices::getInstance();
		$db = $services->getConnectionProvider()->getReplicaDatabase();
		$revisions = $services->getRevisionLookup();
		$permission = $services->getPermissionManager();
		$anon = $services->getUserFactory()->newAnonymous();
		$store = $sourcesOnly ? null : ServicesFactory::getInstance()->getStore();
		$upper = (int)$db->newSelectQueryBuilder()->select('MAX(page_id)')->from('page')
			->caller(__METHOD__)->fetchField();
		$start = $after;
		$summary = ['type' => 'summary', 'wiki' => $db->getDBname(),
			'language' => $services->getContentLanguage()->getCode(), 'start_after' => $start,
			'upper_page_id' => $upper, 'sources_only' => $sourcesOnly, 'pages' => 0,
			'slots' => 0, 'unreadable' => 0, 'errors' => 0, 'source_signals' => [], 'storage' => [], 'source_reconstruction' => []];
		if ($nativeProjection) {
			$summary['native_projection'] = [];
		}
		$exhausted = false;
		while ($summary['pages'] < $limit && $after < $upper) {
			$rows = $db->newSelectQueryBuilder()->select([
				'page_id', 'page_latest', 'page_namespace', 'page_title', 'page_is_redirect'
			])->from('page')->where([$db->expr('page_id', '>', $after), $db->expr('page_id', '<=', $upper)])
				->orderBy('page_id')->limit(min(200, $limit - $summary['pages']))
				->caller(__METHOD__)->fetchResultSet();
			$found = 0;
			foreach ($rows as $page) {
				$found++;
				$after = (int)$page->page_id;
				$summary['pages']++;
				$title = Title::makeTitle((int)$page->page_namespace, $page->page_title);
				$base = ['page_id' => $after, 'revision_id' => (int)$page->page_latest];
				try {
					if (!$permission->userCan('read', $anon, $title)) {
						$summary['unreadable']++;
						continue;
					}
					$base['title'] = $title->getPrefixedText();
					$revision = $revisions->getRevisionById($base['revision_id']);
					if (!$revision || (int)$revision->getPageId() !== $after ||
						$revision->isDeleted(RevisionRecord::DELETED_TEXT) || !$revision->getSlotRoles()) {
						$summary['unreadable']++;
						continue;
					}
					$mainSource = null;
					foreach ($revision->getSlotRoles() as $role) {
						$content = $revision->getContent($role, RevisionRecord::FOR_PUBLIC);
						if (!$content) {
							$summary['unreadable']++;
							continue;
						}
						$source = $content instanceof TextContent ? $content->getText() : $content->serialize();
						if (!is_string($source)) {
							throw new RuntimeException('Nonserializable source');
						}
						$summary['slots']++;
						if ($role === \MediaWiki\Revision\SlotRecord::MAIN && $content->getModel() === CONTENT_MODEL_WIKITEXT) {
							$mainSource = $source;
						}
						$signals = ArgumentMapStorageStudy::sourceSignals($source);
						foreach ($signals as $signal) {
							$summary['source_signals'][$signal] = ($summary['source_signals'][$signal] ?? 0) + 1;
						}
						if ($signals !== []) {
							$this->emit(['type' => 'source-candidate', 'slot' => $role, 'signals' => $signals] + $base +
								($consumerDetails ? $this->consumerDetails($db, $title, $source) : []));
						}
					}
					if ($store !== null && !(int)$page->page_is_redirect) {
						$data = $store->getSemanticData(WikiPage::newFromTitle($title));
						$properties = ArgumentMapStorageStudy::snapshot($data);
						$observations = ArgumentMapStorageStudy::inspect($properties);
						if ($observations === []) {
							continue;
						}
						$candidate = $mainSource === null ? ['status' => 'no-public-wikitext'] :
							ArgumentMapStorageStudy::fromSource($mainSource, $summary['language']);
						$native = null;
						if ($nativeProjection) {
							try {
								$native = $mainSource === null ? ['status' => 'no-public-wikitext'] :
									$this->nativeProjection($mainSource, $title, $base['revision_id']);
							} catch (\Throwable $error) {
								$native = ['status' => 'exception', 'exception' => get_class($error)];
							}
						}
						foreach ($observations as $row) {
							if ($native !== null) {
								$nativeStatus = ArgumentMapStorageStudy::compareNative($properties, $native, $row);
								$summary['native_projection'][$nativeStatus] = ($summary['native_projection'][$nativeStatus] ?? 0) + 1;
								if ($nativeStatus !== 'exact') {
									$diagnostic = [];
									if ($differenceDetails) {
										$diagnostic['fields'] = ArgumentMapStorageStudy::differences($properties, $native, $row);
									}
									if ($freshProducer && $mainSource !== null && $native['status'] === 'candidate') {
										$diagnostic['fresh_producer'] = $this->freshProducer($mainSource, $title,
											$base['revision_id'], $properties, $native, $row);
									}
									$this->emit(['type' => 'native-projection-candidate', 'status' => $nativeStatus,
										'language' => $row['language'], 'kind' => $row['kind']] + $base +
										array_intersect_key($native, ['exception' => true]) + $diagnostic);
								}
							}
							$status = ArgumentMapStorageStudy::compareSource($properties, $candidate, $row);
							$summary['source_reconstruction'][$status] = ($summary['source_reconstruction'][$status] ?? 0) + 1;
							if ($status !== 'exact') {
								$this->emit(['type' => 'source-reconstruction-candidate', 'status' => $status] + $base);
							}
							ArgumentMapStorageStudy::tally($summary['storage'], $row);
							if ($row['status'] !== 'exact') {
								$this->emit(['type' => 'storage-candidate'] + $base + $row);
							}
						}
					}
				} catch (\Throwable $error) {
					$summary['errors']++;
					$this->emit(['type' => 'error', 'exception' => get_class($error)] + $base);
				}
			}
			$store?->clear();
			if (!$found) {
				$exhausted = true;
				break;
			}
		}
		$summary['resume_after'] = $after;
		$summary['range_exhausted'] = $exhausted || $after >= $upper;
		$summary['full_current_scan'] = $start === 0 && $summary['range_exhausted'] &&
			$summary['unreadable'] === 0 && $summary['errors'] === 0;
		$summary['scope'] = 'Public current slots; nonredirect page subjects only, not SMW subobjects or orphan records. ' .
			'Raw typed storage bytes, not final HTML or disk usage. Lexical signals require review; dynamic consumers may be missed. ' .
			'Not an atomic snapshot. No content/semantic mutation; technical caches may warm.';
		if ($nativeProjection) {
			$summary['scope'] .= ' Native projection executes the private parser and compares exact stored representations; ' .
				'other parser functions may execute, no parser output is saved by this script. ' .
				'Equivalent ordered items require exact full-map markup; other non-exact observations block retirement.';
		}
		if ($freshProducer) {
			$summary['scope'] .= ' On candidate mismatches, the installed full producer is parsed without saving its output; ' .
				'other parser functions and technical caches can run.';
		}
		$this->emit($summary);
		if ($summary['errors'] || $summary['unreadable']) {
			$this->fatalError('Incomplete inventory; do not retire map storage.');
		}
	}
}

$maintClass = AuditArgumentMapStorage::class;
require_once RUN_MAINTENANCE_IF_MAIN;
