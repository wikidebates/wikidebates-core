const assert = require('node:assert/strict');
const test = require('node:test');
const { environment, tick } = require('./fixture.cjs');

async function waitFor(predicate){
    for(let i=0;i<100;i++){if(predicate())return;await tick();}
    assert.ok(predicate(),'Expected reading state was reached');
}

for (const skin of ['vector-2022','minerva']) {
    test(skin + ': ordinary reading and assessment retain the same displayed fragments without a local expiry', async t => {
        const env = await environment('<button id="open">Open</button><div id="bodyContent"></div>', {
            skin, wgWikidebatesReadingFragments:true
        });
        t.after(env.close);
        const {window,$,run} = env, D=window.document;
        window.scrollTo=()=>{};
        const requests=[];
        let now=1000,rev=21,source='fragment-cache',htmlOverride=null;
        window.Date.now=()=>now;
        window.mw.Api=function(){
            this.get=params=>{
                requests.push({...params});
                return $.Deferred().resolve({wikidebatesreading:{
                    html:source==='deferred-no-html'?'':htmlOverride??'<h2 id="Summary">Fixture '+rev+'</h2>',
                    title:params.page,pageid:11,revid:rev,source
                }}).promise();
            };
        };
        run('modules/common/parse.js');
        run('modules/reading/core.js');
        run('modules/reading/ui.'+(skin==='minerva'?'minerva':'vector')+'.js');
        const WK=window.Wikidebates;
        const params=page=>WK.wkReadingBuildParseRequestParams(page);
        const key=page=>WK.wkPageParseCache.key(params(page));
        const firstPage='Fictitious argument',secondPage='Second argument';
        const content=()=>D.getElementById('wk-reading-content');
        async function openOrdinary(page){
            WK.wkOpenReadingModeFromPageTitle(page,[{page:'',title:'Debate'},{page,title:page,type:'pour'}],{history:false});
            await waitFor(()=>content()&&!content().hasAttribute('aria-busy'));
        }
        async function close(){
            WK.wkCloseReadingMode();
            await waitFor(()=>!WK.WK_READING.state._wkHistorySkipNextPop);
        }
        const openActivity=()=>assert.equal(WK.wkOpenReadingActivity({title:'Fictitious activity',mount(){}}),true);
        async function display(page,retry=false){
            const entry=await WK.wkReadingLoadActivityFragment(page,retry);
            assert.equal(WK.wkReadingRenderActivityFragment(content(),entry,true),true);
            return entry;
        }

        await assert.rejects(WK.wkReadingLoadActivityFragment(firstPage),/unavailable/);
        await openOrdinary(firstPage);
        assert.match(content().textContent,/Fixture 21/);
        assert.equal(WK.wkReadingCacheDiagnostics.snapshot().fragments.entries,1);
        assert.equal(requests.length,1);
        assert.equal(requests[0].action,'wikidebatesreading');
        assert.equal(requests[0].useskin,skin==='minerva'?'minerva':'vector');
        assert.deepEqual(Object.keys(requests[0]).sort(),['action','formatversion','page','uselang','useskin']);
        await close();
        openActivity();
        now+=60001;rev=22;
        const first=await display(firstPage);
        assert.equal(first.revid,21);
        assert.match(content().textContent,/Fixture 21/);
        assert.equal(requests.length,1,'Ordinary fragment is reused in assessment even after 60 seconds');
        assert.ok(Object.isFrozen(first));

        const second=await WK.wkReadingLoadActivityFragment(secondPage);
        assert.equal(second.revid,22);
        assert.equal(WK.wkReadingCacheDiagnostics.snapshot().fragments.entries,1,'A fetched but undisplayed record stays in the response LRU');
        const descriptor=Object.getOwnPropertyDescriptor(window.Element.prototype,'innerHTML');
        let parses=0;
        Object.defineProperty(window.Element.prototype,'innerHTML',{...descriptor,set(value){parses++;descriptor.set.call(this,value);}});
        try{
            const previous=content().innerHTML;
            assert.equal(WK.wkReadingRenderActivityFragment(content(),'<p>Invalid fragment</p>',true),false);
            assert.equal(content().innerHTML,previous,'Validation must happen before any live insertion');
            assert.equal(WK.wkReadingRenderActivityFragment(content(),{...second},true),false,'An arbitrary record cannot enter the shared store');
            parses=0;
            assert.equal(WK.wkReadingRenderActivityFragment(content(),second,true),true);
            assert.equal(parses,1,'The validated native fragment is parsed exactly once');
        }finally{Object.defineProperty(window.Element.prototype,'innerHTML',descriptor);}
        assert.match(content().textContent,/Fixture 22/);
        assert.equal(WK.wkReadingCacheDiagnostics.snapshot().fragments.entries,2);

        // Visit more arguments than the response LRU can hold. The common
        // fragment store, not a second assessment-specific cache, retains them.
        for(let i=0;i<51;i++)await display('Additional argument '+i);
        const before=WK.wkReadingCacheDiagnostics.snapshot();
        assert.equal(before.fragments.entries,53);
        assert.equal(before.responses.entries,50);
        assert.equal(WK.wkPageParseCache.state(key(firstPage)),'network');
        assert.equal(WK.wkPageParseCache.state(key(secondPage)),'network');
        const count=requests.length;
        now+=3600000;rev=23;
        WK.wkReadingCacheDiagnostics.start();
        assert.equal(await display(firstPage),first);
        assert.equal(await display(secondPage),second);
        assert.equal(requests.length,count,'Both displayed fragments survive response eviction and arbitrary elapsed time');
        assert.equal(WK.wkReadingCacheDiagnostics.stop().measurement.sources.fragment.count,2);
        // An already displayed next argument does not generate a prefetch.
        await WK.wkReadingLoadActivityFragment(firstPage,false,true);
        assert.equal(requests.length,count);

        await close();
        await openOrdinary(secondPage);
        assert.match(content().textContent,/Fixture 22/);
        assert.equal(requests.length,count,'Assessment fragment is reused by ordinary reading after response eviction');
        await close();
        openActivity();
        source='deferred-no-html';
        await assert.rejects(WK.wkReadingLoadActivityFragment(firstPage,true),/cache-miss/);
        assert.equal(WK.wkReadingCachedFragment(key(firstPage)),'','Retry removes only its previous fragment');
        assert.equal(await display(secondPage),second,'Retry does not disturb another displayed argument');
        source='fragment-cache';
        assert.equal((await display(firstPage,true)).revid,23);
        assert.equal(requests.length,count+2);

        htmlOverride='<p>Missing summary</p>';
        const invalid=await WK.wkReadingLoadActivityFragment('Invalid argument');
        assert.equal(WK.wkReadingRenderActivityFragment(content(),invalid,true),false);
        assert.equal(WK.wkReadingCachedFragment(key('Invalid argument')),'','A fragment rejected by the renderer is not promoted');
        htmlOverride=null;
        await display('Invalid argument',true);
        assert.match(content().textContent,/Fixture 23/);
        await close();
        await assert.rejects(WK.wkReadingLoadActivityFragment(firstPage),/unavailable/);
        assert.equal(window.localStorage.length,0);
        assert.equal(window.sessionStorage.length,0);
    });

    test(skin + ': shared fragments preserve the assessment native-response checks', async t => {
        const env=await environment('<div id="bodyContent"></div>',{skin,wgWikidebatesReadingFragments:true});
        t.after(env.close);
        const {window,$,run}=env,D=window.document;
        window.scrollTo=()=>{};
        let requests=0,native=false;
        window.mw.Api=function(){this.get=params=>{
            requests++;
            return $.Deferred().resolve({wikidebatesreading:{
                html:'<h2 id="Summary">Fixture</h2>',
                ...(native?{title:params.page,pageid:1,revid:2,source:'fragment-cache'}:{})
            }}).promise();
        };};
        run('modules/common/parse.js');
        run('modules/reading/core.js');
        run('modules/reading/ui.'+(skin==='minerva'?'minerva':'vector')+'.js');
        const WK=window.Wikidebates,page='Legacy fragment';
        WK.wkOpenReadingModeFromPageTitle(page,[{page,title:page,type:'pour'}],{history:false});
        await waitFor(()=>D.getElementById('wk-reading-content')&&!D.getElementById('wk-reading-content').hasAttribute('aria-busy'));
        assert.match(D.getElementById('wk-reading-content').textContent,/Fixture/);
        WK.wkCloseReadingMode();
        assert.equal(WK.wkOpenReadingActivity({title:'Fixture',mount(){}}),true);
        await assert.rejects(WK.wkReadingLoadActivityFragment(page),/invalid-reading-response/);
        assert.equal(requests,1,'Existing response is not repeatedly downloaded, nor accepted as native');
        native=true;
        const result=await WK.wkReadingLoadActivityFragment(page,true);
        assert.equal(WK.wkReadingRenderActivityFragment(D.getElementById('wk-reading-content'),result,true),true);
        assert.equal(requests,2);
        assert.equal(await WK.wkReadingLoadActivityFragment(page),result);
        WK.wkCloseReadingMode();
    });

    test(skin + ': native reader expands only MobileFrontend page scaffolding and retains native controls', async t => {
        const env = await environment('<button id="open">Open</button><div id="bodyContent"><section id="mf-section-1" class="mf-section-1 collapsible-block" hidden><p>Unchanged article</p></section></div>', {
            skin, wgWikidebatesReadingFragments:true
        });
        t.after(env.close);
        const {window,run} = env, D=window.document;
        window.scrollTo=()=>{};
        run('modules/common/parse.js');
        run('modules/reading/core.js');
        run('modules/reading/ui.'+(skin==='minerva'?'minerva':'vector')+'.js');
        const WK=window.Wikidebates;
        const fragment='<h2 id="Summary" class="section-heading wk-icon-summary" onclick="mfTempOpenSection(1)"><span class="indicator mf-icon mf-icon-expand"></span>Summary</h2>'+
            '<section id="mf-section-1" class="mf-section-1 collapsible-block" hidden style="display:none">'+
            '<div class="argument-summary">Visible native summary</div><span class="mw-editsection"><a href="/w/index.php?title=Fictitious&amp;action=edit">Edit</a></span>'+
            '<div hidden class="fixture-author-hidden">Author-hidden content</div><div class="reference"><a href="#cite_note-1">1</a></div></section>'+
            '<div class="mw-heading mw-heading2 section-heading" onclick="mfTempOpenSection(2)"><span class="indicator mf-icon"></span><h2 id="Justifications">Justifications</h2></div>'+
            '<section id="mf-section-2" class="mf-section-2 collapsible-block"><div class="argument-title"><a href="/wiki/Fictitious">Child</a></div><div id="cite_note-1">Reference</div></section>';
        assert.equal(WK.wkOpenReadingActivity({title:'Fictitious activity',mount(){}}),true);
        const content=D.getElementById('wk-reading-content');
        assert.equal(WK.wkReadingRenderActivityFragment(content,fragment),true);
        assert.equal(content.querySelectorAll('[id^="mf-section-"]').length,0);
        const summary=content.querySelector('.argument-summary');
        assert.equal(summary.textContent,'Visible native summary');
        assert.equal(summary.closest('[hidden],.collapsible-block'),null);
        assert.ok(content.querySelector('.fixture-author-hidden').hidden);
        assert.equal(content.querySelector('#Summary').getAttribute('onclick'),null);
        assert.ok(content.querySelector('#Summary').classList.contains('wk-icon-summary'));
        assert.equal(content.querySelectorAll('.section-heading,.indicator.mf-icon').length,0);
        assert.equal(content.querySelector('.mw-editsection a').target,'_blank');
        assert.equal(content.querySelector('.reference a').getAttribute('href'),'#cite_note-1');
        assert.ok(content.querySelector('#cite_note-1'));
        WK.wkCloseReadingMode();
        assert.equal(D.getElementById('mf-section-1').hidden,true);
        assert.equal(D.getElementById('mf-section-1').textContent,'Unchanged article');
    });

}

