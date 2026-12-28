const { test } = require( 'node:test' );
const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const vm = require( 'node:vm' );

const source = fs.readFileSync( path.join( __dirname, '../../modules/navigation/authNavigation.js' ), 'utf8' );
const href = '/wiki/Sp%C3%A9cial:Connexion';
const target = { href, path: '/w/index.php', query: 'title=Sp%C3%A9cial:Connexion&returnto=Topic&returntoquery=useskin%3Dminerva' };
const expanded = target.path + '?' + target.query;

function fixture( config = { login: target }, marker = 'login', initialHref = href ) {
	const events = {}, windowEvents = {}, timers = [];
	let current = initialHref;
	const link = {
		closest: ( selector ) => selector === 'a[href]' || [].concat( marker ).some( ( id ) => selector === '.wd-auth-return-' + id ) ? link : null,
		getAttribute: () => current,
		setAttribute: ( key, value ) => { assert.equal( key, 'href' ); current = value; }
	};
	const context = {
		mw: { config: { get: () => config } },
		document: { addEventListener: ( name, callback, capture ) => { assert.equal( capture, true ); events[ name ] = callback; } },
		window: { location: { origin: 'https://fr.wikidebates.org' }, addEventListener: ( name, callback ) => { windowEvents[ name ] = callback; } },
		setTimeout: ( callback ) => { timers.push( callback ); }, URL
	};
	vm.runInNewContext( source, context );
	return {
		current: () => current,
		event: ( type = 'click', button = 0, extra = {} ) => events[ type ]?.( { type, button, target: link, ...extra } ),
		reset: () => timers.splice( 0 ).forEach( ( callback ) => callback() ),
		pageshow: () => windowEvents.pageshow?.(),
		change: ( value ) => { current = value; }
	};
}

test( 'Generic href until activation; preserve exact native route and reset', () => {
	const f = fixture();
	assert.equal( f.current(), href );
	f.event();
	assert.equal( f.current(), expanded );
	f.reset();
	assert.equal( f.current(), href );
} );
test( 'Modified click, keyboard click and middle button use the browser default', () => {
	for ( const [ type, button, extra ] of [ [ 'click', 0, { ctrlKey: true } ], [ 'click', 0, { detail: 0 } ], [ 'auxclick', 1, {} ] ] ) {
		const f = fixture();
		f.event( type, button, extra );
		assert.equal( f.current(), expanded );
		f.pageshow();
		assert.equal( f.current(), href );
	}
} );
test( 'Right-click, cancelled events and unrelated links stay generic', () => {
	const f = fixture();
	f.event( 'auxclick', 2 );
	f.event( 'click', 0, { defaultPrevented: true } );
	assert.equal( f.current(), href );
	const unmarked = fixture( { login: target }, 'unrelated' );
	unmarked.event();
	assert.equal( unmarked.current(), href );
	const wrong = fixture( { login: target }, 'login', '/wiki/Other' );
	wrong.event();
	assert.equal( wrong.current(), '/wiki/Other' );
} );
test( 'Missing config and external or invalid target fail safely', () => {
	for ( const config of [ null, {}, { login: { ...target, path: '//outside.example/path' } }, { login: { ...target, path: '/\\outside.example/path' } }, { login: { ...target, query: null } } ] ) {
		const f = fixture( config );
		f.event();
		assert.equal( f.current(), href );
	}
} );
test( 'A later link change is not overwritten by reset', () => {
	const f = fixture();
	f.event();
	f.change( '/wiki/Other' );
	f.reset();
	assert.equal( f.current(), '/wiki/Other' );
} );
test( 'Each marked target can restore its own return path', () => {
	for ( const id of [ 'signup', 'minerva-login', 'mobile', 'watch' ] ) {
		const f = fixture( { [ id ]: target }, id );
		f.event();
		assert.equal( f.current(), expanded );
		f.reset();
		assert.equal( f.current(), href );
	}
} );
test( 'Watch fallback does not intercept the native CTA and resets after a cancelled navigation', () => {
	const watch = { ...target, query: 'title=Sp%C3%A9cial:Connexion&returnto=Portail%3AD%C3%A9bats' };
	const f = fixture( { login: target, watch }, 'watch' );
	f.event( 'click', 0, { preventDefault: () => assert.fail( 'Must not intercept Minerva CTA' ) } );
	assert.equal( f.current(), watch.path + '?' + watch.query );
	f.reset();
	assert.equal( f.current(), href );
} );

test( 'Form warning shares both markers and uses distinct generic absolute URLs', () => {
	const login = { href: 'https://fr.wikidebates.org/wiki/Special:UserLogin',
		path: '/w/index.php', query: 'title=Special:UserLogin&returnto=Special:FormEdit&returntoquery=form%3DExample%26target%3DTopic' };
	const signup = { ...login, href: 'https://fr.wikidebates.org/wiki/Special:UserLogin/signup',
		query: login.query.replace( 'title=Special:UserLogin', 'title=Special:UserLogin/signup' ) };
	for ( const link of [ login, signup ] ) {
		const f = fixture( { login, signup }, [ 'login', 'signup' ], link.href );
		f.event();
		assert.equal( f.current(), link.path + '?' + link.query );
		f.reset();
		assert.equal( f.current(), link.href );
	}
} );
