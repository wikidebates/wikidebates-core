'use strict';
const fragments=require('ext.wikidebates.assessment.model').titles;
const assessment=require('ext.wikidebates.assessment.model');
function eligible(config,flag='wgWikidebatesExercisesDebateAssessment'){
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
function build(content,env){
    const title=fragments.pageName(env.title);
    if(!Number.isSafeInteger(env.pageId)||env.pageId<1)throw new Error('Invalid debate identity');
    const args=[],seen=new Set();
    const lists=Array.from(content.querySelectorAll('ul.argument-list'))
        .filter(x=>x.closest('.mw-parser-output')===content&&
            !x.closest('.wde-host,.argument-content-wrapper,.wk-arg-map')&&
            !x.parentElement.closest('ul.argument-list'));
    // A second top-level list on one side is ambiguous: do not silently omit it.
    for(const side of ['pro','con']){
        const group=lists.filter(l=>l.classList.contains('is-'+side));
        if(group.length>1)throw new Error('Ambiguous argument lists');
        if(!group.length)continue;
        const list=group[0],prefix=side==='pro'?'Pro_argument_':'Con_argument_';
        if(list.classList.contains(side==='pro'?'is-con':'is-pro'))throw new Error('Ambiguous side');
        const children=Array.from(list.children);
        children.forEach((li,i)=>{
            if(!li.matches('li.argument.level-1')||li.id!==prefix+(i+1))throw new Error('Unexpected native list item');
            const heads=Array.from(li.children).filter(x=>x.matches('div.argument-title'));
            if(heads.length!==1)throw new Error('Unexpected argument title');
            // Core emits the page link first, followed by possible editorial banners.
            const link=heads[0].querySelector('a[href]');
            const page=link&&!link.classList.contains('new')&&fragments.articleTitle(link.getAttribute('href'),env,env.base);
            if(!page||seen.has(page)||page===title)throw new Error('Ambiguous or unavailable argument');
            const label=link.textContent.trim();
            if(!label)throw new Error('Empty argument label');
            seen.add(page);args.push({id:side+'-'+(i+1),side,label,page});
        });
    }
    if(lists.some(l=>!l.classList.contains('is-pro')&&!l.classList.contains('is-con')))throw new Error('Unknown side');
    // The stable definition uses content labels, not the user's UI language.
    // The translated prompt is provided separately to the renderer.
    return assessment.prepareDefinition({schemaVersion:1,id:'debate-'+env.pageId,type:'assessment',title,prompt:title,arguments:args});
}
module.exports={eligible,browserEnv,locate,build};
