<?php

use MediaWiki\Extension\Wikidebates\Reading\InterlanguageReplayFence;

require_once (getenv('MW_INSTALL_PATH') ?: dirname(__DIR__, 3)) . '/maintenance/Maintenance.php';

/** Explicit withdrawal before an interwiki security configuration change. */
class WithdrawInterlanguageReplayFence extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->addDescription('Withdraw the current wiki interlanguage replay approval before a security configuration change.');
		$this->requireExtension('Wikidebates');
		$this->addOption('expected-wiki', 'Exact current wiki ID, not a peer wiki.', true, true);
		$this->addOption('expected', 'Exact currently configured 64-hex interlanguage epoch.', true, true);
		$this->addOption('confirm', 'Must be withdraw-interlanguage-replay-fence.', true, true);
	}

	public function execute() {
		if ($this->getOption('confirm') !== 'withdraw-interlanguage-replay-fence') {
			$this->fatalError('Explicit interlanguage withdrawal confirmation required.');
		}
		if (!InterlanguageReplayFence::withdrawForConfigurationChange(
			$this->getServiceContainer()->getMainConfig(),
			(string)$this->getOption('expected-wiki'), (string)$this->getOption('expected')
		)) {
			$this->fatalError('Interlanguage withdrawal not confirmed; do not proceed with the security change.');
		}
		$this->output("INTERLANGUAGE_REPLAY_CONFIGURATION_WITHDRAWN\n");
	}
}

$maintClass = WithdrawInterlanguageReplayFence::class;
require_once RUN_MAINTENANCE_IF_MAIN;
