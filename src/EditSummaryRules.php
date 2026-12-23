<?php

namespace MediaWiki\Extension\Wikidebates;

use MediaWiki\Extension\DebatePHP\MessageCatalog;
use MediaWiki\MediaWikiServices;
use OutputPage;

/** Data-only adapter for the versioned PageForms net-summary contract. */
final class EditSummaryRules {
	private const VERSION = 2;

	public static function build( string $form, string $wikiLanguage, string $userLanguage ): ?array {
		$wiki = MessageCatalog::language( $wikiLanguage );
		$user = MessageCatalog::language( $userLanguage );
		$data = MessageCatalog::json( 'resources/edit-summary-rules.json' );
		if ( $data['version'] !== self::VERSION ) {
			return null;
		}
		$profile = null;
		foreach ( $data['profiles'] as $candidate ) {
			if ( $candidate['forms'][$wiki] === $form ) {
				$profile = $candidate;
				break;
			}
		}
		if ( $profile === null ) {
			return null;
		}

		$rules = [];
		$messageTexts = [];
		foreach ( $profile['rules'] as $id ) {
			$definition = $data['rules'][$id];
			$template = $definition['template'][$wiki];
			if ( $template === null ) {
				continue;
			}
			$rule = [
				'id' => $id,
				'kind' => $definition['kind'],
				'label' => $definition['label'][$user],
				'section' => $definition['section'][$wiki],
			];
			if ( $rule['kind'] === 'instances' ) {
				$rule['selector'] = '.multipleTemplateList[data-pf-template=' . self::quote( $template ) . ']';
				if ( isset( $definition['keyField'] ) ) {
					$rule['keySelector'] = self::instanceField( $definition['keyField'][$wiki] );
				}
				if ( isset( $definition['labelFields'] ) ) {
					$rule['labelSelectors'] = array_map(
						static fn( array $field ): string => self::instanceField( $field[$wiki] ),
						$definition['labelFields']
					);
				}
				if ( isset( $definition['derivedField'] ) ) {
					$rule['derivedSelector'] = self::instanceField( $definition['derivedField'][$wiki] );
				}
				if ( isset( $definition['moveLabel'] ) ) {
					$rule['moveLabel'] = $definition['moveLabel'][$user];
				}
			} else {
				$name = $template . '[' . $definition['field'][$wiki] . ']';
				// Single values, Select2 arrays and numerically indexed checkboxes.
				$rule['selector'] = '[name=' . self::quote( $name ) . '], [name^=' . self::quote( $name . '[' ) . ']';
			}
			foreach ( [ 'ordered', 'showValues', 'useOptionLabels', 'replaceSingle',
				'replaceKey', 'ignoreEmptyInstances', 'moveGroup', 'messages' ] as $option ) {
				if ( array_key_exists( $option, $definition ) ) {
					$rule[$option] = $definition[$option];
				}
			}
			foreach ( $rule['messages'] ?? [] as $key ) {
				$message = MessageCatalog::plainMessage( $key, $user );
				if ( $message === '' ) {
					// Never enable an incomplete declaration with missing translations.
					return null;
				}
				$messageTexts[$key] = $message;
			}
			$rules[] = $rule;
		}
		if ( !$rules ) {
			return null;
		}
		$config = [ 'rules' => $rules, 'messageTexts' => $messageTexts, 'separator' => ' + ' ];
		if ( isset( $profile['section'] ) ) {
			$config['section'] = $profile['section'][$wiki];
			$config['fixedSection'] = true;
			$config['sectionSelector'] = '#formName';
		}
		return $config;
	}

	private static function quote( string $value ): string {
		// All strings come from the versioned declaration, never query parameters.
		return json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR );
	}

	private static function instanceField( string $field ): string {
		$suffix = '[' . $field . ']';
		return '[name$=' . self::quote( $suffix ) . '], [name$=' . self::quote( $suffix . '[]' ) . ']';
	}

	public static function configure( OutputPage $out ): void {
		if ( !$out->getConfig()->get( 'WikidebatesNetEditSummaries' ) ) {
			return;
		}
		$context = $out->getJsConfigVars()['wgPageFormsNetSummaryContext'] ?? null;
		if ( !is_array( $context ) || ( $context['version'] ?? null ) !== self::VERSION ||
			!is_string( $context['form'] ?? null ) ) {
			return;
		}
		$config = self::build(
			$context['form'],
			MediaWikiServices::getInstance()->getContentLanguage()->getCode(),
			$out->getContext()->getLanguage()->getCode()
		);
		if ( $config !== null ) {
			$out->addJsConfigVars( 'wgPageFormsNetSummary', $config );
		}
	}
}
