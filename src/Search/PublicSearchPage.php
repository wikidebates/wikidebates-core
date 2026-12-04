<?php

namespace MediaWiki\Extension\Wikidebates\Search;

use MediaWiki\Content\WikitextContent;
use MediaWiki\Context\IContextSource;
use MediaWiki\Extension\Wikidebates\TemplateSyntax;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\IDBAccessObject;

/** Shared current-public-revision boundary for the two native search paths. */
final class PublicSearchPage {
	/** Cache only within this request; never serve stale/private catalogue data. */
	public static function read( MediaWikiServices $services, IContextSource $context, $anonymous,
		Title $title, array &$checked, ?SearchProfile $profile = null ): ?array {
		$readStarted = $profile?->start();
		try {
			if ( $title->getNamespace() !== NS_MAIN || $title->isExternal() || $title->getFragment() !== '' ) {
				$profile?->count( 'page.invalid_title' );
				return null;
			}
			$key = $title->getDBkey();
			if ( array_key_exists( $key, $checked ) ) {
				$profile?->count( 'page.cache_hit' );
				if ( $checked[$key] === null ) {
					$profile?->count( 'page.cache_negative_hit' );
				}
				return $checked[$key];
			}
			$checked[$key] = null;
			$profile?->count( 'page.cache_miss' );
			$started = $profile?->start();
			try {
				if ( !$services->getPermissionManager()->userCan( 'read', $anonymous, $title ) ||
					!$context->getAuthority()->authorizeRead( 'read', $title ) ) {
					$profile?->count( 'page.denied' );
					return null;
				}
			} finally {
				$profile?->finish( 'page.permission', $started );
			}
			$started = $profile?->start();
			try {
				$rev = $services->getRevisionLookup()->getRevisionByTitle( $title, 0, IDBAccessObject::READ_LATEST );
			} finally {
				$profile?->finish( 'page.revision', $started );
			}
			if ( !$rev || $rev->getVisibility() !== 0 || $rev->getPageId() <= 0 ) {
				$profile?->count( 'page.revision_rejected' );
				return null;
			}
			$started = $profile?->start();
			try {
				$content = $rev->getContent( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC );
			} finally {
				$profile?->finish( 'page.content', $started );
			}
			if ( !$content instanceof WikitextContent ) {
				$profile?->count( 'page.content_rejected' );
				return null;
			}
			$profile?->count( 'page.accepted' );
			return $checked[$key] = [ 'id' => (int)$rev->getPageId(), 'revision' => (int)$rev->getId(),
				'title' => $title, 'content' => $content ];
		} finally {
			$profile?->finish( 'page.read', $readStarted );
		}
	}

	public static function classify( array $record, array $config, ?SearchProfile $profile = null,
		bool $fast = false ): ?string {
		$started = $profile?->start();
		try {
			if ( $record['content']->getRedirectTarget() !== null ) {
				return null;
			}
			$parsed = TemplateSyntax::parse( $record['content']->getText(), $fast );
			if ( !$parsed || $parsed['start'] !== 0 ) {
				return null;
			}
			return match ( $parsed['name'] ) {
				$config['debateTemplate'] => 'debates',
				$config['argumentTemplate'] => 'arguments',
				default => null,
			};
		} finally {
			$profile?->finish( 'page.classify', $started );
		}
	}
}
