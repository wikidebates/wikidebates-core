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
same( [ 'dynamic_parser_name' ], ExtractAudit::signals( '{{#{{{function}}}:Article}}' ), 'Dynamic parser name requires review' );
same( [], ExtractAudit::signals( '{{Lien Wikipédia|article=Science}} {{Wikipedia link|article=Science}}' ),
	'Normal link templates do not depend on the old extractor' );
echo "OK: InterwikiExtracts inventory signals (localized aliases, archive references and dynamic functions)\n";
