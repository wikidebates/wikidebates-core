<?php

namespace MediaWiki\Extension\Wikidebates;

/** Internal transport only: never expose raw scores or indexed titles to the browser. */
final class SemanticSearchClient {
	private const MAX_REQUEST = 4096;
	private const MAX_RESPONSE = 65536;

	public function __construct(
		private string $socketPath,
		private int $timeoutMs = 150
	) {
	}

	private static function failure( string $status ): array {
		return [ 'status' => $status, 'candidates' => [] ];
	}

	/** One absolute deadline for connection, write and read; no retry or network fallback. */
	public function search( string $wiki, string $title, int $limit = 10 ): array {
		return $this->request( 'search', $wiki, $title, $limit );
	}

	/** One query vector, three bounded debate rankings, no change to the duplicate protocol. */
	public function searchDebates( string $wiki, string $title, int $limit = 10 ): array {
		$result = $this->request( 'debate-search', $wiki, $title, $limit );
		return [ 'status' => $result['status'], 'results' => $result['results'] ?? [] ];
	}

	/** General full search: both corpora share one encoded query and one deadline. */
	public function searchNative( string $wiki, string $title, int $limit = 20 ): array {
		$result = $this->request( 'native-search', $wiki, $title, $limit );
		return [
			'status' => $result['status'],
			'candidates' => $result['candidates'] ?? [],
			'debate_status' => $result['debate_status'] ?? $result['status'],
			'results' => $result['results'] ?? [],
		];
	}

	private function request( string $action, string $wiki, string $title, int $limit ): array {
		if ( !in_array( $wiki, [ 'fr', 'en' ], true ) || trim( $title ) === '' ||
			strlen( $title ) > 255 || str_contains( $title, "\0" ) ||
			$limit < 1 || $limit > ( $action === 'debate-search' ? 10 : 30 ) || $this->timeoutMs < 1 || $this->timeoutMs > 1000 ||
			!str_starts_with( $this->socketPath, '/' ) || str_contains( $this->socketPath, "\0" ) ) {
			return self::failure( 'invalid' );
		}
		$deadline = hrtime( true ) + $this->timeoutMs * 1000000;
		$stream = null;
		try {
			$request = json_encode( [
				'version' => 1,
				'action' => $action,
				'wiki' => $wiki,
				'title' => $title,
				'limit' => $limit,
			], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE ) . "\n";
			if ( strlen( $request ) > self::MAX_REQUEST ) {
				return self::failure( 'invalid' );
			}
			$remaining = $deadline - hrtime( true );
			if ( $remaining <= 0 ) {
				return self::failure( 'timeout' );
			}
			$stream = @stream_socket_client(
				'unix://' . $this->socketPath, $errno, $error, $remaining / 1000000000,
				STREAM_CLIENT_CONNECT
			);
			if ( !is_resource( $stream ) ) {
				return self::failure( hrtime( true ) >= $deadline ? 'timeout' : 'unavailable' );
			}
			if ( !stream_set_blocking( $stream, false ) ) {
				return self::failure( 'unavailable' );
			}
			for ( $offset = 0; $offset < strlen( $request ); ) {
				$status = self::wait( $stream, $deadline, true );
				if ( $status !== 'ok' ) {
					return self::failure( $status );
				}
				$count = @fwrite( $stream, substr( $request, $offset ) );
				if ( $count === false || feof( $stream ) ) {
					return self::failure( 'unavailable' );
				}
				$offset += $count;
			}
			$buffer = '';
			while ( strlen( $buffer ) < self::MAX_RESPONSE ) {
				$status = self::wait( $stream, $deadline, false );
				if ( $status !== 'ok' ) {
					return self::failure( $status );
				}
				$part = @fread( $stream, min( 4096, self::MAX_RESPONSE - strlen( $buffer ) ) );
				if ( $part === false || ( $part === '' && feof( $stream ) ) ) {
					return self::failure( 'unavailable' );
				}
				$buffer .= $part;
				$lf = strpos( $buffer, "\n" );
				if ( $lf !== false ) {
					if ( $lf !== strlen( $buffer ) - 1 ) {
						return self::failure( 'invalid' );
					}
					if ( hrtime( true ) >= $deadline ) {
						return self::failure( 'timeout' );
					}
					return self::validate( json_decode( substr( $buffer, 0, $lf ), true, 16, JSON_THROW_ON_ERROR ), $limit, $action );
				}
			}
			return self::failure( 'invalid' );
		} catch ( \JsonException ) {
			return self::failure( 'invalid' );
		} catch ( \Throwable ) {
			return self::failure( 'unavailable' );
		} finally {
			if ( is_resource( $stream ) ) {
				fclose( $stream );
			}
		}
	}

