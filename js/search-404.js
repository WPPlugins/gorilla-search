/**
 * File: js/search-404.js
 * Version: 0.1.7
 * Description: A page not found on a classic theme (Core\NotFound::footer()): the "Looking for something?" block is
 *              printed held (hidden, its box not opening) where the footer starts, since the server cannot see the
 *              theme's layout there or a search box the theme wrote out itself. Run before js/search.js (its
 *              dependency), the box is kept from it until placed; once the page has loaded (its late stylesheets
 *              too): when the page shows another search box outside its banner header, navigation, footer and
 *              sidebars, the block is removed (never two boxes); otherwise it is moved out of every horizontal flex
 *              row or grid it sits in (never a column beside the theme's content) and shown, and its box is handed
 *              to js/search.js (the event gorilla_search_swapped) once it is in view, marked to open when filled.
 *              It acts on the last held block (the footer's). The page's own box counts only when a visitor can
 *              see it (checkVisibility: not transparent, not hidden, not off the page), outside the site's banner
 *              header, and its form searches this site as js/search.js takes it (GET to this site, its buttons
 *              too, the base address read from Node.prototype). Placed at the load event or 3 seconds after the
 *              script ran, whichever comes first. Element methods are called from the prototypes: a control or an
 *              element named like one cannot break it. When the shown block starts before the column of the theme's
 *              message (.error-404, .not-found, .not_found; a theme that closes its content column before the footer
 *              starts), it goes right after that message instead, in its column.
 */
( function () {
	'use strict';

	const E = Element.prototype;
	const get = ( type, key ) => Object.getOwnPropertyDescriptor( type.prototype, key ).get;
	// A search box as js/search.js and the server count it: enabled, its type text as the browser reads it.
	const BOX = 'input[name="s"]:enabled';
	const textBox = ( n ) => /^(text|search)$/.test( get( HTMLInputElement, 'type' ).call( n ) );
	const held = document.querySelectorAll( '.gs-not-found[data-gorilla-search-held]' );
	// The footer's block comes after anything in the content that looks like it.
	const block = held[ held.length - 1 ];
	if ( ! block ) {
		return;
	}
	const input = [ ...E.querySelectorAll.call( block, 'form[data-gorilla-search] ' + BOX ) ].find( textBox );
	const form = input && input.form;
	if ( form ) {
		E.removeAttribute.call( form, 'data-gorilla-search' );
	}
	const chrome = 'nav, footer, aside, .widget, #masthead, [role="banner"], [role="navigation"], [role="contentinfo"], [role="complementary"], .gs-not-found';
	// The site's banner: a header outside the content (a hero's header in main or an article is content).
	const banner = ( node ) => {
		const header = node.closest( 'header' );
		return !! header && ! header.closest( 'main, article, [role="main"]' );
	};
	// Seen: laid out, not transparent or invisible, not moved off the page.
	const seen = ( box ) => {
		const r = box.getBoundingClientRect();
		const shown = box.checkVisibility ? box.checkVisibility( { opacityProperty: true, visibilityProperty: true } ) : box.getClientRects().length > 0;
		return shown && r.width > 1 && r.height > 1 && r.right + scrollX > 0 && r.bottom + scrollY > 0;
	};
	// A search of this site, as js/search.js takes it: a GET form to the page's origin, or over http(s) to the
	// page's or the site home's host (www., the scheme and the port aside; the home from js/search.js's config,
	// printed after this script and read when the block is placed).
	const base = get( Node, 'baseURI' ).call( document );
	const bare = ( u ) => u.hostname.replace( /^www\./, '' );
	const ours = ( u ) => {
		const home = new URL( ( window.gorillaSearchConfig || {} ).home || '/', location.href );
		return u.origin === location.origin || ( /^https?:$/.test( u.protocol ) && [ location, home ].some( ( o ) => bare( o ) === bare( u ) ) );
	};
	const fine = ( n, m, a ) => ! /^(post|dialog)$/i.test( E.getAttribute.call( n, m ) ) && ( ! E.getAttribute.call( n, a ) || ours( new URL( E.getAttribute.call( n, a ), base ) ) );
	// Its controls, and the image buttons tied to it, which elements leaves out.
	const sends = ( f ) => [ ...get( HTMLFormElement, 'elements' ).call( f ) ].concat(
		[ ...Document.prototype.querySelectorAll.call( document, 'input[type=image i]' ) ].filter( ( n ) => get( HTMLInputElement, 'form' ).call( n ) === f )
	);
	const site = ( f ) => {
		try {
			return !! f && fine( f, 'method', 'action' ) && sends( f ).every( ( n ) => fine( n, 'formmethod', 'formaction' ) );
		} catch ( e ) {
			return false;
		}
	};
	const row = ( node ) => {
		const style = getComputedStyle( node );
		return /grid$/.test( style.display ) || ( /flex$/.test( style.display ) && /^row/.test( style.flexDirection ) );
	};
	// Out of every row or grid around it: right after the outermost one.
	const hoist = () => {
		let at = block;
		while ( at.parentElement && at.parentElement !== document.body && row( at.parentElement ) ) {
			at = at.parentElement;
		}
		if ( at !== block ) {
			at.after( block );
		}
	};
	// The theme's own message on a page not found: WordPress's classes, and the same with an underscore.
	const MESSAGE = '.error-404, .not-found, .not_found';
	// Whether the shown block starts before the message's column (after it, right to left).
	const aside = ( message ) => {
		const b = block.getBoundingClientRect();
		const m = message.getBoundingClientRect();
		return 'rtl' === getComputedStyle( block ).direction ? b.right > m.right + 1 : b.left < m.left - 1;
	};
	// The box goes to js/search.js, opening when it holds words.
	const hand = () => {
		E.setAttribute.call( form, 'data-gorilla-search', '' );
		if ( input.value.trim() ) {
			E.setAttribute.call( form, 'data-gorilla-search-open', '' );
		}
		document.dispatchEvent( new CustomEvent( 'gorilla_search_swapped' ) );
	};
	const place = () => {
		// A search box the visitor can see, in the page's content.
		const own = Array.prototype.some.call( document.querySelectorAll( 'form ' + BOX ), ( box ) => {
			return textBox( box ) && seen( box ) && site( box.form ) && ! box.closest( chrome ) && ! banner( box );
		} );
		if ( own ) {
			block.remove();
			return;
		}
		hoist();
		block.removeAttribute( 'data-gorilla-search-held' );
		block.hidden = false;
		// A footer that starts outside the content column (the theme closed its column before the footer): the block
		// goes under the theme's message instead, in its column.
		const message = [ ...document.querySelectorAll( MESSAGE ) ].find( ( n ) => ! n.closest( chrome ) && ! banner( n ) && seen( n ) );
		if ( message && aside( message ) ) {
			E.after.call( message, block );
			hoist();
		}
		if ( ! form ) {
			return;
		}
		if ( ! ( 'IntersectionObserver' in window ) ) {
			hand();
			return;
		}
		// A block below the fold opens, and asks for suggestions, only once the visitor reaches it.
		const watch = new IntersectionObserver( ( entries ) => {
			if ( entries.some( ( entry ) => entry.isIntersecting ) ) {
				watch.disconnect();
				hand();
			}
		} );
		watch.observe( input );
	};
	// At the load event (late stylesheets applied), or 3 seconds on when something never finishes loading.
	let done = false;
	const once = () => {
		if ( ! done ) {
			done = true;
			place();
		}
	};
	if ( 'complete' === document.readyState ) {
		once();
	} else {
		addEventListener( 'load', once, { once: true } );
		setTimeout( once, 3000 );
	}
} )();
