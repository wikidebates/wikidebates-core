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

(static function (): void {
	foreach ( [ 'fr', 'en' ] as $language ) {
		$fields = ReferenceExtractor::config( $language )['fields'];
		$root = $language === 'fr' ? '{{Argument|citations={{Citation' : '{{Argument|quotes={{Quote';
		$quoteName = $language === 'fr' ? 'citation' : 'quote';
		$make = static function ( array $metadata, string $url = 'https://example.test/article' ) use (
			$fields, $root, $quoteName
		): string {
			$text = $root;
			foreach ( $metadata as $key => $value ) {
				$text .= '|' . $fields[$key][0] . '=' . $value;
			}
			return $text . '|' . $fields['link'][0] . '=' . $url .
				'|page=42|' . $quoteName . '=Secret {{Link|text=x}}|location=Section|warning=Keep}}}}';
		};
		$texts = [
			1 => $make( [ 'authors' => 'Ada Test', 'article' => 'Title', 'publisher' => '' ] ),
			2 => $make( [ 'article' => 'Title', 'work' => 'Journal', 'date' => '2000', 'number' => '2' ] ),
			3 => $make( [ 'authors' => 'Ada Test', 'article' => '«Other title»', 'work' => 'J. News', 'date' => '2000' ],
				'https://example.test/other#page=42' ),
			4 => $make( [ 'article' => 'Title', 'work' => 'Journal', 'date' => '2001', 'volume' => '5' ] ),
			5 => $make( [ 'article' => 'Different title', 'work' => 'Journal' ] ),
			6 => $make( [ 'authors' => 'Ada Test', 'article' => 'Title', 'date' => '2000' ], 'https://example.test/mirror' ),
			7 => $make( [ 'authors' => 'Other Test', 'article' => 'Title', 'date' => '2000' ] ),
			8 => $make( [ 'authors' => 'Ada Test', 'work' => 'Book' ] ),
		];
		$records = $hashes = [];
		foreach ( $texts as $id => $text ) {
			$scan = ReferenceExtractor::scan( $text, $language );
			Reconciliation::addPage( $records, $scan, $id, 200 + $id );
			$hashes[$id] = $scan['occurrences'][0]['hash'];
		}
		$snapshot = [
			'version' => 1, 'wiki' => $language . '-test', 'language' => $language,
			'sample' => false, 'references' => Reconciliation::finish( $records ),
		];
		$digest = str_repeat( 'b', 64 );
		$corpus = static fn ( int $id ): array =>
			[ 'kind' => 'corpus', 'hash' => $hashes[$id], 'note' => 'Same reviewed document' ];
		$external = [ 'kind' => 'external', 'url' => 'https://example.test/evidence',
			'note' => 'Reviewed original publication' ];
		$reason = [ 'reason' => 'Reviewed metadata' ];
		$plan = [
			'version' => 1, 'type' => Reconciliation::METADATA_PLAN,
			'wiki' => $snapshot['wiki'], 'snapshot_sha256' => $digest,
			'corrections' => [
				[ 'from' => $hashes[1], 'changes' => [ 'work' => 'Journal', 'number' => '2', 'date' => '2000' ],
					'evidence' => [ 'work' => $corpus( 2 ), 'number' => $corpus( 2 ), 'date' => $corpus( 2 ) ] ] + $reason,
				[ 'from' => $hashes[2], 'changes' => [ 'authors' => 'Ada Test' ],
					'evidence' => [ 'authors' => $corpus( 1 ) ] ] + $reason,
				[ 'from' => $hashes[3], 'changes' => [ 'work' => 'Journal News' ],
					'evidence' => [ 'work' => $external ], 'pages' => [ 3 ] ] + $reason,
			],
		];
		$actions = Reconciliation::plan( $snapshot, $digest, $plan );
		same( [ 1, 2, 3 ], array_keys( $actions ), 'Only selected reviewed metadata pages' );
		$report = [ 'version' => 1, 'wiki' => $snapshot['wiki'], 'snapshot_sha256' => $digest,
			'plan_sha256' => $digest, 'pages' => [] ];
		$merged = null;
		foreach ( $actions as $id => $action ) {
			$result = Reconciliation::rewrite( $texts[$id], $language, $action['rules'] );
			$record = ReferenceExtractor::extract( $result['text'], $language )[0];
			same( $action['rules'][$hashes[$id]]['to'], $record['hash'], 'Exact new metadata identity' );
			$link = '|' . $fields['link'][0] . '=';
			check( str_ends_with( $result['text'], strstr( $texts[$id], $link ) ),
				'Original link, fragment, page, quote and other parameters preserved' );
			if ( $id === 1 || $id === 2 ) {
				same( [
					'authors' => 'Ada Test', 'article' => 'Title', 'work' => 'Journal',
					'number' => '2', 'date' => '2000', 'link' => 'https://example.test/article',
				], $record['fields'], 'Complementary metadata creates a single complete identity' );
				check( !str_contains( $result['text'], '|' . $fields['publisher'][0] . '=' ),
					'Existing empty metadata is removed' );
				$merged ??= $record['hash'];
				same( $merged, $record['hash'], 'Both references converge on a previously absent identity' );
			} else {
				same( 'Journal News', $record['fields']['work'], 'Reviewed publication correction without an observed target' );
				same( '«Other title»', $record['fields']['article'], 'Unchanged quotation marks' );
			}
			$report['pages'][] = [ 'id' => $id, 'status' => 'ready', 'revision' => $action['revision'],
				'rules' => $action['rules'], 'occurrences' => 1,
				'old_sha256' => hash( 'sha256', $texts[$id] ), 'new_sha256' => hash( 'sha256', $result['text'] ) ];
		}
		same( array_keys( $actions ), array_keys( Reconciliation::approvedActions(
			$snapshot, $digest, $plan, $digest, $report, $digest, $digest
		) ), 'Approval reconstructs all metadata changes' );
		$tampered = $report;
		$tampered['pages'][0]['rules'][$hashes[1]]['changes']['work'] = 'Injected';
		rejects( static fn () => Reconciliation::approvedActions(
			$snapshot, $digest, $plan, $digest, $tampered, $digest, $digest
		), 'Preview cannot inject a field value' );
		$wrong = $actions[1]['rules'];
		$wrong[$hashes[1]]['to'] = str_repeat( '0', 64 );
		rejects( static fn () => Reconciliation::rewrite( $texts[1], $language, $wrong ),
			'Full reparse catches an incorrect final identity' );
		$badCases = [
			[ 'from' => $hashes[1], 'changes' => [ 'work' => 'Journal' ], 'evidence' => [] ],
			[ 'from' => $hashes[1], 'changes' => [ 'work' => '' ], 'evidence' => [ 'work' => $external ] ],
			[ 'from' => $hashes[1], 'changes' => [ 'work' => '{{Template}}' ], 'evidence' => [ 'work' => $external ] ],
			[ 'from' => $hashes[1], 'changes' => [ 'work' => 'L’œuvre' ], 'evidence' => [ 'work' => $external ] ],
			[ 'from' => $hashes[1], 'changes' => [ 'link' => 'https://example.test/new' ], 'evidence' => [ 'link' => $external ] ],
			[ 'from' => $hashes[1], 'changes' => [ 'page' => '99' ], 'evidence' => [ 'page' => $external ] ],
			[ 'from' => $hashes[1], 'changes' => [ 'authors' => 'anonymous' ], 'evidence' => [ 'authors' => $external ] ],
			[ 'from' => $hashes[1], 'changes' => [ 'authors' => 'Ada Test' ], 'evidence' => [ 'authors' => $external ] ],
			[ 'from' => $hashes[1], 'changes' => [ 'work' => 'Journal' ], 'evidence' => [ 'work' => $corpus( 5 ) ] ],
			[ 'from' => $hashes[1], 'changes' => [ 'work' => 'Invented' ], 'evidence' => [ 'work' => $corpus( 2 ) ] ],
			[ 'from' => $hashes[1], 'changes' => [ 'work' => 'Journal', 'volume' => '5' ],
				'evidence' => [ 'work' => $corpus( 2 ), 'volume' => $corpus( 4 ) ] ],
			[ 'from' => $hashes[1], 'changes' => [ 'work' => 'Journal', 'date' => '2001' ],
				'evidence' => [ 'work' => $corpus( 2 ), 'date' => $external ] ],
			[ 'from' => $hashes[2], 'changes' => [ 'date' => '2001' ], 'evidence' => [ 'date' => $external ] ],
			[ 'from' => $hashes[2], 'changes' => [ 'number' => '3' ], 'evidence' => [ 'number' => $external ] ],
			[ 'from' => $hashes[6], 'changes' => [ 'work' => 'Journal' ], 'evidence' => [ 'work' => $corpus( 2 ) ] ],
			[ 'from' => $hashes[3], 'changes' => [ 'article' => 'Other title' ], 'evidence' => [ 'article' => $external ] ],
			[ 'from' => $hashes[8], 'changes' => [ 'article' => 'Book chapter' ], 'evidence' => [ 'article' => $external ] ],
			[ 'from' => $hashes[1], 'changes' => [ 'work' => 'Title' ], 'evidence' => [ 'work' => $external ] ],
			[ 'from' => $hashes[1], 'changes' => [ 'work' => 'Journal' ],
				'evidence' => [ 'work' => [ 'url' => 'file:///etc/passwd' ] + $external ] ],
		];
		foreach ( $badCases as $correction ) {
			$bad = $plan;
			$bad['corrections'] = [ $correction + $reason ];
			rejects( static fn () => Reconciliation::plan( $snapshot, $digest, $bad ),
				'Unsafe or unsupported metadata correction refused' );
		}
		$bad = $plan;
		$bad['corrections'][] = [ 'from' => $hashes[1], 'changes' => [ 'authors' => 'Other Test' ],
			'evidence' => [ 'authors' => $external ] ] + $reason;
		rejects( static fn () => Reconciliation::plan( $snapshot, $digest, $bad ), 'Repeated source refused' );
		$bad = $plan;
		$bad['corrections'][0]['changes']['authors'] = 'Other Test';
		$bad['corrections'][0]['evidence']['authors'] = $external;
		rejects( static fn () => Reconciliation::plan( $snapshot, $digest, $bad ),
			'Cannot use a donor field that the same plan replaces' );
		$bad = $plan;
		$bad['keyboard_normalization'] = true;
		rejects( static fn () => Reconciliation::plan( $snapshot, $digest, $bad ), 'Separate keyboard plan required' );
		$sample = $snapshot;
		$sample['sample'] = true;
		rejects( static fn () => Reconciliation::plan( $sample, $digest, $plan ), 'Full export required' );
		rejects( static fn () => Reconciliation::rebaseKeyboardPlan( $snapshot, $digest, $plan, $snapshot, $digest ),
			'Reviewed field evidence cannot be silently rebased' );
	}
	echo "OK: reviewed metadata plans, complementary evidence, exact previews and protected edition fields\n";
})();
