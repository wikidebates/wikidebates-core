'use strict';
const model=require('ext.wikidebates.assessment.model');
const {validate,needsImportance,points,shares,session,foundationValues,importanceValues,importanceKeys,exact}=model;
const {createControls}=require('./assessment-controls.js');
const {createNavigation,nextUnanswered}=require('./assessment-navigation.js');
const {renderSummaryBody,bindSummaryReview}=require('./assessment-summary.js');
function mount(host, definition, m, reader, personal, displayPrompt, options={}) {
    const hosted=options.hosted===true;
    const state=session(definition),data=state.definition,d=host.ownerDocument;
    let index=0,view='argument',reviewing=false,personalController=null;
    const sides={pro:[],con:[]},argumentIndex=new Map();
    data.arguments.forEach((arg,i)=>{sides[arg.side].push(arg);argumentIndex.set(arg.id,i);});
    const oneSide=!sides.pro.length||!sides.con.length;
    let renderVersion=0,ignorePointerUntil=0;
    const controls=createControls(d,m,hosted);
    const {el,button,emphasis,choice}=controls;
    const foundationChoices=Object.keys(foundationValues).map(k=>[k,m[k]]);
    const importanceChoices=importanceValues.map((v,i)=>[v,m[importanceKeys[i]]]);
    const panel=el('section');panel.className='wde-activity wde-assessment'+(hosted?' wk-assessment-hosted':'');panel.setAttribute('aria-label',data.title);
    const body=el('div'),actions=el('div');actions.className='wde-assessment-actions';
    const navigation=createNavigation(panel,body);
    // Keep at most one rendered hosted summary. Match the actual choices,
    // not merely the weights: different appreciations can have equal scores.
    let summaryCache=null;
    if(hosted)bindSummaryReview(body,(id,action)=>{
        if(view!=='summary')return;
        const target=argumentIndex.get(id);
        if(target===undefined)return;
        navigation.rememberSummaryPosition(id,action);
        reviewing=true;index=target;render(true);
    });
    const progress=hosted?null:el('p');
    const progressBar=hosted?el('progress'):null;
    if(hosted){
        progressBar.className='wk-assessment-progress';progressBar.max=data.arguments.length;
        progressBar.setAttribute('aria-label',m.progress);
    }else{
        progress.setAttribute('role','status');progress.setAttribute('aria-live','polite');
    }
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
        state.clear();summaryCache=null;navigation.reset();reviewing=false;index=0;render(true);
    });
    if(hosted){
        reset.classList.add('cdx-button--weight-quiet','wk-assessment-reset');
        panel.append(body,actions);
    }else panel.append(el('h2',data.title),el('p',displayPrompt||data.prompt),el('p',m.local),progress,body,actions,reset);
    if(personal){
        personalController=personal.attach(panel,data,{
            // Retain the v1 archive shape for old encrypted files. The legacy
            // field is always empty in new files and never affects choices.
            snapshot:()=>({rows:state.snapshot(),revisions:[]}),
            restore(saved){
                if(!exact(saved,['rows','revisions'])||!Array.isArray(saved.revisions)||
                    !Array.isArray(saved.rows))throw new Error('Invalid saved progress');
                state.restore(saved.rows);
                summaryCache=null;navigation.reset();reviewing=false;index=0;render(true);
            }
        });
    }
    function updateProgress(){
        const count=state.progress();
        const text=m.progress+' : '+count+'/'+data.arguments.length;
        if(hosted){
            progressBar.value=count;
            progressBar.setAttribute('aria-valuetext',text);
            reset.hidden=!count&&!data.arguments.some(a=>state.read(a.id).foundation!==null);
        }else progress.textContent=text;
    }
    const heading=(label,focus,tag='h3')=>{const h=el(tag,label);h.tabIndex=-1;body.append(h);if(focus)h.focus();return h;};
    function setHostedHeading(label,side,focus,argument){
        if(!options.setHeading||!options.setHeading(label,side,focus,argument))throw new Error('Inactive reading heading');
    }
    function goTo(target){
        if(target===index)return;
        if(hosted)navigation.history.push(index);
        index=target;render(true);
    }
    function render(focus=false,resumeTop=null){
        const version=++renderVersion,current=()=>version===renderVersion&&panel.isConnected;
        navigation.beginRender(hosted?resumeTop:null);
        if(hosted&&view==='summary'&&summaryCache){
            // Detach the existing nodes while an argument is being reviewed.
            // No cached summary nodes are focusable or clickable in this view.
            summaryCache.nodes.append(...body.childNodes);
        }
        view='argument';body.classList.remove('wk-assessment-summary');body.replaceChildren();actions.replaceChildren();updateProgress();
        const a=data.arguments[index],s=state.read(a.id);
        const sideArgs=sides[a.side];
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
                    const next=argumentIndex.get(id);
                    if(next===undefined||next===index||data.arguments[next].side!==a.side)return;
                    goTo(next);
                });
        }
        if(hosted){
            setHostedHeading(a.label,a.side,focus,a);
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
        const foundation=choice(hosted?m.step1:m.foundation,foundationChoices,s.foundation,(v,event)=>{
            if(hosted&&(!loaded||!current()||!allowChoice(event)))return;
            state.setFoundation(a.id,v||null);
            const selected=state.read(a.id);
            // A terminal hosted choice replaces the whole view immediately.
            // Do not rebuild its sibling list or controls just before leaving.
            if(hosted&&!needsImportance(selected.foundation)){advance();return;}
            foundation.setValue(selected.foundation);
            importance.setValue(selected.importance);
            update();
            if(hosted)importance.focusFirst();
        });
        const importance=choice(hosted?m.step2:m.importance,importanceChoices,
            s.importance,(v,event)=>{
                if(hosted&&(!loaded||!current()||!needsImportance(state.read(a.id).foundation)||!allowChoice(event)))return;
                const value=v===''?null:Number(v);
                state.setImportance(a.id,value);
                if(hosted){advance();return;}
                importance.setValue(state.read(a.id).importance);update();
            });
        fs.append(foundation.row,importance.row);body.append(fs);
        const previous=button(m.previous,()=>{
            if(hosted){
                if(!current()||!navigation.history.length)return;
                index=navigation.history.pop();
            }else index--;
            render(true);
        });
        previous.disabled=reviewing||(hosted?!navigation.history.length:index===0);
        // Finish the current camp before moving to the other one, including
        // gaps left by direct jumps and answers that are only partially filled.
        function advance(){
            if(!state.complete(a.id)||(hosted&&(!loaded||!current())))return;
            if(hosted){
                if(state.allComplete()){
                    navigation.retargetSummary(a.id);
                    renderSummary();return;
                }
                reviewing=false;
                const target=nextUnanswered(data.arguments,index,state);
                if(target>=0)goTo(target);
                return;
            }
            if(index===data.arguments.length-1){
                if(state.allComplete())renderSummary();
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
                ((hosted||index===data.arguments.length-1)&&!state.allComplete());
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
        if(loaded)navigation.restorePendingScroll();
        if(a.page){
            if(reader)reader.display(fragmentHost,a.page,[],()=>{
                if(hosted&&!current())return;
                loaded=true;update();navigation.restorePendingScroll();
                const nextArgument=data.arguments[hosted?nextUnanswered(data.arguments,index,state):index+1];
                if(hosted&&!reviewing&&nextArgument&&nextArgument.page&&reader.prefetch)reader.prefetch(nextArgument.page);
            });
            else fragmentHost.append(el('p',a.page));
        }
        if(!hosted&&focus)h.focus();
    }
    function renderSummary(focus=true,resumeTop=null){
        const answers=hosted?state.snapshot():null;
        const reuse=hosted&&summaryCache&&answers.every((row,i)=>{
            const old=summaryCache.answers[i];
            return row.foundation===old.foundation&&row.importance===old.importance;
        });
        const result=reuse?null:state.summary();
        if(!reuse&&!result)return;
        const alreadyDisplayed=view==='summary';
        navigation.beginRender(null);
        ++renderVersion;view='summary';reviewing=false;navigation.history.length=0;
        if(hosted)body.classList.add('wk-assessment-summary');
        if(!reuse){summaryCache=null;body.replaceChildren();}
        actions.replaceChildren();updateProgress();
        const h=hosted?null:heading(m.weights,false);
        const anchor=navigation.takeSummaryReturn();
        if(hosted){
            setHostedHeading(m.summary,null,focus&&!anchor);
            if(options.setSiblings)options.setSiblings(null,'',[],null,null);
        }
        if(reuse){
            if(!alreadyDisplayed)body.replaceChildren(summaryCache.nodes);
        }else{
            renderSummaryBody({body,result,data,m,hosted,oneSide,controls});
            if(hosted)summaryCache={answers,nodes:d.createDocumentFragment()};
        }
        if(hosted){
            actions.append(reset);
            actions.hidden=reset.hidden;
            if(anchor)navigation.restoreSummaryPosition(anchor,focus);
            else navigation.applyScroll(resumeTop);
        }else actions.append(button(m.back,()=>{index=0;render(true);}));
        if(!hosted&&focus)h.focus();
    }
    host.replaceChildren(panel);render();
    return {
        isSummary:()=>view==='summary',
        resume(){
            if(view==='summary')renderSummary(false,navigation.resumeTop());
            else render(false,navigation.resumeTop());
        },
        suspend(top){
            if(hosted)navigation.suspend(top);
            if(personalController&&personalController.suspend)personalController.suspend();
        }
    };
}
module.exports={validate,needsImportance,points,shares,session,mount};
