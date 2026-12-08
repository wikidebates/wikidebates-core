const assert=require('node:assert/strict');
const test=require('node:test');
const fs=require('node:fs');
const path=require('node:path');
const {environment}=require('./fixture.cjs');

const dir=path.resolve(__dirname,'../../modules/assessment');
const cached=new Map();
function load(file){
    const full=path.resolve(dir,file);
    if(cached.has(full))return cached.get(full).exports;
    const module={exports:{}};cached.set(full,module);
    function req(name){
        if(name==='ext.wikidebates.assessment.model')return load('assessment-model.js');
        if(name==='ext.wikidebates.assessment.backup')return load('personal-backup.js');
        if(name==='ext.wikidebates.assessment.player')return load('assessment.js');
        assert.ok(name.startsWith('./'));
        return load(path.relative(dir,path.resolve(path.dirname(full),name)));
    }
    new Function('require','module','exports',fs.readFileSync(full,'utf8'))(req,module,module.exports);
    return module.exports;
}

function installAssessmentRuntime(window,player,reader,m){
    const requests=[],runtime='ext.wikidebates.assessment.runtime';
    let evaluations=0,loads=0;
    const using=window.mw.loader.using;
    window.mw.loader.using=names=>{
        if(Array.isArray(names)&&names.includes(runtime)){requests.push([...names]);loads++;}
        return using(names);
    };
    window.mw.loader.require=name=>{
        assert.equal(name,runtime);
        assert.ok(loads>0,'Runtime requested before evaluation');
        return {create(){
            evaluations++;
            return {player,reader,adviceIconUrl:m.adviceIconUrl,
                build:load('debate-definition.js').build,mount:load('assessment.js').mount};
        }};
    };
    return {requests,evaluations:()=>evaluations};
}

