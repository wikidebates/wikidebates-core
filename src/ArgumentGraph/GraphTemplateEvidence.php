<?php

namespace MediaWiki\Extension\Wikidebates\ArgumentGraph;

use MediaWiki\Parser\Parser;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Title\Title;

/**
 * Observe the ordinary MW 1.43 template-fetch callback during a private
 * graph parse. Never replace its content, selected revisions or dependency
 * results. ParserOutput stores only one observation per title; retain the
 * distinct consulted identities before any later overwrite can hide them.
 *
 * Not an inventory of arbitrary parser-function, hook, database, file or
 * network inputs. Only the reviewed default local callback is supported.
 * Evidence is ephemeral and never stored in ParserCache or graph tables.
 */
final class GraphTemplateEvidence {
	private const MAX_CALLS = 10000;
	private const MAX_NAMES = 1000;

	private array $observations = [];
	private array $hashes = [];
	private ?string $issue = null;
	private int $calls = 0;
	private ?\Closure $callback = null;

	public function attach( ParserOptions $options ): void {
		$original = $options->getTemplateCallback();
		if ( $this->callback !== null || $original !== [ Parser::class, 'statelessFetchTemplate' ] ) {
			$this->issue = 'unsupported-callback';
			return;
		}
		$this->callback = function ( Title $title, Parser $parser ) use ( $original ): array {
			$result = $original( $title, $parser );
			$this->observe( $title, $result );
			return $result;
		};
		$options->setTemplateCallback( $this->callback );
	}

	private static function key( mixed $title ): ?string {
		if ( !$title instanceof Title || $title->isExternal() || $title->getFragment() !== '' ||
			!$title->canExist() || $title->getNamespace() < 0 ) {
			return null;
		}
		return $title->getNamespace() . ':' . $title->getDBkey();
	}

	private function observe( Title $requested, array $result ): void {
		if ( $this->issue !== null ) {
			return;
		}
		if ( ++$this->calls > self::MAX_CALLS ) {
			$this->issue = 'fetch-budget';
			return;
		}
		$key = self::key( $requested );
		$deps = $result['deps'] ?? null;
		if ( $key === null || !is_array( $deps ) || !array_is_list( $deps ) || !$deps ) {
			$this->issue = 'unsupported-fetch';
			return;
		}
		$seen = [];
		foreach ( $deps as $dep ) {
			$name = self::key( $dep['title'] ?? null );
			$page = $dep['page_id'] ?? 0;
			$revision = $dep['rev_id'] ?? 0;
			if ( $name === null || !is_int( $page ) || !is_int( $revision ) ||
				$page < 0 || $revision < 0 || ( $page === 0 ) !== ( $revision === 0 ) ) {
				$this->issue = 'unsupported-dependency';
				return;
			}
			$identity = [ $page, $revision ];
			if ( isset( $this->observations[$name] ) && $this->observations[$name] !== $identity ) {
				$this->issue = 'conflicting-identity';
				return;
			}
			$this->observations[$name] = $seen[$name] = $identity;
			if ( count( $this->observations ) > self::MAX_NAMES ) {
				$this->issue = 'name-budget';
				return;
			}
		}
		if ( !isset( $seen[$key] ) ) {
			$this->issue = 'unrecorded-request';
			return;
		}
		$text = $result['text'] ?? null;
		$record = $result['revision-record'] ?? null;
		if ( $text === false && !$record && end( $seen ) === [ 0, 0 ] ) {
			// A genuine missing template (or missing terminal of a local
			// redirect) remains a dependency, with no text hash to compare.
			return;
		}
		$final = self::key( $result['finalTitle'] ?? $requested );
		if ( !is_string( $text ) || !$record instanceof RevisionRecord ||
			$record->getVisibility() !== 0 || $final === null ||
			( $seen[$final] ?? null ) !== [ $record->getPageId(), $record->getId() ] ) {
			// Includes message fallback text without a revision, external
			// content, skipped/hidden input and unsupported callback output.
			$this->issue = 'unbound-fetch-text';
			return;
		}
		$hash = hash( 'sha256', $text );
		if ( isset( $this->hashes[$final] ) && $this->hashes[$final] !== $hash ) {
			$this->issue = 'conflicting-text';
			return;
		}
		$this->hashes[$final] = $hash;
	}

	/**
	 * Compare the actual fetch identities to the validated ParserOutput
	 * dependency list. Extra untraced dependencies are also unknown:
	 * other APIs (e.g. extension hooks) may have registered them.
	 * Returned hashes are private, for direct SQL byte comparison only.
	 */
	public function finish( ParserOptions $options, array $dependencies ): array {
		if ( $this->issue !== null ) {
			return [ 'status' => $this->issue ];
		}
		if ( $this->callback === null || $options->getTemplateCallback() !== $this->callback ) {
			return [ 'status' => 'callback-changed' ];
		}
		$listed = [];
		foreach ( $dependencies as $dep ) {
			$key = $dep['namespace'] . ':' . $dep['title'];
			$identity = [ $dep['page'], $dep['revision'] ];
			if ( isset( $listed[$key] ) && $listed[$key] !== $identity ) {
				return [ 'status' => 'conflicting-output' ];
			}
			$listed[$key] = $identity;
		}
		$observed = $this->observations;
		ksort( $listed, SORT_STRING );
		ksort( $observed, SORT_STRING );
		if ( $listed !== $observed ) {
			return [ 'status' => 'dependency-list-mismatch' ];
		}
		return [ 'status' => 'agrees', 'calls' => $this->calls, 'hashes' => $this->hashes ];
	}
}
