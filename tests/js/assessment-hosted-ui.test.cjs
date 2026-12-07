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
async function waitFor(fn){
    for(let i=0;i<80;i++){if(fn())return;await new Promise(r=>setTimeout(r,10));}
    assert.fail('Timed out waiting for fixture state');
}
for(const skin of ['vector-2022','minerva']){
    test(skin+': hosted debate uses native panel, buttons, edits and resumes private state',async t=>{
        const markup='<div id="bodyContent"><main id="root"><div class="mw-parser-output"><h2 class="wk-icon-selfeval">Testez-vous</h2>'+
            '<div class="boite-info navigation-not-searchable noprint"><p>Original message</p>'+
            (skin==='minerva'?'<div class="wk-assessment-start-placeholder"><span class="wk-btn__label">Start</span></div>':'<div class="wk-btn wk-auto-id"><a href="/wiki/Legacy"><span class="wk-btn__label">Start</span></a></div>')+'</div>'+
            '<div id="Argument_map" class="wk-arg-map--top"></div>'+
            '<ul class="argument-list is-pro"><li id="Pro_argument_1" class="argument level-1"><div class="argument-title"><a href="/wiki/Fictitious_A">Fixture A</a></div></li></ul>'+
            '<ul class="argument-list is-con"><li id="Con_argument_1" class="argument level-1"><div class="argument-title"><a href="/wiki/Fictitious_B">Fixture B</a></div></li></ul></div></main></div>';
        const env=await environment(markup,{skin,wgWikidebatesReadingFragments:true});
        t.after(env.close);
        const {window,$,run}=env,D=window.document;
        window.scrollTo=()=>{};
        const requests=[];
        let releaseFirst;
        window.mw.Api=function(){this.get=params=>{
            requests.push({...params});
            const deferred=$.Deferred();
            const response={wikidebatesreading:{
                title:params.page,pageid:params.page.endsWith('A')?11:12,revid:21,source:'fragment-cache',
                html:'<h2 id="Summary">Native '+params.page+'</h2><span class="wk-adddata-link"><a href="/wiki/Special:AddData/Fictitious">Add data</a></span><ul class="argument-list is-pro"><li class="argument level-1"><div class="argument-title"><a href="/wiki/Fictitious_child">Child</a><a class="bouton-modifier" href="/w/index.php?title=Fictitious_child&amp;action=edit">Modify</a></div></li></ul>'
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
        const m={start:'Start',resume:'Resume',notice:'Private',unavailable:'Unavailable',prompt:'Prompt',title:'Private assessment',error:'Error',adviceIconUrl:'/wiki/Special:FilePath/Conseil.svg',duration:(min,max)=>`Estimated ${min}–${max} min`};
        const catalog=JSON.parse(fs.readFileSync(path.resolve(dir,'../../i18n/en.json'),'utf8'));
        const player={};
        for(const [key,value] of Object.entries(catalog)){
            if(key.startsWith('wk-assessment-'))player[key.slice('wk-assessment-'.length)]=value;
            if(key.startsWith('wk-assessment-hosted-'))player[key.slice('wk-assessment-hosted-'.length)]=value;
        }
        Object.assign(player,{banner:(s,n,total)=>s+' '+n+' of '+total,adviceIntro:player.adviceintro,noWeight:player.noweight,oneSide:player.oneside,notApplicable:player.notapplicable,hostedDetails:'Detailed results',sideHeading:side=>'Arguments '+side,pointCount:n=>n+' points'});
        const data={origin:window.location.origin,base:window.location.href,indexPath:'/w/index.php',articlePath:'/wiki/$1',pageId:8,title:'Fictitious debate'};
        const root=D.getElementById('root'),block=launch.attach(root,data,m,player,reader,window.mw);
        const opener=block.querySelector('button');
        assert.ok(opener);assert.ok(opener.classList.contains('cdx-button'));assert.equal(opener.getAttribute('aria-label'),'Start');assert.equal(requests.length,0);
        const estimate=block.querySelector('.wk-assessment-duration');
        assert.equal(estimate.textContent,'Estimated 2–6 min');
        assert.equal(estimate.hidden,false);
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
        assert.ok(panel().querySelector('.wk-assessment-banner.bandeau-en-tete.wk-icon-selfeval'));
        assert.ok(heading().matches('.wk-icon-argument.is-pro'));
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
        assert.ok(!panel().textContent.includes('Fictitious debate'));
        assert.ok(!panel().textContent.includes('Private assessment'));
        assert.ok(panel().querySelector('.wde-assessment-actions').hidden);
        assert.ok(btn(player.previous).hidden);
        assert.ok(btn(player.next).hidden);
        assert.ok(btn(player.reset).hidden);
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
        assert.equal(panel().querySelector('.wk-assessment-advice-disclosure').open,true);
        assert.equal(btn(player.undo).hidden,true);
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
        assert.equal(btn(player.undo).hidden,false);
        assert.equal(progress().value,0);
        assert.equal(btn(player.founded).getAttribute('aria-pressed'),'true');
        assert.equal(panel().querySelector('.wde-assessment-actions').hidden,false);
        assert.equal(btn(player.reset).hidden,false);
        assert.ok(btn(player.reset).classList.contains('cdx-button--weight-quiet'));
        assert.ok(!btn(player.reset).classList.contains('cdx-button--action-destructive'));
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
        assert.ok(nextHeading.matches('.wk-icon-argument.is-con:not(.is-pro)'));
        assert.ok(panel().querySelector('.wk-reading-panel').matches('.is-con:not(.is-pro)'));
        assert.equal(D.activeElement,nextHeading);
        assert.equal(scroller.scrollTop,0);
        assert.ok(panel().querySelector('.wk-assessment-evaluation').hidden);
        await waitFor(()=>panel().textContent.includes('Native Fictitious B')&&!btn(player.unknown).disabled);
        assert.equal(panel().querySelector('.wk-assessment-evaluation').hidden,false);
        assert.equal(requests.length,2);
        assert.equal(progress().value,1);
        // Undo returns to the preceding argument and restores only the last
        // change (the foundation is retained, the importance is not).
        btn(player.undo).click();
        await waitFor(()=>heading().textContent==='Fixture A'&&!btn(player.important).disabled);
        assert.equal(btn(player.founded).getAttribute('aria-pressed'),'true');
        assert.equal(btn(player.important).getAttribute('aria-pressed'),'false');
        assert.equal(progress().value,0);
        assert.equal(btn(player.undo).hidden,true);
        assert.equal(panel().querySelector('.wk-assessment-advice-disclosure').open,false);
        btn(player.important).click();
        await waitFor(()=>heading().textContent==='Fixture B'&&!btn(player.unknown).disabled);
        assert.equal(progress().value,1);
        assert.equal(requests.length,2);
        btn(player.previous).click();
        await waitFor(()=>panel().textContent.includes('Native Fictitious A')&&!btn(player.founded).disabled);
        assert.equal(btn(player.founded).getAttribute('aria-pressed'),'true');
        assert.equal(btn(player.important).getAttribute('aria-pressed'),'true');
        if(skin==='vector-2022'){
            panel().querySelector('.wk-reading-panel').click();
            assert.ok(panel(),'Click inside must not close');
            panel().click();
            assert.ok(panel(),'The reading root is inside, as in ordinary reading');
            const outside=new window.MouseEvent('click',{bubbles:true,cancelable:true});
            assert.equal(opener.dispatchEvent(outside),false,'Outside click closes without activating the underlying button');
        }else window.Wikidebates.wkCloseReadingMode();
        assert.equal(panel(),null);assert.equal(D.activeElement,opener);assert.equal(opener.querySelector('.wk-btn__label').textContent,'Resume');assert.equal(opener.getAttribute('aria-label'),'Resume');
        assert.equal(estimate.hidden,true);
        await open();
        assert.equal(heading().textContent,'Fixture A');
        assert.equal(progress().value,1);
        assert.equal(btn(player.important).getAttribute('aria-pressed'),'true');
        btn(player.next).click();
        await waitFor(()=>panel().textContent.includes('Native Fictitious B')&&!btn(player.unknown).disabled);
        btn(player.unknown).click();
        assert.match(panel().textContent,/100 %/);
        assert.ok(panel().querySelector('.wk-assessment-share'));
        assert.equal(btn(player.undo).hidden,false);
        // Undo also works after the final answer has opened the summary.
        btn(player.undo).click();
        await waitFor(()=>heading().textContent==='Fixture B'&&!btn(player.unknown).disabled);
        assert.equal(btn(player.unknown).getAttribute('aria-pressed'),'false');
        assert.equal(progress().value,1);
        btn(player.unknown).click();
        assert.ok(panel().querySelector('.wk-assessment-share'));
        const summaryTitle=heading();
        assert.equal(summaryTitle.textContent,player.summary);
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
        assert.match(panel().querySelector('.wk-assessment-detail-points').textContent,/8 points/);
        assert.ok(panel().querySelector('.wk-assessment-review-link.cdx-button.cdx-button--weight-quiet'));
        assert.equal(btn(player.back),undefined,'No restart link on the hosted summary');
        btn('Fixture A').click();
        await waitFor(()=>btn(player.results)&&!btn(player.results).disabled);
        assert.equal(heading().textContent,'Fixture A');
        btn(player.results).click();
        assert.equal(heading().textContent,player.summary);
        btn('Fixture A').click();
        await waitFor(()=>btn(player.unknown)&&!btn(player.unknown).disabled);
        btn(player.unknown).click();
        assert.equal(heading().textContent,player.summary,'A revised choice returns directly to the summary');
        assert.ok(panel().textContent.includes(player.noWeight));
        assert.ok(Array.from(panel().querySelectorAll('strong')).some(x=>x.textContent.includes('foundation coefficient')));
        assert.equal(requests.length,2);
        for(const request of requests)assert.deepEqual(Object.keys(request).sort(),['action','formatversion','page','uselang','useskin']);
        assert.equal(D.querySelectorAll('#wk-reading-mode').length,1);
        assert.equal(window.localStorage.length,0);assert.equal(window.sessionStorage.length,0);
        window.Wikidebates.wkCloseReadingMode();
        assert.equal(panel(),null);
    });
}