async function waitFor(fn){
    for(let i=0;i<80;i++){if(fn())return;await new Promise(r=>setTimeout(r,10));}
    assert.fail('Timed out waiting for fixture state');
}
for(const skin of ['vector-2022','minerva']){
    test(skin+': hosted debate uses native panel, buttons, edits and resumes private state',async t=>{
        const markup='<div id="bodyContent"><main id="root"><div class="mw-parser-output"><h2 class="wk-icon-selfeval">Testez-vous</h2>'+
            '<div class="boite-info navigation-not-searchable noprint"><p>Original message</p>'+
            (skin==='minerva'?'<div class="wk-assessment-start-placeholder" title="Start the self-assessment"><span class="wk-btn__label">Start</span></div>':'<div class="wk-btn wk-auto-id" title="Start the self-assessment"><a href="/wiki/Legacy"><span class="wk-btn__label">Start</span></a></div>')+'</div>'+
            '<div id="Argument_map" class="wk-arg-map--top"></div>'+
            '<ul class="argument-list is-pro"><li id="Pro_argument_1" class="argument level-1"><div class="argument-title"><a href="/wiki/Fictitious_A">Fixture A</a></div></li></ul>'+
            '<ul class="argument-list is-con"><li id="Con_argument_1" class="argument level-1"><div class="argument-title"><a href="/wiki/Fictitious_B">Fixture B</a></div></li></ul></div></main></div>';
        const env=await environment(markup,{skin,wgWikidebatesReadingFragments:true});
        t.after(env.close);
        const {window,$,run}=env,D=window.document;
        window.scrollTo=()=>{};
        const requests=[];
        let releaseFirst,now=1000,rev=21;
        window.Date.now=()=>now;
        window.mw.Api=function(){this.get=params=>{
            requests.push({...params});
            const deferred=$.Deferred();
            const response={wikidebatesreading:{
                title:params.page,pageid:params.page.endsWith('A')?11:12,revid:rev,source:'fragment-cache',
                html:'<h2 id="Summary">Native '+params.page+'</h2><p>Content '+rev+'</p><span class="wk-adddata-link"><a href="/wiki/Special:AddData/Fictitious">Add data</a></span><ul class="argument-list is-pro"><li class="argument level-1"><div class="argument-title"><a href="/wiki/Fictitious_child">Child</a><a class="bouton-modifier" href="/w/index.php?title=Fictitious_child&amp;action=edit">Modify</a></div></li></ul>'
            }};
            if(requests.length===1)releaseFirst=()=>deferred.resolve(response);
            else deferred.resolve(response);
            return deferred.promise();
        };};
        run('modules/common/parse.js');
        run('modules/reading/core.js');
        run('modules/reading/ui.'+(skin==='minerva'?'minerva':'vector')+'.js');
        run('modules/features/view.ns0.js');
        const launch=load('launch.js'),reader=load('native-reader.js').createReader(window.mw,D,{loading:'Loading',error:'Error',retry:'Retry',open:'Open',cachemiss:'Cache miss',cacheunavailable:'Unavailable'});
        const m={start:'Start',resume:'Resume',notice:'Private',unavailable:'Unavailable',prompt:'Prompt',title:'Private assessment',error:'Error',adviceIconUrl:'/wiki/Special:FilePath/Conseil.svg'};
        const catalog=JSON.parse(fs.readFileSync(path.resolve(dir,'../../i18n/en.json'),'utf8'));
        const player={};
        for(const [key,value] of Object.entries(catalog)){
            if(key.startsWith('wk-assessment-'))player[key.slice('wk-assessment-'.length)]=value;
            if(key.startsWith('wk-assessment-hosted-'))player[key.slice('wk-assessment-hosted-'.length)]=value;
        }
        let pointFormats=0;
        Object.assign(player,{banner:(s,n,total)=>s+' '+n+' of '+total,adviceIntro:player.adviceintro,noWeight:player.noweight,oneSide:player.oneside,notApplicable:player.notapplicable,hostedDetails:'Detailed results',sideHeading:side=>'Arguments '+side,pointCount:n=>{pointFormats++;return n+' points';}});
        const data={origin:window.location.origin,base:window.location.href,indexPath:'/w/index.php',articlePath:'/wiki/$1',pageId:8,title:'Fictitious debate'};
        const runtime=installAssessmentRuntime(window,player,reader,m);
        const root=D.getElementById('root'),block=launch.attach(root,data,m,window.mw);
        const opener=block.querySelector('button');
        assert.ok(opener);assert.ok(opener.classList.contains('cdx-button'));assert.equal(opener.getAttribute('aria-label'),'Start');assert.equal(requests.length,0);
        assert.equal(opener.title,'Start the self-assessment','Native and cached placeholders preserve the static HTML tooltip');
        assert.equal(block.querySelector('.wk-assessment-duration'),null);
        assert.equal(block.textContent.trim(),'Original message➜Start');
        assert.equal(runtime.requests.length,0);
        assert.equal(runtime.evaluations(),0);
        opener.dispatchEvent(new window.MouseEvent('mouseover',{bubbles:true}));
        opener.focus();
        await new Promise(resolve=>setTimeout(resolve,20));
        assert.equal(runtime.requests.length,0,'Neither focus nor hover loads the player');
        const panel=()=>D.querySelector('#wk-reading-mode[data-wk-reading-activity]');
        const btn=text=>Array.from(panel()?.querySelectorAll('button')||[]).find(b=>b.textContent===text);
        const heading=()=>panel().querySelector(skin==='minerva'?'.wk-reading-full-title':'.wk-reading-h1__title');
        async function open(){
            await waitFor(()=>!window.Wikidebates.WK_READING.state._wkHistorySkipNextPop);
            opener.focus();opener.click();
            await waitFor(()=>panel()&&btn(player.founded)&&!btn(player.founded).disabled);
        }
        opener.focus();opener.click();
        await waitFor(()=>panel()&&releaseFirst);
        assert.deepEqual(runtime.requests[0],[skin==='minerva'?'ext.wikidebates.reading.ui.minerva':'ext.wikidebates.reading.ui.vector','ext.wikidebates.assessment.runtime']);
        assert.equal(runtime.evaluations(),1);
        const pendingEvaluation=panel().querySelector('.wk-assessment-evaluation');
        assert.ok(pendingEvaluation.hidden);
        assert.ok(btn(player.founded).disabled);
        assert.equal(panel().querySelector('.wk-assessment-fragment').getAttribute('aria-busy'),'true');
        assert.equal(panel().querySelector('.wk-assessment-fragment').textContent,'');
        assert.equal(panel().querySelector('.wk-assessment-fragment a'),null);
        await waitFor(()=>panel().querySelector('.wk-reading-loading-indicator'));
        assert.equal(panel().querySelector('.wk-assessment-fragment').textContent,'');
        assert.equal(panel().querySelector('.wk-reading-h1__title').textContent,'Fixture A');
        assert.equal(panel().querySelectorAll('.wk-reading-h1__title').length,1);
        releaseFirst();
        await waitFor(()=>!btn(player.founded).disabled);
        assert.equal(pendingEvaluation.hidden,false);
        assert.equal(root.querySelector('.wde-assessment'),null);
        assert.equal(panel().querySelectorAll('select').length,0);
        assert.match(panel().textContent,/for 1 of 1/);
        assert.match(panel().textContent,/Native Fictitious A/);
        assert.ok(panel().querySelector('.wk-assessment-banner.wk-icon-selfeval:not(.bandeau-en-tete)'));
        assert.ok(panel().querySelector('.wk-assessment-banner + progress.wk-assessment-progress'));
        assert.ok(heading().matches('.wk-icon-argument.is-pro'));
        assert.equal(D.querySelector('.wk-reading-siblings__label').textContent,player.sideHeading(player.pro.toLowerCase()));
        assert.equal(D.querySelector('.wk-reading-siblings__current[aria-current="location"]').textContent,'Fixture A');
        assert.ok(D.querySelector('.wk-reading-siblings__list.is-pro'));
        if(skin==='minerva'){
            const nav=D.getElementById('wk-reading-navbtn'),sheet=D.getElementById('wk-reading-left');
            assert.equal(nav.hidden,false);assert.equal(sheet.inert,true);
            nav.click();
            assert.equal(nav.getAttribute('aria-expanded'),'true');
            assert.equal(sheet.inert,false);
            assert.equal(sheet.querySelector('#wk-reading-stack button.is-root').textContent,'Fictitious debate');
            assert.equal(sheet.querySelector('#wk-reading-stack .is-current.is-pro').textContent,'Fixture A');
            D.dispatchEvent(new window.KeyboardEvent('keydown',{key:'Escape',bubbles:true,cancelable:true}));
            assert.ok(panel());assert.equal(sheet.inert,true);
            assert.equal(nav.getAttribute('aria-expanded'),'false');
        }
        if(skin==='minerva')assert.equal(panel().querySelector('.wk-reading-h1__title').getAttribute('aria-hidden'),'true');
        else assert.equal(heading().getAttribute('role'),'heading');
        assert.equal(panel().querySelector('.wk-reading-loading-indicator'),null);
        assert.ok(panel().querySelector('h2.wk-assessment-evaluate'));
        assert.ok(panel().querySelector('.wk-assessment-advice.boite-info .wk-assessment-advice-copy strong'));
        const icon=panel().querySelector('img.wk-assessment-advice-icon.mw-file-element.nomobile');
        if(skin==='minerva')assert.equal(icon,null);
        else{
            assert.equal(icon.getAttribute('aria-hidden'),'true');
            assert.equal(icon.getAttribute('src'),m.adviceIconUrl);
            assert.equal(icon.alt,'');assert.equal(icon.width,45);
            assert.equal(icon.referrerPolicy,'no-referrer');
        }
        const argumentTitle=heading();
        assert.equal(argumentTitle.textContent,'Fixture A');
        assert.equal(argumentTitle.querySelector('a'),null);
        assert.equal(argumentTitle.getAttribute('aria-hidden'),null);
        if(skin==='minerva')assert.equal(argumentTitle.parentElement.id,'wk-reading-content');
        else{
            assert.equal(argumentTitle.closest('#wk-reading-content'),null);
            assert.equal(argumentTitle.parentElement.nextElementSibling.id,'wk-reading-content');
        }
        assert.equal(panel().querySelector('.wk-assessment-debate-title,.wk-assessment-argument-title'),null);
        assert.equal(panel().querySelector('.wk-assessment-hosted > div').firstElementChild.classList.contains('wk-assessment-banner'),true);
        assert.ok(!panel().querySelector('#wk-reading-content').textContent.includes('Fictitious debate'));
        assert.ok(!panel().textContent.includes('Private assessment'));
        assert.ok(panel().querySelector('.wde-assessment-actions').hidden);
        assert.ok(btn(player.previous).hidden);
        assert.equal(btn(player.next),undefined);
        assert.equal(btn(player.reset),undefined);
        assert.ok(block.textContent.includes('Original message'));
        assert.equal(root.querySelectorAll('.wk-debate-assessment-launch').length,1);
        assert.equal(block.querySelectorAll('a,.wk-assessment-start-placeholder,.wk-auto-id').length,0);
        assert.equal(root.querySelector('h2.wk-icon-selfeval').textContent,'Situez-vous');
        assert.equal(panel().querySelector('.wde-personal-backup'),null);
        assert.ok(!panel().textContent.includes(player.local));
        assert.ok(!panel().textContent.includes('Prompt'));
        assert.ok(!panel().textContent.includes(player.progress));
        assert.match(panel().querySelector('.wk-assessment-advice').textContent,/Their sum allows/);
        assert.equal(panel().querySelectorAll('button.wk-assessment-choice.cdx-button.cdx-button--size-large.cdx-button--action-progressive').length,9);
        assert.equal(panel().querySelectorAll('button.wk-assessment-choice.cdx-button--weight-primary').length,9);
        assert.equal(panel().querySelectorAll('button.mw-ui-button').length,0);
        for(const link of panel().querySelectorAll('.argument-title a, .wk-adddata-link a')){
            assert.equal(link.target,'_blank');assert.ok(link.relList.contains('noopener'));
            const click=$.Event('click');$(link).trigger(click);assert.equal(click.isDefaultPrevented(),false);
        }
        // Prefetch must happen before any appreciation, in both skin adapters.
        assert.equal(requests.length,2,'Next argument is prefetched after first load');
        assert.equal(requests[1].page,'Fictitious B');
        assert.equal(requests[1].useskin,skin==='minerva'?'minerva':'vector');
        const progress=()=>panel().querySelector('.wk-assessment-progress');
        assert.equal(progress().value,0);
        assert.equal(progress().max,2);
        assert.equal(progress().getAttribute('aria-label'),player.progress);
        const checkAdvice=()=>{
            const evaluation=panel().querySelector('.wk-assessment-evaluation');
            const advice=evaluation.querySelector(':scope > .wk-assessment-advice.boite-info');
            assert.ok(advice,'The original advice box is directly visible under the evaluation heading');
            assert.equal(advice.previousElementSibling.className,'wk-assessment-evaluate');
            assert.equal(advice.closest('details,[hidden]'),null);
            assert.equal(evaluation.querySelector('.wk-assessment-advice-disclosure'),null);
            assert.match(advice.textContent,/Their sum allows/);
        };
        checkAdvice();
        assert.equal(btn(player.undo),undefined);
        // Arrow navigation changes focus, not the answer.
        btn(player.unfounded).focus();
        btn(player.unfounded).dispatchEvent(new window.KeyboardEvent('keydown',{key:'ArrowDown',bubbles:true,cancelable:true}));
        assert.equal(D.activeElement,btn(player.debatable));
        assert.equal(btn(player.debatable).getAttribute('aria-pressed'),'false');
        assert.ok(btn(player.important).closest('fieldset').hidden);
        btn(player.founded).dispatchEvent(new window.MouseEvent('click',{bubbles:true,cancelable:true,detail:1}));
        // A rapid second pointer action must not accidentally answer step 2.
        btn(player.important).dispatchEvent(new window.MouseEvent('click',{bubbles:true,cancelable:true,detail:1}));
        assert.equal(heading().textContent,'Fixture A');
        assert.equal(btn(player.important).getAttribute('aria-pressed'),'false');
        assert.equal(btn(player.undo),undefined);
        assert.equal(progress().value,0);
        assert.equal(btn(player.founded).getAttribute('aria-pressed'),'true');
        assert.equal(panel().querySelector('.wde-assessment-actions').hidden,true);
        assert.equal(btn(player.reset),undefined);
        assert.ok(!btn(player.founded).classList.contains('cdx-button--weight-primary'));
        assert.ok(btn(player.debatable).classList.contains('cdx-button--weight-primary'));
        assert.equal(panel().querySelectorAll('button.wk-assessment-choice[aria-pressed="true"]').length,1);
        assert.equal(btn(player.important).closest('fieldset').hidden,false);
        const scroller=panel().querySelector('#wk-reading-content');
        scroller.scrollTop=250;
        const staleButton=btn(player.important);
        // A keyboard/assistive-technology click is not subject to the pointer guard.
        staleButton.click();
        staleButton.dispatchEvent(new window.MouseEvent('click',{bubbles:true,cancelable:true,detail:1}));
        const nextHeading=heading();
        assert.equal(nextHeading.textContent,'Fixture B');
        assert.equal(panel().querySelector('.wk-assessment-advice'),null,'Advice is limited to the first argument');
        assert.ok(nextHeading.matches('.wk-icon-argument.is-con:not(.is-pro)'));
        assert.equal(D.querySelector('.wk-reading-siblings__label').textContent,player.sideHeading(player.con.toLowerCase()));
        assert.equal(D.querySelector('.wk-reading-siblings__current').textContent,'Fixture B');
        assert.ok(D.querySelector('.wk-reading-siblings__list.is-con:not(.is-pro)'));
        if(skin==='minerva')assert.equal(D.querySelector('#wk-reading-stack .is-current.is-con:not(.is-pro)').textContent,'Fixture B');
        assert.ok(panel().querySelector('.wk-reading-panel').matches('.is-con:not(.is-pro)'));
        assert.equal(D.activeElement,nextHeading);
        assert.equal(scroller.scrollTop,0);
        assert.ok(panel().querySelector('.wk-assessment-evaluation').hidden);
        await waitFor(()=>panel().textContent.includes('Native Fictitious B')&&!btn(player.unknown).disabled);
        assert.equal(panel().querySelector('.wk-assessment-evaluation').hidden,false);
        assert.equal(requests.length,2);
        assert.equal(progress().value,1);
        // Previous returns to the visited argument without deleting its choices.
        assert.equal(btn(player.undo),undefined);
        btn(player.previous).click();
        await waitFor(()=>panel().textContent.includes('Native Fictitious A')&&!btn(player.founded).disabled);
        assert.equal(btn(player.founded).getAttribute('aria-pressed'),'true');
        assert.equal(btn(player.important).getAttribute('aria-pressed'),'true');
        assert.equal(progress().value,1);
        checkAdvice();
        panel().querySelector('#wk-reading-content').scrollTop=137;
        if(skin==='vector-2022'){
            panel().querySelector('.wk-reading-panel').click();
            assert.ok(panel(),'Click inside must not close');
            panel().click();
            assert.ok(panel(),'The reading root is inside, as in ordinary reading');
            const outside=new window.MouseEvent('click',{bubbles:true,cancelable:true});
            assert.equal(opener.dispatchEvent(outside),false,'Outside click closes without activating the underlying button');
        }else{
            D.getElementById('wk-reading-navbtn').click();
            D.querySelector('#wk-reading-stack button.is-root').click();
        }
        assert.equal(panel(),null);assert.equal(D.activeElement,opener);assert.equal(opener.querySelector('.wk-btn__label').textContent,'Resume');assert.equal(opener.getAttribute('aria-label'),'Resume');assert.equal(opener.title,'Resume');
        assert.equal(block.querySelector('.wk-assessment-duration'),null);
        await open();
        assert.equal(heading().textContent,'Fixture A');
        assert.equal(panel().querySelector('#wk-reading-content').scrollTop,137,'Reopening restores the previous argument scroll offset');
        checkAdvice();
        assert.equal(progress().value,1);
        assert.equal(btn(player.important).getAttribute('aria-pressed'),'true');
        assert.equal(btn(player.next),undefined,'No Next command even when revisiting a completed argument');
        btn(player.important).click();
        await waitFor(()=>panel().textContent.includes('Native Fictitious B')&&!btn(player.unknown).disabled);
        btn(player.unknown).click();
        assert.match(panel().textContent,/100 %/);
        assert.ok(panel().querySelector('.wk-assessment-share'));
        assert.equal(btn(player.undo),undefined);
        const summaryTitle=heading();
        assert.equal(summaryTitle.textContent,player.summary);
        assert.equal(D.getElementById('wk-reading-left').hidden,true);
        if(skin==='minerva'){
            assert.equal(D.getElementById('wk-reading-navbtn').hidden,true);
            assert.equal(D.querySelector('#wk-reading-stack').children.length,0);
        }
        assert.equal(summaryTitle.classList.contains('wk-icon-argument'),false);
        assert.equal(panel().querySelectorAll('.wk-reading-h1__title').length,1);
        assert.equal(panel().querySelector('.wk-assessment-summary-title,.wk-assessment-debate-title'),null);
        assert.equal(panel().querySelector('.wk-assessment-share-label.is-pro').textContent,'100 %');
        assert.equal(panel().querySelector('.wk-assessment-share-label.is-con'),null);
        assert.equal(D.activeElement,summaryTitle);
        assert.equal(panel().querySelector('.wk-assessment-result--pro').textContent,player.pro+' : 8 points (100 %)');
        assert.equal(panel().querySelector('.wk-assessment-result--con').textContent,player.con+' : 0 points (0 %)');
        assert.equal(panel().querySelectorAll('.wk-assessment-detail-list').length,2);
        assert.equal(panel().querySelectorAll('.wk-assessment-point-mark.is-pro').length,8);
        assert.equal(panel().querySelectorAll('.wk-assessment-point-mark.is-con').length,0);
        assert.equal(panel().querySelector('.wde-assessment-actions').hidden,false);
        assert.ok(panel().querySelector('.wde-assessment-actions').contains(btn(player.reset)));
        assert.ok(btn(player.reset).classList.contains('cdx-button--weight-quiet'));
        assert.ok(!btn(player.reset).classList.contains('cdx-button--action-destructive'));
        assert.match(panel().querySelector('.wk-assessment-detail-points').textContent,/8 points/);
        const reviewLink=()=>Array.from(panel().querySelectorAll('.wk-assessment-review-link[role="button"]')).find(n=>n.textContent==='Fixture A');
        assert.equal(reviewLink().tagName,'SPAN','Review title is text-level, not an atomic button');
        assert.equal(reviewLink().tabIndex,0);
        assert.equal(reviewLink().nextSibling.nodeType,3);
        assert.equal(btn(player.back),undefined,'No restart link on the hosted summary');
        const originalReview=reviewLink(),originalPie=panel().querySelector('.wk-assessment-share');
        const formatted=pointFormats;
        panel().querySelector('#wk-reading-content').scrollTop=211;
        window.Wikidebates.wkCloseReadingMode();
        assert.equal(panel(),null);
        assert.equal(opener.querySelector('.wk-btn__label').textContent,player.results);
        assert.equal(opener.getAttribute('aria-label'),player.results);
        assert.equal(opener.title,player.results,'The title describes opening the existing results');
        await waitFor(()=>!window.Wikidebates.WK_READING.state._wkHistorySkipNextPop);
        opener.click();
        await waitFor(()=>panel()&&heading().textContent===player.summary);
        assert.equal(panel().querySelector('#wk-reading-content').scrollTop,211,'Reopening the completed summary restores its scroll offset');
        assert.equal(requests.length,2,'Opening the summary does not reread any argument');
        assert.equal(reviewLink(),originalReview,'Reopening retains the rendered summary');
        assert.equal(panel().querySelector('.wk-assessment-share'),originalPie);
        assert.equal(pointFormats,formatted,'No summary reformatting on reopening');
        // The shared page-lifetime fragment is reused even long after the
        // server content changes; neither the text nor the choices are refreshed.
        now+=3600000;rev=22;
        reviewLink().focus();
        reviewLink().dispatchEvent(new window.KeyboardEvent('keydown',{key:'Enter',bubbles:true,cancelable:true}));
        await waitFor(()=>btn(player.results)&&!btn(player.results).disabled);
        assert.equal(btn(player.next),undefined);
        assert.equal(heading().textContent,'Fixture A');
        assert.match(panel().textContent,/Content 21/);
        assert.doesNotMatch(panel().textContent,/Content 22/);
        assert.equal(btn(player.founded).getAttribute('aria-pressed'),'true');
        assert.equal(btn(player.important).getAttribute('aria-pressed'),'true');
        assert.equal(progress().value,2);
        assert.ok(D.getElementById('wk-reading-siblings').querySelector('.wk-reading-siblings__completed'));
        assert.equal(requests.length,2,'Revisiting after an hour needs no HTML request');
        if(skin==='minerva'){
            assert.equal(D.getElementById('wk-reading-navbtn').hidden,false);
            assert.equal(D.querySelector('#wk-reading-stack .is-current').textContent,'Fixture A');
        }
        assert.equal(originalReview.isConnected,false);
        originalReview.click();
        assert.equal(heading().textContent,'Fixture A','Detached summary controls cannot reopen an argument');
        btn(player.results).click();
        assert.equal(heading().textContent,player.summary);
        assert.equal(reviewLink(),originalReview,'Unchanged review reattaches the existing summary');
        assert.equal(panel().querySelector('.wk-assessment-share'),originalPie);
        assert.equal(pointFormats,formatted);
        // Reconfirming an identical answer also reuses the summary.
        reviewLink().click();
        await waitFor(()=>btn(player.important)&&!btn(player.important).disabled);
        btn(player.important).click();
        assert.equal(heading().textContent,player.summary);
        assert.equal(reviewLink(),originalReview);
        assert.equal(pointFormats,formatted);
        reviewLink().focus();
        reviewLink().dispatchEvent(new window.KeyboardEvent('keydown',{key:' ',bubbles:true,cancelable:true}));
        assert.equal(heading().textContent,player.summary,'Space activates on keyup, not keydown');
        reviewLink().dispatchEvent(new window.KeyboardEvent('keyup',{key:' ',bubbles:true,cancelable:true}));
        await waitFor(()=>btn(player.unknown)&&!btn(player.unknown).disabled);
        btn(player.unknown).click();
        assert.equal(heading().textContent,player.summary,'A revised choice returns directly to the summary');
        assert.notEqual(reviewLink(),originalReview,'Changed answer invalidates the cached summary');
        assert.ok(pointFormats>formatted);
        assert.equal(originalReview.isConnected,false);
        assert.ok(panel().textContent.includes(player.noWeight));
        assert.ok(Array.from(panel().querySelectorAll('strong')).some(x=>x.textContent.includes('foundation coefficient')));
        assert.equal(requests.length,2);
        assert.ok(Array.from(panel().querySelectorAll('.wk-assessment-detail-row')).every(row=>!row.querySelector('.wk-assessment-point-marks')),'No empty point icon groups at zero');
        // Unknown and unfounded both score zero, but are different choices.
        const zeroReview=reviewLink(),zeroFormats=pointFormats;
        zeroReview.click();
        await waitFor(()=>btn(player.unfounded)&&!btn(player.unfounded).disabled);
        btn(player.unfounded).click();
        assert.equal(heading().textContent,player.summary);
        assert.notEqual(reviewLink(),zeroReview,'Equal points must not conceal a changed appreciation');
        assert.ok(pointFormats>zeroFormats);
        assert.ok(reviewLink().closest('li').textContent.includes(player.unfounded));
        let confirmations=0;
        window.confirm=()=>{confirmations++;return false;};
        btn(player.reset).click();
        assert.equal(heading().textContent,player.summary);
        window.confirm=()=>{confirmations++;return true;};
        btn(player.reset).click();
        await waitFor(()=>heading().textContent==='Fixture A'&&!btn(player.unknown).disabled);
        assert.equal(confirmations,2);
        assert.equal(progress().value,0);
        assert.equal(btn(player.reset),undefined);
        assert.equal(btn(player.founded).getAttribute('aria-pressed'),'false');
        assert.equal(reviewLink(),undefined,'Reset discards the old summary');
        assert.equal(requests.length,2,'Resetting choices keeps the argument cache');
        for(const request of requests)assert.deepEqual(Object.keys(request).sort(),['action','formatversion','page','uselang','useskin']);
        assert.equal(D.querySelectorAll('#wk-reading-mode').length,1);
        assert.equal(window.localStorage.length,0);assert.equal(window.sessionStorage.length,0);
        window.Wikidebates.wkCloseReadingMode();
        assert.equal(panel(),null);
        assert.equal(opener.getAttribute('aria-label'),m.resume,'The launcher returns to Resume after clearing the summary');
        assert.equal(opener.title,m.resume);
        assert.equal(runtime.evaluations(),1,'One runtime per session despite reopening');
        assert.equal(runtime.requests.length,1,'No ResourceLoader request on reopening the assessment');
    });
}

