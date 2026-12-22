<?php

namespace MediaWiki\Config {
    interface Config {
        public function get( $name );
        public function has( $name );
    }
}
namespace {
    use MediaWiki\Config\Config;
    use MediaWiki\Extension\Wikidebates\Assessment\Hooks;
    require __DIR__ . '/../src/Assessment/Hooks.php';

    final class FixtureConfig implements Config {
        public function __construct( private array $values ) {}
        public function has( $name ) { return array_key_exists( $name, $this->values ); }
        public function get( $name ) {
            if ( !$this->has( $name ) ) {
                throw new \RuntimeException( 'Unknown config: ' . $name );
            }
            return $this->values[$name];
        }
    }

    $enabled = 'WikidebatesDebateAssessmentEnabled';
    $titles = 'WikidebatesDebateAssessmentPilotTitles';
    $oldEnabled = 'WikidebatesExercisesDebateAssessmentEnabled';
    $oldTitles = 'WikidebatesExercisesDebateAssessmentPilotTitles';
    $defaults = [ $enabled => null, $titles => [] ];
    $pilot = 'Débat_fictif_?';
    $legacy = [ $oldEnabled => true, $oldTitles => [ $pilot ] ];
    $cases = [
        [ [], false, 'Core only, no configuration' ],
        [ $legacy, true, 'Existing explicitly scoped pilot is preserved' ],
        [ [ $oldEnabled => true ], false, 'Legacy list missing' ],
        [ [ $oldTitles => [ $pilot ] ], false, 'Legacy flag missing' ],
        [ [ $oldEnabled => true, $oldTitles => null ], false, 'No historic global activation' ],
        [ [ $oldEnabled => true, $oldTitles => [] ], false, 'Empty legacy list' ],
        [ [ $oldEnabled => true, $oldTitles => [ $pilot, false ] ], false, 'Invalid legacy list' ],
        [ [ $oldEnabled => 'true', $oldTitles => [ $pilot ] ], false, 'Invalid legacy flag' ],
        [ [ $oldEnabled => false, $oldTitles => [ $pilot ] ], false, 'Explicit old disable' ],
        [ [ $enabled => false ] + $legacy, false, 'Core disable wins' ],
        [ [ $enabled => true ] + $legacy, false, 'Explicit Core empty list wins' ],
        [ [ $titles => [ $pilot ] ] + $legacy, false, 'Incomplete Core settings fail closed' ],
        [ [ $enabled => true, $titles => [ $pilot ] ], true, 'Explicit Core-only pilot' ],
        [ [ $enabled => true, $titles => [ $pilot, false ] ] + $legacy, false, 'Malformed Core list does not fall back' ],
        [ [ $enabled => true, $titles => [ 'Other' ] ] + $legacy, false, 'Core title selection wins' ],
        [ [ $enabled => 1, $titles => [ $pilot ] ] + $legacy, false, 'Malformed Core flag' ],
        [ [ $enabled => true, $titles => null ], true, 'Explicit Core global', true ],
        [ [ $enabled => false, $titles => null ] + $legacy, false, 'Global disable wins' ],
        [ [ $enabled => null, $titles => null ] + $legacy, false, 'Partial global fails closed' ],
    ];
    foreach ( $cases as $case ) {
        [ $overrides, $expected, $label ] = $case;
        $config = new FixtureConfig( $overrides + $defaults );
        if ( Hooks::configuredPilotAllows( $config, $pilot ) !== $expected ||
            Hooks::configuredPilotAllows( $config, 'Unlisted' ) !== ( $case[3] ?? false ) ) {
            throw new \RuntimeException( $label );
        }
    }
    foreach ( [
        [ ['wd_kind' => 'argument'], false ],
        [ ['wd_kind' => 'debate'], true ],
        [ null, true ],
        [ [], true ],
        [ ['wd_kind' => 'unknown'], true ],
    ] as [ $data, $expected ] ) {
        if ( Hooks::renderedTypeAllows( $data ) !== $expected ) {
            throw new \RuntimeException( 'Rendered-page type gate' );
        }
    }
    echo count( $cases ) . " assessment pilot compatibility cases and five rendered-type cases passed\n";
}
