<?php

use MediaWiki\Extension\Wikidebates\InterwikiExtractUsageAudit as ExtractAudit;

foreach ( [ 'InterwikiExtract', 'INTERWIKIEXTRACT', 'ExtraitInterwiki', 'ExtractoInterwiki', 'ИзвозМеђувикија',
	'IzvozIntervikija', 'Interwiki<!-- split -->Extract', 'Interwiki&#69;xtract' ] as $word ) {
	check( in_array( 'interwiki_extract', ExtractAudit::signals( '{{#' . $word . ':Article}}' ), true ),
		'Detect spelling, comment and entity variants: ' . $word );
}
foreach ( [ 'Survol de lien Wikipédia', 'Wikipedia_link_hover', 'Archive:Survol de lien Wikipédia' ] as $title ) {
	check( in_array( 'legacy_hover_template', ExtractAudit::signals( '{{' . $title . '|Article}}' ), true ),
		'Detect legacy template name: ' . $title );
}
foreach ( [ 'See also Wikipedia', 'See_also_Wikipedia', 'SEE&#32;ALSO_Wikipedia', 'See<!-- split --> also Wikipedia', 'Voir aussi Wikipédia', 'Voir_aussi_Wikipedia',
	'VOIR&#32;AUSSI_Wikipédia', 'Voir<!-- split --> aussi Wikipédia' ] as $title ) {
	check( in_array( 'legacy_wikipedia_banner', ExtractAudit::signals( '{{Template:' . $title . '|Article|Label}}' ), true ),
		'Detect obsolete banner reference: ' . $title );
}
foreach ( [ 'See also on Wikipedia', 'Voir aussi sur Wikipédia' ] as $title ) {
	check( in_array( 'legacy_wikipedia_banner_variant', ExtractAudit::signals( '{{' . $title . '|Article|Label}}' ), true ),
		'Detect longer obsolete template name: ' . $title );
	same( [], ExtractAudit::signals( '{{#forminput:form=' . $title . '}} [[Form:' . $title . ']]' ),
		'Active form names alone do not indicate obsolete template use' );
}
same( [ 'dynamic_parser_name' ], ExtractAudit::signals( '{{#{{{function}}}:Article}}' ), 'Dynamic parser name requires review' );
same( [], ExtractAudit::signals( '{{Lien Wikipédia|article=Science}} {{Wikipedia link|article=Science}}' ),
	'Normal link templates do not depend on the old extractor' );
echo "OK: InterwikiExtracts inventory signals (localized aliases, archive references and dynamic functions)\n";
