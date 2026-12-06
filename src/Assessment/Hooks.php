<?php
namespace MediaWiki\Extension\Wikidebates\Assessment;

use MediaWiki\MediaWikiServices;

final class Hooks {
    /** Fail closed; only explicitly named pilot debates, never all pages. */
    public static function pilotAllows( string $dbKey, $titles ): bool {
        if ( !is_array( $titles ) || !array_is_list( $titles ) ) { return false; }
        foreach ( $titles as $key ) {
            if ( !is_string( $key ) || $key === '' || preg_match( '/[\x00-\x20\x7f#]/', $key ) ) {
                return false;
            }
        }
        return in_array( $dbKey, $titles, true );
    }
    public static function onBeforePageDisplay( $out, $skin ): void {
        $config = MediaWikiServices::getInstance()->getMainConfig();
        $title = $out->getTitle();
        if ( !$config->get( 'WikidebatesDebateAssessmentEnabled' ) || !$title ||
            $title->getNamespace() !== NS_MAIN ||
            !self::pilotAllows( $title->getDBkey(), $config->get( 'WikidebatesDebateAssessmentPilotTitles' ) ) ||
            !in_array( $skin->getSkinName(), [ 'vector', 'vector-2022', 'minerva', 'minervaneue', 'minervaNeue' ], true ) ) {
            return;
        }
        $out->addJsConfigVars( 'wgWikidebatesDebateAssessment', true );
        $out->addModules( [ 'ext.wikidebates.assessment.launch' ] );
    }
}
