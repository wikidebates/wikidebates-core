'use strict';
const assessment=require('ext.wikidebates.assessment.player');
const definition=require('./debate-definition.js');
const native=require('./native-reader.js');
function create(mw,doc){
    const keys=["pro","con","justifications","objections","unfounded","debatable","founded","unknown","none","little","some","important","very","previous","results","reset","confirm","progress","weights","noWeight","tie","rounding","oneSide"];
    const player=Object.fromEntries(keys.map(k=>[k,mw.message('wk-assessment-'+k.toLowerCase()).text()]));
    for(const k of ["evaluate","step1","step2","adviceIntro","advice1","advice2","advice3","advice4","summary","formula","completed"]){
        player[k]=mw.message('wk-assessment-hosted-'+k.toLowerCase()).text();
    }
    player.banner=(side,pos,total)=>mw.message('wk-assessment-hosted-banner',side,pos,total).text();
    player.hostedDetails=mw.message('wk-assessment-hosted-details').text();
    player.sideHeading=side=>mw.message('wk-assessment-hosted-side',side).text();
    player.pointCount=weight=>mw.message('wk-assessment-hosted-pointcount',weight).text();
    player.history=(key,...params)=>mw.message('wk-assessment-hosted-history-'+key,...params).text();
    const reading=Object.fromEntries(['loading','retry'].map(k=>[k,mw.message('wk-assessment-reading-'+k).text()]));
    for(const k of ['error','cachemiss','cacheunavailable'])reading[k]=mw.message('wk-assessment-hosted-reading-'+k).text();
    return {player,reader:native.createReader(mw,doc,reading),build:definition.build,mount:assessment.mount,
        adviceIconUrl:mw.util.getUrl('Special:FilePath/Conseil.svg')};
}
module.exports={create};
