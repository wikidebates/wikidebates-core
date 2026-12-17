<?php

namespace MediaWiki\Extension\Wikidebates;

/**
 * Append-only receipt for one reviewed batch. Existing receipts are never
 * reopened for execution: interrupted batches require independent reconciliation.
 * The caller must supply a private, trusted directory and campaign lock.
 */
final class ArgumentTitleMigrationReceipt {
	private $stream;
	private bool $failed = false;

	public function __construct( string $path ) {
		$this->stream = fopen( $path, 'xb' );
		if ( $this->stream === false ) {
			throw new \RuntimeException( 'Cannot exclusively create migration receipt.' );
		}
		if ( !chmod( $path, 0600 ) || !flock( $this->stream, LOCK_EX | LOCK_NB ) ) {
			fclose( $this->stream );
			throw new \RuntimeException( 'Cannot secure migration receipt.' );
		}
	}

	public function append( array $event ): void {
		if ( $this->failed ) {
			throw new \RuntimeException( 'Migration receipt is no longer writable.' );
		}
		$this->failed = true;
		$line = json_encode( $event, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE |
			JSON_UNESCAPED_SLASHES ) . "\n";
		if ( fwrite( $this->stream, $line ) !== strlen( $line ) ||
			!fflush( $this->stream ) || !fsync( $this->stream ) ) {
			throw new \RuntimeException( 'Cannot persist migration receipt.' );
		}
		$this->failed = false;
	}

	public function __destruct() {
		if ( is_resource( $this->stream ) ) {
			fclose( $this->stream );
		}
	}
}
