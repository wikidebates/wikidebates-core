'use strict';
let serial=0;
function createControls(d,m,hosted){
    let labelSerial=0;
    const prefix='wde-assessment-'+(++serial)+'-';
    const el=(tag,content)=>{const n=d.createElement(tag);if(content!==undefined)n.textContent=content;return n;};
    const button=(label,fn)=>{const b=el('button',label);b.type='button';if(hosted)b.classList.add('cdx-button','cdx-button--size-large');b.addEventListener('click',event=>{if(!hosted||b.isConnected)fn(event);});return b;};
    // Only the historical triple-apostrophe emphasis convention is recognized.
    // Everything else (including any HTML-like text) remains a literal text node.
    function emphasis(tag,message){
        const node=el(tag);
        const parts=String(message||'').split("'''");
        if(parts.length%2===0){node.textContent=String(message||'');return node;}
        parts.forEach((part,i)=>{if(part)node.append(i%2?el('strong',part):d.createTextNode(part));});
        return node;
    }
    function sideClass(node,side){
        node.classList.add('wk-icon-before','wk-icon-argument','is-'+side);
        return node;
    }
    const labelSelect=(label,choices,value,onChange)=>{
        const row=el('div'),caption=el('label',label),select=el('select');
        do{select.id=prefix+'field-'+(++labelSerial);}while(d.getElementById(select.id));
        caption.htmlFor=select.id;select.setAttribute('autocomplete','off');
        const empty=el('option',m.choose);empty.value='';select.append(empty);
        choices.forEach(([v,l])=>{const o=el('option',l);o.value=String(v);select.append(o);});
        select.value=value===null?'':String(value);
        select.addEventListener('change',()=>onChange(select.value));
        row.append(caption,select);return {row,setValue:v=>{select.value=v===null?'':String(v);},setDisabled:v=>{select.disabled=v;},focusFirst:()=>select.focus()};
    };
    const buttonChoices=(label,choices,value,onChange)=>{
        const row=el('fieldset'),legend=el('legend',label),group=el('div');
        group.className='wk-assessment-choices';row.append(legend,group);
        const buttons=choices.map(([v,l])=>{
            const b=button(l,event=>onChange(String(v),event));
            b.classList.add('wk-assessment-choice','cdx-button--action-progressive');
            group.append(b);return [v,b];
        });
        function setValue(value){
            buttons.forEach(([v,b])=>{
                const selected=value!==null&&String(value)===String(v);
                b.setAttribute('aria-pressed',String(selected));
                // The native normal/primary variants express the historic inverse selection.
                b.classList.toggle('cdx-button--weight-primary',!selected);
            });
        }
        // Tab/Enter/Space retain their native behavior. Arrows and Home/End
        // move focus within a choice group without selecting an answer.
        group.addEventListener('keydown',event=>{
            if(event.altKey||event.ctrlKey||event.metaKey||event.shiftKey)return;
            const enabled=buttons.map(([,b])=>b).filter(b=>!b.disabled);
            const current=enabled.indexOf(event.target);
            if(current<0)return;
            let next=current;
            const rtl=d.defaultView.getComputedStyle(group).direction==='rtl';
            switch(event.key){
                case 'ArrowLeft': next+=(rtl?1:-1);break;
                case 'ArrowRight': next+=(rtl?-1:1);break;
                case 'ArrowUp': next--;break;
                case 'ArrowDown': next++;break;
                case 'Home': next=0;break;
                case 'End': next=enabled.length-1;break;
                default:return;
            }
            event.preventDefault();
            enabled[(next+enabled.length)%enabled.length].focus();
        });
        setValue(value);
        return {row,setValue,setDisabled:disabled=>buttons.forEach(([,b])=>{b.disabled=disabled;}),
            focusFirst:()=>((buttons.find(([,b])=>b.getAttribute('aria-pressed')==='true')||buttons[0])[1]).focus()};
    };
    const choice=hosted?buttonChoices:labelSelect;
    return {el,button,emphasis,sideClass,choice};
}
module.exports={createControls};
