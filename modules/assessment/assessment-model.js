'use strict';
// Historical weighting (model revision 235534); no personal classification or persistence.
const pageName = require('./argument-titles.js').pageName;
const foundationValues = Object.freeze({unfounded:0.01,debatable:1,founded:2,unknown:0});
const importanceValues = Object.freeze([0,1,2,4,6]);
const own = (o,k) => Object.prototype.hasOwnProperty.call(o,k);
const exact = (o,keys) => o && typeof o==='object' && !Array.isArray(o) &&
    Object.keys(o).length===keys.length && keys.every(k=>own(o,k));
const id = s => typeof s==='string' && /^[a-z][a-z0-9-]{0,63}$/.test(s) && !/[^a-z0-9-]/.test(s);
const bytes = s => new TextEncoder().encode(s).length;
const text = s => typeof s==='string' && bytes(s)<=4000 && /[^\s\p{Z}\u0085]/u.test(s) &&
    !Array.from(s).some(c=>c.length===1 && /[\uD800-\uDFFF]/.test(c));
function validate(data) {
    if (!exact(data,['schemaVersion','id','type','title','prompt','arguments']) ||
        data.schemaVersion!==1 || data.type!=='assessment' || !id(data.id) || !text(data.title) || !text(data.prompt) ||
        !Array.isArray(data.arguments) || data.arguments.length<1 || data.arguments.length>60) throw new Error('Invalid assessment');
    const seen=new Set();
    for (const a of data.arguments) {
        const reference=own(a||{},'page');
        if (!exact(a,reference?['id','side','label','page']:['id','side','label','summary','justifications','objections']) ||
            !id(a.id) || seen.has(a.id) || !['pro','con'].includes(a.side) || !text(a.label)) throw new Error('Invalid argument');
        if(reference)pageName(a.page);
        else if(!text(a.summary)||![a.justifications,a.objections].every(list=>Array.isArray(list)&&list.length<=8&&list.every(text)))throw new Error('Invalid argument');
        seen.add(a.id);
    }
    if (bytes(JSON.stringify(data))>32768) throw new Error('Oversize assessment');
    return data;
}
const needsImportance = f => f==='debatable'||f==='founded';
function points(f,i) {
    if (!own(foundationValues,f) || (needsImportance(f) && !importanceValues.includes(i)) ||
        (!needsImportance(f) && i!==null)) throw new Error('Incomplete or invalid assessment');
    return Math.round(foundationValues[f]*(i===null?0:i));
}
function shares(pro,con) {
    if (![pro,con].every(n=>Number.isInteger(n)&&n>=0&&n<=720)) throw new Error('Invalid weights');
    const total=pro+con;
    return total===0?null:{pro:Math.round(pro/total*100),con:Math.round(con/total*100)};
}
function session(definition) {
    const data=JSON.parse(JSON.stringify(validate(definition)));
    const states=new Map(data.arguments.map(a=>[a.id,{foundation:null,importance:null}]));
    const get=k=>{if(!states.has(k))throw new Error('Unknown argument');return states.get(k);};
    const complete=s=>s.foundation!==null&&(!needsImportance(s.foundation)||s.importance!==null);
    return {
        read:k=>({...get(k)}),
        setFoundation(k,v) {
            if(v!==null&&(typeof v!=='string'||!own(foundationValues,v)))throw new Error('Invalid foundation');
            const s=get(k);
            if(s.foundation!==v){s.foundation=v;s.importance=null;}
        },
        setImportance(k,v) {
            const s=get(k);
            if(!needsImportance(s.foundation)||(v!==null&&!importanceValues.includes(v)))throw new Error('Invalid importance');
            s.importance=v;
        },
        complete:k=>complete(get(k)),
        progress:()=>Array.from(states.values()).filter(complete).length,
        clear:()=>states.forEach(s=>{s.foundation=null;s.importance=null;}),
        clearArgument(k){ const s=get(k);s.foundation=null;s.importance=null; },
        snapshot:()=>data.arguments.map(a=>({id:a.id,...get(a.id)})),
        restore(rows){
            if(!Array.isArray(rows)||rows.length!==data.arguments.length)throw new Error('Invalid saved answers');
            const replacement=rows.map((r,i)=>{
                if(!exact(r,['id','foundation','importance'])||r.id!==data.arguments[i].id||
                    (r.foundation!==null&&(typeof r.foundation!=='string'||!own(foundationValues,r.foundation)))||
                    (r.importance!==null&&(!needsImportance(r.foundation)||!importanceValues.includes(r.importance))))throw new Error('Invalid saved answers');
                return {foundation:r.foundation,importance:r.importance};
            });
            data.arguments.forEach((a,i)=>Object.assign(get(a.id),replacement[i]));
        },
        summary() {
            if(!Array.from(states.values()).every(complete))return null;
            const totals={pro:0,con:0};
            const rows=data.arguments.map(a=>{
                const s=get(a.id), weight=points(s.foundation,s.importance);
                totals[a.side]+=weight;
                return {id:a.id,side:a.side,foundation:s.foundation,importance:s.importance,weight};
            });
            return {totals,percentages:shares(totals.pro,totals.con),rows};
        }
    };
}
module.exports={validate,needsImportance,points,shares,session,foundationValues,importanceValues,exact,titles:require('./argument-titles.js')};
