<?php
$root = $argv[1];
$language = $argv[2];
$manifest = json_decode(file_get_contents($root . '/tests/argumentGraphMatchedPublicRevisions.json'), true, 512, JSON_THROW_ON_ERROR)[$language];
$public = json_decode(file_get_contents(getenv('WD_MATCHED_PUBLIC_CORPUS')), true, 512, JSON_THROW_ON_ERROR);
$rows = [];
foreach ($manifest['articles'] as $entry) {
 $row = $public[$entry['rev']];
 if ($row['title'] !== $entry['title'] || hash('sha256',$row['source']) !== $entry['sha']) throw new RuntimeException('Corpus mismatch');
 $rows[$entry['title']] = $row['source'];
}
putenv('WD_TEST_LANGUAGE=' . $language);
require $root . '/tests/mediawikiEnvironment.php';
require $root . '/tests/fullstackSupport.php';
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphCandidate;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphLiteralEvidence;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\RelationRows;
use MediaWiki\Extension\Wikidebates\AutoParentLink;
use MediaWiki\Extension\Wikidebates\Bibliography\ReferenceIndex;
use MediaWiki\Extension\Wikidebates\Bibliography\IndexSource;
use MediaWiki\Extension\Wikidebates\Search\MetadataIndex;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
$services=MediaWikiServices::getInstance();
$db=ReferenceIndex::database();
$fsUser=User::newSystemUser('WD corpus test', ['steal'=>false]);
foreach (['bibliography','page-metadata'] as $schema) {
 $db->sourceFile($root . '/sql/' . $db->getType() . '/' . $schema . '.sql');
}
foreach ($rows as $title=>$text) fsSave($title, $text);
fsFlush();
$ids=[];$projections=[];
foreach ($rows as $title=>$text) {
 $ids[$title]=Title::newFromText($title)->getArticleID();
 $projection=GraphLiteralEvidence::project($text,$language);
 if ($projection && count($projection['left'])+count($projection['right'])>0) $projections[$title]=$projection;
}
$config=AutoParentLink::supportedConfig($language);
$candidate=method_exists(GraphCandidate::class,'relationRows');
$method=new ReflectionMethod(GraphCandidate::class,$candidate?'relationRows':'lookupTarget');
$graph=static function($projection)use($candidate,$method,$language,$config){
 return $candidate?$method->invoke(null,$projection,$language,$config):
 RelationRows::build($projection,$language,[GraphCandidate::class,'normalize'],static fn($key)=>$method->invoke(null,$key,$config));
};
$index=static function($id)use($candidate,$language,$services){
 $GLOBALS['wdBenchmarkIndex']=true;
 $GLOBALS['wdBenchmarkLockStart']=null;
 $shared=$candidate?new IndexSource():null;
 $a= $candidate?ReferenceIndex::refresh($id,$language,$shared):ReferenceIndex::refresh($id,$language);
 $b= $candidate?MetadataIndex::refresh($id,$language,$shared):MetadataIndex::refresh($id,$language);
 $services->getDBLoadBalancerFactory()->commitPrimaryChanges('bench');
 if ($GLOBALS['wdBenchmarkLockStart'] === null) throw new RuntimeException('Page lock observation missing');
 $GLOBALS['wdBenchmarkLockTimes'][]=(hrtime(true)-$GLOBALS['wdBenchmarkLockStart'])/1e6;
 $GLOBALS['wdBenchmarkIndex']=false;
 return [$a,$b];
};
$test=static function($fn,$data){
 $out=[];$first=null;$samples=[];
 for($round=0;$round<11;$round++){
  $GLOBALS['wdBenchmarkLockTimes']=[];$q0=$GLOBALS['wdBenchmarkQueries'];$t0=hrtime(true);
  foreach($data as $title=>$input)$out[$title]=$fn($input);
  $dt=(hrtime(true)-$t0)/1e6;$queries=$GLOBALS['wdBenchmarkQueries']-$q0;
  if($round===0)$first=['ms'=>$dt,'sql'=>$queries,'lock_ms'=>$GLOBALS['wdBenchmarkLockTimes']];else $samples[]=['ms'=>$dt,'sql'=>$queries,'lock_ms'=>$GLOBALS['wdBenchmarkLockTimes']];
 }
 return ['first'=>$first,'warm'=>$samples,'sha256'=>hash('sha256',serialize($out)),'count'=>count($data)];
};
$largest=$projections;
uasort($largest,static fn($a,$b)=>(count($b['left'])+count($b['right']))<=>(count($a['left'])+count($a['right'])));
$largest=array_slice($largest,0,1,true);
$result=['language'=>$language,'candidate'=>$candidate,'backend'=>$db->getType(),'graph'=>$test($graph,$projections),'large'=>$test($graph,$largest),'large_titles'=>array_map(static fn($v)=>count($v['left'])+count($v['right']),$largest),'index'=>$test($index,$ids)]; 
$result['index_rows'] = [];
foreach ([ReferenceIndex::TABLE=>['wbr_page','wbr_hash'], MetadataIndex::TABLE=>['wpm_page','wpm_field','wpm_hash']] as $table=>$order) {
 $stored=[];
 foreach ($db->newSelectQueryBuilder()->select('*')->from($table)->orderBy($order)->caller(__METHOD__)->fetchResultSet() as $row) $stored[]=(array)$row;
 $result['index_rows'][$table]=['count'=>count($stored),'sha256'=>hash('sha256',serialize($stored))];
}
echo json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)."\n";
