'use strict';
const model=require('ext.wikidebates.assessment.model');
const {validate,needsImportance,points,shares,session,foundationValues,importanceValues,exact}=model;
let serial=0;
function mount(host, definition, m, reader, personal, displayPrompt, options={}) {
    const hosted=options.hosted===true;
    const data=JSON.parse(JSON.stringify(validate(definition))), state=session(data), d=host.ownerDocument;
    let index=0, labelSerial=0, view='argument', reviewing=false, personalController=null;
    const revisions=new Map();
    // Navigation history stores only visited argument indices, never answers.
    const navigationHistory=[];
    // One in-memory return anchor, only while revising a completed summary.
    let summaryReturn=null;
    let renderVersion=0,ignorePointerUntil=0;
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
    const panel=el('section');panel.className='wde-activity wde-assessment'+(hosted?' wk-assessment-hosted':'');panel.setAttribute('aria-label',data.title);
    const title=el('h2',data.title),notice=el('p',m.local),progress=el('p');
    progress.setAttribute('role','status');progress.setAttribute('aria-live','polite');
    const body=el('div'),actions=el('div');actions.className='wde-assessment-actions';
    const progressBar=el('progress');
    progressBar.className='wk-assessment-progress';progressBar.max=data.arguments.length;
    progressBar.setAttribute('aria-label',m.progress);
    function allowChoice(event){
        // A second rapid pointer click may otherwise hit the next step or
        // another argument after auto-advance. Keyboard/AT clicks (detail 0)
        // are never rate-limited; detached controls are independently guarded.
        if(!event||event.detail===0)return true;
        const now=d.defaultView.performance.now();
        if(now<ignorePointerUntil)return false;
        ignorePointerUntil=now+300;
        return true;
    }
    const reset=button(m.reset,()=>{
        if(state.progress()||data.arguments.some(a=>state.read(a.id).foundation!==null)){
            if(!d.defaultView.confirm(m.confirm))return;
        }
        state.clear();revisions.clear();navigationHistory.length=0;summaryReturn=null;revisionNotice.textContent='';reviewing=false;index=0;render(true);
    });
    if(hosted){
        reset.classList.add('cdx-button--weight-quiet','wk-assessment-reset');
        panel.append(body,actions);
    }else panel.append(title,el('p',displayPrompt||data.prompt),notice,progress,body,actions,reset);
    const revisionNotice=el('p');revisionNotice.setAttribute('role','status');panel.append(revisionNotice);
    if(personal){
        personalController=personal.attach(panel,data,{
            snapshot:()=>({rows:state.snapshot(),revisions:Array.from(revisions,([id,rev])=>({id,...rev}))}),
            restore(saved){
                if(!exact(saved,['rows','revisions'])||!Array.isArray(saved.revisions)||saved.revisions.length>data.arguments.length||
                    !Array.isArray(saved.rows))throw new Error('Invalid saved progress');
                const incoming=new Map();
                for(const r of saved.revisions){
                    if(!exact(r,['id','pageid','revid'])||!data.arguments.some(a=>a.id===r.id&&a.page)||incoming.has(r.id)||
                        !Number.isSafeInteger(r.pageid)||r.pageid<1||!Number.isSafeInteger(r.revid)||r.revid<1)throw new Error('Invalid saved revision');
                    incoming.set(r.id,{pageid:r.pageid,revid:r.revid});
                }
                for(const a of data.arguments.filter(a=>a.page)){
                    const row=saved.rows.find(r=>r&&r.id===a.id);
                    if(row&&row.foundation!==null&&!incoming.has(a.id))throw new Error('Missing saved revision');
                }
                // Validate the whole replacement before mutating the current session.
                state.restore(saved.rows);
                revisions.clear();incoming.forEach((v,k)=>revisions.set(k,v));
                navigationHistory.length=0;summaryReturn=null;revisionNotice.textContent='';reviewing=false;index=0;render(true);
            }
        });
    }
    function updateProgress(){
        progress.textContent=m.progress+' : '+state.progress()+'/'+data.arguments.length;
        if(hosted){
            progressBar.value=state.progress();
            progressBar.setAttribute('aria-valuetext',progress.textContent);
            reset.hidden=!data.arguments.some(a=>state.read(a.id).foundation!==null);
        }
    }
    const heading=(label,focus,tag='h3')=>{const h=el(tag,label);h.tabIndex=-1;body.append(h);if(focus)h.focus();return h;};
    function setHostedHeading(label,side,focus){
        if(!options.setHeading||!options.setHeading(label,side,focus))throw new Error('Inactive reading heading');
    }
    function goTo(target){
        if(target===index)return;
        if(hosted)navigationHistory.push(index);
        index=target;render(true);
    }
    function rememberSummaryPosition(id,action){
        const scroller=panel.closest('#wk-reading-content');
        if(!scroller)return;
        summaryReturn={id,top:scroller.scrollTop,
            offset:action.getBoundingClientRect().top-scroller.getBoundingClientRect().top-scroller.clientTop};
    }
    function restoreSummaryPosition(anchor,focus){
        const scroller=panel.closest('#wk-reading-content');
        if(!anchor||!scroller)return;
        const row=body.querySelector('[data-wk-assessment-argument="'+anchor.id+'"]');
        const action=row&&row.querySelector('.wk-assessment-review-link');
        if(!action){scroller.scrollTop=anchor.top;return;}
        if(focus)action.focus({preventScroll:true});
        // Follow the same argument even if its score changed its list rank.
        // Clamp the offset after viewport changes or partial visibility.
        const offset=Math.max(0,Math.min(anchor.offset,Math.max(0,scroller.clientHeight-32)));
        scroller.scrollTop+=action.getBoundingClientRect().top-scroller.getBoundingClientRect().top-scroller.clientTop-offset;
    }
    function render(focus=false){
        const version=++renderVersion,current=()=>version===renderVersion&&panel.isConnected;
        view='argument';body.classList.remove('wk-assessment-summary');body.replaceChildren();actions.replaceChildren();updateProgress();
        const a=data.arguments[index],s=state.read(a.id);
        const sideArgs=data.arguments.filter(arg=>arg.side===a.side);
        const h=heading(hosted?m.banner(m[a.side].toLowerCase(),sideArgs.indexOf(a)+1,sideArgs.length):
            m.argument+' '+(index+1)+'/'+data.arguments.length+' — '+m[a.side],false,hosted?'div':'h3');
        if(hosted){
            // The progress element replaces the legacy bandeau-en-tete CSS rule.
            h.className='wk-assessment-banner searchaux wk-icon-before wk-icon-selfeval';
            body.append(progressBar);
        }
        let displayedCompletion;
        function refreshSiblings(){
            if(!hosted||!options.setSiblings)return;
            const complete=state.complete(a.id);
            if(displayedCompletion===complete)return;
            displayedCompletion=complete;
            options.setSiblings(a.side,m.sideHeading(m[a.side].toLowerCase()),
                sideArgs.map(arg=>({id:arg.id,title:arg.label,completed:state.complete(arg.id),
                    completedLabel:m.completed})),a.id,id=>{
                    if(!current())return;
                    const next=data.arguments.findIndex(arg=>arg.id===id&&arg.side===a.side);
                    if(next<0||next===index)return;
                    goTo(next);
                });
        }
        if(hosted){
            setHostedHeading(a.label,a.side,focus);
            refreshSiblings();
        }else body.append(el('h4',a.label));
        let loaded=!a.page;
        const fragmentHost=el('div');
        if(a.page){
            if(hosted)fragmentHost.className='wk-assessment-fragment';
            body.append(fragmentHost);
        }
        else body.append(el('p',a.summary));
        for(const kind of a.page?[]:['justifications','objections']){
            if(!a[kind].length)continue;
            const details=el('details'),list=el('ul');details.append(el('summary',m[kind]));
            a[kind].forEach(reason=>list.append(el('li',reason)));details.append(list);body.append(details);
        }
        const fs=el(hosted?'div':'fieldset');
        if(hosted){
            fs.className='wk-assessment-evaluation';
            fs.hidden=!loaded;
            const evaluate=el('h2',m.evaluate);evaluate.className='wk-assessment-evaluate';fs.append(evaluate);
            if(index===0){
                const advice=el('div');advice.className='wk-assessment-advice boite-info';
                // Original illustration from Modèle:Autoévaluation, revision 235534.
                // Use the local wiki file route, not a copied SVG or remote host.
                if(options.adviceIconUrl){
                    const illustration=el('span');illustration.className='wk-assessment-advice-illustration nomobile';
                    const icon=el('img');icon.className='wk-assessment-advice-icon mw-file-element nomobile';
                    icon.alt='';icon.width=45;icon.referrerPolicy='no-referrer';icon.setAttribute('aria-hidden','true');
                    icon.addEventListener('error',()=>illustration.remove());
                    icon.src=options.adviceIconUrl;
                    illustration.append(icon);advice.append(illustration);
                }
                const copy=el('div');copy.className='wk-assessment-advice-copy';
                copy.append(el('p',m.adviceIntro));
                const list=el('ol');list.append(emphasis('li',m.advice1),emphasis('li',m.advice2));
                copy.append(list,emphasis('p',m.advice3),el('p',m.advice4));
                advice.append(copy);
                fs.append(advice);
            }
        }else fs.append(el('legend',m.foundation));
        const foundation=choice(hosted?m.step1:m.foundation,Object.keys(foundationValues).map(k=>[k,m[k]]),s.foundation,(v,event)=>{
            if(hosted&&(!loaded||!current()||!allowChoice(event)))return;
            state.setFoundation(a.id,v||null);
            foundation.setValue(state.read(a.id).foundation);
            importance.setValue(state.read(a.id).importance);
            update();
            if(hosted){
                if(!needsImportance(state.read(a.id).foundation))advance();
                else importance.focusFirst();
            }
        });
        const importance=choice(hosted?m.step2:m.importance,importanceValues.map((v,i)=>[v,m[['none','little','some','important','very'][i]]]),
            s.importance,(v,event)=>{
                if(hosted&&(!loaded||!current()||!needsImportance(state.read(a.id).foundation)||!allowChoice(event)))return;
                const value=v===''?null:Number(v);
                state.setImportance(a.id,value);importance.setValue(state.read(a.id).importance);update();
                if(hosted)advance();
            });
        fs.append(foundation.row,importance.row);body.append(fs);
        const previous=button(m.previous,()=>{
            if(hosted){
                if(!current()||!navigationHistory.length)return;
                index=navigationHistory.pop();
            }else index--;
            render(true);
        });
        previous.disabled=reviewing||(hosted?!navigationHistory.length:index===0);
        // Finish the current camp before moving to the other one, including
        // gaps left by direct jumps and answers that are only partially filled.
        function nextUnanswered(){
            const pending=(arg,i)=>i!==index&&!state.complete(arg.id);
            let next=data.arguments.findIndex((arg,i)=>i>index&&arg.side===a.side&&pending(arg,i));
            if(next<0)next=data.arguments.findIndex((arg,i)=>arg.side===a.side&&pending(arg,i));
            if(next<0)next=data.arguments.findIndex((arg,i)=>pending(arg,i));
            return next;
        }
        function advance(){
            if(!state.complete(a.id)||(hosted&&(!loaded||!current())))return;
            if(hosted){
                if(state.summary()){
                    if(summaryReturn)summaryReturn.id=a.id;
                    renderSummary();return;
                }
                reviewing=false;
                const target=nextUnanswered();
                if(target>=0)goTo(target);
                return;
            }
            if(index===data.arguments.length-1){
                if(state.summary())renderSummary();
            }else{index++;render(true);}
        }
        // In the hosted debate every completed choice advances automatically.
        // Only a review opened from the completed summary needs a return to it
        // without changing or reconfirming an existing choice.
        const next=hosted?(reviewing?button(m.results,advance):null):
            button(index===data.arguments.length-1?m.results:m.next,advance);
        actions.append(previous);
        if(next)actions.append(next);
        if(hosted){
            previous.classList.add('cdx-button--weight-quiet');
            if(next)next.classList.add('cdx-button--weight-quiet');
        }
        function update(){
            const active=needsImportance(state.read(a.id).foundation);
            foundation.setDisabled(!loaded);
            importance.row.hidden=!active;importance.setDisabled(!active||!loaded);
            if(next)next.disabled=!loaded||!state.complete(a.id)||
                ((hosted||index===data.arguments.length-1)&&!state.summary());
            updateProgress();
            if(hosted){
                refreshSiblings();
                previous.hidden=previous.disabled;
                if(next)next.hidden=next.disabled;
                actions.hidden=previous.hidden&&(!next||next.hidden);
                // Reveal the final enabled controls only after inserting the
                // argument, never while the loading placeholder is visible.
                fs.hidden=!loaded;
            }
        }
        update();
        if(a.page){
            if(reader)reader.display(fragmentHost,a.page,[],meta=>{
                if(hosted&&!current())return;
                const previous=revisions.get(a.id);
                if(previous&&(previous.pageid!==meta.pageid||previous.revid!==meta.revid)){
                    state.clearArgument(a.id);
                    foundation.setValue(null);importance.setValue(null);
                    revisionNotice.textContent=m.revised||'';
                }
                if(!previous||previous.pageid!==meta.pageid||previous.revid!==meta.revid)revisions.set(a.id,{pageid:meta.pageid,revid:meta.revid});
                loaded=true;update();
                const nextArgument=data.arguments[hosted?nextUnanswered():index+1];
                if(hosted&&!reviewing&&nextArgument&&nextArgument.page&&reader.prefetch)reader.prefetch(nextArgument.page);
            });
            else fragmentHost.append(el('p',a.page));
        }
        if(!hosted&&focus)h.focus();
    }
    function renderSummary(focus=true){
        const result=state.summary();if(!result)return;
        const historical=hosted&&typeof m.history==='function';
        const oneSide=new Set(data.arguments.map(a=>a.side)).size===1;
        ++renderVersion;view='summary';reviewing=false;navigationHistory.length=0;if(hosted)body.classList.add('wk-assessment-summary');body.replaceChildren();actions.replaceChildren();updateProgress();
        const h=hosted?null:heading(m.weights,false);
        const anchor=summaryReturn;summaryReturn=null;
        if(hosted){
            setHostedHeading(m.summary,null,focus&&!anchor);
            if(options.setSiblings)options.setSiblings(null,'',[],null,null);
        }
        if(hosted){
            if(!historical||oneSide)body.append(el('p',m.weights));
            if(result.percentages){
                const share=el('div');share.className='wk-assessment-share';share.setAttribute('role','img');
                const value=100*result.totals.pro/(result.totals.pro+result.totals.con);
                share.style.setProperty('--wk-assessment-pro-share',value+'%');
                share.setAttribute('aria-label',m.pro+' : '+result.percentages.pro+' %; '+m.con+' : '+result.percentages.con+' %');
                // Historical pie labels, positioned at the actual sector centres.
                // Keep exact sector sizes even when rounded labels sum to 101.
                for(const side of ['pro','con']){
                    if(!result.totals[side])continue;
                    const pct=side==='pro'?value:100-value;
                    const angle=(side==='pro'?value/2:value+(100-value)/2)*Math.PI/50;
                    // Allow enough space for the label even on a narrow phone.
                    // An exterior label is entirely above the circle; its leader
                    // ends at the exact centre of the small sector's outer arc.
                    const outside=pct<=18;
                    const radius=pct===100?0:outside?50:29;
                    const x=50+radius*Math.sin(angle),y=50-radius*Math.cos(angle);
                    const label=el('span',result.percentages[side]+' %');
                    label.className='wk-assessment-share-label is-'+side;
                    if(outside){
                        share.classList.add('wk-assessment-share--outside-label');
                        label.classList.add('wk-assessment-share-label--outside');
                        share.style.setProperty('--wk-assessment-leader-x',x+'%');
                        share.style.setProperty('--wk-assessment-leader-y',y+'%');
                    }
                    label.setAttribute('aria-hidden','true');
                    label.style.left=x+'%';
                    label.style.top=(outside?0:y)+'%';
                    share.append(label);
                }
                body.append(share);
            }
        }
        if(oneSide)body.append(el('p',m.oneSide));
        for(const side of ['pro','con']){
            const value=result.totals[side],pct=result.percentages;
            const count=hosted?m.pointCount(value):value+' '+m.points.toLowerCase();
            const label=el('p',m[side]+' : '+count+(pct?' ('+pct[side]+' %)':''));
            if(hosted&&pct)label.className='wk-assessment-result wk-assessment-result--'+side;
            if(!historical||oneSide)body.append(label);
            if(pct){
                const meter=el('meter');meter.min=0;meter.max=100;meter.value=pct[side];
                meter.setAttribute('aria-label',m[side]+' : '+pct[side]+' %');body.append(meter);
            }
        }
        if(historical&&!oneSide){
            if(!result.percentages){
                body.append(el('p',m.history('zero')));
            }else{
                const pct=result.percentages;
                const winner=pct.pro===pct.con?null:pct.pro>pct.con?'pro':'con';
                const score=Math.max(pct.pro,pct.con);
                if(winner){
                    const lead=el('p',m.history('result',m[winner].toLowerCase(),score));
                    lead.className='wk-assessment-history-result';body.append(lead);
                }
                // Historical text uses strictly greater-than boundaries on
                // the rounded shares, not a diagnosis of the participant.
                const interpretation=score>90?['91']:score>80?['81',data.title]:
                    score>70?['71',m[winner].toLowerCase()]:
                    score>60?['61',m[winner==='pro'?'con':'pro'].toLowerCase()]:
                    score>50?['51',m[winner].toLowerCase()]:['tie'];
                const analysis=el('p');
                analysis.append(el('strong',m.history('analysis')),d.createTextNode(' '+m.history('analysis-'+interpretation[0],...interpretation.slice(1))));
                body.append(analysis);
            }
        }else if(!result.percentages)body.append(el('p',m.noWeight));
        else if(result.totals.pro===result.totals.con)body.append(el('p',m.tie));
        // Preserve the attested historical wording; descriptive exercises and
        // one-sided debates retain their own explanatory messages.
        if(!historical||oneSide)body.append(el('p',m.rounding));
        body.append(el(hosted?'h2':'h4',hosted?m.hostedDetails:m.details));
        if(hosted)body.append(emphasis('p',m.formula));
        const details=(row,i)=>{
            const li=el('li'),description=m[row.foundation]+'; '+m.importance+' : '+
                (row.importance===null?m.notApplicable:m[['none','little','some','important','very'][importanceValues.indexOf(row.importance)]])+
                '; '+m.points+' : '+row.weight;
            if(hosted){
                li.className='wk-assessment-detail-row';
                li.dataset.wkAssessmentArgument=row.id;
                const content=el('div'),action=el('span',data.arguments[i].label);
                content.className='wk-assessment-detail-text';
                // A native button is an atomic inline box even with display:inline:
                // its title cannot flow naturally into the surrounding sentence.
                // This local review action has inline text layout and button semantics.
                action.className='wk-assessment-review-link';
                action.setAttribute('role','button');
                action.tabIndex=0;
                const review=()=>{
                    if(!action.isConnected)return;
                    rememberSummaryPosition(row.id,action);
                    reviewing=true;index=i;render(true);
                };
                action.addEventListener('click',review);
                action.addEventListener('keydown',event=>{
                    if(event.key==='Enter'||event.key===' '){
                        event.preventDefault();
                        if(event.key==='Enter'&&!event.repeat)review();
                    }
                });
                action.addEventListener('keyup',event=>{
                    if(event.key===' '){event.preventDefault();review();}
                });
                if(historical){
                    content.append(action,d.createTextNode('\u00a0: '));
                    const description=emphasis('span',row.foundation==='unknown'?m.history('detail-unknown'):
                        m.history('detail-foundation',m[row.foundation].toLowerCase()));
                    content.append(description);
                    if(row.importance!==null)content.append(emphasis('span',m.history('detail-importance',
                        m[['none','little','some','important','very'][importanceValues.indexOf(row.importance)]].toLowerCase())));
                    else content.append(d.createTextNode('.'));
                }else{
                    content.append(action,d.createTextNode(' — '),el('strong',m[row.foundation]));
                    if(row.importance!==null){
                        content.append(d.createTextNode(' · '),el('strong',m[['none','little','some','important','very'][importanceValues.indexOf(row.importance)]]));
                    }
                }
                const score=el('div');score.className='wk-assessment-detail-points';
                const marks=el('span');marks.className='wk-assessment-point-marks';marks.setAttribute('aria-hidden','true');
                for(let n=0;n<row.weight;n++){
                    const mark=sideClass(el('span'),row.side);mark.classList.add('wk-assessment-point-mark','mw-no-invert');marks.append(mark);
                }
                if(row.weight>0)score.append(marks);
                score.append(el('span',m.pointCount(row.weight)));
                li.append(content,score);
            }else li.textContent=data.arguments[i].label+' — '+description;
            return li;
        };
        if(hosted){
            for(const side of ['pro','con']){
                const rows=result.rows.map((row,i)=>({row,i})).filter(x=>x.row.side===side).sort((a,b)=>b.row.weight-a.row.weight);
                if(!rows.length)continue;
                const list=el('ol');list.className='wk-assessment-detail-list';
                rows.forEach(({row,i})=>list.append(details(row,i)));
                body.append(sideClass(el('h3',m.sideHeading(m[side].toLowerCase())),side),list);
            }
        }else{
            const ul=el('ul');result.rows.forEach((row,i)=>ul.append(details(row,i)));body.append(ul);
        }
        if(hosted){
            actions.append(reset);
            actions.hidden=reset.hidden;
            restoreSummaryPosition(anchor,focus);
        }else actions.append(button(m.back,()=>{index=0;render(true);}));
        if(!hosted&&focus)h.focus();
    }
    host.replaceChildren(panel);render();
    return {resume(){if(view==='summary')renderSummary(false);else render(false);},
        suspend(){if(personalController&&personalController.suspend)personalController.suspend();}};
}
module.exports={validate,needsImportance,points,shares,session,mount};
