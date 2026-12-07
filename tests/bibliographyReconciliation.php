<?php

use MediaWiki\Extension\Wikidebates\Bibliography\Reconciliation;
use MediaWiki\Extension\Wikidebates\Bibliography\ReferenceExtractor;

(static function (): void {
	$source = "{{Argument\n|citations={{Citation\n|auteurs= E. Durkheim \n|ouvrage=Le Suicide\n|édition=PUF\n|date=1960\n|page=42\n|citation=Texte avec {{Lien|page=Exemple}} et [[test|label]]\n|lien=https://example.test/book#page=42\n|localisation=Partie II\n|avertissements=Avertissement\n}}\n|résumé=Un texte inchangé\n}}";
	$target = "{{Débat|bibliographie-pour={{Référence bibliographique pour|auteurs=Émile Durkheim|ouvrage=Le Suicide|édition=Presses universitaires de France|lieu=Paris|date=1960}}}}";
	$otherEdition = str_replace( '1960', '1990', $target );
	$scan = ReferenceExtractor::scan( $source, 'fr' );
	same( 1, count( $scan['occurrences'] ), 'One eligible occurrence' );
	check( $scan['occurrences'][0]['editable'], 'Canonical citation can be rewritten' );
	same( ReferenceExtractor::extract( $source, 'fr' )[0]['fields'], $scan['occurrences'][0]['fields'],
		'Audit and existing autocomplete agree' );
	$records = [];
	foreach ( [ $source, $target, $otherEdition, $source ] as $i => $text ) {
		Reconciliation::addPage( $records, ReferenceExtractor::scan( $text, 'fr' ), $i + 1, 100 + $i );
	}
	$snapshot = [
		'version' => 1, 'wiki' => 'fr-test', 'language' => 'fr',
		'references' => Reconciliation::finish( $records ),
	];
	$from = ReferenceExtractor::extract( $source, 'fr' )[0]['hash'];
	$to = ReferenceExtractor::extract( $target, 'fr' )[0]['hash'];
	$edition = ReferenceExtractor::extract( $otherEdition, 'fr' )[0]['hash'];
	$groups = Reconciliation::candidates( $snapshot['references'] );
	check( in_array( 3, array_map( static fn ( array $g ): int => count( $g['hashes'] ), $groups ), true ),
		'Candidates include conflicting editions without merging them' );
	$digest = str_repeat( 'a', 64 );
	$plan = [
		'version' => 1, 'wiki' => 'fr-test', 'snapshot_sha256' => $digest,
		'corrections' => [ [
			'from' => $from, 'to' => $to, 'reason' => 'Spelling and publisher variants',
			'edition_evidence' => 'Same edition verified in fixture', 'pages' => [ 1 ],
		] ],
	];
	$actions = Reconciliation::plan( $snapshot, $digest, $plan );
	same( [ 1 ], array_keys( $actions ), 'Optional explicit source page selection' );
	same( 100, $actions[1]['revision'], 'Frozen source revision' );
	$preview = Reconciliation::rewrite( $source, 'fr', $actions[1]['rules'] );
	$expected = str_replace(
		[ '|date=1960', '|auteurs= E. Durkheim ', '|édition=PUF' ],
		[ "|lieu=Paris\n|date=1960", '|auteurs= Émile Durkheim ', '|édition=Presses universitaires de France' ],
		$source
	);
	same( $expected, $preview['text'], 'Only exact metadata and one missing field changed byte-for-byte' );
	same( 1, $preview['occurrences'], 'One rewritten occurrence' );
	same( $to, ReferenceExtractor::extract( $preview['text'], 'fr' )[0]['hash'], 'New metadata matches chosen observed source' );
	check( !str_contains( json_encode( $snapshot ), 'Texte avec' ), 'Export excludes quoted text' );
	check( !str_contains( json_encode( $snapshot ), '#page=42' ), 'Passage link never exported' );
	$bad = $plan;
	$bad['corrections'][0]['to'] = $edition;
	rejects( static fn () => Reconciliation::plan( $snapshot, $digest, $bad ), 'Conflicting dates rejected' );
	$bad = $plan;
	unset( $bad['corrections'][0]['edition_evidence'] );
	rejects( static fn () => Reconciliation::plan( $snapshot, $digest, $bad ), 'No edition changes without explicit evidence' );
	rejects( static fn () => Reconciliation::plan( $snapshot, str_repeat( 'b', 64 ), $plan ), 'Snapshot digest mismatch' );
	$bad = $plan;
	$bad['corrections'][0]['to'] = str_repeat( 'b', 64 );
	rejects( static fn () => Reconciliation::plan( $snapshot, $digest, $bad ), 'No invented target' );
	$unsafe = str_replace( '|date=1960', '|date=1960|date=1960', $source );
	rejects( static fn () => Reconciliation::rewrite( $unsafe, 'fr', $actions[1]['rules'] ), 'Duplicate parameters refused' );
	rejects( static fn () => Reconciliation::rewrite( '<pre>' . $source . '</pre>', 'fr', $actions[1]['rules'] ), 'Examples outside primary root refused' );
	rejects( static fn () => Reconciliation::rewrite( $target, 'fr', $actions[1]['rules'] ), 'Missing source occurrence refused' );
	$en = '{{Argument|quotes={{Quote|authors=Ada|work=Book|issue=4|quote={{Other|x=y}}|page=7|date=2000}}}}';
	$es = ReferenceExtractor::scan( $en, 'en' )['occurrences'][0];
	$er = [ $es['hash'] => [ 'changes' => [ 'authors' => 'Ada Lovelace', 'publisher' => 'Press' ],
		'count' => 1, 'editable' => 1 ] ];
	same( '{{Argument|quotes={{Quote|authors=Ada Lovelace|work=Book|issue=4|quote={{Other|x=y}}|page=7|publisher=Press|date=2000}}}}',
		Reconciliation::rewrite( $en, 'en', $er )['text'], 'EN preserves issue, page and nested excerpt' );

	// Date equivalence is deliberately narrow; no inference of precision.
	foreach ( [
		[ '04 mar 2022', 'fr', '2022-03-04' ],
		[ '4 mars 2022', 'fr', '2022-03-04' ],
		[ '04 mars 2022', 'fr', '2022-03-04' ],
		[ '05/05/2021', 'fr', '2021-05-05' ],
		[ '1 février 1935', 'fr', '1935-02-01' ],
		[ '1er février 1935', 'fr', '1935-02-01' ],
		[ '08-10-2021', 'fr', '2021-10-08' ],
		[ '08-10-2021', 'en', null ],
		[ '2021/10/08', 'fr', '2021-10-08' ],
		[ '2021/10/08', 'en', '2021-10-08' ],
		[ '29-02-2021', 'fr', null ],
		[ '2er juin 2021', 'fr', null ],
		[ '2021/02/29', 'en', null ],
		[ 'March 29, 2025', 'en', '2025-03-29' ],
		[ '29 March 2025', 'en', '2025-03-29' ],
		[ '28/12/2021', 'en', '2021-12-28' ],
		[ '12/28/2021', 'en', '2021-12-28' ],
		[ '03/04/2022', 'fr', '2022-04-03' ],
		[ '03/04/2022', 'en', null ],
		[ '03/03/2022', 'en', '2022-03-03' ],
		[ '2024-02-29', 'en', '2024-02-29' ],
		[ '2023-02-29', 'en', null ],
		[ '31 avril 2022', 'fr', null ],
		[ '1900-02-29', 'fr', null ],
		[ '4 mars 22', 'fr', null ],
		[ 'mars 2022', 'fr', null ],
		[ '2022', 'fr', null ],
		[ 'vers 4 mars 2022', 'fr', null ],
		[ '2021-2022', 'en', null ],
	] as [ $value, $lang, $expectedDay ] ) {
		same( $expectedDay, ReferenceExtractor::dateKey( $value, $lang ), 'Date key: ' . $value . ' / ' . $lang );
	}
	$dated = str_replace( '1960', '04 mar 2022', $source );
	$datedTarget = str_replace( '1960', '4 mars 2022', $source );
	$datedOther = str_replace( '1960', '5 mars 2022', $source );
	$datedRecords = [];
	foreach ( [ $dated, $datedTarget, $datedOther ] as $i => $text ) {
		Reconciliation::addPage( $datedRecords, ReferenceExtractor::scan( $text, 'fr' ), $i + 1, 200 + $i );
	}
	$datedSnapshot = $snapshot;
	$datedSnapshot['references'] = Reconciliation::finish( $datedRecords );
	$datedPlan = [
		'version' => 1, 'wiki' => 'fr-test', 'snapshot_sha256' => $digest,
		'corrections' => [ [
			'from' => ReferenceExtractor::extract( $dated, 'fr' )[0]['hash'],
			'to' => ReferenceExtractor::extract( $datedTarget, 'fr' )[0]['hash'],
			'reason' => 'Same date, two representations',
			'edition_evidence' => 'Same complete calendar date (2022-03-04)',
		] ],
	];
	$datedActions = Reconciliation::plan( $datedSnapshot, $digest, $datedPlan );
	same( $datedTarget, Reconciliation::rewrite( $dated, 'fr', $datedActions[1]['rules'] )['text'],
		'Only equivalent date text changed, with all source-specific bytes preserved' );
	$datedPlan['corrections'][0]['to'] = ReferenceExtractor::extract( $datedOther, 'fr' )[0]['hash'];
	rejects( static fn () => Reconciliation::plan( $datedSnapshot, $digest, $datedPlan ),
		'Actual one-day difference still refused' );

	// Keyboard cleanup composes with the previous plan, without requiring
	// an already observed spelling or changing citation/link bytes.
	foreach ( [ 'fr', 'en' ] as $lang ) {
		same( "L'oeuvre d'Émile «Ae» - Oe... et ae", ReferenceExtractor::keyboardValue(
			"L’œuvre d’Émile «Æ» – Œ…\u{202F}et æ", $lang ), 'Keyboard normalization' );
		same( "d'Ada - Gérardin-Laverge", ReferenceExtractor::keyboardValue(
			'dʼAda – Gérardin‑Laverge', $lang ), 'Modifier apostrophe and nonbreaking hyphen' );
		same( '«French» “English” "straight"', ReferenceExtractor::keyboardValue(
			'«French» “English” "straight"', $lang ), 'All double quotation marks remain unchanged' );
		foreach ( [ "''L’œuvre''", "L’'ouvrage", 'https://example.test/œ', '[[œ]]', 'Émile' ] as $protected ) {
			same( $protected, ReferenceExtractor::keyboardValue( $protected, $lang ), 'Protected keyboard value' );
		}
	}
	$straight = "{{Argument|quotes={{Quote|authors=Ada|work=L'oeuvre|quote=Texte d’auteur…|link=https://example.test/book#page=42}}}}";
	$curly = str_replace( "L'oeuvre", 'L’œuvre', $straight );
	$unique = str_replace( "L'oeuvre", 'Une œuvre «unique»', $straight );
	$uniqueExpected = str_replace( "L'oeuvre", 'Une oeuvre «unique»', $straight );
	$makeSnapshot = static function ( array $pages ): array {
		$refs = [];
		foreach ( $pages as $id => $text ) {
			Reconciliation::addPage( $refs, ReferenceExtractor::scan( $text, 'en' ), $id, 100 + $id );
		}
		return [ 'version' => 1, 'wiki' => 'en-test', 'language' => 'en', 'references' => Reconciliation::finish( $refs ) ];
	};
	$original = $makeSnapshot( [ 1 => $straight, 2 => $curly, 3 => $straight, 4 => $unique ] );
	$oldPlan = [
		'version' => 1, 'wiki' => 'en-test', 'snapshot_sha256' => $digest,
		'corrections' => [ [
			'from' => ReferenceExtractor::extract( $straight, 'en' )[0]['hash'],
			'to' => ReferenceExtractor::extract( $curly, 'en' )[0]['hash'],
			'reason' => 'Previously proposed typographic change',
		] ],
	];
	// An approved legacy report is no longer allowed to reintroduce
	// typography even if the snapshot and approval match exactly.
	$oldActions = Reconciliation::plan( $original, $digest, $oldPlan );
	$oldReport = [ 'version' => 1, 'wiki' => 'en-test', 'snapshot_sha256' => $digest,
		'plan_sha256' => $digest, 'pages' => [] ];
	foreach ( $oldActions as $id => $action ) {
		$oldReport['pages'][] = [
			'id' => $id, 'status' => 'ready', 'revision' => $action['revision'],
			'rules' => $action['rules'], 'occurrences' => 1,
			'old_sha256' => hash( 'sha256', $straight ), 'new_sha256' => hash( 'sha256', $curly ),
		];
	}
	rejects( static fn () => Reconciliation::approvedActions(
		$original, $digest, $oldPlan, $digest, $oldReport, $digest, $digest
	), 'Legacy typographic writes are rejected' );
	// Page 1 was already changed; page 3 has not yet been changed.
	$current = $makeSnapshot( [ 1 => $curly, 2 => $curly, 3 => $straight, 4 => $unique ] );
	$newDigest = str_repeat( 'b', 64 );
	$rebased = Reconciliation::rebaseKeyboardPlan( $original, $digest, $oldPlan, $current, $newDigest );
	$keyboardPlan = $rebased['plan'];
	$keyboardActions = Reconciliation::plan( $current, $newDigest, $keyboardPlan );
	same( [ 1, 2, 4 ], array_keys( $keyboardActions ), 'Undo introduced typography, avoid unnecessary edits' );
	same( $straight, Reconciliation::rewrite( $curly, 'en', $keyboardActions[1]['rules'] )['text'],
		'Previously saved typography corrected; passage and quote preserved' );
	same( $uniqueExpected, Reconciliation::rewrite( $unique, 'en', $keyboardActions[4]['rules'] )['text'],
		'New deterministic spelling does not require an observed target' );
	$review = Reconciliation::keyboardReview( $current, $newDigest, $keyboardPlan );
	same( 3, $review['pages'], 'Keyboard plan review page count' );
	same( 3, $review['occurrences'], 'Keyboard plan review occurrence count' );
	$again = $makeSnapshot( [ 1 => $straight, 2 => $straight, 3 => $straight, 4 => $uniqueExpected ] );
	$rebasedAgain = Reconciliation::rebaseKeyboardPlan( $original, $digest, $oldPlan, $again, $newDigest );
	same( [], Reconciliation::plan( $again, $newDigest, $rebasedAgain['plan'] ), 'Idempotent keyboard normalization' );
	same( 'target_absent', $rebasedAgain['skipped'][0]['reason'], 'Missing old target is not guessed' );

	// Old editorial plans may still prefer straight quotes. Neither a
	// fresh keyboard plan nor a previously approved direct plan may
	// replace existing quotation marks. Unrelated field changes survive.
	$french = str_replace( "L'oeuvre", '«L’œuvre»', $straight );
	$english = str_replace( "L'oeuvre", '“L’œuvre”', $straight );
	$ascii = str_replace( [ "L'oeuvre", 'authors=Ada' ], [ '"L\'oeuvre"', 'authors=Ada Lovelace' ], $straight );
	$quotedSnapshot = $makeSnapshot( [ 1 => $french, 2 => $english, 3 => $ascii ] );
	$quotedPlan = [
		'version' => 1, 'wiki' => 'en-test', 'snapshot_sha256' => $digest,
		'corrections' => [ [
			'from' => ReferenceExtractor::extract( $french, 'en' )[0]['hash'],
			'to' => ReferenceExtractor::extract( $ascii, 'en' )[0]['hash'],
			'reason' => 'Historical editorial target with different quotes',
		] ],
	];
	$legacyActions = Reconciliation::plan( $quotedSnapshot, $digest, $quotedPlan );
	$legacyReport = [ 'version' => 1, 'wiki' => 'en-test', 'snapshot_sha256' => $digest,
		'plan_sha256' => $digest, 'pages' => [ [
			'id' => 1, 'status' => 'ready', 'revision' => $legacyActions[1]['revision'],
			'rules' => $legacyActions[1]['rules'], 'occurrences' => 1,
			'old_sha256' => hash( 'sha256', $french ), 'new_sha256' => hash( 'sha256', $ascii ),
		] ] ];
	rejects( static fn () => Reconciliation::approvedActions(
		$quotedSnapshot, $digest, $quotedPlan, $digest, $legacyReport, $digest, $digest
	), 'Legacy direct quote conversion refused' );
	$quotedPlan['keyboard_normalization'] = true;
	$quotedActions = Reconciliation::plan( $quotedSnapshot, $digest, $quotedPlan );
	same( [ 1, 2 ], array_keys( $quotedActions ), 'Only non-normalized references change' );
	$frenchExpected = str_replace( [ 'L’œuvre', 'authors=Ada' ], [ "L'oeuvre", 'authors=Ada Lovelace' ], $french );
	same( $frenchExpected, Reconciliation::rewrite( $french, 'en', $quotedActions[1]['rules'] )['text'],
		'Preserve French quotation marks with other editorial corrections' );
	same( str_replace( 'L’œuvre', "L'oeuvre", $english ),
		Reconciliation::rewrite( $english, 'en', $quotedActions[2]['rules'] )['text'],
		'Preserve English quotation marks' );

	$fixture = json_decode( file_get_contents( __DIR__ . '/../debatephp/tests/fixtures/pages.json' ), true, 512, JSON_THROW_ON_ERROR );
	foreach ( $fixture as $page ) {
		$actual = [];
		foreach ( ReferenceExtractor::scan( $page['text'], 'fr' )['occurrences'] as $record ) {
			$actual[$record['hash']] = $record['fields'];
			$raw = substr( $page['text'], $record['start'], $record['end'] - $record['start'] );
			same( implode( '|', $record['template']['parts'] ) . '}}', $raw, 'Production snapshot byte offsets' );
		}
		same( array_column( ReferenceExtractor::extract( $page['text'], 'fr' ), 'fields', 'hash' ),
			$actual, 'Read-only audit matches current extractor on historical snapshot' );
	}
	echo "OK: bibliography export, candidate groups, snapshot-bound plans and byte-preserving preview\n";
})();

