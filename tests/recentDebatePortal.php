<?php

use MediaWiki\Extension\Wikidebates\RecentDebatePortal;

$recentCollator = new Collator( 'en' );
$recentParents = [ [ 'Alpha', 'Beta', 'Alpha' ], [ 'Beta', 'Alphabet' ], [], [ 'Alpha' ], [ 'Beta' ] ];
same( [ 'Alpha', 'Beta', 'Alphabet' ], RecentDebatePortal::rankParents( $recentParents, false, $recentCollator ),
	'Modified debates follow the first appearance of each exact parent' );
same( [ 'Beta', 'Alpha', 'Alphabet' ], RecentDebatePortal::rankParents( $recentParents, true, $recentCollator ),
	'Active debates count distinct source pages per exact parent' );
same( [ 'Beta', 'Alpha' ], RecentDebatePortal::rankParents( [ [ 'Alpha', 'Beta' ] ], true, $recentCollator ),
	'Equal activity uses descending title as before' );
same( [ range( 0, 4 ), range( 5, 10 ) ], RecentDebatePortal::windows( 'modified', range( 0, 14 ) ),
	'Modified preview and expansion share no missing index' );
same( [ range( 0, 9 ), range( 10, 24 ) ], RecentDebatePortal::windows( 'created', range( 0, 24 ) ),
	'Created preview and expansion share no missing index' );
same( [ [ 0 ], [] ], RecentDebatePortal::windows( 'modified', [ 0 ] ), 'No fabricated placeholder items' );
same( [ range( 0, 4 ), [] ], RecentDebatePortal::windows( 'active', range( 0, 5 ) ), 'Active preview has no expansion' );
same( 'Contenu à afficher', RecentDebatePortal::names( 'fr' )['preview'], 'Original French preview property' );
same( 'Contenu supplémentaire', RecentDebatePortal::names( 'fr' )['extra'], 'Original French extra property' );
same( 'Parent debate', RecentDebatePortal::names( 'en' )['parent'], 'Reuse English parent property' );
echo "OK: native recent debate ranking, exact parents, limits and non-overlapping preview windows\n";
