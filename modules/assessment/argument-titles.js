'use strict';
// The server's reading API owns all disk-cache, visibility, redirect and expiry checks.
// No response, assessment ID, current page title or coefficients are sent.
const forbidden = /[:#<>\[\]{}|\u0000-\u001f\u007f]/u;
function pageName(value) {
    if (typeof value !== 'string' || new TextEncoder().encode(value).length > 255 ||
        !value.trim() || forbidden.test(value)) throw new Error('invalid argument title');
    const name = value.replace(/_/g, ' ').trim().replace(/ +/g, ' ');
    if (!name || name === '.' || name === '..' || /(?:^|\/)\.\.?(?:\/|$)/.test(name)) throw new Error('invalid argument title');
    return name;
}
function legacyTitle(value) {
    return pageName(decodeURIComponent(value.replace(/\+/g, ' ')));
}
// Only an ordinary same-wiki article link, never a redlink, diff, edit or special page.
function articleTitle(value,env,base=env.origin) {
    if(typeof value!=='string'||!value)return null;
    try {
        const u=new URL(value,base);
        if(u.origin!==env.origin||u.username||u.password||u.hash)return null;
        const index=new URL(env.indexPath,env.origin);
        let name;
        if(u.pathname===index.pathname&&u.searchParams.has('title')){
            if([...u.searchParams.keys()].some(k=>!['title','action'].includes(k))||
                u.searchParams.getAll('title').length!==1||
                (u.searchParams.has('action')&&(u.searchParams.getAll('action').length!==1||u.searchParams.get('action')!=='view')))return null;
            name=u.searchParams.get('title');
        }else{
            const parts=env.articlePath.split('$1');
            if(parts.length!==2||!parts[0].startsWith('/')||parts[1]!==''||u.search||!u.pathname.startsWith(parts[0]))return null;
            name=decodeURIComponent(u.pathname.slice(parts[0].length));
        }
        return pageName(name);
    }catch(_){return null;}
}
function followingMobileBody(heading) {
    const next=heading&&heading.nextElementSibling;
    if(!next||!next.matches('section,div'))return null;
    return /^mf-section-\d+$/.test(next.id)||
        Array.from(next.classList).some(c=>/^mf-section-\d+$/.test(c))||
        next.classList.contains('mf-collapsible-content')?next:null;
}
module.exports={pageName,legacyTitle,articleTitle,followingMobileBody};
