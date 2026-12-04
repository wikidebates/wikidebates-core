<?php

namespace MediaWiki\Extension\Wikidebates\Search;

/** Request-local, opt-in CLI measurements; no logging, titles or persistent cache. */
final class SearchProfile {
	private array $stages = [];
	private array $counters = [];

	public function start(): int {
		return hrtime( true );
	}

	public function finish( string $name, int $started ): void {
		$elapsed = hrtime( true ) - $started;
		$this->stages[$name] ??= [ 'calls' => 0, 'ns' => 0 ];
		$this->stages[$name]['calls']++;
		$this->stages[$name]['ns'] += $elapsed;
	}

	public function count( string $name, int $amount = 1 ): void {
		$this->counters[$name] = ( $this->counters[$name] ?? 0 ) + $amount;
	}

	public function snapshot(): array {
		$stages = $this->stages;
		foreach ( $stages as &$stage ) {
			$stage['ms'] = $stage['ns'] / 1000000;
			unset( $stage['ns'] );
		}
		unset( $stage );
		$counters = $this->counters;
		ksort( $stages );
		ksort( $counters );
		return [ 'stages' => $stages, 'counters' => $counters ];
	}
}