for(const skin of ['vector-2022','minerva']){
test(skin+': assessment list navigates the same camp, handles loading errors and cannot omit arguments',async t=>{
    const markup='<h1 id="firstHeading"><span class="mw-page-title-main">Displayed debate title</span></h1><div class="vector-column-start"><div class="vector-sticky-pinned-container"><nav id="mw-panel-toc"></nav></div></div>'+
        '<div id="bodyContent"><main id="root"><div class="mw-parser-output"><h2 class="wk-icon-selfeval">Testez-vous</h2>'+
        '<div class="boite-info navigation-not-searchable noprint"><div class="wk-assessment-start-placeholder"><span class="wk-btn__label">Start</span></div></div>'+
        '<div id="Argument_map" class="wk-arg-map--top"></div>'+
        ['pro','con'].map(side=>'<ul class="argument-list is-'+side+'">'+
            (side==='pro'?['A','B']:['C','D']).map((letter,i)=>'<li id="'+(side==='pro'?'Pro':'Con')+'_argument_'+(i+1)+'" class="argument level-1"><div class="argument-title"><a href="/wiki/Fixture_'+letter+'">Fixture '+letter+'</a></div></li>').join('')+'</ul>').join('')+'</div></main></div>';
    const env=await environment(markup,{skin,wgWikidebatesReadingFragments:true});
    t.after(env.close);
    const {window,$,run}=env,D=window.document;
    window.scrollTo=()=>{};
    const requests=[];let failB=true;
    window.mw.Api=function(){this.get=params=>{
        requests.push({...params});const deferred=$.Deferred();
        if(params.page==='Fixture B'&&failB)deferred.reject('http');
        else deferred.resolve({wikidebatesreading:{title:params.page,pageid:11,revid:21,source:'fragment-cache',html:'<h2 id="Summary">Native '+params.page+'</h2>'}});
        return deferred.promise();
    };};
    run('modules/common/parse.js');run('modules/reading/core.js');run('modules/reading/ui.'+(skin==='minerva'?'minerva':'vector')+'.js');run('modules/features/view.ns0.js');
    const catalog=JSON.parse(fs.readFileSync(path.resolve(dir,'../../i18n/fr.json'),'utf8'));
    const player={};
    for(const [key,value] of Object.entries(catalog)){
        if(key.startsWith('wk-assessment-'))player[key.slice('wk-assessment-'.length)]=value;
        if(key.startsWith('wk-assessment-hosted-'))player[key.slice('wk-assessment-hosted-'.length)]=value;
    }
    Object.assign(player,{banner:(s,n,total)=>s+' '+n+'/'+total,adviceIntro:player.adviceintro,noWeight:player.noweight,oneSide:player.oneside,notApplicable:player.notapplicable,
        hostedDetails:player.details,sideHeading:side=>catalog['wk-assessment-hosted-side'].replace('$1',side),pointCount:n=>n+' points'});
    const m={start:'Start',resume:'Resume',notice:'Private',unavailable:'Unavailable',prompt:'Prompt',title:'Private assessment',error:'Error'};
    const reader=load('native-reader.js').createReader(window.mw,D,{loading:'Loading',error:'Erreur de chargement',retry:'Réessayer',cachemiss:'Cache miss',cacheunavailable:'Unavailable'});
    installAssessmentRuntime(window,player,reader,m);
    const block=load('launch.js').attach(D.getElementById('root'),{origin:window.location.origin,base:window.location.href,indexPath:'/w/index.php',articlePath:'/wiki/$1',pageId:8,title:'Fixture debate'},m,window.mw);
    const opener=block.querySelector('button');opener.click();
    const panel=()=>D.getElementById('wk-reading-mode');
    const btn=text=>Array.from(panel()?.querySelectorAll('button')||[]).find(b=>b.textContent===text);
    const heading=()=>D.querySelector('.wk-reading-h1__title')?.textContent;
    const sidebar=()=>D.getElementById('wk-reading-siblings');
    const choose=text=>{
        if(skin==='minerva'){
            const nav=D.getElementById('wk-reading-navbtn');nav.click();
            assert.equal(nav.getAttribute('aria-expanded'),'true');
            assert.equal(D.getElementById('wk-reading-left').inert,false);
        }
        return Array.from(sidebar().querySelectorAll('button')).find(b=>b.textContent===text);
    };
    const ready=async title=>waitFor(()=>heading()===title&&btn(player.unknown)&&!btn(player.unknown).disabled);
    await ready('Fixture A');
    if(skin==='minerva'){
        assert.equal(sidebar().parentElement.parentElement,panel());
        assert.equal(D.querySelector('#wk-reading-stack .is-root').textContent,'Displayed debate title');
        assert.equal(D.querySelector('#wk-reading-stack .is-current').textContent,'Fixture A');
    }else assert.equal(sidebar().parentElement.parentElement,D.querySelector('.vector-column-start .vector-sticky-pinned-container'));
    assert.equal(sidebar().querySelector('.wk-reading-siblings__label').textContent,'Arguments « pour »');
    assert.equal(sidebar().getAttribute('aria-label'),'Arguments « pour »');
    assert.deepEqual(Array.from(sidebar().querySelectorAll('.wk-reading-siblings__item'),n=>n.textContent),['Fixture A','Fixture B']);
    assert.equal(sidebar().querySelector('a'),null);
    const proList=sidebar().querySelector('ul');
    const proRows=Array.from(proList.children);
    const marks=()=>Array.from(sidebar().querySelectorAll('.wk-reading-siblings__item')).filter(n=>n.querySelector('.wk-reading-siblings__completed')).map(n=>n.textContent);
    assert.deepEqual(marks(),[]);
    const history=window.history.length,historyState=JSON.stringify(window.history.state),url=window.location.href;
    btn(player.founded).click();
    assert.deepEqual(marks(),[],'An unfinished importance choice does not earn a check');
    choose('Fixture B').click();
    await waitFor(()=>panel().querySelector('.wk-reading-error'));
    assert.equal(heading(),'Fixture B');
    assert.equal(sidebar().querySelector('ul'),proList);
    assert.ok(proRows.every((row,i)=>proList.children[i]===row));
    assert.equal(sidebar().querySelector('[aria-current]').textContent,'Fixture B');
    if(skin==='minerva'){
        assert.equal(D.getElementById('wk-reading-left').inert,true);
        assert.equal(D.getElementById('wk-reading-navbtn').getAttribute('aria-expanded'),'false');
        assert.equal(D.querySelector('#wk-reading-stack .is-current').textContent,'Fixture B');
    }
    const warning=panel().querySelector('.wk-reading-error');
    assert.ok(warning.matches('.cdx-message.cdx-message--block.cdx-message--warning[role="alert"]'));
    assert.ok(warning.querySelector('.cdx-message__icon[aria-hidden="true"]'));
    assert.ok(warning.querySelector('.cdx-message__content .wk-reading-retry.cdx-button'));
    assert.equal(warning.querySelector('a'),null);
    assert.ok(!panel().textContent.includes('Native Fixture A'));
    assert.ok(panel().querySelector('.wk-assessment-evaluation').hidden);
    assert.equal(panel().querySelector('.wk-assessment-progress').value,0);
    failB=false;
    const retry=warning.querySelector('.wk-reading-retry');
    retry.click();retry.click();
    await ready('Fixture B');
    assert.equal(panel().querySelector('.wk-reading-error'),null);
    btn(player.unknown).click();
    await ready('Fixture A');
    assert.equal(btn(player.founded).getAttribute('aria-pressed'),'true');
    assert.equal(panel().querySelector('.wk-assessment-progress').value,1);
    assert.deepEqual(marks(),['Fixture B'],'A completed zero-point evaluation is checked');
    assert.equal(sidebar().querySelector('ul'),proList);
    assert.ok(proRows.every((row,i)=>proList.children[i]===row));
    assert.equal(sidebar().querySelector('button[aria-label]').getAttribute('aria-label'),'Fixture B — '+player.completed);
    // Previous is actual navigation history: the jump back to A came from B.
    btn(player.previous).click();await ready('Fixture B');
    assert.equal(btn(player.unknown).getAttribute('aria-pressed'),'true');
    assert.equal(sidebar().querySelector('.wk-reading-siblings__completed[role="img"]').getAttribute('aria-label'),player.completed);
    btn(player.founded).click();
    assert.deepEqual(marks(),[],'Changing a completed choice to an incomplete one removes the check immediately');
    assert.equal(btn(player.next),undefined);
    btn(player.unknown).click();await ready('Fixture A');
    btn(player.important).click();await ready('Fixture C');
    assert.equal(sidebar().querySelector('.wk-reading-siblings__label').textContent,'Arguments « contre »');
    assert.deepEqual(Array.from(sidebar().querySelectorAll('.wk-reading-siblings__item'),n=>n.textContent),['Fixture C','Fixture D']);
    assert.ok(sidebar().querySelector('.wk-reading-siblings__list.is-con'));
    assert.notEqual(sidebar().querySelector('ul'),proList);
    assert.deepEqual(marks(),[]);
    choose('Fixture D').click();await ready('Fixture D');
    btn(player.unknown).click();await ready('Fixture C');
    assert.equal(panel().querySelector('.wk-assessment-progress').value,3);
    assert.deepEqual(marks(),['Fixture D']);
    assert.equal(panel().querySelector('.wk-assessment-share'),null);
    btn(player.unknown).click();
    assert.equal(heading(),player.summary);
    assert.equal(D.getElementById('wk-reading-left').hidden,true);
    assert.equal(sidebar().children.length,0);
    assert.equal(window.history.length,history);
    assert.equal(JSON.stringify(window.history.state),historyState);
    assert.equal(window.location.href,url);
    assert.equal(window.localStorage.length,0);assert.equal(window.sessionStorage.length,0);
    window.Wikidebates.wkCloseReadingMode();
    assert.equal(D.getElementById('wk-reading-left'),null);
    assert.equal(D.documentElement.classList.contains('wk-reading-left-in-vector'),false);
    assert.equal(D.getElementById('wk-reading-navbtn'),null);
});
}

