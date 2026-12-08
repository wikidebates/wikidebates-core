const assert = require('node:assert/strict');
const test = require('node:test');
const { environment } = require('./fixture.cjs');

for (const skin of ['vector-2022','minerva']) {
    test(skin + ': assessment shares native request cache and rechecks revision after 60 seconds', async t => {
        const env = await environment('<button id="open">Open</button><div id="bodyContent"></div>', {
            skin, wgWikidebatesReadingFragments:true
        });
        t.after(env.close);
        const {window,$,run} = env, D=window.document;
        window.scrollTo=()=>{};
        let requests=[], now=1000, rev=21, source='fragment-cache';
        window.Date.now=()=>now;
        window.mw.Api=function(){
            this.get=params=>{
                requests.push({...params});
                return $.Deferred().resolve({wikidebatesreading:{
                    html:source==='deferred-no-html'?'':'<h2 id="Summary">Fixture '+rev+'</h2>',
                    title:params.page,pageid:11,revid:rev,source
                }}).promise();
            };
        };
        run('modules/common/parse.js');
        run('modules/reading/core.js');
        run('modules/reading/ui.'+(skin==='minerva'?'minerva':'vector')+'.js');
        const WK=window.Wikidebates;
        await assert.rejects(WK.wkReadingLoadActivityFragment('Fictitious argument'),/unavailable/);
        const params={action:'parse',formatversion:2,page:'Fictitious argument',prop:'text',usearticle:1,uselang:'fr',redirects:1,useskin:skin==='minerva'?'minerva':'vector'};
        // An ordinary read filled the existing shared response cache.
        await WK.wkParsePage(params);
        assert.equal(requests.length,1);
        assert.equal(WK.wkOpenReadingActivity({title:'Fictitious activity',mount(){}}),true);
        let first=await WK.wkReadingLoadActivityFragment(params.page);
        assert.equal(first.revid,21);
        assert.equal(requests.length,1);
        assert.equal(requests[0].action,'wikidebatesreading');
        assert.equal(requests[0].useskin,params.useskin);
        assert.deepEqual(Object.keys(requests[0]).sort(),['action','formatversion','page','uselang','useskin']);
        rev=22;now+=59999;
        assert.equal((await WK.wkReadingLoadActivityFragment(params.page)).revid,21);
        assert.equal(requests.length,1);
        now+=1;
        const second=await WK.wkReadingLoadActivityFragment(params.page);
        assert.equal(second.revid,22);
        assert.equal(requests.length,2);
        // No second response cache: ordinary read sees the same refreshed response.
        assert.equal((await WK.wkParsePage(params)).reading.revid,22);
        assert.equal(requests.length,2);
        const content=D.getElementById('wk-reading-content');
        const descriptor=Object.getOwnPropertyDescriptor(window.Element.prototype,'innerHTML');
        let parses=0;
        Object.defineProperty(window.Element.prototype,'innerHTML',{...descriptor,set(value){parses++;descriptor.set.call(this,value);}});
        try{
            const previous=content.innerHTML;
            assert.equal(WK.wkReadingRenderActivityFragment(content,'<p>Invalid fragment</p>',true),false);
            assert.equal(content.innerHTML,previous,'Validation must happen before any live insertion');
            parses=0;
            assert.equal(WK.wkReadingRenderActivityFragment(content,second.html,true),true);
            assert.equal(parses,1,'The validated native fragment is parsed exactly once');
        }finally{Object.defineProperty(window.Element.prototype,'innerHTML',descriptor);}
        assert.match(content.textContent,/Fixture 22/);
        source='deferred-no-html';
        await assert.rejects(WK.wkReadingLoadActivityFragment(params.page,true),/cache-miss/);
        source='fragment-cache';rev=23;
        assert.equal((await WK.wkReadingLoadActivityFragment(params.page,true)).revid,23);
        assert.equal(requests.length,4);
        WK.wkCloseReadingMode();
        await assert.rejects(WK.wkReadingLoadActivityFragment(params.page),/unavailable/);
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
        assert.deepEqual(await speculative,await foreground);
        assert.equal((await WK.wkReadingLoadActivityFragment('Next argument')).revid,21);
        assert.equal(requests.length,1);
        connection.saveData=true;
        const mandatory=WK.wkReadingLoadActivityFragment('Another argument');
        assert.equal(requests.length,2,'Data saver suppresses speculation, not an actual read');
        release();await mandatory;
        WK.wkCloseReadingMode();
    });
}
