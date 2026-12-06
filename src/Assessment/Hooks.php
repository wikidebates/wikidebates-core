<?php
namespace MediaWiki\Extension\Wikidebates\Assessment;

use MediaWiki\MediaWikiServices;
use MediaWiki\Config\Config;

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
    /**
     * Restore only an explicitly scoped legacy pilot during the migration.
     * An explicit Core setting always wins, including false and an empty list.
     * Never inherit the historic null-list (global activation) convention.
     */
    public static function configuredPilotAllows( Config $config, string $dbKey ): bool {
        $enabled = $config->get( 'WikidebatesDebateAssessmentEnabled' );
        $titles = $config->get( 'WikidebatesDebateAssessmentPilotTitles' );
        if ( $enabled !== null || $titles !== [] ) {
            return $enabled === true && self::pilotAllows( $dbKey, $titles );
        }
        return $config->has( 'WikidebatesExercisesDebateAssessmentEnabled' ) &&
            $config->has( 'WikidebatesExercisesDebateAssessmentPilotTitles' ) &&
            $config->get( 'WikidebatesExercisesDebateAssessmentEnabled' ) === true &&
            self::pilotAllows( $dbKey, $config->get( 'WikidebatesExercisesDebateAssessmentPilotTitles' ) );
    }
    public static function onBeforePageDisplay( $out, $skin ): void {
        $config = MediaWikiServices::getInstance()->getMainConfig();
        $title = $out->getTitle();
        if ( !$title || $title->getNamespace() !== NS_MAIN ||
            !self::configuredPilotAllows( $config, $title->getDBkey() ) ||
            !in_array( $skin->getSkinName(), [ 'vector', 'vector-2022', 'minerva', 'minervaneue', 'minervaNeue' ], true ) ) {
            return;
        }
        $out->addJsConfigVars( 'wgWikidebatesDebateAssessment', true );
        $out->addModules( [ 'ext.wikidebates.assessment.launch' ] );
    }
}