test('hosted historical result uses the original strict thresholds, neutral ties and local detailed wording',async t=>{
    const env=await environment('<div id="host"></div>',{skin:'vector-2022'});
    t.after(env.close);
    const {window}=env,D=window.document,host=D.getElementById('host');
    const catalog=JSON.parse(fs.readFileSync(require('node:path').resolve(dir,'../../i18n/fr.json'),'utf8'));
    const m={};
    for(const [key,value] of Object.entries(catalog)){
        if(key.startsWith('wk-assessment-'))m[key.slice('wk-assessment-'.length)]=value;
        if(key.startsWith('wk-assessment-hosted-'))m[key.slice('wk-assessment-hosted-'.length)]=value;
    }
    const translate=(key,...params)=>{
        assert.ok(Object.hasOwn(catalog,'wk-assessment-hosted-'+key),key);
        return catalog['wk-assessment-hosted-'+key].replace(/\$([1-9]\d*)/g,(_,n)=>String(params[Number(n)-1]));
    };
    Object.assign(m,{banner:(s,n,total)=>s+' '+n+'/'+total,adviceIntro:m.adviceintro,noWeight:m.noweight,oneSide:m.oneside,notApplicable:m.notapplicable,
        hostedDetails:m.details,sideHeading:side=>translate('side',side),pointCount:n=>n+(n<=1?' point':' points'),history:(key,...params)=>translate('history-'+key,...params)});
    const player=load('assessment.js');
    function weights(total){
        const result=[];
        for(const n of [12,8,6,4,2,1])while(total>=n){result.push(n);total-=n;}
        return result.length?result:[0];
    }
    const choices={0:['unknown',null],1:['debatable','little'],2:['founded','little'],4:['founded','some'],6:['debatable','very'],8:['founded','important'],12:['founded','very']};
    function exercise(pro,con,expected,oneSide=false){
        let title='';
        const args=[['pro',weights(pro)],...oneSide?[]:[['con',weights(con)]]].flatMap(([side,list])=>list.map((weight,i)=>({id:side+'-'+i,side,label:'Argument '+side+' '+i,summary:'Fictitious content',justifications:[],objections:[],weight})));
        const data={schemaVersion:1,id:'fixture',type:'assessment',title:'Question fictive ?',prompt:'Question fictive ?',arguments:args.map(({weight,...a})=>a)};
        const click=key=>{
            const b=Array.from(host.querySelectorAll('button.wk-assessment-choice')).find(n=>n.textContent===m[key]&&!n.disabled);
            assert.ok(b,key);b.click();
        };
        player.mount(host,data,m,null,null,null,{hosted:true,setHeading:(label)=>{title=label;return true;}});
        for(const a of args){
            assert.equal(title,a.label);
            const [foundation,importance]=choices[a.weight];
            click(foundation);if(importance)click(importance);
        }
        assert.equal(title,m.summary);
        const summary=host.querySelector('.wk-assessment-summary');
        const result=summary.querySelector('.wk-assessment-history-result');
        const analysis=Array.from(summary.querySelectorAll('p')).find(n=>n.firstChild?.textContent===m.history('analysis'));
        if(expected==='zero'){
            assert.equal(result,null);assert.equal(analysis,undefined);
            assert.ok(summary.textContent.includes(m.history('zero')));
            assert.ok(!summary.textContent.includes(m.noWeight));
            assert.equal(summary.querySelector('.wk-assessment-share'),null);
            assert.ok(summary.textContent.includes("vous n'avez pas d'opinion sur cet argument."));
        }else if(oneSide){
            assert.equal(result,null);assert.equal(analysis,undefined);
            assert.ok(summary.textContent.includes(m.oneSide));
        }else{
            const leading=pro>con?'pour':'contre';
            const score=Math.round(Math.max(pro,con)/(pro+con)*100);
            if(expected==='tie'){
                assert.equal(result,null);
                assert.ok(!summary.textContent.includes(m.tie));
            }else assert.equal(result.textContent,m.history('result',leading,score));
            const arg=expected==='81'?data.title:expected==='61'?(leading==='pour'?'contre':'pour'):leading;
            assert.equal(analysis.textContent,m.history('analysis')+' '+m.history('analysis-'+expected,arg));
            assert.ok(summary.querySelector('.wk-assessment-share'));
        }
        if(pro+con>0){
            const share=summary.querySelector('.wk-assessment-share');
            assert.equal(share.style.getPropertyValue('--wk-assessment-pro-share'),100*pro/(pro+con)+'%');
            for(const [side,total] of [['pro',pro],['con',con]]){
                const label=share.querySelector('.wk-assessment-share-label.is-'+side);
                if(!total){assert.equal(label,null);continue;}
                assert.equal(label.textContent,Math.round(100*total/(pro+con))+' %');
                if(total===pro+con){
                    assert.equal(label.style.left,'50%');assert.equal(label.style.top,'50%');
                }else if(100*total/(pro+con)<=18){
                    assert.ok(label.classList.contains('wk-assessment-share-label--outside'));
                    assert.equal(label.style.top,'0%');
                }else assert.ok(!label.classList.contains('wk-assessment-share-label--outside'));
            }
        }
        assert.equal(summary.textContent.includes(m.rounding),oneSide);
        assert.ok(summary.querySelector('.wk-assessment-detail-row strong'));
        assert.ok(!summary.textContent.includes("'''"));
        assert.equal(summary.querySelectorAll('.wk-assessment-review-link').length,args.length);
        assert.equal(window.localStorage.length,0);assert.equal(window.sessionStorage.length,0);
    }
    for(const [pct,expected] of [[100,'91'],[91,'91'],[90,'81'],[81,'81'],[80,'71'],[71,'71'],[70,'61'],[61,'61'],[60,'51'],[51,'51'],[50,'tie']]){
        exercise(pct,100-pct,expected);
        if(pct!==50)exercise(100-pct,pct,expected);
    }
    exercise(125,124,'tie'); // Rounded tie, but not equal sums.
    exercise(1,240,'91'); // A nonzero sector whose historical label rounds to zero.
    exercise(240,1,'91');
    exercise(18,82,'81');exercise(82,18,'81');
    exercise(0,0,'zero');
    exercise(12,0,'oneSide',true);
});


