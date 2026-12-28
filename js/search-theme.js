/**
 * File: js/search-theme.js
 * Version: 0.1.1
 * Description: A page-builder theme's header search form, which the server cannot mark (no filter, only an action
 *              inside the form: SearchBox::builder_header()), taken over for js/search.js. Printed only with that
 *              theme, before js/search.js. A form holding the hidden, disabled field data-gorilla-search-theme is
 *              marked (data-gorilla-search) after the server's checks: GET to this site, no button (an image button
 *              tied from elsewhere included) that sends it elsewhere, not a box another script or search plugin owns
 *              (the config's others), and not a product search form (an input post_type=product) unless the field
 *              says products are searched (data-gorilla-search-with-products: Pro on a plan with products), as the server
 *              leaves such a form to WordPress. Its post type field is then enabled (unless the form has its own),
 *              the Advanced placeholder set. A click in the drop-down of a form taken here is not one outside the
 *              theme's search overlay, which the theme closes on mouseup. Should another script replace a form taken
 *              here on window load, js/search.js is told (gorilla_search_swapped) and drops its box. No markup
 *              written, nothing sent.
 */
( function () {
	'use strict';

	const cfg = window.gorillaSearchConfig || {};
	const E = Element.prototype;
	const attr = ( node, name ) => E.getAttribute.call( node, name );
	const has = ( node, name ) => E.hasAttribute.call( node, name );
	// A control named like a property hides it: the prototypes' own getters.
	const get = ( type, key ) => Object.getOwnPropertyDescriptor( type.prototype, key ).get;
	const base = get( Node, 'baseURI' ).call( document );
	const home = new URL( 'string' === typeof cfg.home ? cfg.home : '/', location.href );
	// GET to this site, as js/search.js reads it: the page's origin, or http(s) to its or the home's host.
	const bare = ( u ) => u.hostname.replace( /^www\./, '' );
	const ours = ( u ) => u.origin === location.origin || ( /^https?:$/.test( u.protocol ) && [ location, home ].some( ( o ) => bare( o ) === bare( u ) ) );
	const fine = ( n, m, a ) => ! /^(post|dialog)$/i.test( attr( n, m ) ) && ( ! attr( n, a ) || ours( new URL( attr( n, a ), base ) ) );
	const textBox = ( n ) => /^(text|search)$/.test( get( HTMLInputElement, 'type' ).call( n ) );
	const controls = ( f ) => [ ...get( HTMLFormElement, 'elements' ).call( f ) ];
	// Its controls and tied image buttons (not in elements), as js/search.js reads them.
	const sends = ( f ) => controls( f ).concat(
		[ ...Document.prototype.querySelectorAll.call( document, 'input[type=image i]' ) ].filter( ( n ) => get( HTMLInputElement, 'form' ).call( n ) === f )
	);
	const inDoc = ( n ) => Node.prototype.contains.call( document, n );
	// A page element named like a method hides it: the prototypes' own.
	const on = ( type, fn, opts ) => EventTarget.prototype.addEventListener.call( window, type, fn, opts );
	const swapped = () => EventTarget.prototype.dispatchEvent.call( document, new CustomEvent( 'gorilla_search_swapped' ) );
	// Another search plugin's box, by the marks the server knows: a class or an attribute on the form or inside it.
	const marks = ( Array.isArray( cfg.others ) ? cfg.others : [] ).map( ( m ) => String( m ).toLowerCase() );
	const marked = ( f ) => [ f, ...E.querySelectorAll.call( f, '*' ) ].some( ( n ) => [ ...n.attributes ].some(
		( a ) => marks.some( ( m ) => a.name.toLowerCase().includes( m ) || a.value.toLowerCase().includes( m ) )
	) );

	function claim( field ) {
		const form = get( HTMLInputElement, 'form' ).call( field );
		if ( ! form || has( form, 'data-gorilla-search' ) ) {
			return false;
		}
		const input = [ ...E.querySelectorAll.call( form, 'input[name="s"]:enabled' ) ].find( textBox );
		// Another script's autocomplete already owns the field.
		if ( ! input || /^combobox$/i.test( attr( input, 'role' ) || '' ) || has( input, 'aria-autocomplete' ) || marked( form ) ) {
			return false;
		}
		if ( ! fine( form, 'method', 'action' ) || ! sends( form ).every( ( n ) => fine( n, 'formmethod', 'formaction' ) ) ) {
			return false;
		}
		// A product search form is WordPress's where products are not searched (the free edition, the free plan).
		const shop = ( n ) => n !== field && n instanceof HTMLInputElement && 'post_type' === attr( n, 'name' ) && 'product' === attr( n, 'value' );
		if ( ! has( field, 'data-gorilla-search-with-products' ) && controls( form ).some( shop ) ) {
			return false;
		}
		// The post type (a store's) is sent from now on, unless the form has an enabled one of its own.
		const own = controls( form ).some( ( n ) => n !== field && 'post_type' === attr( n, 'name' ) && ! has( n, 'disabled' ) );
		if ( attr( field, 'name' ) && ! own ) {
			E.removeAttribute.call( field, 'disabled' );
		}
		const placeholder = attr( field, 'data-gorilla-search-placeholder' );
		if ( placeholder ) {
			E.setAttribute.call( input, 'placeholder', placeholder );
		}
		E.setAttribute.call( form, 'data-gorilla-search', '' );
		return [ form, input ];
	}

	// The forms taken here, each with its search box.
	const taken = [];
	Document.prototype.querySelectorAll.call( document, 'input[data-gorilla-search-theme]' ).forEach( ( field ) => {
		// A bad form stops only itself.
		try {
			const pair = claim( field );
			if ( pair ) {
				taken.push( pair );
			}
		} catch ( e ) {}
	} );
	if ( taken.length ) {
		// js/search.js sets up new marked forms on this event, should it have run first.
		swapped();
		// A drop-down of a form taken here: the list its box controls.
		const ours = ( wrap ) => taken.some( ( [ , input ] ) => {
			const list = Document.prototype.getElementById.call( document, attr( input, 'aria-controls' ) || '' );
			return list && Node.prototype.contains.call( wrap, list );
		} );
		on( 'mouseup', ( event ) => {
			const target = event.target;
			const wrap = target instanceof Element && E.closest.call( target, '.gs-suggest' );
			if ( wrap && ours( wrap ) ) {
				event.stopPropagation();
			}
		}, true );
		// Another script may replace the theme's form on load: the box of a form gone from the page goes too.
		on( 'load', () => setTimeout( () => {
			if ( taken.some( ( [ form ] ) => ! inDoc( form ) ) ) {
				swapped();
			}
		} ), { once: true } );
	}
}() );