(static function (): void {
	$format = \MediaWiki\Extension\Wikidebates\Bibliography\ReferenceFormatting::class;
	$text = "{{Argument\n|citations={{Citation\n|citation=Extrait {{Lien|page=Exemple}}\n|ouvrage=Ouvrage\n|page=p. 169\n|date=08/10/2021\n|lien=https://example.test/book#page=169\n}}\n}}";
	$records = [];
	$scan = ReferenceExtractor::scan( $text, 'fr' );
	$ref = $scan['occurrences'][0];
	Reconciliation::addPage( $records, $scan, 1, 100 );
	$snapshot = [ 'version' => 1, 'wiki' => 'fr-test', 'language' => 'fr', 'sample' => false,
		'references' => Reconciliation::finish( $records ) ];
	$digest = str_repeat( 'a', 64 );
	$proof = [ 'kind' => 'date_equivalence', 'note' => 'Same full day' ];
	$plan = [ 'version' => 1, 'type' => Reconciliation::METADATA_PLAN, 'wiki' => 'fr-test',
		'snapshot_sha256' => $digest, 'corrections' => [ [
			'from' => $ref['hash'], 'reason' => 'Reviewed formatting',
			'changes' => [ 'date' => '8 octobre 2021', 'publisher' => 'Press' ],
			'evidence' => [ 'date' => $proof, 'publisher' => [
				'kind' => 'external', 'url' => 'https://example.test/book', 'note' => 'Edition verified'
			] ],
		] ] ];
	$actions = Reconciliation::plan( $snapshot, $digest, $plan );
	$expected = str_replace( [ '|page=p. 169', '|date=08/10/2021' ],
		[ '|page=169', "|édition=Press\n|date=8 octobre 2021" ], $text );
	same( $expected, Reconciliation::rewrite( $text, 'fr', $actions[1]['rules'] )['text'],
		'Canonical insertion, equivalent date, simple pagination and protected excerpt' );
	same( 'Complétion des références bibliographiques',
		$format::summary( $scan['occurrences'], $actions[1]['rules'], 'fr' ), 'Summary of missing metadata' );
	$bad = $plan;
	$bad['corrections'][0]['changes']['date'] = '08-10-2021';
	$badActions = Reconciliation::plan( $snapshot, $digest, $bad );
	rejects( static fn () => Reconciliation::rewrite( $text, 'fr', $badActions[1]['rules'] ),
		'Do not emit French day-first hyphen dates even when the day is equivalent' );
	foreach ( [ '9 octobre 2021', 'octobre 2021', '2021' ] as $value ) {
		$bad = $plan;
		$bad['corrections'][0]['changes']['date'] = $value;
		rejects( static fn () => Reconciliation::plan( $snapshot, $digest, $bad ),
			'Date equivalence cannot invent a day or change precision' );
	}
	$bad = $plan;
	$bad['corrections'][0]['evidence']['publisher'] = $proof;
	rejects( static fn () => Reconciliation::plan( $snapshot, $digest, $bad ),
		'Date evidence cannot authorize a different field' );
	foreach ( [ 'p. 169' => '169', 'pp. 169–172' => '169-172', 'p. XII' => 'p. XII',
		'p. 169 et suivantes' => 'p. 169 et suivantes', '172-169' => '172-169' ] as $input => $output ) {
		same( $output, $format::page( $input ), 'Only simple literal pagination normalized' );
	}
	same( [ '{{Bibliographical reference', 'authors=A', 'work=W', 'location=L', 'page=5', 'publisher=P' ],
		$format::insert( [ '{{Bibliographical reference', 'authors=A', 'work=W', 'location=L', 'page=5' ],
			[ 'publisher' => 'P' ], 'en', false ), 'Bibliography order is distinct from quote order' );
	$unknown = [ '{{Citation', 'date=08-10-2021', 'custom={{X}}', 'citation=Y', 'page=p. 169' ];
	$tidied = $format::tidy( $unknown, 'fr', true );
	same( [ '{{Citation', 'date=08/10/2021', 'custom={{X}}', 'citation=Y', 'page=169' ],
		$tidied['parts'], 'Unknown fields remain in place' );
	check( $tidied['order_refused'], 'Unknown fields prevent automatic reordering' );
	same( 'Harmonisation des références bibliographiques',
		$format::summary( $scan['occurrences'], [ $ref['hash'] => [ 'changes' => [ 'date' => '8 octobre 2021' ] ] ], 'fr' ),
		'Equivalent date summary does not claim a factual correction' );
	echo "OK: bibliography formatting, canonical insertion, dates and summaries\n";
})();

