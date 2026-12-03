<?php

// Offline replay: no MediaWiki bootstrap, socket, database or HTTP requests.
use MediaWiki\Extension\Wikidebates\Search\NativeSearchRanking;

require_once dirname( __DIR__ ) . '/src/Search/DebateCompletion.php';
require_once dirname( __DIR__ ) . '/src/Search/NativeSearchRanking.php';

if ( PHP_SAPI !== 'cli' || $argc !== 4 || !extension_loaded( 'intl' ) || !extension_loaded( 'mbstring' ) ) {
	fwrite( STDERR, "Usage: php maintenance/ReplayArgumentRanking.php AUDIT.json LEXICAL-FR.json LEXICAL-EN.json (intl, mbstring required)\n" );
	exit( 2 );
}

$read = static function ( string $path ): array {
	if ( !is_file( $path ) || filesize( $path ) > 64 * 1024 * 1024 ) {
		throw new RuntimeException( 'Invalid input file.' );
	}
	return json_decode( file_get_contents( $path ), true, 64, JSON_THROW_ON_ERROR );
};
$audit = $read( $argv[1] );
$reports = [ 'fr' => $read( $argv[2] ), 'en' => $read( $argv[3] ) ];
$ids = static fn ( array $items ): array => array_column( $items, 'page_id' );
$totals = [];
foreach ( $reports as $language => $report ) {
	if ( ( $report['complete'] ?? false ) !== true || $report['wiki'] !== $language ||
		$audit[$language]['summary']['wiki'] !== $language ) {
		throw new RuntimeException( 'Wrong or incomplete report.' );
	}
	$completion = [];
	foreach ( $report['rows'] as $row ) {
		if ( $row['mode'] !== 'completion' ) {
			continue;
		}
		if ( isset( $completion[$row['id']] ) || $row['status'] !== 'ok' ) {
			throw new RuntimeException( 'Invalid completion row.' );
		}
		$completion[$row['id']] = $row;
	}
	$summary = [ 'cases' => 0, 'baseline_mismatches' => 0, 'baseline_nonempty' => 0, 'v2_nonempty' => 0,
		'baseline_results' => 0, 'v2_results' => 0, 'changed' => 0, 'first_changed' => 0,
		'recovered' => 0, 'lost' => 0, 'negative_nonempty' => 0 ];
	$seen = [];
	foreach ( $audit[$language]['rows'] as $row ) {
		$id = $row['id'];
		$query = $row['query'];
		if ( isset( $seen[$id] ) || !isset( $completion[$id] ) || $completion[$id]['query'] !== $query ||
			$completion[$id]['kind'] !== $row['kind'] || $row['status'] !== 'ok' ||
			!in_array( $row['argument_semantic_status'], [ 'ok', 'skipped' ], true ) ) {
			throw new RuntimeException( 'Mismatched or unavailable audit case: ' . $id );
		}
		$seen[$id] = true;
		$data = $row['argument_audit'];
		$semantic = $data['semantic'] ?? [];
		if ( $row['argument_semantic_status'] === 'ok' && !array_key_exists( 'semantic', $data ) ) {
			throw new RuntimeException( 'Missing semantic evidence: ' . $id );
		}
		$baseline = NativeSearchRanking::rankArguments( $query, $language, $data['native'], $data['relaxed'],
			$semantic, array_fill_keys( $data['parent_ids'] ?? [], true ), 5 );
		$old = $ids( $row['arguments'] );
		$summary['baseline_mismatches'] += (int)( $ids( $baseline ) !== $old );
		// Old lexical snapshots have no URLs. The pure ranker does not use them.
		// This is an offline historical comparison, not a live permission check.
		$candidates = [];
		if ( $row['argument_semantic_status'] === 'ok' ) {
			foreach ( $completion[$id]['items'] as $item ) {
				if ( $item['type'] === 'argument' ) {
					$candidates[] = [ 'page_id' => $item['page_id'], 'title' => $item['title'], 'url' => '' ];
				}
			}
		}
		$new = $ids( NativeSearchRanking::rankArgumentsV2( $query, $language, $data['native'], $data['relaxed'],
			$semantic, $candidates, 5 ) );
		$summary['cases']++;
		$summary['baseline_nonempty'] += (int)(bool)$old;
		$summary['v2_nonempty'] += (int)(bool)$new;
		$summary['baseline_results'] += count( $old );
		$summary['v2_results'] += count( $new );
		$summary['changed'] += (int)( $old !== $new );
		$summary['first_changed'] += (int)( array_slice( $old, 0, 1 ) !== array_slice( $new, 0, 1 ) );
		$summary['recovered'] += (int)( !$old && $new );
		$summary['lost'] += (int)( $old && !$new );
		$summary['negative_nonempty'] += (int)( $row['kind'] === 'negative' && $new );
	}
	if ( count( $seen ) !== count( $completion ) || !$seen || $summary['baseline_mismatches'] ) {
		throw new RuntimeException( 'Incomplete replay or baseline mismatch for ' . $language );
	}
	$totals[$language] = $summary;
}
echo json_encode( $totals, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE ) . "\n";
