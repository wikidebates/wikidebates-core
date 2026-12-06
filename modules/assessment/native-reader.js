'use strict';
const {pageName}=require('ext.wikidebates.assessment.model').titles;

// Only the existing same-wiki, server-rendered reading fragment is inserted.
// Never send a response, coefficient, assessment ID, password or archive.
function createReader(mw,doc,m){
    const active=new WeakMap(),origin=doc.defaultView.location.origin;
    const el=(tag,text)=>{const n=doc.createElement(tag);if(text!==undefined)n.textContent=text;return n;};
    function linkFor(value,label){
        const page=pageName(value),url=new URL(mw.util.getUrl(page),origin);
        if(url.origin!==origin||!['https:','http:'].includes(url.protocol))throw new Error('Invalid article URL');
        const a=el('a',label||m.open);a.href=url.href;a.target='_blank';a.rel='noopener noreferrer';
        return a;
    }
    function display(target,value,parents,onReady,retry=false){
        const ticket={};active.set(target,ticket);
        let page;
        try{page=pageName(value);}catch(_){target.textContent=m.error;return;}
        const status=el('p',m.loading);status.setAttribute('role','status');
        target.replaceChildren(status,linkFor(page));target.setAttribute('aria-busy','true');
        function valid(){return target.isConnected&&active.get(target)===ticket&&!!target.closest('[data-wk-reading-activity]');}
        Promise.resolve().then(()=>{
            const WK=doc.defaultView.Wikidebates;
            return WK.wkReadingLoadActivityFragment(page,retry);
        }).then(result=>{
            if(!valid())return;
            pageName(result.title);
            const inert=doc.createElement('template');inert.innerHTML=result.html;
            if(!inert.content.querySelector('[id="Summary"]'))throw new Error('Invalid native fragment');
            if(!doc.defaultView.Wikidebates.wkReadingRenderActivityFragment(target,result.html))throw new Error('Inactive reader');
            target.removeAttribute('aria-busy');
            if(onReady)onReady({pageid:result.pageid,revid:result.revid});
        }).catch(error=>{
            if(!valid())return;
            target.removeAttribute('aria-busy');status.setAttribute('role','alert');
            status.textContent=error.message==='cache-miss'?m.cachemiss:error.message==='cache-api-unavailable'?m.cacheunavailable:m.error;
            const again=el('button',m.retry);again.type='button';again.classList.add('cdx-button','cdx-button--size-large');
            again.addEventListener('click',()=>display(target,page,parents,onReady,true));
            target.replaceChildren(status,again,linkFor(page));
        });
    }
    return {display,linkFor};
}
module.exports={createReader};
