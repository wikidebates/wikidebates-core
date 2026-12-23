<?php

use MediaWiki\Extension\Wikidebates\Reading\AnonymousCacheSafety;
use MediaWiki\Extension\Wikidebates\Reading\LiteralArgumentFileClass;
use MediaWiki\Title\Title;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal as Journal;

// The parent entrypoint and HTTP router require disposable MariaDB/loopback.
// Only this synthetic fixture's model and pages are edited.
$modelText = $wrap('{{#argument:render|justifications={{{justifications|}}}|objections={{{objections|}}}|summary={{{résumé|}}}}}');
fsSave('Template:Argument',$modelText);
$pages = [];
foreach (['class','pilot','syntax','language','late','direct','frozen'] as $name) {
	$pages[$name] = 'WD literal class ' . ($name === 'class' ? 'accepted' : $name);
	$source = $argument('|résumé=WD graph readable summary' .
		($name === 'syntax' ? ' [[WD literal class accepted]]' : ''));
	if ($name !== 'syntax') {
		same('literal-candidate',LiteralArgumentFileClass::sourceStatus('fr',$source),'Actual saved literal subject');
	}
	fsSave($pages[$name],$source);
}
fsFlush();
$commit();
if (Journal::pending($db) !== []) { $repair(); }
$commit();
Title::clearCaches();
$modelPage = AnonymousCacheSafety::forTitle(Title::makeTitle(NS_TEMPLATE,'Argument'));
check(is_array($modelPage),'Actual public literal class model');
$model = ['pageid'=>$modelPage['pageId'],'revision'=>$modelPage['revisionId'],'namespace'=>NS_TEMPLATE,'title'=>'Argument'];
check(LiteralArgumentFileClass::modelMatches($modelText,hash('sha256',$modelText)),'Independent fixture model bytes');
$httpLab->literalClassPublication($pages,$model,hash('sha256',$modelText));
$commit();
