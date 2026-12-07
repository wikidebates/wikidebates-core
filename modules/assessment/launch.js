'use strict';
const definition=require('./debate-definition.js');
const assessment=require('ext.wikidebates.assessment.player');
const {followingMobileBody}=require('ext.wikidebates.assessment.model').titles;
const mounted=new WeakSet();

function skinModule(skin){
    if(['minerva','minervaneue','minervaNeue'].includes(skin))return 'ext.wikidebates.reading.ui.minerva';
    if(['vector','vector-2022'].includes(skin))return 'ext.wikidebates.reading.ui.vector';
    return null;
}
function attach(root,env,m,player,reader,mw){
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
    const toggle=el('button'),status=el('p'),host=el('div'),estimate=el('p');
    estimate.className='wk-assessment-duration';estimate.hidden=true;
    const arrow=el('span','➜'),caption=el('span',label);
    arrow.className='wk-btn__icon';arrow.setAttribute('aria-hidden','true');
    caption.className='wk-btn__label';
    toggle.append(arrow,caption);
    toggle.type='button';toggle.classList.add('cdx-button','wk-assessment-start');toggle.setAttribute('aria-expanded','false');toggle.setAttribute('aria-label',label);
    status.setAttribute('role','status');host.className='wk-assessment-host';
    old.replaceWith(estimate,toggle,status);
    block.classList.add('wk-debate-assessment-launch');mounted.add(heading);
    // Keep headings/collapse controls intact on cached pages.
    const walker=d.createTreeWalker(heading,4);
    for(let n=walker.nextNode();n;n=walker.nextNode()){
        if(n.nodeValue.trim()==='Testez-vous')n.nodeValue=n.nodeValue.replace('Testez-vous','Situez-vous');
    }
    let data;
    try{data=definition.build(content,env);}catch(_){
        toggle.disabled=true;status.textContent=m.unavailable;return block;
    }
    // An indicative range, not a measured reading time. No content request
    // or personal reading-speed measurement is needed for this estimate.
    if(typeof m.duration==='function'){
        estimate.textContent=m.duration(data.arguments.length,3*data.arguments.length);
        estimate.hidden=false;
    }
    let controller=null,pending=false,opened=false;
    toggle.addEventListener('click',async()=>{
        if(pending||opened)return;
        const module=skinModule(mw.config.get('skin'));
        if(!module){status.textContent=m.error;return;}
        pending=true;toggle.setAttribute('aria-busy','true');status.textContent='';
        try{
            await mw.loader.using(module);
            if(!toggle.isConnected)return;
            const WK=d.defaultView.Wikidebates;
            if(!WK||typeof WK.wkOpenReadingActivity!=='function')throw new Error('Reading activity unavailable');
            toggle.focus();
            const ok=WK.wkOpenReadingActivity({
                title:m.title,
                mount(target){
                    target.append(host);
                    if(controller)controller.resume();
                    else controller=assessment.mount(host,data,player,reader,null,m.prompt,{
                        hosted:true,setHeading:(label,side,focus)=>WK.wkReadingSetActivityHeading(label,side,focus),
                        adviceIconUrl:module.endsWith('.vector')?m.adviceIconUrl:undefined
                    });
                },
                onClose(){
                    opened=false;
                    if(controller)controller.suspend();
                    toggle.setAttribute('aria-expanded','false');
                    caption.textContent=controller?m.resume:label;
                    if(controller)estimate.hidden=true;
                    toggle.setAttribute('aria-label',caption.textContent);
                }
            });
            if(!ok)throw new Error('Unable to open activity');
            opened=true;toggle.setAttribute('aria-expanded','true');
        }catch(_){status.textContent=m.error;}
        finally{pending=false;toggle.removeAttribute('aria-busy');}
    });
    return block;
}
module.exports={attach,skinModule};
