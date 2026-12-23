'use strict';
// Only explicit local file encryption/decryption; no storage API, requests or logging.
const FORMAT='wikidebates-private-backup-v1';
const MAX_FILE=131072;
const enc=new TextEncoder();
const dec=new TextDecoder('utf-8',{fatal:true});
const exact=(o,keys)=>o&&typeof o==='object'&&!Array.isArray(o)&&Object.keys(o).length===keys.length&&keys.every(k=>Object.prototype.hasOwnProperty.call(o,k));
const hex=bytes=>Array.from(new Uint8Array(bytes),n=>n.toString(16).padStart(2,'0')).join('');
function unhex(value,size){
    if(typeof value!=='string'||value.length%2||value.length>MAX_FILE||!/^[0-9a-f]+$/.test(value)||(size&&value.length!==size*2))throw new Error('Invalid archive');
    return Uint8Array.from(value.match(/../g),x=>parseInt(x,16));
}
function canonical(x){
    if(Array.isArray(x))return x.map(canonical);
    if(x&&typeof x==='object')return Object.fromEntries(Object.keys(x).sort().map(k=>[k,canonical(x[k])]));
    return x;
}
async function fingerprint(c,definition){
    return hex(await c.subtle.digest('SHA-256',enc.encode(JSON.stringify(canonical(definition)))));
}
async function key(c,password,salt){
    if(typeof password!=='string'||Array.from(password).length<12||enc.encode(password).length>4096)throw new Error('Invalid password');
    const material=await c.subtle.importKey('raw',enc.encode(password),'PBKDF2',false,['deriveKey']);
    return c.subtle.deriveKey({name:'PBKDF2',salt,iterations:600000,hash:'SHA-256'},material,
        {name:'AES-GCM',length:256},false,['encrypt','decrypt']);
}
function options(iv){return {name:'AES-GCM',iv,additionalData:enc.encode(FORMAT),tagLength:128};}
async function encrypt(c,scope,definition,progress,password){
    const salt=c.getRandomValues(new Uint8Array(16)),iv=c.getRandomValues(new Uint8Array(12));
    const secret=await key(c,password,salt);
    const payload={format:FORMAT,scope,fingerprint:await fingerprint(c,definition),progress};
    const ciphertext=await c.subtle.encrypt(options(iv),secret,enc.encode(JSON.stringify(payload)));
    const result=JSON.stringify({format:FORMAT,salt:hex(salt),iv:hex(iv),ciphertext:hex(ciphertext)});
    if(enc.encode(result).length>MAX_FILE)throw new Error('Archive too large');
    return result;
}
async function decrypt(c,scope,definition,archive,password){
    if(typeof archive!=='string'||enc.encode(archive).length>MAX_FILE)throw new Error('Invalid archive');
    const x=JSON.parse(archive);
    if(!exact(x,['format','salt','iv','ciphertext'])||x.format!==FORMAT)throw new Error('Invalid archive');
    const salt=unhex(x.salt,16),iv=unhex(x.iv,12),cipher=unhex(x.ciphertext);
    if(cipher.length<16)throw new Error('Invalid archive');
    const secret=await key(c,password,salt);
    const data=JSON.parse(dec.decode(await c.subtle.decrypt(options(iv),secret,cipher)));
    if(!exact(data,['format','scope','fingerprint','progress'])||data.format!==FORMAT||data.scope!==scope||
        data.fingerprint!==await fingerprint(c,definition))throw new Error('Incompatible archive');
    return data.progress;
}
function attach(panel,definition,session,m,scope){
    const d=panel.ownerDocument,w=d.defaultView,c=w.crypto;
    const el=(tag,text)=>{const n=d.createElement(tag);if(text!==undefined)n.textContent=text;return n;};
    const details=el('details');details.className='wde-personal-backup';details.append(el('summary',m.personal),el('p',m.personalhelp));
    panel.append(details);
    if(!w.isSecureContext||!c||!c.subtle){details.append(el('p',m.unavailable));return;}
    const password=el('input');password.type='password';password.autocomplete='new-password';password.maxLength=1024;
    const passLabel=el('label');passLabel.append(el('span',m.password),password);
    const file=el('input');file.type='file';file.accept='.wde,application/json';
    const fileLabel=el('label');fileLabel.append(el('span',m.file),file);
    const status=el('p');status.setAttribute('role','status');status.setAttribute('aria-live','polite');
    const save=el('button',m.savefile),restore=el('button',m.restorefile);save.type=restore.type='button';
    if(panel.classList?.contains('wk-assessment-hosted')){
        for(const control of [save,restore])control.classList.add('cdx-button','cdx-button--size-large');
    }
    details.append(passLabel,save,fileLabel,restore,status);
    let busy=false,generation=0;
    function working(on){busy=on;save.disabled=restore.disabled=password.disabled=file.disabled=on;if(on)status.textContent=m.working;}
    function takePassword(){const v=password.value;password.value='';return v;}
    save.addEventListener('click',async()=>{
        if(busy)return;
        const ticket=++generation,pass=takePassword(),progress=session.snapshot();working(true);
        try{
            const archive=await encrypt(c,scope,definition,progress,pass);
            if(ticket!==generation||!panel.isConnected)return;
            const url=w.URL.createObjectURL(new w.Blob([archive],{type:'application/json'}));
            const a=el('a');a.href=url;a.download='wikidebats-sauvegarde.wde';a.rel='noopener noreferrer';
            details.append(a);try{a.click();}finally{a.remove();w.setTimeout(()=>w.URL.revokeObjectURL(url),30000);}
            status.textContent=m.saved;
        }catch(_){status.textContent=m.saveerror;}finally{working(false);}
    });
    restore.addEventListener('click',async()=>{
        if(busy)return;
        const ticket=++generation,chosen=file.files&&file.files[0],pass=takePassword();file.value='';working(true);
        try{
            if(!chosen||chosen.size>MAX_FILE)throw new Error('Invalid file');
            const progress=await decrypt(c,scope,definition,await chosen.text(),pass);
            if(ticket!==generation||!panel.isConnected)return;
            if(w.confirm(m.replaceanswers)){session.restore(progress);status.textContent=m.restored;}
            else status.textContent='';
        }catch(_){status.textContent=m.saveerror;}finally{working(false);}
    });
    return {suspend(){generation++;password.value='';file.value='';status.textContent='';}};
}
module.exports={encrypt,decrypt,attach,MAX_FILE};
