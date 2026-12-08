'use strict';
const launch=require('./launch.js');
const definition=require('./debate-shell.js');
const m=Object.fromEntries(['start','resume','unavailable'].map(k=>[k,mw.message('wk-assessment-debate-'+k).text()]));
m.title=mw.message('wk-assessment-hosted-title').text();
m.error=mw.message('wk-assessment-hosted-error').text();
mw.hook('wikipage.content').add(content=>{
    const root=content&&content[0];
    if(root&&definition.eligible(mw.config)){
        launch.attach(root,definition.browserEnv(mw,document),m,mw);
    }
});
