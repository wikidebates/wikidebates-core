( function () {
	'use strict';

	const WK = window.Wikidebates;
	const selector = '.wk-help-tooltip';
	const seen = new WeakSet();
	let current = null;
	let serial = 0;

	function position( item ) {
		const rect = item.button.getBoundingClientRect();
		const panel = item.panel;
		const width = panel.offsetWidth;
		const height = panel.offsetHeight;
		const gap = 6;
		const left = Math.max( 8, Math.min( rect.left, window.innerWidth - width - 8 ) );
		const below = rect.bottom + gap;
		const top = below + height <= window.innerHeight - 8 ?
			below : Math.max( 8, rect.top - height - gap );
		panel.style.left = left + 'px';
		panel.style.top = top + 'px';
	}

	function close( item, restoreFocus = false ) {
		if ( !item ) {
			return;
		}
		window.clearTimeout( item.timer );
		if ( current !== item ) {
			return;
		}
		current = null;
		item.pinned = false;
		item.button.setAttribute( 'aria-expanded', 'false' );
		if ( typeof item.panel.hidePopover === 'function' && item.panel.hasAttribute( 'popover' ) ) {
			try {
				item.panel.hidePopover();
			} catch ( e ) {
				// The browser may already have closed a detached popover.
			}
		}
		item.panel.hidden = true;
		if ( restoreFocus ) {
			item.button.focus();
		}
	}

	function open( item ) {
		if ( !item.root.isConnected ) {
			return;
		}
		window.clearTimeout( item.timer );
		if ( current === item ) {
			return;
		}
		close( current );
		current = item;
		item.panel.hidden = false;
		if ( typeof item.panel.showPopover === 'function' ) {
			item.panel.setAttribute( 'popover', 'manual' );
			try {
				item.panel.showPopover();
			} catch ( e ) {
				item.panel.removeAttribute( 'popover' );
			}
		}
		item.button.setAttribute( 'aria-expanded', 'true' );
		position( item );
	}

	function enhance( root ) {
		if ( seen.has( root ) ) {
			return;
		}
		const panels = Array.from( root.children ).filter( ( child ) =>
			child.classList.contains( 'wk-help-content' ) );
		if ( panels.length !== 1 ) {
			return;
		}
		const panel = panels[ 0 ];
		// Nested or malformed legacy markup remains readable, never hidden.
		if ( panel.querySelector( selector ) ) {
			return;
		}
		seen.add( root );
		const button = document.createElement( 'button' );
		button.type = 'button';
		button.className = 'wk-help-trigger';
		const label = mw.message( 'wikidebates-help-tooltip' ).text();
		// Preserve existing images and formatting when they are safe
		// phrasing content. Never nest links or form inputs in a button.
		const nodes = Array.from( root.childNodes ).filter( ( node ) => node !== panel );
		const phrasing = /^(SPAN|B|STRONG|I|EM|IMG|SMALL|SUP|SUB|BR|S|U|CODE|WBR)$/;
		const movable = nodes.every( ( node ) => node.nodeType === 3 ||
			( node.nodeType === 1 && phrasing.test( node.tagName ) &&
				Array.from( node.querySelectorAll( '*' ) ).every( ( child ) =>
					phrasing.test( child.tagName ) && !child.hasAttribute( 'tabindex' ) ) &&
				!node.hasAttribute( 'tabindex' ) ) );
		const hasLabel = nodes.some( ( node ) => node.textContent.trim() ||
			( node.nodeType === 1 && ( node.tagName === 'IMG' || node.querySelector( 'img' ) ) ) );
		if ( movable && hasLabel && !root.classList.contains( 'wk-help-icon' ) ) {
			for ( const node of nodes ) {
				button.appendChild( node );
			}
		} else {
			button.textContent = 'ⓘ';
		}
		if ( !button.textContent.trim() || button.textContent === 'ⓘ' ) {
			button.setAttribute( 'aria-label', label );
		}
		do {
			serial++;
		} while ( document.getElementById( 'wk-help-panel-' + serial ) );
		panel.id = 'wk-help-panel-' + serial;
		button.setAttribute( 'aria-controls', panel.id );
		button.setAttribute( 'aria-expanded', 'false' );
		root.insertBefore( button, panel );
		panel.classList.add( 'wk-help-popover' );
		panel.hidden = true;
		const item = { root: root, button: button, panel: panel, pinned: false, timer: null };

		button.addEventListener( 'click', () => {
			if ( current === item && item.pinned ) {
				close( item );
			} else {
				open( item );
				item.pinned = true;
			}
		} );
		const enter = ( event ) => {
			if ( event.pointerType !== 'touch' && ( !current || !current.pinned || current === item ) ) {
				open( item );
			}
		};
		const leave = () => {
			window.clearTimeout( item.timer );
			if ( !item.pinned ) {
				item.timer = window.setTimeout( () => {
					if ( !item.pinned && !panel.contains( document.activeElement ) ) {
						close( item );
					}
				}, 180 );
			}
		};
		button.addEventListener( 'pointerenter', enter );
		panel.addEventListener( 'pointerenter', enter );
		button.addEventListener( 'pointerleave', leave );
		panel.addEventListener( 'pointerleave', leave );
		root.addEventListener( 'focusout', ( event ) => {
			if ( !root.contains( event.relatedTarget ) ) {
				close( item );
			}
		} );
	}

	function scan( root ) {
		const el = WK.wkRootNode( root );
		if ( !el || !el.querySelectorAll ) {
			return;
		}
		if ( el.matches && el.matches( selector ) ) {
			enhance( el );
		}
		el.querySelectorAll( selector ).forEach( enhance );
	}

	if ( !WK.wkOnce( 'wk:helpTooltips:init' ) ) {
		return;
	}
	document.addEventListener( 'pointerdown', ( event ) => {
		if ( current && !current.root.contains( event.target ) ) {
			close( current );
		}
	} );
	document.addEventListener( 'keydown', ( event ) => {
		if ( event.key === 'Escape' && current ) {
			close( current, true );
			event.preventDefault();
		}
	} );
	window.addEventListener( 'resize', () => {
		if ( current ) {
			position( current );
		}
	} );
	window.addEventListener( 'scroll', () => {
		if ( current ) {
			position( current );
		}
	}, { passive: true } );
	WK.wkBindContentScan( scan );
}() );
