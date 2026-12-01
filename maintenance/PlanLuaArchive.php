<?php

use MediaWiki\Extension\WikidebatesLuaArchive\ArchiveContentHandler;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Title\Title;

require_once dirname(__DIR__, 3) . '/maintenance/Maintenance.php';

/** Read-only preflight and verification for native module moves on FR/EN. */
class PlanLuaArchive extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->addDescription('Plan or verify moves of all historical module and module-talk pages into namespaces 3200/3201.');
		$this->addOption('verify', 'Verify a previously generated JSON plan', false, true);
	}

	public function execute() {
		$services = $this->getServiceContainer();
		$lang = $services->getContentLanguage()->getCode();
		if (!in_array($lang, ['fr', 'en'], true)) {
			$this->fatalError('Only the historical FR and EN wikis are supported.');
		}
		foreach (['Scribunto', 'SemanticScribunto', 'VariablesLua'] as $name) {
			if (ExtensionRegistry::getInstance()->isLoaded($name)) {
				$this->fatalError('Lua runtime still loaded: ' . $name);
			}
		}
		if (!defined('NS_MODULE') || NS_MODULE !== 828 ||
			!defined('NS_MODULE_TALK') || NS_MODULE_TALK !== 829 ||
			!($services->getContentHandlerFactory()->getContentHandler('Scribunto') instanceof ArchiveContentHandler)) {
			$this->fatalError('Expected inert Lua archive handler and module namespaces.');
		}
		$names = [
			828 => 'Module',
			829 => $lang === 'fr' ? 'Discussion module' : 'Module talk',
			3200 => 'Archive',
			3201 => $lang === 'fr' ? 'Discussion archive' : 'Archive talk'
		];
		foreach ($names as $namespace => $name) {
			if (Title::newFromText($name . ':WD archive probe')?->getNamespace() !== $namespace) {
				$this->fatalError('Namespace not configured as expected: ' . $namespace . ' ' . $name);
			}
		}
		$db = $services->getConnectionProvider()->getPrimaryDatabase();
		$findPage = static function(int $namespace, string $dbkey) use ($db) {
			return $db->newSelectQueryBuilder()
				->select(['page_id', 'page_namespace', 'page_title', 'page_latest', 'rev_sha1'])
				->from('page')->leftJoin('revision', null, 'rev_id = page_latest')
				->where(['page_namespace' => $namespace, 'page_title' => $dbkey])
				->caller(__METHOD__)->fetchRow();
		};
		// Use persisted slot metadata, not page_content_model (a denormalized
		// field that may be NULL on old pages and is refreshed by a move).
		$slotSignature = static function(int $revision) use ($db): array {
			$slots = [];
			$rows = $db->newSelectQueryBuilder()
				->select(['role_name', 'slot_content_id', 'model_name', 'content_sha1'])
				->from('slots')->join('slot_roles', null, 'role_id = slot_role_id')
				->join('content', null, 'content_id = slot_content_id')
				->join('content_models', null, 'model_id = content_model')
				->where(['slot_revision_id' => $revision])->orderBy('role_name')
				->caller(__METHOD__)->fetchResultSet();
			foreach ($rows as $slot) {
				$slots[] = [
					'role' => $slot->role_name, 'content_id' => (int)$slot->slot_content_id,
					'model' => $slot->model_name, 'sha1' => $slot->content_sha1
				];
			}
			return $slots;
		};
		if ($this->hasOption('verify')) {
			$raw = file_get_contents($this->getOption('verify'));
			if ($raw === false) {
				$this->fatalError('Cannot read the plan file.');
			}
			$plan = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
			if (($plan['format'] ?? null) !== 1 || ($plan['wiki'] ?? null) !== $db->getDBname() ||
				($plan['language'] ?? null) !== $lang || !is_array($plan['moves'] ?? null)) {
				$this->fatalError('Invalid plan or wrong wiki.');
			}
			$errors = 0;
			foreach ($plan['moves'] as $move) {
				$source = $findPage($move['source_namespace'], $move['source_dbkey']);
				$destination = $findPage($move['destination_namespace'], $move['destination_dbkey']);
				$revision = $db->newSelectQueryBuilder()->select('rev_page')->from('revision')
					->where(['rev_id' => $move['revision_id']])->caller(__METHOD__)->fetchField();
				if ($source || !$destination || (int)$destination->page_id !== $move['page_id'] ||
					(int)$revision !== $move['page_id'] ||
					($move['sha1'] !== '' && $destination->rev_sha1 !== $move['sha1']) ||
					$slotSignature((int)$destination->page_latest) !== $move['slots'] ||
					$slotSignature($move['revision_id']) !== $move['slots']) {
					$this->error('Verification failed: ' . $move['source'] . ' -> ' . $move['destination']);
					$errors++;
				}
			}
			$remaining = (int)$db->newSelectQueryBuilder()->select('COUNT(*)')->from('page')
				->where(['page_namespace' => [828, 829]])->caller(__METHOD__)->fetchField();
			$this->output(json_encode([
				'wiki' => $db->getDBname(), 'planned' => count($plan['moves']),
				'verified' => count($plan['moves']) - $errors, 'errors' => $errors,
				'remaining_module_pages' => $remaining
			], JSON_THROW_ON_ERROR) . "\n");
			if ($errors || $remaining) {
				$this->fatalError('Archive verification incomplete.');
			}
			return;
		}

		$rows = $db->newSelectQueryBuilder()
			->select(['page_id', 'page_namespace', 'page_title', 'page_latest', 'rev_sha1'])
			->from('page')->leftJoin('revision', null, 'rev_id = page_latest')
			->where(['page_namespace' => [828, 829]])->orderBy(['page_namespace', 'page_title'])
			->caller(__METHOD__)->fetchResultSet();
		$moves = [];
		$errors = 0;
		foreach ($rows as $row) {
			$namespace = (int)$row->page_namespace;
			$destinationNamespace = $namespace === 828 ? 3200 : 3201;
			$source = Title::makeTitleSafe($namespace, $row->page_title);
			$destination = Title::makeTitleSafe($destinationNamespace, 'Module:' . $row->page_title);
			$slots = $slotSignature((int)$row->page_latest);
			if (!$source || !$destination || $source->getNamespace() !== $namespace ||
				$source->getDBkey() !== $row->page_title ||
				$destination->getNamespace() !== $destinationNamespace ||
				$destination->getDBkey() !== 'Module:' . $row->page_title ||
				!$row->page_latest || $row->rev_sha1 === null || !in_array('main', array_column($slots, 'role'), true) ||
				$findPage($destinationNamespace, $destination->getDBkey())) {
				$this->error('Invalid source/destination, missing revision or collision: ' . $namespace . ':' . $row->page_title);
				$errors++;
				continue;
			}
			$status = $services->getMovePageFactory()->newMovePage($source, $destination)->isValidMove();
			if (!$status->isOK()) {
				$this->error('Move blocked: ' . $source->getPrefixedText() . ': ' . $status->getWikiText());
				$errors++;
				continue;
			}
			$moves[] = [
				'page_id' => (int)$row->page_id, 'revision_id' => (int)$row->page_latest,
				'slots' => $slots, 'sha1' => $row->rev_sha1,
				'source_namespace' => $namespace, 'source_dbkey' => $source->getDBkey(),
				'destination_namespace' => $destinationNamespace, 'destination_dbkey' => $destination->getDBkey(),
				'source' => $source->getPrefixedText(), 'destination' => $destination->getPrefixedText()
			];
		}
		if ($errors) {
			$this->fatalError('Preflight failed; no plan emitted and no moves performed.');
		}
		$this->output(json_encode([
			'format' => 1, 'wiki' => $db->getDBname(), 'language' => $lang, 'moves' => $moves
		], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
	}
}

$maintClass = PlanLuaArchive::class;
require_once RUN_MAINTENANCE_IF_MAIN;
