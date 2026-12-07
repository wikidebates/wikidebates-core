'use strict';

const cloud = require( './vendor/d3-cloud.js' );
const SVG = 'http://www.w3.org/2000/svg';
const COLORS = [ '#4e79a7', '#f28e2c', '#e15759', '#76b7b2', '#59a14f',
	'#edc949', '#af7aa1', '#ff9da7', '#9c755f', '#bab0ab' ];
const enhanced = new WeakSet();

function svgElement( name, attrs ) {
	const node = document.createElementNS( SVG, name );
	Object.keys( attrs ).forEach( ( key ) => node.setAttribute( key, String( attrs[ key ] ) ) );
	return node;
}

function localHref( link ) {
	const href = link && link.getAttribute( 'href' );
	if ( !href ) {
		return null;
	}
	try {
		const url = new URL( href, document.baseURI );
		if ( url.origin === location.origin && [ 'http:', 'https:' ].includes( url.protocol ) &&
			!url.username && !url.password ) {
			return url.href;
		}
	} catch ( e ) {
		// Nonrepresentable links are still readable as text.
	}
	return null;
}

function enhance( root ) {
	if ( enhanced.has( root ) ) {
		return;
	}
	enhanced.add( root );
	const width = Number( root.dataset.width ) - 5;
	const height = Number( root.dataset.height ) - 5;
	const fallback = root.querySelector( '.wk-metadata-cloud-fallback' );
	const items = root.querySelectorAll( '.wk-metadata-cloud-links > li' );
	if ( !fallback || ![ 295, 595, 995 ].includes( width ) ||
		![ 115, 295 ].includes( height ) || !items.length || items.length > 1000 ) {
		return;
	}
	try {
		const measure = document.createElement( 'canvas' ).getContext( '2d' );
		if ( !measure ) {
			return;
		}
		// d3-cloud's collision board uses 32-pixel words. Keep the viewport's
		// original dimensions but align its internal placement width.
		const layoutWidth = Math.floor( width / 32 ) * 32;
		const font = 'Impact, sans-serif';
		const words = Array.from( items ).map( ( item ) => {
			const text = item.textContent.trim();
			const size = Math.floor( parseFloat( getComputedStyle( item ).fontSize ) );
			if ( !text || !Number.isFinite( size ) || size < 4 || size > 100 ) {
				return null;
			}
			measure.font = size + 'px ' + font;
			const extent = measure.measureText( text ).width + 8;
			const horizontal = extent <= layoutWidth && size * 2 <= height;
			const vertical = extent <= height && size * 2 <= layoutWidth;
			if ( !horizontal && !vertical ) {
				return null;
			}
			return {
				text: text,
				size: size,
				href: localHref( item.querySelector( 'a' ) ),
				rotation: vertical && ( !horizontal || Math.random() < 0.5 ) ? 90 : 0
			};
		} ).filter( Boolean );
		if ( !words.length ) {
			return;
		}
		const layout = cloud().size( [ layoutWidth, height ] ).words( words )
			.font( font ).fontSize( ( word ) => word.size )
			.rotate( ( word ) => word.rotation ).padding( 1 ).timeInterval( 12 )
			.on( 'end', ( placed ) => {
				if ( !placed.length || !root.isConnected ) {
					return;
				}
				const svg = svgElement( 'svg', {
					width: width, height: height, viewBox: '0 0 ' + width + ' ' + height,
					class: 'wk-metadata-cloud-svg'
				} );
				const group = svgElement( 'g', {
					transform: 'translate(' + width / 2 + ' ' + height / 2 + ')'
				} );
				const colors = new Map();
				placed.forEach( ( word ) => {
					const key = word.text.toLowerCase();
					if ( !colors.has( key ) ) {
						colors.set( key, COLORS[ colors.size % COLORS.length ] );
					}
					const label = svgElement( 'text', {
						transform: 'translate(' + word.x + ' ' + word.y + ') rotate(' + word.rotate + ')',
						'text-anchor': 'middle', 'font-family': word.font,
						'font-size': word.size, fill: colors.get( key )
					} );
					label.textContent = word.text;
					if ( word.href ) {
						const link = svgElement( 'a', { href: word.href, 'aria-label': word.text } );
						link.appendChild( label );
						group.appendChild( link );
					} else {
						group.appendChild( label );
					}
				} );
				svg.appendChild( group );
				root.insertBefore( svg, fallback );
				// Keep every weighted tag available even when it did not fit.
				// Do not collapse a fallback that currently has keyboard focus.
				if ( !fallback.contains( document.activeElement ) ) {
					fallback.open = false;
				}
			} );
		layout.start();
	} catch ( e ) {
		// Canvas or SVG unavailable: the server-rendered list remains open.
	}
}

mw.hook( 'wikipage.content' ).add( ( $content ) => {
	$content.find( '.wk-metadata-cloud' ).addBack( '.wk-metadata-cloud' ).each( function () {
		enhance( this );
	} );
} );
