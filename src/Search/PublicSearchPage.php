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
		Title $title, array &$checked ): ?array {
		if ( $title->getNamespace() !== NS_MAIN || $title->isExternal() || $title->getFragment() !== '' ) {
			return null;
		}
		$key = $title->getDBkey();
		if ( array_key_exists( $key, $checked ) ) {
			return $checked[$key];
		}
		$checked[$key] = null;
		if ( !$services->getPermissionManager()->userCan( 'read', $anonymous, $title ) ||
			!$context->getAuthority()->authorizeRead( 'read', $title ) ) {
			return null;
		}
		$rev = $services->getRevisionLookup()->getRevisionByTitle( $title, 0, IDBAccessObject::READ_LATEST );
		if ( !$rev || $rev->getVisibility() !== 0 || $rev->getPageId() <= 0 ) {
			return null;
		}
		$content = $rev->getContent( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC );
		if ( !$content instanceof WikitextContent ) {
			return null;
		}
		return $checked[$key] = [ 'id' => (int)$rev->getPageId(), 'revision' => (int)$rev->getId(),
			'title' => $title, 'content' => $content ];
	}

	public static function classify( array $record, array $config ): ?string {
		if ( $record['content']->getRedirectTarget() !== null ) {
			return null;
		}
		$parsed = TemplateSyntax::parse( $record['content']->getText() );
		if ( !$parsed || $parsed['start'] !== 0 ) {
			return null;
		}
		return match ( $parsed['name'] ) {
			$config['debateTemplate'] => 'debates',
			$config['argumentTemplate'] => 'arguments',
			default => null,
		};
	}
}
