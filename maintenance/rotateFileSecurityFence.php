<?php

use MediaWiki\Extension\Wikidebates\Reading\FileSecurityFence;
use MediaWiki\WikiMap\WikiMap;

require_once (getenv('MW_INSTALL_PATH') ?: dirname(__DIR__, 3)) . '/maintenance/Maintenance.php';

/** Explicit administrative security operation; no wiki data or payload deletion. */
class RotateFileSecurityFence extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->addDescription('Initialize or revoke the private per-wiki global durable-file security fence.');
		$this->requireExtension('Wikidebates');
		$this->addOption('expected', 'absent, revoked or the current 64-hex epoch.', true, true);
		$this->addOption('next', 'revoked or a newly independently approved 64-hex epoch.', true, true);
		$this->addOption('confirm', 'Must be rotate-file-security-fence.', true, true);
	}

	public function execute() {
		if ($this->getOption('confirm') !== 'rotate-file-security-fence') {
			$this->fatalError('Explicit security operation confirmation required.');
		}
		$root = $this->getServiceContainer()->getMainConfig()->get('MinervaFileCacheDirectory');
		$expected = (string)$this->getOption('expected');
		$next = (string)$this->getOption('next');
		if (!is_string($root) || !FileSecurityFence::rotate($root, WikiMap::getCurrentWikiId(),
			$expected === 'absent' ? null : $expected, $next)) {
			$this->fatalError('Security fence unchanged or unavailable; inspect the private marker before retrying.');
		}
		$this->output("FILE_SECURITY_FENCE_UPDATED\n");
	}
}

$maintClass = RotateFileSecurityFence::class;
require_once RUN_MAINTENANCE_IF_MAIN;
