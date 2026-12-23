<?php
namespace MediaWiki\Extension\DebatePHP;

/** Optional private assessment presentation for the real wiki renderer. */
interface DebateAssessmentContext {
    public function usesPrivateAssessment(): bool;
}
