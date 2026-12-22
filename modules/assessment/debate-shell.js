'use strict';
function eligible(config,flag='wgWikidebatesDebateAssessment'){
    const rev=config.get('wgRevisionId'),latest=config.get('wgCurRevisionId'),id=config.get('wgArticleId');
    return config.get(flag)===true &&
        config.get('wgNamespaceNumber')===0 && config.get('wgAction')==='view' &&
        Number.isSafeInteger(id)&&id>0&&Number.isSafeInteger(rev)&&rev>0&&rev===latest&&
        !config.get('wgIsRedirect');
}
function browserEnv(mw,doc){
    return {origin:doc.defaultView.location.origin,base:doc.defaultView.location.href,
        indexPath:mw.util.wikiScript('index'),articlePath:mw.config.get('wgArticlePath'),
        pageId:mw.config.get('wgArticleId'),title:mw.config.get('wgTitle')};
}
// The native renderer marks non-draft debates with the historical self-assessment
// section. Never infer a debate merely from pro/con lists (arguments have them too).
function locate(root){
    const headings=Array.from(root.querySelectorAll('h2.wk-icon-selfeval'));
    if(headings.length!==1)return null;
    const heading=headings[0],content=heading.closest('.mw-parser-output');
    if(!content||!root.contains(content)||heading.closest('.wde-host,.argument-content-wrapper'))return null;
    const maps=Array.from(content.querySelectorAll('#Argument_map.wk-arg-map--top'))
        .filter(x=>x.closest('.mw-parser-output')===content&&!x.closest('.wde-host,.argument-content-wrapper'));
    if(maps.length!==1)return null;
    return {heading,content};
}

// Recognize the native Minerva section wrapper without loading the model.
function followingMobileBody(heading){
    const next=heading&&heading.nextElementSibling;
    if(!next||!next.matches('section,div'))return null;
    return /^mf-section-\d+$/.test(next.id)||
        Array.from(next.classList).some(c=>/^mf-section-\d+$/.test(c))||
        next.classList.contains('mf-collapsible-content')?next:null;
}
module.exports={eligible,browserEnv,locate,followingMobileBody};
