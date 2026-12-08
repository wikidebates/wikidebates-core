'use strict';
const {importanceValues,importanceKeys}=require('ext.wikidebates.assessment.model');
const {renderChart}=require('./assessment-chart.js');
// One set of handlers for the whole summary, including its reused nodes.
function bindSummaryReview(body,onReview){
    function actionFor(event){
        if(!body.isConnected||!body.classList.contains('wk-assessment-summary'))return null;
        const action=event.target?.closest?.('.wk-assessment-review-link');
        return action&&body.contains(action)?action:null;
    }
    function review(action){
        const row=action.closest('[data-wk-assessment-argument]');
        if(row&&body.contains(row))onReview(row.dataset.wkAssessmentArgument,action);
    }
    body.addEventListener('click',event=>{
        const action=actionFor(event);
        if(action)review(action);
    });
    body.addEventListener('keydown',event=>{
        if(event.key!=='Enter'&&event.key!==' ')return;
        const action=actionFor(event);
        if(!action)return;
        event.preventDefault();
        if(event.key==='Enter'&&!event.repeat)review(action);
    });
    body.addEventListener('keyup',event=>{
        if(event.key!==' ')return;
        const action=actionFor(event);
        if(action){event.preventDefault();review(action);}
    });
}
function renderSummaryBody({body,result,data,m,hosted,oneSide,controls}){
    const {el,emphasis,sideClass}=controls,d=body.ownerDocument;
    const historical=hosted&&typeof m.history==='function';
    if(hosted){
        if(!historical||oneSide)body.append(el('p',m.weights));
        const chart=renderChart(result,m,el);
        if(chart)body.append(chart);
    }
    if(oneSide)body.append(el('p',m.oneSide));
    for(const side of ['pro','con']){
        const value=result.totals[side],pct=result.percentages;
        if(!historical||oneSide){
            const count=hosted?m.pointCount(value):value+' '+m.points.toLowerCase();
            const label=el('p',m[side]+' : '+count+(pct?' ('+pct[side]+' %)':''));
            if(hosted&&pct)label.className='wk-assessment-result wk-assessment-result--'+side;
            body.append(label);
        }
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
        const li=el('li');
        const importanceLabel=row.importance===null?m.notApplicable:m[importanceKeys[importanceValues.indexOf(row.importance)]];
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
            if(historical){
                content.append(action,d.createTextNode('\u00a0: '));
                const description=emphasis('span',row.foundation==='unknown'?m.history('detail-unknown'):
                    m.history('detail-foundation',m[row.foundation].toLowerCase()));
                content.append(description);
                if(row.importance!==null)content.append(emphasis('span',m.history('detail-importance',
                    importanceLabel.toLowerCase())));
                else content.append(d.createTextNode('.'));
            }else{
                content.append(action,d.createTextNode(' — '),el('strong',m[row.foundation]));
                if(row.importance!==null){
                    content.append(d.createTextNode(' · '),el('strong',importanceLabel));
                }
            }
            const score=el('div');score.className='wk-assessment-detail-points';
            if(row.weight>0){
                const marks=el('span');marks.className='wk-assessment-point-marks';marks.setAttribute('aria-hidden','true');
                for(let n=0;n<row.weight;n++){
                    const mark=sideClass(el('span'),row.side);mark.classList.add('wk-assessment-point-mark','mw-no-invert');marks.append(mark);
                }
                score.append(marks);
            }
            score.append(el('span',m.pointCount(row.weight)));
            li.append(content,score);
        }else li.textContent=data.arguments[i].label+' — '+m[row.foundation]+'; '+m.importance+' : '+importanceLabel+'; '+m.points+' : '+row.weight;
        return li;
    };
    if(hosted){
        const groups={pro:[],con:[]};
        result.rows.forEach((row,i)=>groups[row.side].push({row,i}));
        for(const side of ['pro','con']){
            const rows=groups[side].sort((a,b)=>b.row.weight-a.row.weight);
            if(!rows.length)continue;
            const list=el('ol');list.className='wk-assessment-detail-list';
            rows.forEach(({row,i})=>list.append(details(row,i)));
            body.append(sideClass(el('h3',m.sideHeading(m[side].toLowerCase())),side),list);
        }
    }else{
        const ul=el('ul');result.rows.forEach((row,i)=>ul.append(details(row,i)));body.append(ul);
    }
}
module.exports={renderSummaryBody,bindSummaryReview};
