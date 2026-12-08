'use strict';
const launch=require('./launch.js');
const definition=require('./debate-definition.js');
const native=require('./native-reader.js');
const keys=['local','static','pro','con','justifications','objections','foundation','importance','unfounded','debatable','founded','unknown',
    'none','little','some','important','very','choose','previous','next','results','back','reset','confirm','progress','argument',
    'weights','points','noWeight','tie','rounding','details','notApplicable','oneSide','revised','personal','personalhelp','password','savefile','file','restorefile','saved','restored','saveerror','replaceanswers','unavailable','working'];
const player=Object.fromEntries(keys.map(k=>[k,mw.message('wk-assessment-'+k.toLowerCase()).text()]));
for(const k of ['evaluate','step1','step2','adviceIntro','advice1','advice2','advice3','advice4','summary','formula','undo','advice']){
    player[k]=mw.message('wk-assessment-hosted-'+k.toLowerCase()).text();
}
player.banner=(side,pos,total)=>mw.message('wk-assessment-hosted-banner',side,pos,total).text();
player.hostedDetails=mw.message('wk-assessment-hosted-details').text();
player.sideHeading=side=>mw.message('wk-assessment-hosted-side',side).text();
player.pointCount=weight=>mw.message('wk-assessment-hosted-pointcount',weight).text();
player.history=(key,...params)=>mw.message('wk-assessment-hosted-history-'+key,...params).text();
const m=Object.fromEntries(['start','resume','notice','unavailable','prompt'].map(k=>[k,mw.message('wk-assessment-debate-'+k).text()]));
// File resolution, including shared repositories, belongs to MediaWiki.
m.adviceIconUrl=mw.util.getUrl('Special:FilePath/Conseil.svg');
m.title=mw.message('wk-assessment-hosted-title').text();m.error=mw.message('wk-assessment-hosted-error').text();
const reading=Object.fromEntries(['loading','retry'].map(k=>[k,mw.message('wk-assessment-reading-'+k).text()]));
for(const k of ['error','cachemiss','cacheunavailable'])reading[k]=mw.message('wk-assessment-hosted-reading-'+k).text();
const reader=native.createReader(mw,document,reading);
mw.hook('wikipage.content').add(content=>{
    const root=content&&content[0];
    if(root&&definition.eligible(mw.config,'wgWikidebatesDebateAssessment')){
        launch.attach(root,definition.browserEnv(mw,document),m,player,reader,mw);
    }
});