(static function (): void {
	$format = \MediaWiki\Extension\Wikidebates\Bibliography\ReferenceFormatting::class;
	$audit = \MediaWiki\Extension\Wikidebates\Bibliography\ReferenceAuthorAudit::class;
	foreach ( [
		[ 'fr', "Jean-Christophe Sellin, préface d'Alexis Corbière" ],
		[ 'fr', 'Léo Figuères (préface de Christian Picquet)' ],
		[ 'fr', 'Éric Ancelet, préface de Jean Elmiger' ],
		[ 'fr', 'Anne Cordier, Séverine Erhel (dir.)' ],
		[ 'fr', 'Alice Dupont, traduction par Jean Durand' ],
		[ 'fr', 'Alex Williams, Nick Srnicek, Traduction Yves Citton' ],
		[ 'fr', 'Stuart Chase cité par Lénine' ],
		[ 'fr', "Saint Bonaventure (selon Thomas d'Aquin)" ],
		[ 'en', 'Alice Brown, illustrated by Bob Smith' ],
		[ 'fr', 'Sous la direction de Michel Dreyfus' ],
		[ 'fr', 'Dr Marc Gozlan' ],
		[ 'en', 'Jean-Christophe Sellin, foreword by Alexis Corbière' ],
		[ 'en', 'Michael Martin (ed.)' ],
		[ 'en', 'Ada Test, translated by Bob Test' ],
		[ 'en', 'Ada Test et al.' ],
	] as [ $lang, $authors ] ) {
		check( $format::hasAuthorAnnotations( $authors ), 'Explicit author annotation detected: ' . $authors );
		check( !$audit::usableAuthors( $authors, $lang ), 'Annotated authors not proposed' );
		$source = $lang === 'fr' ? '{{Argument|citations={{Citation|auteurs=Ada Test|ouvrage=Book|citation=Extrait}}}}' :
			'{{Argument|quotes={{Quote|authors=Ada Test|work=Book|quote=Excerpt}}}}';
		$ref = ReferenceExtractor::scan( $source, $lang )['occurrences'][0];
		$rule = [ $ref['hash'] => [ 'changes' => [ 'authors' => $authors ], 'count' => 1, 'editable' => 1 ] ];
		rejects( static fn () => Reconciliation::rewrite( $source, $lang, $rule ), 'Writer refuses an explicit credit label' );
	}
	foreach ( [
		'Jean-Christophe Sellin', 'Éric Ancelet', 'Daniel Borrillo, Thomas Perroud', 'Michael Martin',
		'Commission nationale de l informatique et des libertés (CNIL)', 'Centre Avec',
		'Direction de l information légale et administrative française', 'M. J. Doe',
	] as $authors ) {
		check( !$format::hasAuthorAnnotations( $authors ), 'Ordinary names and institutional acronyms preserved' );
		check( $audit::usableAuthors( $authors, 'fr' ), 'Ordinary authors remain eligible' );
	}
	$old = '{{Argument|quotes={{Quote|authors=Alice Brown, foreword by John Smith|work=Book|quote=Excerpt}}}}';
	$ref = ReferenceExtractor::scan( $old, 'en' )['occurrences'][0];
	$rules = [ $ref['hash'] => [ 'changes' => [ 'authors' => 'Alice Brown' ], 'count' => 1, 'editable' => 1 ] ];
	same( str_replace( 'Alice Brown, foreword by John Smith', 'Alice Brown', $old ),
		Reconciliation::rewrite( $old, 'en', $rules )['text'], 'Removing a secondary credit remains possible' );
	$rules = [ $ref['hash'] => [ 'changes' => [ 'publisher' => 'Press' ], 'count' => 1, 'editable' => 1 ] ];
	same( str_replace( '|quote=Excerpt', '|quote=Excerpt|publisher=Press', $old ),
		Reconciliation::rewrite( $old, 'en', $rules )['text'], 'Unrelated metadata change does not rewrite existing authors' );
	echo "OK: author names without secondary credits or explicit role annotations\n";
})();
