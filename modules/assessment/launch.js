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
function attach(root,env,m,player,reader,personal,mw){
    const found=definition.locate(root);
    if(!found||mounted.has(found.heading))return null;
    const {heading,content}=found,d=heading.ownerDocument;
    const el=(tag,text)=>{const n=d.createElement(tag);if(text!==undefined)n.textContent=text;return n;};
    const block=el('section');block.className='wde-debate-launch';
    const insertion=heading.parentElement.classList.contains('mw-heading')?heading.parentElement:heading;
    const mobileBody=followingMobileBody(insertion);
    function insert(){if(mobileBody)mobileBody.prepend(block);else insertion.after(block);mounted.add(heading);}
    let data;
    try{data=definition.build(content,env);}catch(_){block.append(el('p',m.unavailable));insert();return block;}
    const toggle=el('button',m.start),status=el('p'),host=el('div');
    toggle.type='button';toggle.classList.add('cdx-button','cdx-button--size-large','cdx-button--action-progressive','cdx-button--weight-primary');toggle.setAttribute('aria-expanded','false');
    status.setAttribute('role','status');host.className='wk-assessment-host';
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
                    else controller=assessment.mount(host,data,player,reader,personal,m.prompt,{hosted:true,adviceIconUrl:module.endsWith('.vector')?m.adviceIconUrl:undefined});
                },
                onClose(){
                    opened=false;
                    if(controller)controller.suspend();
                    toggle.setAttribute('aria-expanded','false');
                    toggle.textContent=controller?m.resume:m.start;
                }
            });
            if(!ok)throw new Error('Unable to open activity');
            opened=true;toggle.setAttribute('aria-expanded','true');
        }catch(_){status.textContent=m.error;}
        finally{pending=false;toggle.removeAttribute('aria-busy');}
    });
    block.append(el('p',m.notice),toggle,status);insert();return block;
}
module.exports={attach,skinModule};
