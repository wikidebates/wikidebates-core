'use strict';
const definition=require('./debate-shell.js');
const {followingMobileBody}=definition;
const runtimeModule='ext.wikidebates.assessment.runtime';
const mounted=new WeakSet();

function attach(root,env,m,mw){
    const found=definition.locate(root);
    if(!found||mounted.has(found.heading))return null;
    const {heading,content}=found,d=heading.ownerDocument;
    const el=(tag,text)=>{const n=d.createElement(tag);if(text!==undefined)n.textContent=text;return n;};
    // Reuse the one existing historical box, including its original messages.
    // The fallback recognises the precise old launcher in still-cached HTML.
    const insertion=heading.parentElement.classList.contains('mw-heading')?heading.parentElement:heading;
    const mobileBody=followingMobileBody(insertion);
    const candidates=mobileBody?Array.from(mobileBody.children):[insertion.nextElementSibling];
    const boxes=candidates.filter(n=>n&&n.matches('.boite-info.navigation-not-searchable.noprint')&&content.contains(n));
    if(boxes.length!==1)return null;
    const block=boxes[0];
    const starts=Array.from(block.querySelectorAll('.wk-assessment-start-placeholder,.wk-btn.wk-auto-id'));
    if(starts.length!==1)return null;
    const old=starts[0],label=old.querySelector('.wk-btn__label')?.textContent.trim()||m.start;
    // The short static tooltip is part of the server HTML (or an older
    // cached launcher). No tooltip module, listener or extra request.
    const startTooltip=old.getAttribute('title')?.trim()||m.start||label;
    const toggle=el('button'),status=el('p'),host=el('div');
    const arrow=el('span','➜'),caption=el('span',label);
    arrow.className='wk-btn__icon';arrow.setAttribute('aria-hidden','true');
    caption.className='wk-btn__label';
    toggle.append(arrow,caption);
    toggle.type='button';toggle.classList.add('cdx-button','wk-assessment-start');toggle.setAttribute('aria-expanded','false');toggle.setAttribute('aria-label',label);
    toggle.title=startTooltip;
    status.setAttribute('role','status');host.className='wk-assessment-host';
    old.replaceWith(toggle,status);
    block.classList.add('wk-debate-assessment-launch');mounted.add(heading);
    // Keep headings/collapse controls intact on cached pages.
    const walker=d.createTreeWalker(heading,4);
    for(let n=walker.nextNode();n;n=walker.nextNode()){
        if(n.nodeValue.trim()==='Testez-vous')n.nodeValue=n.nodeValue.replace('Testez-vous','Situez-vous');
    }
    let data,runtime,loadedModule=null,controller=null,pending=false,opened=false;
    toggle.addEventListener('click',async()=>{
        if(pending||opened)return;
        const WK=d.defaultView.Wikidebates;
        const module=WK.wkReadingUiModule(mw.config.get('skin'));
        if(!module){status.textContent=m.error;return;}
        pending=true;toggle.setAttribute('aria-busy','true');status.textContent='';
        try{
            // Explicit click only: do not schedule the assessment runtime
            // during page startup, idle time, hover, or speculative navigation.
            const origin=d.defaultView.location.href;
            if(!runtime||loadedModule!==module){
                await WK.wkLoadModules([module,runtimeModule]);
                loadedModule=module;
            }
            if(!toggle.isConnected||d.defaultView.location.href!==origin)return;
            if(!runtime){
                const candidate=mw.loader.require(runtimeModule).create(mw,d);
                try{data=candidate.build(content,env);}catch(_){
                    toggle.disabled=true;status.textContent=m.unavailable;return;
                }
                runtime=candidate;
            }
            if(!WK||typeof WK.wkOpenReadingActivity!=='function')throw new Error('Reading activity unavailable');
            toggle.focus();
            const ok=WK.wkOpenReadingActivity({
                title:m.title,
                siblings:true,
                debateTitle:module.endsWith('.minerva')?data.title:undefined,
                mount(target){
                    target.append(host);
                    if(controller)controller.resume();
                    else controller=runtime.mount(host,data,runtime.player,runtime.reader,null,null,{
                        hosted:true,setHeading:(label,side,focus)=>WK.wkReadingSetActivityHeading(label,side,focus),
                        setSiblings:(...args)=>WK.wkReadingSetActivitySiblings(...args),
                        adviceIconUrl:module.endsWith('.vector')?runtime.adviceIconUrl:undefined
                    });
                },
                onClose(scrollTop){
                    opened=false;
                    if(controller)controller.suspend(scrollTop);
                    toggle.setAttribute('aria-expanded','false');
                    caption.textContent=controller?(controller.isSummary()?runtime.player.results:m.resume):label;
                    toggle.setAttribute('aria-label',caption.textContent);
                    toggle.title=controller?caption.textContent:startTooltip;
                }
            });
            if(!ok)throw new Error('Unable to open activity');
            opened=true;toggle.setAttribute('aria-expanded','true');
        }catch(_){status.textContent=m.error;}
        finally{pending=false;toggle.removeAttribute('aria-busy');}
    });
    return block;
}
module.exports={attach};