test('shared assessment archives restore choices without consulting obsolete revision metadata',async t=>{
    const env=await environment('<div id="host"></div>',{skin:'vector-2022'});
    t.after(env.close);
    const {window}=env,D=window.document,host=D.getElementById('host');
    const data={schemaVersion:1,id:'fixture',type:'assessment',title:'Fixture',prompt:'Prompt',
        arguments:[{id:'a',side:'pro',label:'Fixture A',page:'Fixture A'}]};
    const m={founded:'Founded',unknown:'Unknown',important:'Important'};
    let callbacks,ready;
    const personal={attach(panel,definition,session){callbacks=session;return {};}};
    const reader={display(target,page,parents,onReady){ready=onReady;}};
    load('assessment.js').mount(host,data,m,reader,personal);
    ready({pageid:1,revid:1});
    callbacks.restore({rows:[{id:'a',foundation:'founded',importance:4}],revisions:[{id:'a',pageid:7,revid:2}]});
    ready({pageid:9,revid:99});
    assert.deepEqual(callbacks.snapshot(),{rows:[{id:'a',foundation:'founded',importance:4}],revisions:[]});
    callbacks.restore(callbacks.snapshot());
    ready({pageid:9,revid:100});
    assert.deepEqual(callbacks.snapshot().rows,[{id:'a',foundation:'founded',importance:4}]);
});


