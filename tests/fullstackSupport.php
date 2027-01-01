<?php

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\ContentHandler;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;

function fsCanonical($value) {
	if (!is_array($value)) { return $value; }
	$value = array_map('fsCanonical', $value);
	if (!array_is_list($value)) { ksort($value); }
	return $value;
}

/** Drain SMW jobs without consuming deliberately blocked cache-purge jobs. */
function fsFlush(array $blockedJobTypes = []): array {
	$services = MediaWikiServices::getInstance();
	$counts = [];
	for ($round = 0; $round < 20; $round++) {
		DeferredUpdates::doUpdates();
		$services->getDBLoadBalancerFactory()->commitPrimaryChanges(__METHOD__);
		$group = $services->getJobQueueGroup();
		$executed = 0;
		foreach ($group->getQueueTypes() as $type) {
			if (in_array($type, $blockedJobTypes, true)) { continue; }
			while ($job = $group->pop($type)) {
				check(++$executed <= 500, 'Isolated job queue converges');
				check($job->run() !== false, 'Job succeeded: ' . $job->getType() . ' ' . $job->getLastError());
				$group->ack($job);
				$counts[$job->getType()] = ($counts[$job->getType()] ?? 0) + 1;
				DeferredUpdates::doUpdates();
				$services->getDBLoadBalancerFactory()->commitPrimaryChanges(__METHOD__);
			}
		}
		if (!$executed && DeferredUpdates::pendingUpdatesCount() === 0) {
			if ($blockedJobTypes === []) {
				if (defined('WD_TEST_MAP_PERFORMANCE')) {
					// queuesHaveJobs() caches a positive result for 15 s in
					// Redis. Verify the actual isolated SQL queue instead.
					fsAssertEmptyPerformanceQueue();
				} else {
					check(!$group->queuesHaveJobs(), 'No unprocessed job types remain');
				}
			}
			return $counts;
		}
	}
	throw new RuntimeException('Deferred updates did not converge');
}

function fsSave(string $name, string $text, ?string $model = null, string $comment = 'Isolated Wikidebates integration test'): void {
	global $fsUser;
	$services = MediaWikiServices::getInstance();
	$title = Title::newFromText($name);
	check($title !== null, 'Valid synthetic title: ' . $name);
	$page = $services->getWikiPageFactory()->newFromTitle($title);
	$updater = $page->newPageUpdater($fsUser);
	$updater->setContent(SlotRecord::MAIN, ContentHandler::makeContent($text, $title, $model));
	$updater->saveRevision(CommentStoreComment::newUnsavedComment($comment), EDIT_SUPPRESS_RC);
	check($updater->wasSuccessful(), 'Synthetic page saved: ' . $name . ' ' . $updater->getStatus()->getWikiText());
}

function fsValues(string $name, string $property): array {
	$store = \SMW\Services\ServicesFactory::getInstance()->getStore();
	$store->clear();
	$subject = \SMW\DataItems\WikiPage::newFromTitle(Title::newFromText($name));
	$values = array_map(static fn($item): array => [$item->getDIType(), $item->getSerialization()], $store->getPropertyValues($subject, new \SMW\DataItems\Property(str_replace(' ', '_', $property))));
	sort($values);
	return $values;
}

function fsSnapshot(\SMW\SemanticData $data, bool $includeInternal = false): array {
	$properties = [];
	foreach ($data->getProperties() as $property) {
		$key = $property->getKey();
		if (!$includeInternal && str_starts_with($key, '_')) { continue; }
		$values = array_map(static fn($item): array => [$item->getDIType(), $item->getSerialization()], $data->getPropertyValues($property));
		sort($values);
		$properties[$key] = $values;
	}
	ksort($properties);
	$subobjects = [];
	foreach ($data->getSubSemanticData() as $child) {
		$subobjects[$child->getSubject()->getSubobjectName()] = fsSnapshot($child, $includeInternal);
	}
	ksort($subobjects);
	return ['properties' => $properties, 'subobjects' => $subobjects];
}

function fsStored(string $title): array {
	$store = \SMW\Services\ServicesFactory::getInstance()->getStore();
	$store->clear();
	return fsSnapshot($store->getSemanticData(\SMW\DataItems\WikiPage::newFromTitle(Title::newFromText($title))));
}

function fsPayload(string $variant): array {
	return match ($variant) {
		'initial' => ['WD FS Text' => ['first', 'A|B=C & é', '0'], 'WD FS Number' => 42, 'WD FS Date' => '2026-01-01', 'WD FS Page' => 'WD FS target'],
		'updated' => ['WD FS Text' => 'updated', 'WD FS Number' => 0, 'WD FS Date' => '2026-02-02', 'WD FS Page' => 'WD FS replacement'],
		default => []
	};
}

/** Exact map DB keys retired by the native renderers; keep real Page relations. */
function fsRetiredMapKeys(): array {
	return array_fill_keys([
		'Carte_des_arguments', 'Liste_des_arguments_pour', 'Liste_des_arguments_contre',
		'Liste_des_justifications', 'Liste_des_objections', 'Argument_map',
		'Pro_list', 'Con_list', 'Justification_list', 'Objection_list'
	], true);
}

