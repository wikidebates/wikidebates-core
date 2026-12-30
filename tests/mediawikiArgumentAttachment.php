<?php

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\Wikidebates\ArgumentAttachment;
use MediaWiki\Extension\Wikidebates\ArgumentCandidates;
use MediaWiki\Extension\Wikidebates\ArgumentCreation;
use MediaWiki\Extension\Wikidebates\ArgumentEntryPoint;
use MediaWiki\Status\Status;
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
	// Isolate the native result contract from the search backend. SQLite in
	// this lab is not a configured full-text index and may return null.
	$set = new \FauxSearchResultSet( [ Title::newFromText( 'WD result fixture' ) ] );
	same( $set, ArgumentCandidates::resultSet( $set ), 'Direct native search result is understood' );
	same( $set, ArgumentCandidates::resultSet( Status::newGood( $set ) ), 'Cirrus-style Status is unwrapped' );
	same( null, ArgumentCandidates::resultSet( Status::newFatal( 'error' ) ), 'Failed search is not an empty success' );
	same( null, ArgumentCandidates::resultSet( null ), 'Unavailable engine is not an empty success' );
	$empty = new \FauxSearchResultSet( [] );
	same( $empty, ArgumentCandidates::resultSet( Status::newGood( $empty ) ), 'A successful zero-result search stays successful' );
	same( '("nuclear" OR "energy") incategory:"Arguments"',
		ArgumentCandidates::searchTerm( 'Nuclear energy', 'en', 'Arguments', true ),
		'Cirrus query uses its native full-text category filter' );
	same( '("category" OR "nuclear" OR "energy") incategory:"Arguments"',
		ArgumentCandidates::searchTerm( 'nuclear energy -category: OR', 'en', 'Arguments', true ),
		'User query operators cannot inject a filter' );

	// Regression examples from the FR/EN production search report.
	$examples = [
		[ 'fr', 'revenu conditions vie base', 'Le revenu de base apporte de meilleures conditions de vie',
			'Le revenu de base est un mauvais combat politique' ],
		[ 'fr', 'liberté expression', 'La liberté d’expression doit être maximale',
			'Le mélange des civilisations encourage la créativité artistique et l’appréciation de la diversité culturelle' ],
		[ 'en', 'basic income poverty', 'Basic income helps fight poverty',
			'Basic income is the wrong political battle' ],
		[ 'en', 'freedom speech', 'Freedom of speech must be maximized',
			'Discourse paves the way for actions and inspires them' ],
	];
	foreach ( $examples as [ $lang, $query, $good, $weak ] ) {
		$score = ArgumentCandidates::titleScore( $query, $good, $lang );
		check( $score > 0 && $score > ArgumentCandidates::titleScore( $query, $weak, $lang ),
			'Relevant title ranked before broad topic match: ' . $lang . ' ' . $query );
	}
	same( 0.0, ArgumentCandidates::titleScore( 'nuclear carbon emissions',
		'The Air Quotas system could be extended to all carbon products and services', 'en' ),
		'An incidental carbon term does not justify a duplicate suggestion' );
	same( 0.0, ArgumentCandidates::titleScore( 'nucléaire carbone émissions',
		'Les voitures électriques réduisent les émissions de gaz à effet de serre', 'fr' ),
		'An incidental emissions term does not justify a duplicate suggestion' );
	check( ArgumentCandidates::titleScore( 'energie nucleaire emissions',
		'Énergie nucléaire et émission', 'fr' ) > 0.9, 'Accent and conservative plural variants are ranked closely' );
	check( ArgumentCandidates::titleScore( 'liberté expression', 'La liberté d’expression doit être limitée', 'fr' ) > 0,
		'Lexically close opposite claims are suggestions, never automatically equivalent' );
	echo "OK: native search result contracts and production-inspired title ranking\n";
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
	$straight = $save( "WD attachment l'esprit", '{{' . $argument . '}}' );
	$typographic = $save( 'WD attachment l’autre', '{{' . $argument . '}}' );
	$dotted = $save( "WD attachment l'histoire de l'art.", '{{' . $argument . '}}' );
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
	foreach ( [
		[ 'WD attachment l’esprit', $straight ],
		[ "WD attachment l'autre", $typographic ],
		[ 'WD attachment l’histoire de l’art', $dotted ],
	] as [ $spelling, $stored ] ) {
		$literal = Title::newFromText( $spelling );
		check( !$literal->equals( $stored ), 'Real MediaWiki preserves distinct title identity' );
		same( 'missing', ArgumentCandidates::exact( $context, $spelling, $candidateParent )['status'],
			'The literal lookup stays missing' );
		$editorial = ArgumentCandidates::find( $context, $spelling, $candidateParent );
		same( 'exact', $editorial['status'], 'Real primary lookup finds editorial duplicate' );
		same( $stored->getText(), $editorial['exact']['title'], 'Display preserves stored title' );
		same( $stored->getLocalURL(), $editorial['exact']['url'], 'Link preserves stored page URL' );
		same( $selection( $stored ), $editorial['exact']['selection'], 'Reuse preserves real revision identity' );
		same( [], $editorial['similar'], 'No similar list for an editorial exact match' );
		check( empty( $editorial['additionalSimilar'] ), 'No secondary list for an editorial exact match' );
		same( 'exact', ArgumentCreation::validate( $context, $parentId, $pro, $spelling )['status'],
			'Creation handoff refuses an apostrophe duplicate' );
		check( !ArgumentCreation::creationAllowed( $context, $literal, $parentId, $pro, $config, EDIT_NEW,
			new WikitextContent( $newText ) ), 'Final PageForms guard also refuses this duplicate' );
	}
	same( "WD attachment l'esprit", $straight->getText(), 'No existing page has been renamed' );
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
	$wideList = '';
	for ( $i = 0; $i < 251; $i++ ) {
		$wideList .= '{{' . $config['types'][$just]['template'] . '|page=WD attachment wide missing ' . $i . '}}';
	}
	$wide = $save( 'WD attachment wide', '{{' . $argument . '|' . $config['types'][$just]['parameter']
		. '=' . $wideList . '}}' );
	$wideSelection = $selection( $wide );
	$wideParent = $save( 'WD attachment wide parent', '{{' . $argument . '}}' );
	$wideParentId = $record( $wideParent )->getPageId();
	$wideProof = [];
	$widePlan = ArgumentAttachment::prepare( $context, $wideParentId, $obj, $wideSelection, $wideProof );
	same( 'insert', $widePlan['status'], 'Reuse beyond the former 250-title ceiling' );
	check( count( $wideProof ) > 250, 'Wide reuse preserves its public revision read set' );
	$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
	$wideResult = ArgumentAttachment::attach( $context, $wideParentId, $obj, $wideSelection, $token );
	check( $wideResult['status'] === 'attached', 'Wide reuse actually writes the parent revision: '
		. $wideResult['status'] . ' ' . ( $wideResult['detail'] ?? '' ) );
	$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
	same( $widePlan['text'], $record( $wideParent )->getContent( SlotRecord::MAIN )->getText(),
		'Wide reuse persists the expected parent text' );
	same( $wideSelection, $selection( $wide ), 'Wide child revision is not changed' );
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
	$firstBlock = '{{' . $config['types'][$pro]['template'] . "\n|page=" . $child->getText() . "\n}}";
	$prefix = '{{' . $debate . "\n|other= untouched  \n|" . $config['types'][$pro]['parameter'] . '=';
	$suffix = "\n}}\n<!-- suffix -->";
	same( $prefix . $firstBlock . $suffix, $record( $parent )->getContent( SlotRecord::MAIN )->getText(),
		'First actual reuse has canonical parent line boundaries' );
	$parentRevision = $record( $parent )->getId();
	same( 'already-linked', ArgumentAttachment::attach(
		$context, $parentId, $pro, $childSelection, $token
	)['status'], 'Repeated POST does not create another link' );
	same( $parentRevision, $record( $parent )->getId(), 'Repeated POST does not create a revision' );

	$secondSelection = $selection( $straight );
	$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
	same( 'attached', ArgumentAttachment::attach( $context, $parentId, $pro, $secondSelection, $token )['status'],
		'Second actual reuse attaches another existing argument' );
	$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
	$secondBlock = '{{' . $config['types'][$pro]['template'] . "\n|page=" . $straight->getText() . "\n}}";
	same( $prefix . $firstBlock . $secondBlock . $suffix,
		$record( $parent )->getContent( SlotRecord::MAIN )->getText(),
		'Second actual reuse juxtaposes child templates without a line break' );
	same( $secondSelection, $selection( $straight ), 'Second existing child revision remains unchanged' );

	$save( 'WD attachment child', '{{' . $argument . '|name=Changed}}' );
	same( 'invalid-child', ArgumentAttachment::prepare(
		$context, $parentId, $pro, $childSelection
	)['status'], 'Old result cannot silently attach a changed child' );
	echo "OK: direct existing argument attachment, CSRF, native edit filter, cycles and revision identity\n";
} )();