for(const skin of ['vector-2022','minerva']){
    test(skin+': next argument prefetch shares the in-flight response and obeys data saving',async t=>{
        const env=await environment('<div id="bodyContent"></div>',{skin,wgWikidebatesReadingFragments:true});
        t.after(env.close);
        const {window,$,run}=env;
        window.scrollTo=()=>{};
        const requests=[];
        const connection={saveData:true,effectiveType:'4g'};
        Object.defineProperty(window.navigator,'connection',{value:connection,configurable:true});
        let release;
        window.mw.Api=function(){this.get=params=>{
            requests.push({...params});const deferred=$.Deferred();
            release=()=>deferred.resolve({wikidebatesreading:{
                title:params.page,pageid:11,revid:21,source:'fragment-cache',html:'<h2 id="Summary">Fixture</h2>'
            }});
            return deferred.promise();
        };};
        run('modules/common/parse.js');
        run('modules/reading/core.js');
        run('modules/reading/ui.'+(skin==='minerva'?'minerva':'vector')+'.js');
        const WK=window.Wikidebates;
        assert.equal(WK.wkOpenReadingActivity({title:'Fixture',mount(){}}),true);
        assert.equal(await WK.wkReadingLoadActivityFragment('Next argument',false,true),null);
        assert.equal(requests.length,0);
        connection.saveData=false;connection.effectiveType='2g';
        assert.equal(await WK.wkReadingLoadActivityFragment('Next argument',false,true),null);
        assert.equal(requests.length,0);
        connection.effectiveType='4g';
        const speculative=WK.wkReadingLoadActivityFragment('Next argument',false,true);
        const foreground=WK.wkReadingLoadActivityFragment('Next argument',false);
        assert.equal(requests.length,1);
        assert.equal(requests[0].useskin,skin==='minerva'?'minerva':'vector');
        release();
        const prefetched=await speculative,opened=await foreground;
        assert.deepEqual(prefetched,opened);
        assert.equal(WK.wkReadingCacheDiagnostics.snapshot().fragments.entries,0,'Speculation cannot grow the fragment store');
        assert.equal(WK.wkReadingRenderActivityFragment(window.document.getElementById('wk-reading-content'),opened,true),true);
        assert.equal(WK.wkReadingCacheDiagnostics.snapshot().fragments.entries,1);
        assert.equal(await WK.wkReadingLoadActivityFragment('Next argument'),opened);
        assert.equal((await WK.wkReadingLoadActivityFragment('Next argument')).revid,21);
        assert.equal(requests.length,1);
        connection.saveData=true;
        const mandatory=WK.wkReadingLoadActivityFragment('Another argument');
        assert.equal(requests.length,2,'Data saver suppresses speculation, not an actual read');
        release();await mandatory;
        WK.wkCloseReadingMode();
    });
}