	private static function wait( $stream, int $deadline, bool $writing ): string {
		$remaining = $deadline - hrtime( true );
		if ( $remaining <= 0 ) {
			return 'timeout';
		}
		$micros = (int)ceil( $remaining / 1000 );
		$read = $writing ? [] : [ $stream ];
		$write = $writing ? [ $stream ] : [];
		$except = [];
		$ready = @stream_select( $read, $write, $except, intdiv( $micros, 1000000 ), $micros % 1000000 );
		return $ready === false ? 'unavailable' : ( $ready === 0 ? 'timeout' : 'ok' );
	}

	private static function validate( mixed $value, int $limit, string $action ): array {
		if ( !is_array( $value ) || !is_bool( $value['ok'] ?? null ) ) {
			return self::failure( 'invalid' );
		}
		if ( !$value['ok'] ) {
			$error = $value['error'] ?? null;
			return self::failure( in_array( $error, [ 'busy', 'timeout' ], true ) ? $error : 'unavailable' );
		}
		if ( $action === 'debate-search' ) {
			return self::validateDebates( $value['results'] ?? null, $limit );
		}
		$items = self::validateItems( $value['candidates'] ?? null, $limit, false );
		if ( $items === null ) {
			return self::failure( 'invalid' );
		}
		if ( $action !== 'native-search' ) {
			return [ 'status' => 'ok', 'candidates' => $items ];
		}
		if ( !array_key_exists( 'results', $value ) ) {
			return self::failure( 'invalid' );
		}
		$debates = $value['results'] === null ? self::failure( 'unavailable' ) :
			self::validateDebates( $value['results'], min( $limit, 10 ) );
		return [ 'status' => 'ok', 'candidates' => $items, 'debate_status' => $debates['status'],
			'results' => $debates['results'] ?? [] ];
	}

	private static function validateItems( mixed $items, int $limit, bool $revision ): ?array {
		if ( !is_array( $items ) || !array_is_list( $items ) || count( $items ) > $limit ) {
			return null;
		}
		$seen = [];
		$result = [];
		foreach ( $items as $item ) {
			if ( !is_array( $item ) || !is_int( $id = $item['page_id'] ?? null ) || $id <= 0 ||
				isset( $seen[$id] ) || !is_string( $title = $item['title'] ?? null ) ||
				trim( $title ) === '' || strlen( $title ) > 255 || str_contains( $title, "\0" ) ||
				( !is_int( $score = $item['score'] ?? null ) && !is_float( $score ) ) ||
				!is_finite( (float)$score ) || $score < -1 || $score > 1 ) {
				return null;
			}
			$seen[$id] = true;
			$row = [ 'page_id' => $id, 'title' => $title, 'score' => (float)$score ];
			if ( $revision ) {
				if ( !is_int( $rev = $item['revision_id'] ?? null ) || $rev <= 0 ) {
					return null;
				}
				$row['revision_id'] = $rev;
			}
			$result[] = $row;
		}
		return $result;
	}

	/** All three lists must agree on each page's indexed identity and revision. */
	private static function validateDebates( mixed $value, int $limit ): array {
		$modes = [ 'query-title', 'passage-title', 'passage-metadata' ];
		if ( !is_array( $value ) || count( $value ) !== count( $modes ) ) {
			return self::failure( 'invalid' );
		}
		$result = $identities = [];
		foreach ( $modes as $mode ) {
			$items = self::validateItems( $value[$mode] ?? null, $limit, true );
			if ( $items === null ) {
				return self::failure( 'invalid' );
			}
			foreach ( $items as $item ) {
				$id = $item['page_id'];
				$identity = [ $item['title'], $item['revision_id'] ];
				if ( isset( $identities[$id] ) && $identities[$id] !== $identity ) {
					return self::failure( 'invalid' );
				}
				$identities[$id] = $identity;
			}
			$result[$mode] = $items;
		}
		return [ 'status' => 'ok', 'results' => $result ];
	}
}
