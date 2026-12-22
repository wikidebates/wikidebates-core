'use strict';
const {pageName}=require('ext.wikidebates.assessment.model').titles;

// Only the existing same-wiki, server-rendered reading fragment is inserted.
// Never send a response, coefficient, assessment ID, password or archive.
function createReader(mw,doc,m){
    const active=new WeakMap();
    function display(target,value,parents,onReady,retry=false){
        const ticket={};active.set(target,ticket);
        let page;
        try{page=pageName(value);}catch(_){target.replaceChildren();doc.defaultView.Wikidebates.readingActions.renderLoadError(target,m.error);return;}
        target.replaceChildren();
        function valid(){return target.isConnected&&active.get(target)===ticket&&!!target.closest('[data-wk-reading-activity]');}
        const finish=doc.defaultView.Wikidebates.readingActions.beginLoading(target,m.loading,valid);
        Promise.resolve().then(()=>{
            // The user may already have left this view before the request
            // starts. Do not launch obsolete work; requests already in
            // flight still finish and can populate the shared response LRU.
            if(!valid())return null;
            return doc.defaultView.Wikidebates.wkReadingLoadActivityFragment(page,retry);
        }).then(result=>{
            if(result===null||!valid()){finish();return;}
            pageName(result.title);
            if(!doc.defaultView.Wikidebates.wkReadingRenderActivityFragment(target,result,true))throw new Error('Invalid native fragment or inactive reader');
            finish();
            if(onReady)onReady();
        }).catch(error=>{
            finish();
            if(!valid())return;
            target.replaceChildren();
            doc.defaultView.Wikidebates.readingActions.renderLoadError(target,
                error.message==='cache-miss'?m.cachemiss:error.message==='cache-api-unavailable'?m.cacheunavailable:m.error,
                m.retry,()=>display(target,page,parents,onReady,true));
        });
    }
    function prefetch(value){
        // First reuse a displayed fragment; otherwise use the reader's bounded
        // response cache and low-priority queue.
        // Speculative failure stays silent; foreground reads still own retry.
        try{
            const page=pageName(value);
            Promise.resolve(doc.defaultView.Wikidebates.wkReadingLoadActivityFragment(page,false,true)).catch(()=>{});
        }catch(_){}
    }
    return {display,prefetch};
}
module.exports={createReader};