/** Page IDs are a separate retirement from the historical map storage. */
function fsRetiredNumberKeys(): array {
	return array_fill_keys([
		'Argument_number', 'Debate_number', "Numéro_d'argument", 'Numéro_de_débat'
	], true);
}

function fsAssertNoRetiredNumberFields(array $snapshot, string $where): void {
	same([], array_intersect_key($snapshot['properties'], fsRetiredNumberKeys()),
		'No retired number fields: ' . $where);
	foreach ($snapshot['subobjects'] as $name => $child) {
		fsAssertNoRetiredNumberFields($child, $where . '/' . $name);
	}
}

/** Canonical page titles are now supplied by native MediaWiki identity. */
function fsRetiredTitleKeys(): array {
	return array_fill_keys([
		'Argument_page_name', "Nom_de_page_d'argument", 'Debate_name', 'Nom_de_débat'
	], true);
}

function fsAssertNoRetiredTitleFields(array $snapshot, string $where): void {
	same([], array_intersect_key($snapshot['properties'], fsRetiredTitleKeys()),
		'No retired title fields: ' . $where);
	foreach ($snapshot['subobjects'] as $name => $child) {
		fsAssertNoRetiredTitleFields($child, $where . '/' . $name);
	}
}

/** The section choices now use native categories only. */
function fsRetiredSectionKeys(): array {
	return array_fill_keys( [ 'Rubrique', 'Section' ], true );
}

function fsAssertNoRetiredSections( array $snapshot, string $where ): void {
	same( [], array_intersect_key( $snapshot['properties'], fsRetiredSectionKeys() ),
		'No retired section fields: ' . $where );
	foreach ( $snapshot['subobjects'] as $name => $child ) {
		fsAssertNoRetiredSections( $child, $where . '/' . $name );
	}
}

/** Debate topics now use the native page property only. */
function fsRetiredTopicKeys(): array {
	return array_fill_keys( [ 'Sujet_de_débat', 'Debate_topic' ], true );
}

function fsAssertNoRetiredTopics( array $snapshot, string $where ): void {
	same( [], array_intersect_key( $snapshot['properties'], fsRetiredTopicKeys() ),
		'No retired topic fields: ' . $where );
	foreach ( $snapshot['subobjects'] as $name => $child ) {
		fsAssertNoRetiredTopics( $child, $where . '/' . $name );
	}
}

/** The seven bibliographic and keyword fields now live in the native metadata index. */
function fsRetiredMetadataKeys(): array {
	return array_fill_keys( [
		'Mot-clé', 'Keyword', 'Auteur', 'Author',
		"Nom_d'ouvrage", 'Work_name', "Nom_d'article", 'Article_name',
		"Maison_d'édition", 'Publishing_house',
		"Lieu_d'édition", 'Place_of_publication',
		'Nom_de_site_Internet', 'Website_name',
	], true );
}

function fsAssertNoRetiredMetadata( array $snapshot, string $where ): void {
	same( [], array_intersect_key( $snapshot['properties'], fsRetiredMetadataKeys() ),
		'No retired native metadata fields: ' . $where );
	foreach ( $snapshot['subobjects'] as $name => $child ) {
		fsAssertNoRetiredMetadata( $child, $where . '/' . $name );
	}
}

/** Semantic fields removed from the pro/con web reference sections. */
function fsRetiredSideAuthorKeys(): array {
	return array_fill_keys(['Auteur_pour', 'Auteur_contre', 'Pro_author', 'Con_author'], true);
}

function fsAssertNoRetiredSideAuthors(array $snapshot, string $where): void {
	same([], array_intersect_key($snapshot['properties'], fsRetiredSideAuthorKeys()),
		'No retired side author fields: ' . $where);
	foreach ($snapshot['subobjects'] as $name => $child) {
		fsAssertNoRetiredSideAuthors($child, $where . '/' . $name);
	}
}

function fsAssertNoRetiredMapFields(array $snapshot, string $where): void {
	same([], array_intersect_key($snapshot['properties'], fsRetiredMapKeys()),
		'No retired map fields: ' . $where);
	foreach ($snapshot['subobjects'] as $name => $child) {
		fsAssertNoRetiredMapFields($child, $where . '/' . $name);
	}
}

/** Exact queue check only in the disposable Redis performance laboratory. */
function fsAssertEmptyPerformanceQueue(): void {
	check(defined('WD_TEST_MAP_PERFORMANCE') && getenv('WD_MAP_PERF_DISPOSABLE') === '1',
		'Performance queue assertion is lab-only');
	$db = MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase();
	$count = (int)$db->newSelectQueryBuilder()->select('COUNT(*)')->from('job')
		->caller(__METHOD__)->fetchField();
	same(0, $count, 'No actual unprocessed SQL jobs remain');
}
