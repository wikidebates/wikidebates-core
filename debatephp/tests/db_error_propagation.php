<?php

// Isolated stubs: this script runs in its own process without MediaWiki.
namespace Wikimedia\Rdbms {
	class DBError extends \RuntimeException {}
}

namespace {
	require __DIR__ . '/bootstrap.php';

	use MediaWiki\Extension\DebatePHP\DatabaseFailure;
	use MediaWiki\Extension\DebatePHP\MediaWikiContext;
	use Wikimedia\Rdbms\DBError;

	DatabaseFailure::rethrow(new RuntimeException('Expected recoverable failure'));
	$failure = new DBError('Simulated SQL failure');
	try {
		DatabaseFailure::rethrow($failure);
		throw new LogicException('Database guard swallowed SQL failure');
	} catch (DBError $e) {
		if ($e !== $failure) {
			throw new LogicException('Database guard replaced the original SQL failure');
		}
	}

	echo "Database failures propagate through the native guard; ordinary fallback preserved\n";
}
