<?php

namespace Wikimedia\Rdbms {
	class ILoadBalancer {
		public const DB_PRIMARY = -1;
		public const CONN_TRX_AUTOCOMMIT = 1;
	}
	class IDatabase {
		public const DBO_TRX = 1;
	}
}
namespace MediaWiki\Title {
	class Title {
		public function canExist(): bool { return true; }
		public function isExternal(): bool { return false; }
		public function getNamespace(): int { return 0; }
		public function getDBkey(): string { return 'Fixture'; }
	}
}
namespace MediaWiki {
	class MediaWikiServices {
		public static $instance;
		public static function getInstance() { return self::$instance; }
	}
}
namespace {
	use MediaWiki\Extension\Wikidebates\Reading\ProtectionRevision;
	use MediaWiki\MediaWikiServices;
	use MediaWiki\Title\Title;

	require dirname(__DIR__, 2) . '/src/Reading/ProtectionRevision.php';
	$db = new class {
		public array $parents = [12 => 11, 11 => 10];
		public array $logged = [11 => true, 12 => true];
		public array $visible = [10 => true, 11 => true, 12 => true];
		public array $content = [10 => 42, 11 => 42, 12 => 42];
		public bool $transaction = false;
		public function getType(): string { return 'mysql'; }
		public function getReferenceRole(): int { return -1; }
		public function trxLevel(): int { return (int)$this->transaction; }
		public function getFlag($flag): bool { return false; }
		public function selectRow($table, $fields, $where, ...$rest) {
			if ($table === 'revision') {
				$id = $where['rev_id'];
				return ($this->visible[$id] ?? false) && isset($this->parents[$id]) &&
					$where['rev_page'] === 7 && $where['rev_deleted'] === 0
					? (object)['rev_parent_id' => $this->parents[$id]] : false;
			}
			if ($table === ['logging', 'log_search'] && $where['ls_field'] === 'associated_rev_id' &&
				$where['log_type'] === 'protect' && $where['log_deleted'] === 0 &&
				$where['log_page'] === 7 && $where['log_title'] === 'Fixture' &&
				$where['log_action'] === ['protect', 'modify', 'unprotect']) {
				return ($this->logged[(int)$where['ls_value']] ?? false) ? (object)['log_id' => 1] : false;
			}
			throw new \RuntimeException('Unexpected log query');
		}
		public function select($table, $fields, $where, ...$rest): array {
			$rows = [];
			foreach ($where['rev_id'] as $id) {
				if (!$this->visible[$id]) { continue; }
				$rows[] = (object)['rev_id' => $id, 'slot_role_id' => 1,
					'slot_content_id' => $this->content[$id], 'slot_origin' => 10];
			}
			return $rows;
		}
	};
	MediaWikiServices::$instance = new class($db) {
		public array $types = ['edit', 'move', 'create', 'upload'];
		public function __construct(private $db) {}
		public function getMainConfig(): object { return $this; }
		public function get($name): array { return $this->types; }
		public function getDBLoadBalancer(): object { return $this; }
		public function getConnection(...$unused): object { return $this->db; }
	};
	$title = new Title();
	$from = ['pageid' => 7, 'revision' => 10];
	$to = ['pageid' => 7, 'revision' => 12];
	$proof = static fn(): bool => ProtectionRevision::matches($title, $from, $to);
	$assert = static function (bool $ok, string $message): void {
		if (!$ok) { throw new \RuntimeException($message); }
	};
	$assert($proof(), 'Native logged protection chain with exact inherited slots');
	$db->logged[11] = false;
	$assert(!$proof(), 'Same-content ordinary or ambiguous revision cannot cross proof');
	$db->logged[11] = true;
	$db->content[12] = 43;
	$assert(!$proof(), 'Changed slot is refused despite protection log');
	$db->content[12] = 42;
	$db->visible[10] = false;
	$assert(!$proof(), 'Hidden original is refused');
	$db->visible[10] = true;
	$db->visible[11] = false;
	$assert(!$proof(), 'Hidden intermediate revision is refused');
	$db->visible[11] = true;
	$db->parents[12] = 9;
	$assert(!$proof(), 'Non-ancestral original is refused');
	$db->parents[12] = 11;
	$db->transaction = true;
	$assert(!$proof(), 'Snapshot transaction cannot certify protection chain');
	$db->transaction = false;
	MediaWikiServices::$instance->types[] = 'read';
	$assert(!$proof(), 'Custom read restriction type is refused');
	MediaWikiServices::$instance->types = ['edit', 'move'];
	$assert(!ProtectionRevision::matches($title, $from, ['pageid' => 8, 'revision' => 12]),
		'Different page identity is refused');
	$assert($proof(), 'Original valid proof still works after negative observations');
	echo "WD_PROTECTION_REVISION_UNIT=PASS\n";
}