test('prepared assessment definitions are immutable and reused without sharing caller-owned mutations',()=>{
    const model=load('assessment-model.js');
    const original={schemaVersion:1,id:'fixture',type:'assessment',title:'Fixture',prompt:'Prompt',
        arguments:[{id:'a',side:'pro',label:'Fixture A',summary:'Content',justifications:['Reason'],objections:[]}]};
    const prepared=model.prepareDefinition(original);
    assert.notEqual(prepared,original);
    assert.ok(Object.isFrozen(prepared.arguments[0].justifications));
    assert.equal(model.prepareDefinition(prepared),prepared);
    const session=model.session(prepared);
    assert.equal(session.definition,prepared);
    original.arguments[0].justifications.push('Other');
    assert.deepEqual(session.definition.arguments[0].justifications,['Reason']);
    assert.throws(()=>session.definition.arguments.push({}));
    assert.equal(session.allComplete(),false);
    session.setFoundation('a','unknown');
    assert.equal(session.allComplete(),true);
    assert.equal(session.progress(),1);
    assert.equal(session.summary().totals.pro,0);
});


test('only the click loads the assessment engine and all its requested messages are declared',()=>{
    const manifest=JSON.parse(fs.readFileSync(path.resolve(dir,'../../extension.json'),'utf8')).ResourceModules;
    const launcher=manifest['ext.wikidebates.assessment.launch'],runtime=manifest['ext.wikidebates.assessment.runtime'];
    const dependencyClosure=(name,seen=new Set())=>{
        if(seen.has(name))return seen;
        seen.add(name);
        for(const dependency of manifest[name]?.dependencies||[])dependencyClosure(dependency,seen);
        return seen;
    };
    const early=dependencyClosure('ext.wikidebates.assessment.launch');
    for(const name of ['ext.wikidebates.assessment.runtime','ext.wikidebates.assessment.model','ext.wikidebates.assessment.player'])assert.ok(!early.has(name));
    const messageCalls=[];
    const catalog=JSON.parse(fs.readFileSync(path.resolve(dir,'../../i18n/en.json'),'utf8'));
    const fakeMw={message(key){messageCalls.push(key);assert.ok(runtime.messages.includes(key),'Missing runtime message: '+key);return {text:()=>catalog[key]};},util:{getUrl:()=>'/wiki/Advice'}};
    const engine=load('runtime.js').create(fakeMw,{});
    engine.player.banner('pro',1,2);
    engine.player.sideHeading('pro');
    engine.player.pointCount(4);
    for(const key of ['analysis','analysis-51','analysis-61','analysis-71','analysis-81','analysis-91','analysis-tie','detail-foundation','detail-importance','detail-unknown','result','zero'])engine.player.history(key);
    assert.deepEqual([...new Set(messageCalls)].sort(),runtime.messages);
    assert.equal(typeof engine.mount,'function');
});


