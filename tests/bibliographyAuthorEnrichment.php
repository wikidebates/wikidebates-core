<?php

use MediaWiki\Extension\Wikidebates\Bibliography\Reconciliation;
use MediaWiki\Extension\Wikidebates\Bibliography\ReferenceAuthorAudit;
use MediaWiki\Extension\Wikidebates\Bibliography\ReferenceExtractor;

(static function (): void {
	$make = static function ( string $lang, array $fields, string $extra = '' ): string {
		$config = ReferenceExtractor::config( $lang )['fields'];
		$params = [];
		foreach ( $fields as $key => $value ) {
			$params[] = $config[$key][0] . '=' . $value;
		}
		return ( $lang === 'fr' ? '{{Argument|citations={{Citation|' : '{{Argument|quotes={{Quote|' ) .
			implode( '|', $params ) . '|page=42|location=|warning=Keep' . $extra .
			( $lang === 'fr' ? '|citation=Secret}}}}' : '|quote=Secret}}}}' );
	};
	$url = 'https://example.test/article/one';
	$frArticle = [ 'article' => 'Exact article title', 'work' => 'Journal', 'date' => '4 mars 2000', 'link' => $url ];
	$enArticle = array_replace( $frArticle, [ 'date' => '4 March 2000' ] ) + [ 'authors' => 'Ada Test' ];
	$ambiguous = [ 'article' => 'Another title with competing authors', 'work' => 'Journal', 'date' => '2000-03-04' ];
	$weak = [ 'work' => 'An autonomous work without anchors' ];
	$book = [ 'work' => 'Exact independent book title', 'date' => '2000', 'publisher' => 'Press' ];
	$homepage = [ 'article' => 'Title on homepage', 'link' => 'https://example.test/' ];
	$shared = [ 'article' => 'Title in collection', 'link' => 'https://example.test/collection' ];
	$placeholder = [ 'article' => 'Placeholder attribution', 'link' => 'https://example.test/placeholder' ];
	$fr = [
		1 => $make( 'fr', $frArticle + [ 'authors' => '' ], '|volume= |numéro=|édition=' ),
		2 => $make( 'fr', $frArticle ),
		3 => $make( 'fr', $ambiguous ),
		4 => $make( 'fr', $weak ),
		5 => $make( 'fr', $book ),
		6 => $make( 'fr', $homepage ),
		7 => $make( 'fr', $shared ),
		8 => $make( 'fr', $placeholder ),
		9 => $make( 'fr', [ 'work' => 'Existing attributed book', 'authors' => 'Ada Test' ], '|article=|date=' ),
		10 => $make( 'fr', [ 'work' => 'Book with duplicate parameter', 'authors' => 'Ada Test' ], '|article=|article=' ),
	];
	// Two occurrences of the same identity, only one has an empty field.
	$first = $make( 'fr', [ 'work' => 'Existing attributed book', 'authors' => 'Ada Test' ] );
	$fr[9] = substr( $fr[9], 0, -2 ) . substr( $first, strlen( '{{Argument|citations=' ), -2 ) . '}}';
	$en = [
		1 => $make( 'en', $enArticle ),
		2 => $make( 'en', $ambiguous + [ 'authors' => 'Ada Test' ] ),
		3 => $make( 'en', $ambiguous + [ 'authors' => 'Other Test' ] ),
		4 => $make( 'en', $weak + [ 'authors' => 'Ada Test' ] ),
		5 => $make( 'en', $book + [ 'authors' => 'Ada Test' ] ),
		6 => $make( 'en', $homepage + [ 'authors' => 'Ada Test' ] ),
		7 => $make( 'en', $shared + [ 'authors' => 'Ada Test' ] ),
		8 => $make( 'en', [ 'article' => 'Another document in collection', 'link' => $shared['link'], 'authors' => 'Other Test' ] ),
		9 => $make( 'en', $placeholder + [ 'authors' => 'Unknown' ] ),
	];
	$input = static function ( string $language, array $texts ): array {
		$records = [];
		$stats = [ 'occurrences' => 0, 'empty_metadata_occurrences' => 0, 'empty_metadata_parameters' => 0 ];
		foreach ( $texts as $id => $text ) {
			$scan = ReferenceExtractor::scan( $text, $language );
			foreach ( $scan['occurrences'] as $record ) {
				$count = count( $record['empty_metadata'] );
				$stats['occurrences']++;
				$stats['empty_metadata_occurrences'] += (int)( $count > 0 );
				$stats['empty_metadata_parameters'] += $count;
			}
			Reconciliation::addPage( $records, $scan, $id, 100 + $id );
		}
		$stats['distinct_references'] = count( $records );
		return [
			'sha256' => str_repeat( $language === 'fr' ? 'a' : 'b', 64 ),
			'data' => [
				'version' => 1, 'wiki' => $language . '-test', 'language' => $language, 'sample' => false,
				'references' => Reconciliation::finish( $records ), 'statistics' => $stats,
			],
		];
	};
	$inputs = [ 'fr' => $input( 'fr', $fr ), 'en' => $input( 'en', $en ) ];
	$result = ReferenceAuthorAudit::prepare( $inputs );
	$report = $result['report'];
	$stats = $report['statistics']['fr'];
	same( 7, $stats['missing_authors'], 'Every distinct authorless reference included' );
	same( 2, $stats['proposed_authors'], 'Cross-language dated article and exact book edition proposed' );
	same( 3, $stats['proposed_authors_occurrences'], 'Page repetitions included' );
	same( 1, $stats['statuses']['ambiguous'], 'Conflicting authors block proposal' );
	same( 4, $stats['statuses']['weak_unique'], 'Weak title, homepage, shared URL and placeholder not proposed' );
	same( 1, $stats['unsafe_empty_metadata_occurrences'], 'Duplicate parameters counted but not rewritten' );
	same( 4, $stats['planned_pages'], 'Three author pages and one cleanup-only page' );
	same( 4, $stats['planned_occurrences'], 'Only actual changed occurrences counted' );
	$plan = $result['plans']['fr'];
	$actions = Reconciliation::plan( $inputs['fr']['data'], $inputs['fr']['sha256'], $plan );
	same( [ 1, 2, 5, 9 ], array_keys( $actions ), 'No unrelated pages or unsafe duplicates' );
	$rows = [];
	foreach ( $actions as $id => $action ) {
		$rewrite = Reconciliation::rewrite( $fr[$id], 'fr', $action['rules'] );
		check( !preg_match( '/\|(?:article|volume|numéro|édition|date|auteurs)=\s*(?=\||}})/u', $rewrite['text'] ),
			'Empty bibliography metadata removed' );
		check( str_contains( $rewrite['text'], '|page=42|location=|warning=Keep' ), 'Non-metadata fields unchanged' );
		if ( $id === 9 ) {
			same( 1, $rewrite['occurrences'], 'Only the occurrence containing empty parameters is counted' );
			same( 2, count( ReferenceExtractor::scan( $rewrite['text'], 'fr' )['occurrences'] ), 'Both citations survive' );
			$rule = array_values( $action['rules'] )[0];
			same( 2, $rule['count'], 'Match all equal identities' );
			same( 1, $rule['changed_count'], 'Cleanup changes only one equal identity' );
		} else {
			same( 'Ada Test', ReferenceExtractor::extract( $rewrite['text'], 'fr' )[0]['fields']['authors'],
				'Only missing author is completed' );
		}
		$rows[] = [ 'id' => $id, 'status' => 'ready', 'revision' => $action['revision'], 'rules' => $action['rules'],
			'old_sha256' => hash( 'sha256', $fr[$id] ), 'new_sha256' => hash( 'sha256', $rewrite['text'] ),
			'occurrences' => $rewrite['occurrences'] ];
	}
	$preview = [ 'version' => 1, 'wiki' => 'fr-test', 'snapshot_sha256' => $inputs['fr']['sha256'],
		'plan_sha256' => $inputs['fr']['sha256'], 'pages' => $rows ];
	same( array_keys( $actions ), array_keys( Reconciliation::approvedActions(
		$inputs['fr']['data'], $inputs['fr']['sha256'], $plan, $inputs['fr']['sha256'],
		$preview, $inputs['fr']['sha256'], $inputs['fr']['sha256']
	) ), 'Author and cleanup approval reconstructs exact rules' );
	$bad = $plan;
	$bad['corrections'][0]['authors'] = 'Unknown';
	rejects( static fn () => Reconciliation::plan( $inputs['fr']['data'], $inputs['fr']['sha256'], $bad ),
		'Do not invent placeholder authors' );
	$bad = $plan;
	$bad['corrections'][0]['article'] = 'Injected';
	rejects( static fn () => Reconciliation::plan( $inputs['fr']['data'], $inputs['fr']['sha256'], $bad ),
		'Author plan cannot change other metadata' );
	$bad = $plan;
	$bad['corrections'][0]['from'] = ReferenceExtractor::extract( $fr[9], 'fr' )[0]['hash'];
	rejects( static fn () => Reconciliation::plan( $inputs['fr']['data'], $inputs['fr']['sha256'], $bad ),
		'Existing author cannot be overwritten' );
	$bad = $inputs;
	unset( $bad['fr']['data']['references'][0]['pages'][0]['empty_metadata_occurrences'] );
	rejects( static fn () => ReferenceAuthorAudit::prepare( $bad ), 'Fresh cleanup counts mandatory' );
	$external = $plan;
	$external['corrections'][0]['evidence'] = [ 'kind' => 'external', 'url' => $url, 'note' => 'Original fixture byline' ];
	same( $actions, Reconciliation::plan( $inputs['fr']['data'], $inputs['fr']['sha256'], $external ),
		'External evidence also supports exact missing-author-only actions' );
	check( !str_contains( json_encode( $report ), 'Secret' ) &&
		!str_contains( json_encode( $report ), '"pages"' ), 'Editorial report excludes quote text and page identifiers' );
	// External metadata is a distinct source, matched by exact original
	// export and URL. Weak bylines, conflicting authors, title mismatch and
	// different publication dates cannot become a bulk proposal.
	$findByTitle = [];
	foreach ( $report['findings'] as $finding ) {
		$findByTitle[$finding['fields']['article'] ?? $finding['fields']['work']] = $finding;
	}
	$row = static function ( array $finding, array $candidates ): array {
		return [
			'language' => $finding['language'], 'wiki' => $finding['wiki'], 'hash' => $finding['hash'],
			'requested_url' => $finding['fields']['link'], 'final_url' => 'https://example.test/actual-document',
			'candidates' => $candidates,
		];
	};
	$externalRows = [
		$row( $findByTitle['Title on homepage'], [ [
			'method' => 'jsonld', 'title' => 'Title on homepage', 'authors' => 'Ada Test',
		] ] ),
		$row( $findByTitle['Title in collection'], [ [
			'method' => 'highwire', 'title' => 'Different document', 'authors' => 'Ada Test',
		] ] ),
		$row( $findByTitle['Placeholder attribution'], [ [
			'method' => 'jsonld', 'title' => 'Placeholder attribution', 'authors' => 'Ada Test',
		] ] ),
	];
	$externalEvidence = [ 'version' => 1, 'type' => 'bibliography-author-evidence',
		'source_sha256' => $report['source_sha256'], 'results' => $externalRows ];
	$extended = ReferenceAuthorAudit::prepare( $inputs, $externalEvidence );
	same( 3, $extended['report']['statistics']['fr']['proposed_authors'], 'Matching external byline adds one author proposal' );
	same( 1, $extended['report']['statistics']['fr']['external_proposed_authors'], 'External proposal counted separately' );
	same( 1, $extended['report']['statistics']['fr']['statuses']['external_corpus_conflict'], 'Conflicting corpus attribution held' );
	same( 1, $extended['report']['statistics']['fr']['statuses']['external_title_not_matched'], 'Wrong title refused' );
	$bad = $externalEvidence;
	$bad['results'][0]['requested_url'] = 'https://example.test/other';
	rejects( static fn () => ReferenceAuthorAudit::prepare( $inputs, $bad ), 'Cannot reuse evidence from another URL' );
	$bad = $externalEvidence;
	$bad['source_sha256']['en'] = str_repeat( 'c', 64 );
	rejects( static fn () => ReferenceAuthorAudit::prepare( $inputs, $bad ), 'Cannot reuse evidence from another export' );
	$weakEvidence = $externalEvidence;
	$weakEvidence['results'][0]['candidates'][0]['method'] = 'og_byline';
	same( 2, ReferenceAuthorAudit::prepare( $inputs, $weakEvidence )['report']['statistics']['fr']['proposed_authors'],
		'Generic page bylines remain review-only' );
	$conflictEn = $en;
	$conflictEn[10] = $make( 'en', array_replace( $enArticle, [ 'authors' => 'Conflicting Test', 'work' => 'Another Journal' ] ) );
	$conflictResult = ReferenceAuthorAudit::prepare( [ 'fr' => $inputs['fr'], 'en' => $input( 'en', $conflictEn ) ] );
	$conflictFinding = array_column( $conflictResult['report']['findings'], null, 'hash' )[
		ReferenceExtractor::extract( $fr[1], 'fr' )[0]['hash']
	];
	same( 'ambiguous', $conflictFinding['status'], 'Contradictory bylines on the same document URL cannot be ignored' );
	$after = $fr;
	foreach ( $actions as $id => $action ) {
		$after[$id] = Reconciliation::rewrite( $fr[$id], 'fr', $action['rules'] )['text'];
	}
	$again = ReferenceAuthorAudit::prepare( [ 'fr' => $input( 'fr', $after ), 'en' => $inputs['en'] ] );
	same( 0, $again['report']['statistics']['fr']['planned_pages'], 'Idempotent after accepted corrections and cleanup' );
	echo "OK: bulk cross-wiki author proposals, conflicts, exact cleanup counts and idempotent reviewed enrichment\n";
})();
