'use strict';
const {pageName}=require('ext.wikidebates.assessment.model').titles;

// Only the existing same-wiki, server-rendered reading fragment is inserted.
// Never send a response, coefficient, assessment ID, password or archive.
function createReader(mw,doc,m){
    const active=new WeakMap();
    const el=(tag,text)=>{const n=doc.createElement(tag);if(text!==undefined)n.textContent=text;return n;};
    function display(target,value,parents,onReady,retry=false){
        const ticket={};active.set(target,ticket);
        let page;
        try{page=pageName(value);}catch(_){target.textContent=m.error;return;}
        target.replaceChildren();
        function valid(){return target.isConnected&&active.get(target)===ticket&&!!target.closest('[data-wk-reading-activity]');}
        const finish=doc.defaultView.Wikidebates.readingActions.beginLoading(target,m.loading,valid);
        Promise.resolve().then(()=>{
            const WK=doc.defaultView.Wikidebates;
            return WK.wkReadingLoadActivityFragment(page,retry);
        }).then(result=>{
            if(!valid()){finish();return;}
            pageName(result.title);
            const inert=doc.createElement('template');inert.innerHTML=result.html;
            if(!inert.content.querySelector('[id="Summary"]'))throw new Error('Invalid native fragment');
            if(!doc.defaultView.Wikidebates.wkReadingRenderActivityFragment(target,result.html))throw new Error('Inactive reader');
            finish();
            if(onReady)onReady({pageid:result.pageid,revid:result.revid});
        }).catch(error=>{
            finish();
            if(!valid())return;
            const status=el('p',error.message==='cache-miss'?m.cachemiss:error.message==='cache-api-unavailable'?m.cacheunavailable:m.error);
            status.setAttribute('role','alert');
            const again=el('button',m.retry);again.type='button';again.classList.add('cdx-button','cdx-button--size-large');
            again.addEventListener('click',()=>display(target,page,parents,onReady,true));
            target.replaceChildren(status,again);
        });
    }
    function prefetch(value){
        // Reuse the reader's bounded response cache and low-priority queue.
        // Speculative failure stays silent; foreground reads still own retry.
        try{
            const page=pageName(value);
            Promise.resolve(doc.defaultView.Wikidebates.wkReadingLoadActivityFragment(page,false,true)).catch(()=>{});
        }catch(_){}
    }
    return {display,prefetch};
}
module.exports={createReader};