test('native assessment reads skip detached and superseded requests before dispatch',async t=>{
    const env=await environment('<div data-wk-reading-activity><div id="obsolete"></div><div id="current"></div></div>');
    t.after(env.close);
    const {window,run}=env,D=window.document;
    run('modules/common/parse.js');
    run('modules/reading/core.js');
    const WK=window.Wikidebates,requests=[],rendered=[],ready=[];
    WK.wkReadingLoadActivityFragment=page=>{requests.push(page);return Promise.resolve({title:page,html:'<h2 id="Summary">Fixture</h2>'});};
    WK.wkReadingRenderActivityFragment=(target,result)=>{rendered.push(result.title);return true;};
    const reader=load('native-reader.js').createReader(window.mw,D,{loading:'Loading',error:'Error',retry:'Retry'});
    const obsolete=D.getElementById('obsolete'),current=D.getElementById('current');
    reader.display(obsolete,'Detached',[],()=>ready.push('Detached'));
    obsolete.remove();
    reader.display(current,'Superseded',[],()=>ready.push('Superseded'));
    reader.display(current,'Current',[],()=>ready.push('Current'));
    await waitFor(()=>ready.length===1);
    assert.deepEqual(requests,['Current']);
    assert.deepEqual(rendered,['Current']);
    assert.deepEqual(ready,['Current']);
    assert.equal(current.hasAttribute('aria-busy'),false);
});


