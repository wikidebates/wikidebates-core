<?php

require __DIR__ . '/bootstrap.php';

use MediaWiki\Extension\Wikidebates\Reading\{FileReplayPolicy as Base, LiteralFileReplayReview as Review,
	LiteralArgumentFilePublication as Publication, FilePublicationSeal as Seal, GraphFileRetention, GraphHtmlProfile};

final class ClassReviewConfig {
	public function __construct(private array $settings) {}
	public function get(string $name): mixed { return $this->settings[$name] ?? false; }
}
$epoch = str_repeat('a',64);
$pilotEpoch = str_repeat('b',64);
$model = ['pageid' => 17, 'revision' => 42, 'namespace' => 10, 'title' => 'Argument'];
$p = ['model' => $model, 'model_sha256' => str_repeat('c',64), 'graph_contract' => str_repeat('d',64),
	'environment_sha256' => str_repeat('e',64), 'review_sha256' => str_repeat('f',64)];
$review = ['security_epoch' => $epoch, 'publication' => $p];
$scope = ['security_epoch' => $pilotEpoch, 'legacy_sources' => [], 'scope' => [str_repeat('1',64),str_repeat('2',64)]];
$config = static fn($value, $base = false, $indirect = false, $lang = 'fr') =>
	new ClassReviewConfig([Review::CONFIG => $value, Base::CONFIG => $base,
		Base::INDIRECT_CONFIG => $indirect, 'LanguageCode' => $lang, GraphFileRetention::CONFIG => true]);
$enabled = $config($review, $scope);
$base = Review::readBase($enabled);
check(is_array($base) && Base::epoch($base) !== $epoch && Base::epoch($base) !== $pilotEpoch, 'Independent derived class epoch');
same($base, Review::readBase($config(array_replace($review,['publication'=>false]),$scope)), 'Freeze keeps old read epoch');
same($base, Review::readBase($config(array_replace($review,['publication'=>array_replace($p,
	['graph_contract'=>str_repeat('4',64),'model'=>array_replace($model,['revision'=>43])])]),$scope)), 'Compatible review changes do not revoke old epoch');
check(Review::readBase($config(array_replace($review,['security_epoch'=>str_repeat('9',64)]),$scope)) !== $base, 'Explicit revocation changes class epoch');
foreach ([
	$config(false,$scope), $config($review,$scope,false,'en'), $config($review,$scope,$pilotEpoch),
	$config($review,['security_epoch'=>$pilotEpoch,'legacy_sources'=>[]]),
	$config($review,['scope'=>[]]), $config($review + ['unknown'=>true],$scope),
	$config(array_replace($review,['publication'=>['graph_contract'=>$p['graph_contract']]]),$scope),
	$config(array_replace($review,['publication'=>array_replace($p,['model'=>array_replace($model,['namespace'=>0])])]),$scope),
	$config($review,array_replace($scope,['security_epoch'=>$base['security_epoch']])),
] as $disabled) {
	same(null, Review::readBase($disabled), 'Invalid or conflicting approval refused');
}
$entry = ['retention'=>['version'=>3,'security_epoch'=>$base['security_epoch'],'transclusions'=>[$model]]];
same($base,Review::forAuthenticatedEntry($enabled,$entry,'html',0),'Class epoch and exact source shape');
same(null,Review::forAuthenticatedEntry($enabled,$entry,'html',10),'No non-main class');
foreach ([
	['version'=>1,'security_epoch'=>$base['security_epoch'],'transclusions'=>[$model]],
	['version'=>2,'security_epoch'=>$base['security_epoch'],'transclusions'=>[$model]],
	['version'=>3,'security_epoch'=>$pilotEpoch,'transclusions'=>[$model]],
	['version'=>3,'security_epoch'=>$base['security_epoch'],'transclusions'=>[]],
	['version'=>3,'security_epoch'=>$base['security_epoch'],'transclusions'=>[array_replace($model,['title'=>'Other'])]],
] as $seal) {
	same(null,Review::forAuthenticatedEntry($enabled,['retention'=>$seal],'html',0),'No old or unsupported class migration');
}
same(null,Review::forAuthenticatedEntry($enabled,$entry,'reading',0),'No direct Reading class authorization');
$derived = $entry + ['metadata'=>['_graph_html'=>['stamp'=>['reason'=>'page-view']]]];
same($base,Review::forAuthenticatedEntry($enabled,$derived,'reading',0),'Only original page-view-derived Reading');
$derived['metadata']['_graph_html']['profile'] = [];
same(null,Review::forAuthenticatedEntry($enabled,$derived,'reading',0),'No shared profile authorization');
// Standalone contract/environment doubles. Real HTTP/SQL checks are separate.
final class ClassGraphContract {
	public static string $contract;
	public static int $calls = 0;
	public static function configuredContract(string $language): ?string { self::$calls++; return self::$contract; }
}
final class ClassEnvironment {
	public const STANDARD_VECTOR_CONFIG = 'WikidebatesNativeGraphStandardVectorProfile';
	public const TRANSITION_CONFIG = 'WikidebatesNativeGraphStandardProfileTransition';
	public static function standardVectorEnabled($config): bool {
		return $config->get(self::STANDARD_VECTOR_CONFIG) === true;
	}
	public static string $digest;
	public static int $calls = 0;
	public static function environmentDigest($config): ?string { self::$calls++; return self::$digest; }
}
class_alias(ClassGraphContract::class,'MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReadReview');
class_alias(ClassEnvironment::class,'MediaWiki\Extension\Wikidebates\Reading\GraphHtmlProfile');
same([],Review::admissionState($config(false)),'Legacy no-review signature unchanged');
$state = Review::admissionState($enabled);
same($state,Review::admissionState($config($review,array_replace($scope,['scope'=>array_reverse($scope['scope'])]))),'Scope order not semantic');
same($state,Review::admissionState($config(array_replace($review,['publication'=>false]),$scope)),'Publication freeze does not reset frontier');
check($state !== Review::admissionState($config($review,array_replace($scope,['scope'=>[$scope['scope'][0]]]))),'Scope withdrawal changes frontier evidence');
check($state !== Review::admissionState($config(array_replace($review,['security_epoch'=>str_repeat('9',64)]),$scope)),'Class revocation changes frontier evidence');
check($state !== Review::admissionState($config(false,$scope)),'Class disable changes frontier evidence');
rejects(static fn()=>Review::admissionState($config(['unknown'=>true],$scope)),'Malformed review not a resumable frontier');

