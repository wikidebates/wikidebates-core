<?php

/**
 * One-off read-only preview using current public wikitext from the API.
 * The output has the same plan/revision binding as the server-side preview.
 * It never submits an edit, even if a plan contains an unexpected field.
 */
use MediaWiki\Extension\Wikidebates\Bibliography\Reconciliation;

require_once dirname( __DIR__ ) . '/src/TemplateSyntax.php';
require_once dirname( __DIR__ ) . '/src/Bibliography/ReferenceExtractor.php';
require_once dirname( __DIR__ ) . '/src/Bibliography/Reconciliation.php';

if ( PHP_SAPI !== 'cli' || $argc !== 4 ) {
	fwrite( STDERR, "Usage: php tools/PreviewPublicBibliographyPlan.php EXPORT.json PLAN.json NEW_PREVIEW.json\n" );
	exit( 1 );
}

try {
	$input = Reconciliation::readJson( $argv[1] );
	$plan = Reconciliation::readJson( $argv[2] );
	$snapshot = $input['data'];
	$language = $snapshot['language'] ?? '';
	if ( !in_array( $language, [ 'fr', 'en' ], true ) ||
		( $snapshot['wiki'] ?? '' ) !== $language . 'wikidebates' ||
		file_exists( $argv[3] ) ) {
		throw new RuntimeException( 'Unexpected wiki identity or existing output.' );
	}
	$actions = Reconciliation::plan( $snapshot, $input['sha256'], $plan['data'] );
	$report = [];
	foreach ( array_chunk( $actions, 50, true ) as $chunk ) {
		$params = [
			'action' => 'query', 'format' => 'json', 'formatversion' => 2, 'maxlag' => 5,
			'pageids' => implode( '|', array_keys( $chunk ) ),
			'prop' => 'info|revisions', 'rvprop' => 'ids|flags|content|contentmodel', 'rvslots' => 'main',
		];
		$url = "https://$language.wikidebates.org/w/api.php?" . http_build_query( $params );
		$curl = curl_init( $url );
		curl_setopt_array( $curl, [
			CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 45,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_USERAGENT => 'WikidebatesBibliographyAudit/1.0 (Wikidebates project maintenance; https://github.com/wikidebates/wikidebates-core)',
			CURLOPT_HTTPHEADER => [ 'Accept: application/json' ],
		] );
		$body = curl_exec( $curl );
		$status = (int)curl_getinfo( $curl, CURLINFO_HTTP_CODE );
		curl_close( $curl );
		if ( $body === false || $status !== 200 ) {
			throw new RuntimeException( "Public API returned HTTP $status; no preview published." );
		}
		$data = json_decode( $body, true, 512, JSON_THROW_ON_ERROR );
		if ( isset( $data['error'] ) || !empty( $data['warnings'] ) ||
			isset( $data['continue'] ) || !isset( $data['query']['pages'] ) ) {
			throw new RuntimeException( 'Incomplete or unsuccessful public API response.' );
		}
		$pages = array_column( $data['query']['pages'], null, 'pageid' );
		foreach ( $chunk as $id => $action ) {
			$page = $pages[$id] ?? [];
			$rev = $page['revisions'][0] ?? [];
			$slot = $rev['slots']['main'] ?? [];
			if ( ( $page['ns'] ?? null ) !== 0 || !empty( $page['redirect'] ) ||
				( $page['lastrevid'] ?? null ) !== $action['revision'] ||
				( $rev['revid'] ?? null ) !== $action['revision'] ||
				array_intersect_key( $rev, array_flip( [ 'texthidden', 'userhidden', 'commenthidden', 'sha1hidden', 'suppressed' ] ) ) ||
				isset( $slot['texthidden'] ) || isset( $slot['contenthidden'] ) ) {
				$report[] = [ 'id' => $id, 'status' => 'stale_or_unavailable' ];
				continue;
			}
			if ( ( $slot['contentmodel'] ?? '' ) !== 'wikitext' || !is_string( $slot['content'] ?? null ) ) {
				$report[] = [ 'id' => $id, 'status' => 'not_wikitext' ];
				continue;
			}
			try {
				$before = $slot['content'];
				$after = Reconciliation::rewrite( $before, $language, $action['rules'] );
				$report[] = [
					'id' => $id, 'revision' => $action['revision'], 'status' => 'ready',
					'old_sha256' => hash( 'sha256', $before ), 'new_sha256' => hash( 'sha256', $after['text'] ),
					'occurrences' => $after['occurrences'], 'rules' => $action['rules'],
				];
			} catch ( RuntimeException $e ) {
				$report[] = [ 'id' => $id, 'status' => 'refused', 'reason' => $e->getMessage() ];
			}
		}
		usleep( 1250000 );
	}
	Reconciliation::writeJson( $argv[3], [
		'version' => Reconciliation::VERSION, 'wiki' => $snapshot['wiki'],
		'snapshot_sha256' => $input['sha256'], 'plan_sha256' => $plan['sha256'],
		'pages' => $report,
	] );
	$stats = array_count_values( array_column( $report, 'status' ) );
	echo 'WD_PREVIEW_SUMMARY ' . json_encode( [
		'wiki' => $snapshot['wiki'], 'corrections' => count( $plan['data']['corrections'] ),
		'pages' => count( $report ), 'status' => $stats,
		'occurrences' => array_sum( array_column( $report, 'occurrences' ) ),
		'preview_sha256' => hash_file( 'sha256', $argv[3] ),
	], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) . "\n";
} catch ( Throwable $e ) {
	fwrite( STDERR, $e->getMessage() . "\n" );
	exit( 1 );
}
