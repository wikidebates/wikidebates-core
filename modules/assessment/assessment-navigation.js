'use strict';
// Preserve only navigation and the currently visible scroll offset, in memory.
function nextUnanswered(args,index,state){
    const side=args[index].side;
    const pending=(arg,i)=>i!==index&&!state.complete(arg.id);
    let next=args.findIndex((arg,i)=>i>index&&arg.side===side&&pending(arg,i));
    if(next<0)next=args.findIndex((arg,i)=>arg.side===side&&pending(arg,i));
    if(next<0)next=args.findIndex(pending);
    return next;
}
function createNavigation(panel,body){
    const history=[];
    let summaryReturn=null,suspendedTop=0,pendingScroll=null;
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
    function applyScroll(top){
        const scroller=panel.closest('#wk-reading-content');
        if(scroller&&top!==null)scroller.scrollTop=top;
    }
    function restorePendingScroll(){
        if(pendingScroll===null)return;
        // The native fragment may arrive asynchronously. Apply the offset
        // only after it and the evaluation controls are visible.
        const scroller=panel.closest('#wk-reading-content');
        if(scroller&&scroller.scrollTop===0)applyScroll(pendingScroll);
        pendingScroll=null;
    }
    return {
        history,
        reset(){history.length=0;summaryReturn=null;suspendedTop=0;pendingScroll=null;},
        beginRender(top){pendingScroll=top;},
        rememberSummaryPosition,restoreSummaryPosition,applyScroll,restorePendingScroll,
        takeSummaryReturn(){const anchor=summaryReturn;summaryReturn=null;return anchor;},
        retargetSummary(id){if(summaryReturn)summaryReturn.id=id;},
        resumeTop:()=>suspendedTop,
        suspend(top){
            if(Number.isFinite(top)&&top>=0){
                suspendedTop=top===0&&pendingScroll!==null?pendingScroll:top;
            }
        }
    };
}
module.exports={createNavigation,nextUnanswered};
