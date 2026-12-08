'use strict';
const launch=require('./launch.js');
const definition=require('./debate-shell.js');
const m=Object.fromEntries(['start','resume','unavailable'].map(k=>[k,mw.message('wk-assessment-debate-'+k).text()]));
m.title=mw.message('wk-assessment-hosted-title').text();
m.error=mw.message('wk-assessment-hosted-error').text();
// Share the reader's coalesced content notifications. Limit the initial
// document scan to the actual article, not menus or an open reader.
document.defaultView.Wikidebates.wkBindContentScan(root=>{
    if(!definition.eligible(mw.config))return;
    const article=document.getElementById('mw-content-text')||document.getElementById('bodyContent')||document;
    if(root===document||root.contains(article))root=article;
    else if(!article.contains(root))return;
    if(root.closest?.('#wk-reading-mode,.wde-host,.argument-content-wrapper'))return;
    launch.attach(root,definition.browserEnv(mw,document),m,mw);
});
