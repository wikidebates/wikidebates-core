'use strict';
function renderChart(result,m,el){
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
        return share;
    }
    return null;
}
module.exports={renderChart};