$profileConfig = static fn(array $overrides = []) => new ClassReviewConfig(array_replace([
	Review::CONFIG => false, Base::CONFIG => false, Base::INDIRECT_CONFIG => false,
	GraphFileRetention::CONFIG => true, GraphHtmlProfile::STANDARD_VECTOR_CONFIG => false,
	GraphHtmlProfile::TRANSITION_CONFIG => false
], $overrides));
$exact = Review::admissionState($profileConfig());
$standard = Review::admissionState($profileConfig([GraphHtmlProfile::STANDARD_VECTOR_CONFIG => true]));
same([], $exact, 'Inactive profiles preserve legacy signature');
check($standard !== $exact, 'Vector-only standard profile changes frontier without replay review');
same(true, $standard['standard_vector'], 'Standard Vector bound explicitly');
$transition = ['security_epoch' => $pilotEpoch, 'sources' => [
	'vector-2022' => [str_repeat('8', 64), str_repeat('7', 64)],
	'minerva' => [str_repeat('6', 64)]
]];
$profileWithTransition = [
	GraphHtmlProfile::STANDARD_VECTOR_CONFIG => true,
	GraphHtmlProfile::TRANSITION_CONFIG => $transition
];
$aliased = Review::admissionState($profileConfig($profileWithTransition));
check($aliased !== $standard, 'Alias approval changes frontier evidence');
$reordered = ['sources' => array_reverse($transition['sources'], true), 'security_epoch' => $pilotEpoch];
$reordered['sources']['vector-2022'] = array_reverse($reordered['sources']['vector-2022']);
same($aliased, Review::admissionState($profileConfig(array_replace($profileWithTransition,
	[GraphHtmlProfile::TRANSITION_CONFIG => $reordered]))), 'Transition source order not semantic');
$withdrawn = $transition;
array_pop($withdrawn['sources']['vector-2022']);
check($aliased !== Review::admissionState($profileConfig(array_replace($profileWithTransition,
	[GraphHtmlProfile::TRANSITION_CONFIG => $withdrawn]))), 'Alias source withdrawal changes frontier evidence');
check($aliased !== Review::admissionState($profileConfig(array_replace($profileWithTransition,
	[GraphHtmlProfile::TRANSITION_CONFIG => array_replace($transition, ['security_epoch' => $epoch])]))),
	'Alias epoch rotation changes frontier evidence');
same($standard, Review::admissionState($profileConfig(array_replace($profileWithTransition,
	[GraphHtmlProfile::TRANSITION_CONFIG => false]))), 'Disabling transition restores unaliased signature');
