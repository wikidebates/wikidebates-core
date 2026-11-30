<?php

/** Seed an old on-disk record without restoring its retired production writer. */
function writeLegacyJournalFixture(
	string $root, string $wiki, int $pageId, int $revisionId, bool $ready = false
): array {
	$dir = $root . '/' . hash('sha256', $wiki);
	$record = [
		'schema' => 3, 'pageId' => $pageId, 'revisionId' => $revisionId,
		'generation' => bin2hex(random_bytes(16)), 'queuedAt' => time(),
		'touchAfter' => '20261122180000', 'ready' => $ready
	];
	// All callers use their own disposable journal and have created its directory.
	$path = $dir . '/' . $pageId . '.json';
	$bytes = json_encode($record, JSON_THROW_ON_ERROR);
	if (file_put_contents($path, $bytes) !== strlen($bytes) || !chmod($path, 0600)) {
		throw new RuntimeException('Cannot write disposable legacy journal fixture');
	}
	return $record;
}
