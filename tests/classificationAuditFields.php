<?php

use MediaWiki\Extension\Wikidebates\Maintenance\ClassificationAuditFields;

require_once __DIR__ . '/../maintenance/ClassificationAuditFields.php';

$sectionMap = json_decode( file_get_contents( __DIR__ . '/../resources/debate-portal-sections.json' ),
	true, 512, JSON_THROW_ON_ERROR );
foreach ( [
	'fr' => [ 'Débat', 'mots-clés', 'rubriques', 'Économie', 'aucun', 'aucune', 'emploi' ],
	'en' => [ 'Debate', 'keywords', 'sections', 'Economy', 'none', 'none', 'employment' ],
] as $language => [ $debate, $keyword, $section, $valid, $noKeyword, $noSection, $term ] ) {
	$inspect = static fn ( string $source ): array =>
		ClassificationAuditFields::inspect( $source, $language, array_column( $sectionMap, $language ) );
	foreach ( [ 'Argument', $debate ] as $root ) {
		$prefix = '{{' . $root;
		$a = $inspect( $prefix . '}}' );
		same( 'missing', $a['status'], 'Absent fields' );
		same( 'absent', $a['fields']['keywords']['state'], 'Absent keywords' );
		same( 'absent', $a['fields']['sections']['state'], 'Absent sections' );
		$a = $inspect( $prefix . '|' . $keyword . '=<!-- comment --> , &nbsp;|' . $section . '=   }}' );
		same( 'empty', $a['fields']['keywords']['state'], 'Comment and separator only' );
		same( 'empty', $a['fields']['sections']['state'], 'Whitespace only' );
		$a = $inspect( $prefix . '|' . $keyword . '=' . $noKeyword . '|' . $section . '=' . $noSection . '}}' );
		same( 'placeholder', $a['fields']['keywords']['state'], 'Placeholder keyword' );
		same( 'placeholder', $a['fields']['sections']['state'], 'Placeholder section' );
		$a = $inspect( $prefix . '|' . $keyword . '=' . $term . '|' . $section . '=' . $valid . '}}' );
		same( 'present', $a['status'], 'Complete classification' );
		$a = $inspect( $prefix . '|' . $keyword . '=' . $term . '}}' );
		same( 'missing', $a['status'], 'Only missing sections' );
		same( 'present', $a['fields']['keywords']['state'], 'Preserve existing keyword' );
		$a = $inspect( $prefix . '|' . $section . '=' . $valid . '}}' );
		same( 'missing', $a['status'], 'Only missing keywords' );
		same( 'present', $a['fields']['sections']['state'], 'Preserve existing section' );
		$a = $inspect( $prefix . '|summary={{Example|' . $keyword . '=nested|' . $section . '=' . $valid . '}}}}' );
		same( 'absent', $a['fields']['keywords']['state'], 'Nested keyword is not top-level' );
		same( 'absent', $a['fields']['sections']['state'], 'Nested section is not top-level' );
		$a = $inspect( $prefix . '|' . $keyword . '=' . $term . '|' . $keyword . '=|' . $section . '=' . $valid . '}}' );
		same( 'review', $a['fields']['keywords']['state'], 'Duplicate parameters are ambiguous' );
		$a = $inspect( $prefix . '|' . $keyword . '={{Dynamic}}|' . $section . '=' . $valid . '}}' );
		same( 'review', $a['fields']['keywords']['state'], 'Do not expand dynamic keyword' );
		$a = $inspect( $prefix . '|' . $keyword . '=' . $term . '|' . $section . '=Invented section}}' );
		same( 'review', $a['fields']['sections']['state'], 'Unknown section, not missing' );
		$a = $inspect( $prefix . '|' . $keyword . '=' . $term . ', ' . $noKeyword . '|' . $section . '=' . $valid . '}}' );
		same( 'review', $a['fields']['keywords']['state'], 'Mixed placeholder must be reviewed' );
		same( 'review', $inspect( $prefix . '}} and text' )['status'], 'Noncanonical outer content' );
		same( 'review', $inspect( $prefix . '}}{{Argument}}' )['status'], 'Multiple content roots' );
		same( 'review', $inspect( $prefix . '|' . $keyword . '=broken' )['status'], 'Broken possible root' );
		same( 'not-canonical', $inspect( '<!-- ' . $prefix . '}} -->' )['status'], 'Comment is not content' );
		same( 'not-canonical', $inspect( '{{Other|a=' . $prefix . '}}}}' )['status'], 'Nested content example' );
	}
}
echo "OK: FR/EN editorial classification audit\n";
