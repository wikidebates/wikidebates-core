<?php
/** Standalone declaration contract: no DB, MediaWiki install, or network. */

require_once __DIR__ . '/../debatephp/src/MessageCatalog.php';
require_once __DIR__ . '/../src/EditSummaryRules.php';

use MediaWiki\Extension\DebatePHP\MessageCatalog;
use MediaWiki\Extension\Wikidebates\EditSummaryRules;

function verify( bool $condition, string $reason ): void {
	if ( !$condition ) {
		throw new RuntimeException( $reason );
	}
}

$schema = json_decode( file_get_contents( __DIR__ . '/fixtures/edit-summary-form-schema.json' ), true, 512, JSON_THROW_ON_ERROR );
$data = MessageCatalog::json( 'resources/edit-summary-rules.json' );
$counts = [ 'fr' => 0, 'en' => 0 ];
$checks = 0;
foreach ( [ 'fr', 'en' ] as $wiki ) {
	foreach ( $data['profiles'] as $profile ) {
		$form = $profile['forms'][$wiki];
		if ( $form === null ) {
			continue;
		}
		verify( isset( $schema['forms'][$wiki][$form] ), "Missing audited form: $wiki/$form" );
		$source = $schema['forms'][$wiki][$form];
		verify( is_int( $source['revision'] ) && $source['revision'] > 0, "Invalid revision: $form" );
		$counts[$wiki]++;
		$expected = [];
		foreach ( $profile['rules'] as $id ) {
			$definition = $data['rules'][$id];
			$template = $definition['template'][$wiki];
			if ( $template === null ) {
				continue;
			}
			verify( isset( $source['templates'][$template] ), "Unknown template: $wiki/$form/$template" );
			$fields = $definition['kind'] === 'instances' ?
				array_merge( $definition['labelFields'] ?? [], array_filter( [
					$definition['keyField'] ?? null, $definition['derivedField'] ?? null
				] ) ) : [ $definition['field'] ];
			foreach ( $fields as $field ) {
				verify( in_array( $field[$wiki], $source['templates'][$template], true ),
					"Unknown field: $wiki/$form/$template/" . $field[$wiki] );
			}
			verify( !isset( $expected[$id] ), "Duplicate rule: $form/$id" );
			$expected[$id] = $definition;
			$checks++;
		}
		foreach ( [ 'fr', 'en', 'fr-ca', 'fr-fr', 'en-gb', 'de' ] as $user ) {
			$config = EditSummaryRules::build( $form, $wiki, $user );
			verify( is_array( $config ), "Missing configuration: $wiki/$form/$user" );
			verify( array_column( $config['rules'], 'id' ) === array_keys( $expected ),
				"Unexpected compiled rules: $wiki/$form/$user" );
			foreach ( $config['rules'] as $rule ) {
				$definition = $expected[$rule['id']];
				verify( $rule['section'] === $definition['section'][$wiki], 'Section must use content language' );
				verify( $rule['label'] === $definition['label'][MessageCatalog::language( $user )], 'Label must use user language' );
				verify( str_contains( $rule['selector'], $definition['template'][$wiki] ), 'Selector must use actual template name' );
				foreach ( $rule['messages'] ?? [] as $key ) {
					verify( isset( $config['messageTexts'][$key] ) &&
						$config['messageTexts'][$key] === MessageCatalog::plainMessage( $key, $user ), "Missing message: $key" );
				}
			}
			verify( isset( $config['fixedSection'] ) === isset( $profile['section'] ), 'Focused forms alone have a fixed section' );
		}
	}
}
verify( $counts === [ 'fr' => 31, 'en' => 29 ], 'Unexpected audited form coverage' );
verify( EditSummaryRules::build( 'New argument', 'en', 'fr' ) === null, 'Creation forms are not part of this migration' );
verify( EditSummaryRules::build( 'Recherche avancée', 'fr', 'fr' ) === null, 'Query form must not generate summaries' );
foreach ( [ 'Liste de débats', 'Texte libre', 'Page d\'utilisateur', 'Nouveau débat', 'Nouvel argument' ] as $form ) {
	verify( EditSummaryRules::build( $form, 'fr', 'fr' ) === null, "Manual-only or creation form: $form" );
}
verify( EditSummaryRules::build( 'New debate', 'en', 'en' ) === null, 'Creation form must not generate an editorial summary' );
verify( EditSummaryRules::build( 'Argument', 'en', 'fr' )['rules'][0]['selector'] ===
	'[name="Argument[established-name]"], [name^="Argument[established-name]["]', 'Exact English technical name with French UI' );
// The text is a complete localized phrase, not "de" plus a label with an article.
foreach ( [ 'fr', 'en' ] as $wiki ) {
	foreach ( [ 'Argument', $wiki === 'fr' ? 'Résumé' : 'Summary', $wiki === 'fr' ? 'Débat dédié' : 'Dedicated debate' ] as $form ) {
		foreach ( [ 'fr', 'fr-ca', 'en', 'en-gb' ] as $user ) {
			$config = EditSummaryRules::build( $form, $wiki, $user );
			$rules = array_column( $config['rules'], null, 'id' );
			$rule = $rules['argument-summary'];
			$expectedText = MessageCatalog::language( $user ) === 'fr' ?
				'Modification du résumé de l’argument' : 'Modified the argument summary';
			foreach ( [ 'add', 'remove', 'modify' ] as $operation ) {
				$text = MessageCatalog::substitute( $config['messageTexts'][$rule['messages'][$operation]], [ $rule['label'] ] );
				verify( $text === $expectedText, "Incorrect automatic argument summary: $wiki/$form/$user/$operation" );
			}
		}
	}
}
echo json_encode( [ 'profiles' => $counts, 'audited_rule_bindings' => $checks, 'status' => 'pass' ], JSON_THROW_ON_ERROR ) . PHP_EOL;
