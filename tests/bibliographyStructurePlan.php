<?php

use MediaWiki\Extension\Wikidebates\Bibliography\Reconciliation;
use MediaWiki\Extension\Wikidebates\Bibliography\ReferenceExtractor;

(static function (): void {
	foreach ( [ 'fr', 'en' ] as $language ) {
		$fields = ReferenceExtractor::config( $language )['fields'];
		$workName = $fields['work'][0];
		$publisherName = $fields['publisher'][0];
		$authorName = $fields['authors'][0];
		$linkName = $fields['link'][0];
		$root = $language === 'fr' ? '{{Argument|citations={{Citation' : '{{Argument|quotes={{Quote';
		$quoteName = $language === 'fr' ? 'citation' : 'quote';
		$make = static fn ( string $metadata ): string => $root . '|' . $metadata .
			'|' . $authorName . '=Ada Test|date=2000|page=42|' . $quoteName . '=Secret {{Link|text=x}}' .
			'|' . $linkName . '=https://example.test/doc#page=42|location=Section|warning=Keep}}}}';
		$texts = [
			1 => $make( $workName . '=Journal' ),
			2 => $make( $workName . '=«Article title»|article= ' ),
			3 => $make( 'article=«Book title»|' . $publisherName . '=Press|volume=' ),
			4 => $make( 'article=Other book|' . $workName . '=Other Press' ),
			5 => $make( 'article=Article without publication' ),
			6 => $make( 'article=Real chapter|' . $workName . '=Collected book|' . $publisherName . '=Press' ),
			7 => $make( 'article=Book with redundant publisher|' . $workName . '=Press|' . $publisherName . '=Press' ),
		];
		$records = $hashes = [];
		foreach ( $texts as $id => $text ) {
			$scan = ReferenceExtractor::scan( $text, $language );
			Reconciliation::addPage( $records, $scan, $id, 100 + $id );
			$hashes[$id] = $scan['occurrences'][0]['hash'];
		}
		$snapshot = [
			'version' => 1, 'wiki' => $language . '-test', 'language' => $language,
			'sample' => false, 'references' => Reconciliation::finish( $records ),
		];
		$digest = str_repeat( 'a', 64 );
		$evidence = [ 'reason' => 'Verified structure', 'evidence' => 'Fixture original document',
			'source_url' => 'https://example.test/doc' ];
		$plan = [
			'version' => 1, 'type' => Reconciliation::STRUCTURE_PLAN,
			'wiki' => $snapshot['wiki'], 'snapshot_sha256' => $digest,
			'corrections' => [
				[ 'from' => $hashes[1], 'operation' => 'complete_article', 'article' => 'Title' ] + $evidence,
				[ 'from' => $hashes[2], 'operation' => 'work_to_article', 'publication' => 'Journal' ] + $evidence,
				[ 'from' => $hashes[3], 'operation' => 'article_to_work' ] + $evidence,
				[ 'from' => $hashes[4], 'operation' => 'article_to_work_and_publisher' ] + $evidence,
				[ 'from' => $hashes[5], 'operation' => 'complete_work', 'publication' => 'Journal' ] + $evidence,
				[ 'from' => $hashes[7], 'operation' => 'article_to_work', 'pages' => [ 7 ] ] + $evidence,
			],
		];
		$actions = Reconciliation::plan( $snapshot, $digest, $plan );
		same( [ 1, 2, 3, 4, 5, 7 ], array_keys( $actions ), 'All explicit operations, no unrelated page' );
		$report = [ 'version' => 1, 'wiki' => $snapshot['wiki'], 'snapshot_sha256' => $digest,
			'plan_sha256' => $digest, 'pages' => [] ];
		$afterFields = [
			1 => [ 'article' => 'Title', 'work' => 'Journal' ],
			2 => [ 'article' => '«Article title»', 'work' => 'Journal' ],
			3 => [ 'work' => '«Book title»', 'publisher' => 'Press' ],
			4 => [ 'work' => 'Other book', 'publisher' => 'Other Press' ],
			5 => [ 'article' => 'Article without publication', 'work' => 'Journal' ],
			7 => [ 'work' => 'Book with redundant publisher', 'publisher' => 'Press' ],
		];
		foreach ( $actions as $id => $action ) {
			$rewritten = Reconciliation::rewrite( $texts[$id], $language, $action['rules'] );
			if ( in_array( $id, [ 3, 4, 7 ], true ) ) {
				check( !str_contains( $rewritten['text'], '|article=' ), 'Moved article parameter is removed entirely' );
				check( !str_contains( $rewritten['text'], '|volume=' ), 'Other empty bibliographic fields are omitted on reclassification' );
			}
			$record = ReferenceExtractor::extract( $rewritten['text'], $language )[0];
			same( [ 'authors' => 'Ada Test' ] + $afterFields[$id] + [ 'date' => '2000' ],
				$record['fields'], 'Expected title movements with all other fields preserved' );
			same( $action['rules'][$hashes[$id]]['to'], $record['hash'], 'Exact new metadata identity' );
			$tail = strstr( $texts[$id], '|' . $authorName . '=' );
			check( str_ends_with( $rewritten['text'], $tail ), 'Quote, link fragment, page and unrelated bytes untouched' );
			$report['pages'][] = [ 'id' => $id, 'status' => 'ready', 'revision' => $action['revision'],
				'rules' => $action['rules'], 'occurrences' => 1,
				'old_sha256' => hash( 'sha256', $texts[$id] ), 'new_sha256' => hash( 'sha256', $rewritten['text'] ) ];
		}
		same( array_keys( $actions ), array_keys( Reconciliation::approvedActions(
			$snapshot, $digest, $plan, $digest, $report, $digest, $digest
		) ), 'Approval reconstructs literal movements, preserving quoted titles' );
		$tampered = $report;
		$tampered['pages'][0]['rules'][$hashes[1]]['changes']['date'] = '1999';
		rejects( static fn () => Reconciliation::approvedActions(
			$snapshot, $digest, $plan, $digest, $tampered, $digest, $digest
		), 'A report cannot inject another metadata field' );
		$invalid = [
			[ 'from' => $hashes[6], 'operation' => 'article_to_work' ],
			[ 'from' => $hashes[6], 'operation' => 'article_to_work_and_publisher' ],
			[ 'from' => $hashes[3], 'operation' => 'complete_article', 'article' => 'Other' ],
			[ 'from' => $hashes[1], 'operation' => 'complete_article', 'article' => '{{Unsafe}}' ],
			[ 'from' => $hashes[1], 'operation' => 'complete_article', 'article' => 'Title', 'authors' => 'Injected' ],
			[ 'from' => $hashes[1], 'operation' => 'work_to_article', 'publication' => 'Journal' ],
			[ 'from' => $hashes[1], 'operation' => 'complete_article', 'article' => 'L’œuvre' ],
			[ 'from' => $hashes[1], 'operation' => 'complete_article', 'article' => 'Title', 'source_url' => 'file:///etc/passwd' ],
		];
		foreach ( $invalid as $correction ) {
			$bad = $plan;
			$bad['corrections'] = [ $correction + $evidence ];
			rejects( static fn () => Reconciliation::plan( $snapshot, $digest, $bad ), 'Unsafe structure operation refused' );
		}
		$bad = $plan;
		unset( $bad['corrections'][0]['evidence'] );
		rejects( static fn () => Reconciliation::plan( $snapshot, $digest, $bad ), 'Evidence mandatory' );
		$bad = $plan;
		$bad['keyboard_normalization'] = true;
		rejects( static fn () => Reconciliation::plan( $snapshot, $digest, $bad ), 'No mixed normalization and structure plans' );
		$sample = $snapshot;
		$sample['sample'] = true;
		rejects( static fn () => Reconciliation::plan( $sample, $digest, $plan ), 'No sampled structure plan' );
		rejects( static fn () => Reconciliation::rebaseKeyboardPlan( $snapshot, $digest, $plan, $snapshot, $digest ),
			'Keyboard rebase cannot reinterpret a structure plan' );
		$oldPlan = $plan;
		unset( $oldPlan['type'] );
		$oldPlan['corrections'] = [ [ 'from' => $hashes[1], 'to' => $hashes[3], 'reason' => 'Ordinary correction' ] ];
		rejects( static fn () => Reconciliation::plan( $snapshot, $digest, $oldPlan ), 'Ordinary cross-kind prohibition retained' );
		$wrong = $actions[2]['rules'];
		$wrong[$hashes[2]]['to'] = str_repeat( '0', 64 );
		rejects( static fn () => Reconciliation::rewrite( $texts[2], $language, $wrong ), 'Reparse catches wrong identity' );
		$duplicate = str_replace( $workName . '=Journal', $workName . '=Journal|' . $workName . '=Journal', $texts[1] );
		rejects( static fn () => Reconciliation::rewrite( $duplicate, $language, $actions[1]['rules'] ),
			'Ambiguous duplicate parameters refused' );
	}
	echo "OK: explicit bibliography structure plans, literal title movements, protected metadata and approved exact preview\n";
})();
