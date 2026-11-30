<?php

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\Wikidebates\ArgumentAttachment;
use MediaWiki\Extension\Wikidebates\ArgumentCandidates;
use MediaWiki\Extension\Wikidebates\ArgumentCreation;
use MediaWiki\Extension\Wikidebates\AutoParentLink;
use MediaWiki\MediaWikiServices;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Session\CsrfTokenSet;
use MediaWiki\Session\SessionManager;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use Wikimedia\Rdbms\IDBAccessObject;

( static function (): void {
	$services = MediaWikiServices::getInstance();
	$language = $services->getContentLanguage()->getCode();
	$config = AutoParentLink::supportedConfig( $language );
	if ( $config === null ) {
		return;
	}
	$pro = array_key_first( $config['types'] );
	$roles = array_keys( $config['types'] );
	$just = $roles[2];
	$obj = $roles[3];
	$user = User::newSystemUser( 'Wikidebates attachment fixture', [ 'steal' => false ] );
	check( $user !== null, 'Attachment test user created' );
	$factory = $services->getWikiPageFactory();
	$lookup = $services->getRevisionLookup();
	$save = static function ( string $name, string $text ) use ( $factory, $user ): Title {
		$title = Title::newFromText( $name );
		$updater = $factory->newFromTitle( $title )->newPageUpdater( $user );
		$updater->setContent( SlotRecord::MAIN, new WikitextContent( $text ) );
		$updater->saveRevision( CommentStoreComment::newUnsavedComment( 'Attachment fixture' ) );
		check( $updater->wasSuccessful(), 'Fixture saved: ' . $name );
		return $title;
	};
	$record = static fn( Title $title ) => $lookup->getRevisionByTitle( $title, 0, IDBAccessObject::READ_LATEST );
	$selection = static function ( Title $title ) use ( $record ): string {
		$rev = $record( $title );
		return $rev->getPageId() . ':' . $rev->getId();
	};
	$edge = static fn( string $role, string $name ) => '|' . $config['types'][$role]['parameter']
		. '={{' . $config['types'][$role]['template'] . '|page=' . $name . '}}';
	$argument = $config['argumentTemplate'];
	$debate = $config['debateTemplate'];
	$parentText = '{{' . $debate . "|other= untouched  \n}}\n<!-- suffix -->";
	$parent = $save( 'WD attachment parent', $parentText );
	$child = $save( 'WD attachment child', '{{' . $argument . '}}' );
	$alias = $save( 'WD attachment alias', '#REDIRECT [[WD attachment child]]' );
	$a = $save( 'WD attachment A', '{{' . $argument . '}}' );
	$b = $save( 'WD attachment B', '{{' . $argument . $edge( $obj, 'WD attachment A' ) . '}}' );
	$c = $save( 'WD attachment C', '{{' . $argument . $edge( $just, 'WD attachment B' ) . '}}' );
	$uncertain = $save( 'WD attachment uncertain', '{{' . $argument . '|'
		. $config['types'][$just]['parameter'] . '={{Unknown wrapper|page=WD attachment A}}}}' );
	$duplicate = $save( 'WD attachment duplicate', '{{' . $debate . $edge( $pro, 'WD attachment alias' ) . '}}' );

	$session = SessionManager::singleton()->getEmptySession();
	$session->setUser( $user );
	$request = new FauxRequest( [], true, $session );
	$context = new RequestContext();
	$context->setRequest( $request );
	$context->setUser( $user );
	$context->setTitle( Title::newFromText( 'Special:AddArgument' ) );
	$token = ( new CsrfTokenSet( $request ) )->getToken()->toString();
	$parentId = $record( $parent )->getPageId();
	$aId = $record( $a )->getPageId();

	$newTitle = Title::newFromText( 'WD attachment not yet created' );
	$newText = AutoParentLink::initialiseNewArgument( '{{' . $argument . '}}', $parentId, $pro, $config );
	same( 'missing', ArgumentCreation::validate( $context, $parentId, $pro, $newTitle->getText() )['status'],
		'Creation validates the missing title and parent' );
	same( 'exact', ArgumentCreation::validate( $context, $parentId, $pro, $child->getText() )['status'],
		'An existing argument must never enter the creation form' );
	same( 'exact', ArgumentCreation::validate( $context, $parentId, $pro, $alias->getText() )['status'],
		'A redirect to an argument must never enter the creation form' );
	check( ArgumentCreation::creationAllowed( $context, $newTitle, $parentId, $pro, $config, EDIT_NEW,
		new WikitextContent( $newText ) ), 'Guard accepts an initialized new argument' );
	check( !ArgumentCreation::creationAllowed( $context, $newTitle, $parentId, $pro, $config, EDIT_UPDATE,
		new WikitextContent( $newText ) ), 'Guard never permits updating an existing page' );
	check( !ArgumentCreation::creationAllowed( $context, $newTitle, $parentId, $pro, $config, EDIT_NEW,
		new WikitextContent( '{{' . $argument . '}}' ) ), 'Guard refuses lost initialization' );
	$save( $newTitle->getText(), '{{' . $argument . '}}' );
	check( !ArgumentCreation::creationAllowed( $context, $newTitle, $parentId, $pro, $config, EDIT_NEW,
		new WikitextContent( $newText ) ), 'Guard catches an intervening creation on the primary' );

	$childSelection = $selection( $child );
	$prepared = ArgumentAttachment::prepare( $context, $parentId, $pro, $childSelection );
	same( 'insert', $prepared['status'], 'Existing argument plan' );
	same( $parentText, $record( $parent )->getContent( SlotRecord::MAIN )->getText(), 'Planning is read-only' );
	$candidateParent = ArgumentCandidates::parent( $context, $parentId, $pro );
	$exact = ArgumentCandidates::find( $context, 'WD attachment alias', $candidateParent );
	same( 'exact', $exact['status'], 'Exact alias resolves without the search index' );
	same( $childSelection, $exact['exact']['selection'], 'Selection is the actual child identity and revision' );
	same( 'already-linked', ArgumentAttachment::prepare(
		$context, $record( $duplicate )->getPageId(), $pro, $childSelection
	)['status'], 'An existing redirect edge is idempotent' );
	same( 'cycle', ArgumentAttachment::prepare( $context, $aId, $just, $selection( $a ) )['status'], 'Self edge refused' );
	same( 'cycle', ArgumentAttachment::prepare( $context, $aId, $just, $selection( $c ) )['status'], 'Mixed-role indirect cycle refused' );
	same( 'graph-unverified', ArgumentAttachment::prepare(
		$context, $aId, $obj, $selection( $uncertain )
	)['status'], 'Dynamic or unknown relation is not proof of safety' );
	same( 'bad-token', ArgumentAttachment::attach( $context, $parentId, $pro, $childSelection, 'bad' )['status'],
		'Invalid CSRF token is refused before editing' );
	same( $parentText, $record( $parent )->getContent( SlotRecord::MAIN )->getText(), 'Invalid POST leaves parent untouched' );

	// Explicitly finish fixture writes before the transaction-scoped advisory lock.
	$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
	$blocked = $services->getHookContainer()->scopedRegister( 'EditFilterMergedContent',
		static function ( $ctx, $content, $status ) use ( $parent ): bool {
			if ( $ctx->getTitle()->equals( $parent ) ) {
				$status->fatal( 'hookaborted' );
				return false;
			}
			return true;
		}
	);
	try {
		$result = ArgumentAttachment::attach( $context, $parentId, $pro, $childSelection, $token );
		same( 'edit-refused', $result['status'], 'Native edit filter cannot be bypassed' );
		same( $parentText, $record( $parent )->getContent( SlotRecord::MAIN )->getText(), 'Filtered edit leaves parent untouched' );
	} finally {
		$blocked = null;
	}
	$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
	$result = ArgumentAttachment::attach( $context, $parentId, $pro, $childSelection, $token );
	check( $result['status'] === 'attached', 'Native edit successfully attaches the argument: '
		. $result['status'] . ' ' . ( $result['detail'] ?? '' ) );
	$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
	same( $prepared['text'], $record( $parent )->getContent( SlotRecord::MAIN )->getText(), 'Only expected parent text changes' );
	same( $childSelection, $selection( $child ), 'Existing child revision remains unchanged' );
	$parentRevision = $record( $parent )->getId();
	same( 'already-linked', ArgumentAttachment::attach(
		$context, $parentId, $pro, $childSelection, $token
	)['status'], 'Repeated POST does not create another link' );
	same( $parentRevision, $record( $parent )->getId(), 'Repeated POST does not create a revision' );

	$save( 'WD attachment child', '{{' . $argument . '|name=Changed}}' );
	same( 'invalid-child', ArgumentAttachment::prepare(
		$context, $parentId, $pro, $childSelection
	)['status'], 'Old result cannot silently attach a changed child' );
	echo "OK: direct existing argument attachment, CSRF, native edit filter, cycles and revision identity\n";
} )();