test('assessment launcher subscribes to the common content dispatcher without loading runtime',async t=>{
    const article='<div id="bodyContent"><main id="mw-content-text"><div class="mw-parser-output">'+
        '<h2 class="wk-icon-selfeval">Testez-vous</h2><div class="boite-info navigation-not-searchable noprint">'+
        '<div class="wk-btn wk-auto-id"><a href="/wiki/Legacy_(ID)"><span class="wk-btn__label">Start</span></a></div>'+
        '</div><div id="Argument_map" class="wk-arg-map--top"></div></div></main></div>';
    const env=await environment(article+'<aside><h2 class="wk-icon-selfeval">Unrelated</h2></aside>',{
        wgWikidebatesDebateAssessment:true,wgAction:'view',wgRevisionId:9,wgCurRevisionId:9,wgArticleId:8,wgTitle:'Fixture debate',wgArticlePath:'/wiki/$1'
    });
    t.after(env.close);
    const {window,loads}=env,D=window.document;
    window.mw.message=key=>({text:()=>key});
    window.mw.util.wikiScript=()=>'/w/index.php';
    const calls=[];
    window.mw.loader.using=names=>{calls.push(names);return env.$.Deferred().resolve().promise();};
    const observed=[];
    window.Wikidebates.wkBindContentScan(root=>observed.push(root));
    await waitFor(()=>observed.length===1);
    new Function('require','mw','document',fs.readFileSync(path.join(dir,'init.js'),'utf8'))(
        name=>load(name.replace('./','')),window.mw,D);
    await waitFor(()=>D.querySelector('.wk-assessment-start'));
    const button=D.querySelector('.wk-assessment-start');
    assert.equal(button.textContent,'➜Start');
    assert.equal(button.title,'wk-assessment-debate-start','A cached placeholder without a title uses the existing translated launcher message');
    assert.equal(D.querySelector('.wk-auto-id'),null);
    assert.deepEqual(observed,[D],'Registering launcher does not rescan existing subscribers');
    const root=D.getElementById('mw-content-text');
    window.mw.hook('wikipage.content').fire(env.$(root.firstElementChild));
    window.mw.hook('wikipage.content').fire(env.$(root));
    await waitFor(()=>observed.length===2);
    assert.equal(observed[1],root);
    assert.equal(D.querySelector('.wk-assessment-start'),button);
    assert.equal(D.querySelectorAll('.wk-assessment-start').length,1);
    assert.deepEqual(calls,[]);
    assert.deepEqual(loads,[]);
});
