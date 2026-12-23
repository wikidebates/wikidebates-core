<?php

namespace MediaWiki\Extension\Wikidebates;

/** Private, append-only receipt ledger. A torn or altered record blocks writes. */
final class ArgumentTitleMigrationJournal {
	private $file;
	private string $digest = '';
	private array $state = [ 'cursor' => 0, 'pending' => null, 'end_reached' => false ];
	private int $sequence = 0;

	public function __construct( string $path ) {
		if ( is_link( $path ) ) {
			throw new \RuntimeException( 'Symlinked migration journal.' );
		}
		$this->file = fopen( $path, 'c+b' );
		if ( !$this->file || !flock( $this->file, LOCK_EX | LOCK_NB ) ) {
			throw new \RuntimeException( 'Migration journal unavailable or busy.' );
		}
		$info = fstat( $this->file );
		$named = lstat( $path );
		if ( !$info || !$named || $info['uid'] !== posix_geteuid() ||
			( $info['mode'] & 0177777 ) !== 0100600 || $info['nlink'] !== 1 ||
			$info['ino'] !== $named['ino'] || $info['dev'] !== $named['dev'] ||
			$info['size'] > 128 * 1024 * 1024 ) {
			throw new \RuntimeException( 'Unsafe migration journal.' );
		}
		rewind( $this->file );
		while ( ( $line = fgets( $this->file, 1048577 ) ) !== false ) {
			if ( !str_ends_with( $line, "\n" ) ) {
				throw new \RuntimeException( 'Incomplete migration journal; do not retry an edit.' );
			}
			$row = json_decode( $line, true, 512, JSON_THROW_ON_ERROR );
			$hash = $row['hash'] ?? null;
			unset( $row['hash'] );
			if ( ( $row['sequence'] ?? null ) !== $this->sequence + 1 ||
				( $row['previous'] ?? null ) !== $this->digest ||
				$hash !== self::hash( $row ) || !self::validState( $row['state'] ?? null ) ) {
				throw new \RuntimeException( 'Invalid migration journal chain.' );
			}
			$this->sequence++;
			$this->digest = $hash;
			$this->state = $row['state'];
		}
		if ( !feof( $this->file ) ) {
			throw new \RuntimeException( 'Cannot read migration journal.' );
		}
	}

	private static function validState( $state ): bool {
		return is_array( $state ) && is_int( $state['cursor'] ?? null ) && $state['cursor'] >= 0 &&
			is_bool( $state['end_reached'] ?? null ) && array_key_exists( 'pending', $state ) &&
			( $state['pending'] === null || is_array( $state['pending'] ) );
	}

	private static function hash( array $row ): string {
		return hash( 'sha256', json_encode( $row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES |
			JSON_UNESCAPED_UNICODE ) );
	}

	public function state(): array {
		return $this->state;
	}

	public function record( array $event, array $state ): void {
		if ( !self::validState( $state ) ) {
			throw new \InvalidArgumentException( 'Invalid migration journal state.' );
		}
		$row = [ 'sequence' => $this->sequence + 1, 'previous' => $this->digest,
			'date' => gmdate( DATE_ATOM ), 'event' => $event, 'state' => $state ];
		$row['hash'] = self::hash( $row );
		$line = json_encode( $row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES |
			JSON_UNESCAPED_UNICODE ) . "\n";
		if ( strlen( $line ) > 1048576 || fseek( $this->file, 0, SEEK_END ) !== 0 ||
			ftell( $this->file ) + strlen( $line ) > 128 * 1024 * 1024 ||
			fwrite( $this->file, $line ) !== strlen( $line ) ||
			!fflush( $this->file ) || !fsync( $this->file ) ) {
			throw new \RuntimeException( 'Cannot durably record migration; stop without replay.' );
		}
		$this->sequence++;
		$this->digest = $row['hash'];
		$this->state = $state;
	}

	public function __destruct() {
		if ( is_resource( $this->file ) ) {
			fclose( $this->file );
		}
	}
}
