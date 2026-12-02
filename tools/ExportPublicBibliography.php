<?php

/**
 * One-off public API export for a wiki whose server is not accessible here.
 * No authentication, page edits, database access or server-side code changes.
 * Reuses the exact production export schema and literal bibliography parser.
 */
use MediaWiki\Extension\Wikidebates\Bibliography\Reconciliation;
use MediaWiki\Extension\Wikidebates\Bibliography\ReferenceExtractor;

require_once dirname( __DIR__ ) . '/src/TemplateSyntax.php';
require_once dirname( __DIR__ ) . '/src/Bibliography/ReferenceExtractor.php';
require_once dirname( __DIR__ ) . '/src/Bibliography/Reconciliation.php';

if ( PHP_SAPI !== 'cli' || $argc !== 3 || !in_array( $argv[1], [ 'fr', 'en' ], true ) ) {
	fwrite( STDERR, "Usage: php tools/ExportPublicBibliography.php fr|en NEW_EXPORT.json\n" );
	exit( 1 );
}

function publicBibliographyQuery( string $language, array $params ): array {
	static $requests = 0;
	$params += [ 'action' => 'query', 'format' => 'json', 'formatversion' => 2, 'maxlag' => 5 ];
	$url = "https://$language.wikidebates.org/w/api.php?" . http_build_query( $params );
	for ( $attempt = 0; $attempt < 4; $attempt++ ) {
		if ( $requests++ >= 1500 ) {
			throw new RuntimeException( 'Public API request cap reached; no complete snapshot produced.' );
		}
		if ( $requests > 1 ) {
			usleep( 1250000 );
		}
		$retryAfter = 0;
		$curl = curl_init( $url );
		curl_setopt_array( $curl, [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_CONNECTTIMEOUT => 10,
			CURLOPT_TIMEOUT => 45,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_USERAGENT => 'WikidebatesBibliographyAudit/1.0 (Wikidebates project maintenance; https://github.com/wikidebates/wikidebates-core)',
			CURLOPT_HTTPHEADER => [ 'Accept: application/json' ],
			CURLOPT_HEADERFUNCTION => static function ( $handle, string $line ) use ( &$retryAfter ): int {
				if ( preg_match( '/^Retry-After:\s*(\d+)/i', $line, $match ) ) {
					$retryAfter = (int)$match[1];
				}
				return strlen( $line );
			},
		] );
		$body = curl_exec( $curl );
		$status = (int)curl_getinfo( $curl, CURLINFO_HTTP_CODE );
		curl_close( $curl );
		if ( $retryAfter > 60 ) {
			throw new RuntimeException( 'Server requested a long retry delay; stopping the audit.' );
		}
		if ( $body === false || in_array( $status, [ 429, 502, 503, 504 ], true ) ) {
			sleep( max( $retryAfter, 5 * ( $attempt + 1 ) ) );
			continue;
		}
		if ( $status !== 200 ) {
			throw new RuntimeException( "Public API returned HTTP $status; stopping without bypassing restrictions." );
		}
		$data = json_decode( $body, true, 512, JSON_THROW_ON_ERROR );
		if ( !is_array( $data ) ) {
			throw new RuntimeException( 'Invalid public API response.' );
		}
		if ( isset( $data['error'] ) ) {
			$code = $data['error']['code'] ?? 'unknown';
			if ( in_array( $code, [ 'maxlag', 'ratelimited', 'readonly' ], true ) ) {
				sleep( max( $retryAfter, 5 * ( $attempt + 1 ) ) );
				continue;
			}
			throw new RuntimeException( "Public API error: $code" );
		}
		if ( !empty( $data['warnings'] ) ) {
			throw new RuntimeException( 'Public API returned warnings: ' .
				json_encode( $data['warnings'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) );
		}
		return $data;
	}
	throw new RuntimeException( 'Public API unavailable after bounded retries.' );
}

try {
	$language = $argv[1];
	$output = $argv[2];
	if ( file_exists( $output ) ) {
		throw new RuntimeException( 'Output already exists.' );
	}
	$site = publicBibliographyQuery( $language, [ 'meta' => 'siteinfo', 'siprop' => 'general' ] );
	$general = $site['query']['general'] ?? [];
	$wiki = $language . 'wikidebates';
	if ( ( $general['wikiid'] ?? null ) !== $wiki || ( $general['lang'] ?? null ) !== $language ) {
		throw new RuntimeException( 'Unexpected wiki identity or language.' );
	}
	$references = [];
	$seen = [];
	$stats = [
		'pages_scanned' => 0, 'public_wikitext_pages' => 0, 'pages_with_references' => 0,
		'occurrences' => 0, 'distinct_references' => 0, 'skipped_pages' => 0,
		'skipped' => [], 'api_batches' => 0,
	];
	$params = [
		'generator' => 'allpages', 'gapnamespace' => 0, 'gapfilterredir' => 'nonredirects',
		'gaplimit' => 50, 'prop' => 'revisions', 'rvprop' => 'ids|flags|content|contentmodel',
		'rvslots' => 'main',
	];
	$continuation = [];
	$previous = [];
	do {
		$response = publicBibliographyQuery( $language, $params + $continuation );
		$stats['api_batches']++;
		if ( !isset( $response['query']['pages'] ) &&
			( !isset( $response['batchcomplete'] ) || isset( $response['continue'] ) ) ) {
			throw new RuntimeException( 'Missing pages in an incomplete API response.' );
		}
		foreach ( $response['query']['pages'] ?? [] as $page ) {
			$id = $page['pageid'] ?? null;
			if ( !is_int( $id ) || $id <= 0 || ( $page['ns'] ?? null ) !== 0 ) {
				throw new RuntimeException( 'Unexpected public page identity.' );
			}
			$revision = $page['revisions'][0] ?? [];
			$revid = $revision['revid'] ?? 0;
			if ( isset( $seen[$id] ) ) {
				if ( $seen[$id] !== $revid ) {
					throw new RuntimeException( 'A page changed while revisiting its continuation; restart the export.' );
				}
				continue;
			}
			$seen[$id] = $revid;
			$stats['pages_scanned']++;
			$slot = $revision['slots']['main'] ?? [];
			if ( !is_int( $revid ) || $revid <= 0 ||
				isset( $revision['texthidden'] ) || isset( $revision['suppressed'] ) ||
				isset( $slot['texthidden'] ) || isset( $slot['contenthidden'] ) ||
				( $slot['contentmodel'] ?? null ) !== 'wikitext' || !is_string( $slot['content'] ?? null ) ) {
				$stats['skipped_pages']++;
				continue;
			}
			$stats['public_wikitext_pages']++;
			$scan = ReferenceExtractor::scan( $slot['content'], $language );
			foreach ( $scan['skipped'] as $key => $count ) {
				$stats['skipped'][$key] = ( $stats['skipped'][$key] ?? 0 ) + $count;
			}
			if ( $scan['occurrences'] ) {
				$stats['pages_with_references']++;
				$stats['occurrences'] += count( $scan['occurrences'] );
				Reconciliation::addPage( $references, $scan, $id, $revid );
			}
		}
		$continuation = $response['continue'] ?? [];
		if ( !is_array( $continuation ) ) {
			throw new RuntimeException( 'Invalid continuation.' );
		}
		if ( $continuation ) {
			$key = json_encode( $continuation, JSON_THROW_ON_ERROR );
			if ( isset( $previous[$key] ) ) {
				throw new RuntimeException( 'Repeated continuation; stopping without publishing a partial snapshot.' );
			}
			$previous[$key] = true;
		}
		if ( $stats['api_batches'] % 20 === 0 || !$continuation ) {
			echo "$language: {$stats['pages_scanned']} pages, {$stats['occurrences']} reference occurrences, {$stats['api_batches']} batches\n";
		}
	} while ( $continuation );

	if ( !$stats['public_wikitext_pages'] ) {
		throw new RuntimeException( 'No public wikitext returned; refusing to publish an empty export.' );
	}
	$stats['distinct_references'] = count( $references );
	Reconciliation::writeJson( $output, [
		'version' => Reconciliation::VERSION, 'wiki' => $wiki, 'language' => $language,
		'exported_at' => gmdate( 'c' ), 'source' => 'public-api', 'sample' => false,
		'statistics' => $stats, 'references' => Reconciliation::finish( $references ),
	] );
	echo 'WD_EXPORT_STATS ' . json_encode( $stats, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) . "\n";
} catch ( Throwable $e ) {
	fwrite( STDERR, $e->getMessage() . "\n" );
	exit( 1 );
}