same($aliased, Review::admissionState($profileConfig($profileWithTransition +
	[Base::DEADLINE_CONFIG => $pilotEpoch])), 'Publication-only deadline does not reset frontier');
check($aliased !== Review::admissionState($profileConfig(array_replace($profileWithTransition,
	[GraphHtmlProfile::STANDARD_VECTOR_CONFIG => false]))), 'Disabling Vector changes frontier even with alias review');

// An independently bounded predecessor scope must be part of the same
// reconstruction identity, regardless of descriptor/list ordering.
$bounded = $transition + ['scope' => [str_repeat('a', 64), str_repeat('b', 64)]];
$boundedState = Review::admissionState($profileConfig(array_replace($profileWithTransition,
	[GraphHtmlProfile::TRANSITION_CONFIG => $bounded])));
check($boundedState !== $aliased, 'Adding predecessor scope changes frontier evidence');
$boundedReordered = $reordered + ['scope' => array_reverse($bounded['scope'])];
same($boundedState, Review::admissionState($profileConfig(array_replace($profileWithTransition,
	[GraphHtmlProfile::TRANSITION_CONFIG => $boundedReordered]))), 'Predecessor scope order not semantic');
$boundedWithdrawn = $bounded;
array_pop($boundedWithdrawn['scope']);
check($boundedState !== Review::admissionState($profileConfig(array_replace($profileWithTransition,
	[GraphHtmlProfile::TRANSITION_CONFIG => $boundedWithdrawn]))), 'Predecessor scope withdrawal changes frontier evidence');

final class ObservedLanguageLinks {
	public function __construct(private array $links) {}
	public function getLanguageLinks(): array { return $this->links; }
}
check(Publication::hasNoLanguageLinks(new ObservedLanguageLinks([])),'Actually empty output links');
check(!Publication::hasNoLanguageLinks(new ObservedLanguageLinks(['en:Foreign source'])),'Actual supplemental links veto publication');
check(!Publication::hasNoLanguageLinks(new stdClass()),'Missing output method not proof of no links');

// Real original V3 MAC with a separate class epoch. No wire-format change.
$i = ['format'=>'WikidebatesReviewedGraphHTML-1','pageid'=>12,'revision'=>34,'touched'=>'20261213080000',
	'epoch'=>'old','coreEpoch'=>'old','contract'=>$p['graph_contract'],'skin'=>'vector-2022'];
$original = ['identity'=>$i,'created'=>10,'expires'=>20,'generation'=>str_repeat('0',32),
	'body'=>'Original public bytes','variant'=>'exact','headers'=>['Content-Type'=>['text/html']]];
$key = str_repeat('test-fixture-only-',3);
$original['retention'] = Seal::create($original,'html','frwikidebates','Test','exact',$key,$base['security_epoch'],[$model]);
check(Seal::verifies($original,'html','frwikidebates','Test','exact',$key),'Authenticate original class bytes');
same($base,Review::forAuthenticatedEntry($enabled,$original,'html',0),'Read original class epoch');
check(!Base::acceptsSubjectSeal($scope,$original,'html','Test',$i),'Pilot alone never reads class seal');
$changed = $original;
$changed['retention']['security_epoch'] = $pilotEpoch;
check(!Seal::verifies($changed,'html','frwikidebates','Test','exact',$key),'Class cannot be relabeled as pilot');

ClassGraphContract::$contract = $p['graph_contract'];
ClassEnvironment::$digest = $p['environment_sha256'];
same($base,Review::forAuthenticatedEntry($enabled,$original,'html',0),'Read does not need new renderer review');
same(0,ClassGraphContract::$calls,'No contract query in class approval');
same(0,ClassEnvironment::$calls,'No environment inventory in class approval');
check(Review::publication($enabled,$i,'html') !== null,'Exact new publication descriptor');
same(null,Review::publication($enabled,array_replace($i,['contract'=>str_repeat('9',64)]),'html'),'Wrong publication contract');
same(null,Review::publication($config(array_replace($review,['publication'=>false]),$scope),$i,'html'),'Freeze prevents new publication');
ClassEnvironment::$digest = str_repeat('8',64);
same(null,Review::publication($enabled,$i,'html'),'Environment drift prevents publication');
same($base,Review::forAuthenticatedEntry($enabled,$original,'html',0),'Environment drift alone does not revoke original');
echo "LITERAL_FILE_CLASS_REVIEW=PASS\n";
