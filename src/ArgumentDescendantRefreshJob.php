<?php

namespace MediaWiki\Extension\Wikidebates;

/** Acknowledge pending jobs from the retired SMW descendant refresh path. */
final class ArgumentDescendantRefreshJob extends \Job {
	public const TYPE = 'wikidebatesArgumentDescendants';

	public function __construct( $title, array $params = [] ) {
		parent::__construct( self::TYPE, $title, $params );
	}

	public function run(): bool {
		return true;
	}
}
