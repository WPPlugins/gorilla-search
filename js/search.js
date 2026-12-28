/**
 * File: js/search.js
 * Version: 0.1.43
 * Description: Suggestions from the search server for the marked boxes; a failure opens nothing. Combobox; 6
 *              products, 3 pages; js/search-grouped.js hooks in. A 404's box (data-gorilla-search-open) opens on
 *              load where there is room under it, focus kept. Not a counted search.
 */
( function () {
	'use strict';

	const cfg = window.gorillaSearchConfig;
	const cols = cfg && cfg.collections;
	if ( ! cols || ! ( cols.products || cols.content ) ) {
		return;
	}
	const products = cols.products;
	const content = cols.content;
	const text = cfg.text || {};
	const show = cfg.show || {};
	const home = new URL( cfg.home || '/', location.href );
	const MIN = 2;
	// The least room (pixels) under a 404's box for its list to open by itself.
	const ROOM = 200;
	// Shown to the eye, read through its own screen-reader words.
	const HIDE = { 'aria-hidden': 'true' };
	// A form's control named like a method hides it.
	const E = Element.prototype;
	const attr = ( node, name ) => E.getAttribute.call( node, name );
	const get = ( type, key ) => Object.getOwnPropertyDescriptor( type.prototype, key ).get;
	const base = get( Node, 'baseURI' ).call( document );
	// GET to this site: the page's origin, or http(s) to its or the home's host (www., scheme, port aside).
	const bare = ( u ) => u.hostname.replace( /^www\./, '' );
	const ours = ( u ) => u.origin === location.origin || ( /^https?:$/.test( u.protocol ) && [ location, home ].some( ( o ) => bare( o ) === bare( u ) ) );
	const fine = ( n, m, a ) => ! /^(post|dialog)$/i.test( attr( n, m ) ) && ( ! attr( n, a ) || ours( new URL( attr( n, a ), base ) ) );
	// A text box as the browser reads its type, as the server counts it.
	const textBox = ( n ) => /^(text|search)$/.test( get( HTMLInputElement, 'type' ).call( n ) );
	// Its controls and tied image buttons (not in elements).
	const sends = ( f ) => [ ...get( HTMLFormElement, 'elements' ).call( f ) ].concat(
		[ ...Document.prototype.querySelectorAll.call( document, 'input[type=image i]' ) ].filter( ( n ) => get( HTMLInputElement, 'form' ).call( n ) === f )
	);
	let boxes = [];
	let count = 0;
	let opening = false;

	function el( tag, className, value ) {
		const node = document.createElement( tag );
		node.className = className;
		node.textContent = value || '';
		return node;
	}

	function attrs( node, map ) {
		Object.keys( map ).forEach( ( name ) => node.setAttribute( name, map[ name ] ) );
		return node;
	}

	const str = ( value ) => ( 'string' === typeof value ? value : '' );

	const num = Number.isFinite;

	// Milliseconds, for the timing line: the page's monotonic clock where there is one.
	const clock = () => ( window.performance && performance.now ? performance.now() : Date.now() );

	const hidden = ( value ) => el( 'span', 'gs-suggest-sr', value );

	// One pass: a value is never filled again (the shopper's words); a placeholder without a value shows nothing.
	function format( pattern, a, b ) {
		return str( pattern ).replace( /%(?:(\d)\$)?s/g, ( m, n ) => {
			const v = [ a, a, b ][ n || 1 ];
			return undefined === v ? '' : String( v );
		} );
	}

	// "See all" holds the count's %s; older words (a cached page) take the count after them.
	text.seeAll = /%(1\$)?s/.test( str( text.seeAll ) ) ? text.seeAll : `${ str( text.seeAll ) } (%s)`;

	// The site's thousands separator between groups of three digits.
	const GROUPS = /\B(?=(\d{3})+(?!\d))/g;
	function number( n ) {
		return String( n ).replace( GROUPS, () => str( text.thousand ) );
	}

	// A link: http(s), the store's origin, no add-to-cart. An image: an allowed host, https or own; a query
	// string only over https, on a host in cfg.imageQuery.
	const IMG = /\.(jpe?g|png|gif|webp|avif)$/i;
	function safe( url, image ) {
		try {
			const u = new URL( str( url ), home );
			const own = u.host === home.host;
			const host = u.hostname.toLowerCase();
			let ok = str( url ) && /^https?:$/.test( u.protocol ) && ! u.searchParams.has( 'add-to-cart' );
			if ( image ) {
				const q = ( cfg.imageQuery || [] ).includes( host );
				ok = ok && ( ! u.search || ( 'https:' === u.protocol && q && IMG.test( u.pathname ) ) );
				ok = ok && ( cfg.imageHosts || [] ).includes( host );
				ok = ok && ( 'https:' === u.protocol || ( own && u.protocol === home.protocol ) );
			} else {
				ok = ok && u.origin === home.origin;
			}
			return ok ? u.href : '';
		} catch ( e ) {
			return '';
		}
	}

	function money( amount ) {
		const p = cfg.price;
		const d = Math.max( 0, p.decimals | 0 );
		const parts = Number( Math.round( amount + 'e' + d ) + 'e-' + d ).toFixed( d ).split( '.' );
		let n = parts[ 0 ].replace( GROUPS, () => p.thousand );
		if ( parts[ 1 ] && ! ( p.trim && /^0+$/.test( parts[ 1 ] ) ) ) {
			n += p.decimal + parts[ 1 ];
		}
		return { right: n + p.symbol, left_space: p.symbol + ' ' + n, right_space: n + ' ' + p.symbol }[ p.position ] || p.symbol + n;
	}

	// A range, or <del> beside a sale price, in WooCommerce's words for screen readers.
	function price( doc ) {
		const p = cfg.price;
		if ( ! p || ! show.price || ! num( doc.price ) || doc.price <= 0 ) {
			return null;
		}
		const node = el( 'span', 'gs-suggest-price' );
		const low = money( doc.price );
		if ( num( doc.price_max ) && doc.price_max > doc.price ) {
			const high = money( doc.price_max );
			node.appendChild( attrs( el( 'span', '', format( p.range, low, high ) ), HIDE ) );
			node.appendChild( hidden( format( p.rangeSr, low, high ) ) );
		} else if ( true === doc.on_sale && num( doc.regular_price ) && doc.regular_price > doc.price ) {
			const regular = money( doc.regular_price );
			node.appendChild( attrs( el( 'del', '', regular ), HIDE ) );
			node.appendChild( hidden( format( p.was, regular ) ) );
			node.appendChild( document.createTextNode( ' ' ) );
			node.appendChild( attrs( el( 'ins', '', low ), HIDE ) );
			node.appendChild( hidden( format( p.now, low ) ) );
		} else {
			node.textContent = low;
		}
		return node;
	}

	// The grouped dropdown (js/search-grouped.js, loaded first while switched on).
	const G = cfg.grouped && 'function' === typeof window.gorillaSearchGrouped ? cfg.grouped : null;

	function setup( form, input ) {
		const id = 'gs-suggest-' + ( ++count );
		// What is searched: the box's text, trimmed, 200 characters at most.
		const query = () => input.value.trim().slice( 0, 200 );
		const wrap = el( 'div', G ? 'gs-suggest gs-suggest--grouped' : 'gs-suggest' );
		const list = el( 'div', 'gs-suggest-list' );
		const status = el( 'div', 'gs-suggest-status' );
		// In the dropdown only while an answer is late.
		const loading = attrs( el( 'div', 'gs-suggest-loading', str( text.loading ) ), HIDE );
		let options = [], active = -1, opened = false, shown = null, composing = false, loose = false;
		let timer = 0, wait = 0, seq = 0, abort = null, narrow = 288;
		let started = 0;
		// gorillaSearch.open()'s promise; the grouped dropdown's part when on.
		let ready = null;
		const ext = G && window.gorillaSearchGrouped( {
			cfg, form, input, wrap, list, status, el, attrs, str, format, number, safe, hidden, HIDE, MIN,
			option, product, clear, quiet, open, close, select, cancel, search, resultsUrl, done, took,
			now: () => ( { opened, options, composing } ),
			drawn: ( q ) => {
				shown = q;
			},
			wait: ( resolve ) => {
				done( false );
				ready = resolve;
			}
		} );

		attrs( list, { id, role: 'listbox', 'aria-label': text.list } );
		attrs( status, { role: 'status', 'aria-live': 'polite' } );
		attrs( input, { role: 'combobox', 'aria-autocomplete': 'list', 'aria-expanded': 'false', 'aria-controls': id, autocomplete: 'off' } );
		wrap.appendChild( list );
		document.body.appendChild( wrap );
		document.body.appendChild( status );
		close();

		const css = ( name, value ) => wrap.style.setProperty( '--gs-' + name, value );
		// The link after the list (the credit or "Search the shop for"), no option, reached by Tab.
		const link = () => wrap.querySelector( 'a[href]:not([role="option"])' );

		// Whether text in color c reads on the background (a color not written as rgb counts as yes).
		const light = ( c ) => {
			const v = /^rgba?\(([\d.]+)[,\s]+([\d.]+)[,\s]+([\d.]+)/.exec( c ) || [];
			return v[ 1 ] * 0.3 + v[ 2 ] * 0.59 + v[ 3 ] * 0.11;
		};
		const reads = ( c, background ) => ! ( Math.abs( light( c ) - light( background ) ) < 100 );

		// The first opaque colors from the input up; text that does not read there (a light box in a dark header) gives
		// way to the input's own, then to black or white. Only with focus.
		function open() {
			if ( document.activeElement !== input && ! loose ) {
				return close();
			}
			let z = 99998;
			let painted = false;
			for ( let node = input; node; node = node.parentElement ) {
				const style = getComputedStyle( node );
				const rgb = /^rgba?\(([^)]*)\)$/.exec( style.backgroundColor );
				const parts = rgb ? rgb[ 1 ].split( /[\s,/]+/ ) : [];
				z = Math.max( z, parseInt( style.zIndex, 10 ) || 0 );
				if ( ! painted && ( 3 === parts.length || 1 === parseFloat( parts[ 3 ] ) ) ) {
					css( 'auto-background', style.backgroundColor );
					css( 'auto-color', [ style.color, getComputedStyle( input ).color, 'rgb(0, 0, 0)' ].find( ( c ) => reads( c, style.backgroundColor ) ) || '#fff' );
					painted = true;
				}
			}
			// Above a theme's search modal.
			css( 'auto-z', z + 1 );
			css( 'auto-font', getComputedStyle( input ).fontFamily );
			opened = true;
			wrap.style.display = '';
			// The narrowest dropdown: --gs-min-width in pixels.
			css( 'width', 'var(--gs-min-width, 288px)' );
			narrow = wrap.offsetWidth || 288;
			place();
			input.setAttribute( 'aria-expanded', options.length ? 'true' : 'false' );
		}

		// The box with its buttons, and the room under it.
		function spot() {
			const view = window.visualViewport;
			const height = view ? view.height + view.offsetTop : innerHeight;
			const r = input.getBoundingClientRect();
			const box = { left: r.left, right: r.right, top: r.top, bottom: r.bottom };
			form.querySelectorAll( 'button, [type="submit"], [type="image"]' ).forEach( ( button ) => {
				const b = button.getBoundingClientRect();
				if ( b.width && b.height ) {
					box.top = Math.min( box.top, b.top );
					box.bottom = Math.max( box.bottom, b.bottom );
					if ( b.top < r.bottom && b.bottom > r.top ) {
						box.left = Math.min( box.left, b.left );
						box.right = Math.max( box.right, b.right );
					}
				}
			} );
			box.below = height - box.bottom - 16;
			return box;
		}

		// Under the box, or above when that fits better; never above a 404's opened by itself.
		function place() {
			const box = spot();
			const below = box.below;
			const page = document.documentElement.clientWidth;
			const width = Math.min( Math.max( box.right - box.left, narrow ), page - 16 );
			const above = box.top - 16;
			const need = list.scrollHeight + wrap.offsetHeight - list.offsetHeight;
			const up = need > below && above > below && ! loose;
			css( 'top', up ? 'auto' : box.bottom + 'px' );
			css( 'bottom', up ? innerHeight - box.top + 'px' : 'auto' );
			css( 'left', Math.max( 8, Math.min( box.left, page - 8 - width ) ) + 'px' );
			css( 'width', width + 'px' );
			css( 'max-height', Math.max( 120, up ? above : below ) + 'px' );
		}

		function select( index ) {
			if ( options[ active ] ) {
				options[ active ].setAttribute( 'aria-selected', 'false' );
			}
			active = options[ index ] ? index : -1;
			if ( active < 0 ) {
				return input.removeAttribute( 'aria-activedescendant' );
			}
			options[ active ].setAttribute( 'aria-selected', 'true' );
			input.setAttribute( 'aria-activedescendant', options[ active ].id );
			options[ active ].scrollIntoView( { block: 'nearest' } );
		}

		function quiet() {
			clearTimeout( wait );
			if ( loading.isConnected ) {
				loading.remove();
				status.textContent = '';
			}
		}

		function close() {
			quiet();
			select( -1 );
			opened = false;
			wrap.style.display = 'none';
			input.setAttribute( 'aria-expanded', 'false' );
			done( false );
		}

		// Settles gorillaSearch.open()'s promise, if one waits.
		function done( ok ) {
			if ( ready ) {
				const settle = ready;
				ready = null;
				settle( ok );
			}
		}

		function cancel() {
			clearTimeout( timer );
			clearTimeout( wait );
			seq++;
			if ( abort ) {
				abort.abort();
			}
		}

		function option( href, className, into ) {
			const node = into.appendChild( el( href ? 'a' : 'div', 'gs-suggest-option ' + className ) );
			attrs( node, href ? { href } : {} );
			return attrs( node, { id: id + '-' + options.push( node ), role: 'option', 'aria-selected': 'false' } );
		}

		function group( label ) {
			const node = attrs( list.appendChild( el( 'div', 'gs-suggest-group' ) ), { role: 'group', 'aria-label': label } );
			attrs( node.appendChild( el( 'div', 'gs-suggest-heading', label ) ), HIDE );
			return node;
		}

		function product( doc, into ) {
			const node = option( safe( doc.url ), 'gs-suggest-product', into );
			const src = safe( doc.image, true ) || str( cfg.placeholder );
			const body = el( 'span', 'gs-suggest-body' );
			if ( show.image ) {
				attrs( node.appendChild( el( src ? 'img' : 'span', 'gs-suggest-image' ) ), src ? { src, alt: '', loading: 'lazy' } : {} );
			}
			[
				el( 'span', 'gs-suggest-title', str( doc.title ) ),
				price( doc ),
				'outofstock' === doc.stock_status && el( 'span', 'gs-suggest-stock', text.outOfStock ),
				show.excerpt && str( doc.excerpt ) && el( 'span', 'gs-suggest-excerpt', doc.excerpt )
			].filter( Boolean ).forEach( body.appendChild, body );
			node.appendChild( body );
		}

		// The form's action and fields; pages: Search::IN.
		function resultsUrl( q, pages ) {
			const u = new URL( safe( attr( form, 'action' ) || home.href ) || home.href );
			new FormData( form ).forEach( ( value, name ) => u.searchParams.set( name, str( value ) ) );
			u.searchParams.set( 's', q );
			if ( pages ) {
				u.searchParams.delete( 'post_type' );
				u.searchParams.set( 'gs_in', 'content' );
			}
			return u.href;
		}

		// Empties the dropdown: no options, nothing after the list.
		function clear() {
			select( -1 );
			options = [];
			list.textContent = '';
			list.removeAttribute( 'aria-owns' );
			while ( wrap.lastChild !== list ) {
				wrap.lastChild.remove();
			}
			while ( wrap.firstChild !== list ) {
				wrap.firstChild.remove();
			}
			list.classList.remove( 'gs-suggest-list--two' );
		}

		// The timing line (null when off), hidden from screen readers.
		function took( found ) {
			if ( true !== show.time || ! started ) {
				return null;
			}
			const secs = Math.max( 0.01, ( clock() - started ) / 1000 ).toFixed( 2 ).split( '.' ).join( str( text.decimal ) || '.' );
			return attrs( el( 'span', 'gs-suggest-time', format( 1 === found ? text.timeOne : text.time, number( found ), secs ) ), HIDE );
		}

		function render( q, found, productHits, contentHits, pages ) {
			const all = resultsUrl( q, pages );
			quiet();
			clear();
			let into = productHits.length && contentHits.length ? group( text.products ) : list;
			productHits.forEach( ( hit ) => product( hit.document || {}, into ) );
			into = contentHits.length ? group( text.content ) : list;
			contentHits.forEach( ( hit ) => {
				const doc = hit.document || {};
				option( safe( doc.url ), 'gs-suggest-page', into ).appendChild( el( 'span', 'gs-suggest-title', str( doc.title ) ) );
			} );
			if ( options.length && found > 0 ) {
				const time = took( found );
				if ( time ) {
					wrap.appendChild( time );
				}
				option( all, 'gs-suggest-all', wrap ).textContent = pages ? format( text.seeAllContent, number( found ) ) : format( text.seeAll, number( found ) );
				list.setAttribute( 'aria-owns', options[ options.length - 1 ].id );
			}
			if ( ! options.length ) {
				wrap.appendChild( el( 'div', 'gs-suggest-none', format( text.none, q ) ) );
				attrs( wrap.appendChild( el( 'a', 'gs-suggest-all', format( text.searchAll, q ) ) ), { href: all } );
			}
			if ( cfg.credit && options.length ) {
				// Not an option: Tab from the box reaches it (link()).
				let w = String( cfg.credit.text ).split( /%(?:1\$)?s/ );
				if ( w.length < 2 ) {
					w = [ w[ 0 ] + ' ', '' ];
				}
				const credit = attrs( wrap.appendChild( el( 'a', 'gs-suggest-credit', w[ 0 ] ) ), {
					href: cfg.credit.url,
					target: '_blank',
					rel: ( true === cfg.credit.sponsored ? 'sponsored ' : '' ) + 'nofollow noopener noreferrer'
				} );
				credit.append( el( 'strong', '', cfg.credit.name ), w.slice( 1 ).join( '' ) );
				if ( cfg.credit.note ) {
					credit.appendChild( hidden( ' ' + cfg.credit.note ) );
				}
			}
			status.textContent = options.length ? format( pages ? text.foundContent : text.found, number( found ) ) : format( text.none, q );
			shown = q;
			open();
		}

		// An answer with its count and hits (grouped_hits for the grouped search).
		const listed = ( result ) => Array.isArray( result.hits ) || ( !! ext && Array.isArray( result.grouped_hits ) );
		const valid = ( result ) => result && ! result.error && listed( result ) && num( result.found );

		function search() {
			const q = query();
			// A key per collection; 6 products and 3 pages at most.
			const searches = ext ? ext.searches( q ) : [ products, content ].filter( Boolean ).map( ( c ) => (
				{ collection: c.name, q, per_page: c === products ? 6 : 3, include_fields: c.fields, 'x-typesense-api-key': c.key }
			) );
			// Each key once, in its search, in a text/plain body: no preflight.
			const url = cfg.url.replace( /\/+$/, '' ) + '/multi_search';
			cancel();
			const mine = seq;
			// 2 s at most: a later answer is dropped, the dropdown closes.
			const stop = setTimeout( () => {
				if ( mine === seq ) {
					cancel();
					close();
				}
			}, 2000 );
			// 300 ms without an answer: the loading signal, announced once.
			wait = setTimeout( () => {
				if ( ! opened ) {
					clear();
				}
				if ( ! loading.isConnected ) {
					wrap.appendChild( loading );
					status.textContent = str( text.loading );
				}
				open();
			}, 300 );
			abort = window.AbortController ? new AbortController() : null;
			started = true === show.time ? clock() : 0;
			fetch( url, { method: 'POST', headers: { 'Content-Type': 'text/plain' }, body: JSON.stringify( { searches: searches } ), credentials: 'omit', signal: abort && abort.signal } )
				.then( ( response ) => {
					if ( ! response.ok ) {
						throw new Error( response.status );
					}
					return response.json();
				} )
				.then( ( answer ) => {
					let results = answer && answer.results;
					if ( mine !== seq ) {
						return;
					}
					if ( ! Array.isArray( results ) || results.length !== searches.length || ! results.some( valid ) ) {
						throw new Error( 'answer' );
					}
					clearTimeout( stop );
					// Which sets answered.
					const ok = results.map( ( r ) => !! valid( r ) );
					results = results.map( ( r ) => ( valid( r ) ? r : { found: 0, hits: [] } ) );
					if ( ext ) {
						return ext.draw( q, results, ok );
					}
					const productHits = products ? results[ 0 ].hits.slice( 0, 6 ) : [];
					const contentHits = content ? results[ searches.length - 1 ].hits.slice( 0, 3 ) : [];
					const pages = !! text.foundContent && contentHits.length > 0 && ! ( products && ( ! ok[ 0 ] || results[ 0 ].found ) );
					render( q, results[ pages ? searches.length - 1 : 0 ].found, productHits, contentHits, pages );
				} )
				.catch( () => {
					clearTimeout( stop );
					if ( mine === seq ) {
						close();
					}
				} );
		}

		// Nothing searching: the loading signal goes; a dropdown holding only it closes.
		function idle() {
			if ( loading.isConnected && ! options.length ) {
				return close();
			}
			quiet();
		}

		// Typing clears the selection; nothing while composing.
		function typed() {
			loose = false;
			done( false );
			cancel();
			select( -1 );
			if ( composing ) {
				return idle();
			}
			if ( input.value.trim().length < MIN ) {
				close();
				status.textContent = '';
			} else {
				timer = setTimeout( search, 250 );
			}
		}

		input.addEventListener( 'input', ( event ) => {
			composing = !! event.isComposing;
			typed();
		} );
		input.addEventListener( 'compositionstart', () => {
			composing = true;
			// A search gorillaSearch.open() waits for is dropped: its promise is told now.
			done( false );
			cancel();
			idle();
		} );
		input.addEventListener( 'compositionend', () => {
			composing = false;
			typed();
		} );

		input.addEventListener( 'keydown', ( event ) => {
			const key = event.key;
			const current = shown === query();
			const chosen = opened && current && options[ active ] ? options[ active ].getAttribute( 'href' ) : '';
			const modified = event.shiftKey || event.ctrlKey || event.metaKey || event.altKey;
			if ( event.isComposing ) {
				return;
			}
			const to = ext && /^Page(Up|Down)$/.test( key ) && opened && current && ! modified ? ext.page( key, active ) : -1;
			if ( to >= 0 ) {
				event.preventDefault();
				return select( to );
			}
			if ( /^Arrow(Up|Down)$/.test( key ) && options.length && current ) {
				event.preventDefault();
				if ( ! opened ) {
					return open();
				}
				// Past the last back to the text; up from the text to the last.
				const next = 'ArrowDown' === key ? active + 1 : active - 1;
				if ( next >= options.length ) {
					return select( -1 );
				}
				return select( next < -1 ? options.length - 1 : next );
			}
			// Home and End: the first and last suggestion while one is selected.
			if ( /^(Home|End)$/.test( key ) && opened && current && active >= 0 && ! modified ) {
				event.preventDefault();
				return select( 'Home' === key ? 0 : options.length - 1 );
			}
			// Ctrl or Cmd+Enter: the suggestion in a new tab; this page stays.
			if ( 'Enter' === key && chosen && ( event.ctrlKey || event.metaKey ) ) {
				event.preventDefault();
				return window.open( chosen, '_blank', 'noopener' );
			}
			const after = 'Tab' === key && ! modified && opened && current && link();
			if ( after ) {
				event.preventDefault();
				cancel();
				select( -1 );
				return after.focus();
			}
			if ( /^(Escape|Enter|Tab)$/.test( key ) ) {
				if ( 'Escape' === key && opened ) {
					// Esc closes the dropdown, not a theme's overlay.
					event.preventDefault();
					event.stopPropagation();
				}
				cancel();
				close();
			}
			if ( 'Enter' === key && chosen ) {
				event.preventDefault();
				location.assign( chosen );
			}
		} );

		// Focus anywhere but the box and its links closes.
		const leave = ( event ) => {
			if ( event.relatedTarget !== input && ! wrap.contains( event.relatedTarget ) ) {
				cancel();
				close();
			}
		};
		input.addEventListener( 'blur', leave );
		wrap.addEventListener( 'focusout', leave );
		wrap.addEventListener( 'mousedown', ( event ) => event.preventDefault() );
		// On it: Shift+Tab and Esc back to the box; Tab goes on from the box. Tab and Esc close.
		wrap.addEventListener( 'keydown', ( event ) => {
			const esc = 'Escape' === event.key;
			if ( event.target !== link() || ! ( esc || 'Tab' === event.key ) || event.ctrlKey || event.metaKey || event.altKey ) {
				return;
			}
			if ( esc || event.shiftKey ) {
				event.preventDefault();
				event.stopPropagation();
			}
			input.focus();
			if ( esc || ! event.shiftKey ) {
				close();
				// One Tab, from the box, for pop-up traps.
				if ( ! esc && ( event.stopPropagation(), ! input.dispatchEvent( new KeyboardEvent( 'keydown', { key: 'Tab', code: 'Tab', keyCode: 9, which: 9, bubbles: true, cancelable: true } ) ) ) ) {
					event.preventDefault();
				}
			}
		} );

		boxes.push( {
			input: input,
			place: () => opened && place(),
			remove: () => {
				cancel();
				done( false );
				wrap.remove();
				status.remove();
			}
		} );

		// Text typed before this script ran searches at once.
		if ( document.activeElement === input && input.value !== input.defaultValue && input.value.trim().length >= MIN ) {
			search();
		}
		if ( ext ) {
			ext.ready();
		}
		// A page not found: the filled box opens in the top window once seen with room under it, or on a click.
		if ( ! opening && E.hasAttribute.call( form, 'data-gorilla-search-open' ) && query().length >= MIN && window.top === window.self ) {
			opening = true;
			const on = [ 'keydown', 'pointerdown', 'focusin' ];
			// Esc, a click or focus anywhere but the box and its list closes it.
			const end = ( event ) => {
				if ( 'keydown' === event.type ? 'Escape' === event.key : event.target !== input && ! wrap.contains( event.target ) ) {
					on.forEach( ( type ) => document.removeEventListener( type, end, true ) );
					loose = false;
					cancel();
					close();
				}
			};
			// Until then it waits; typing in it or going to another field ends that.
			const until = [ 'visibilitychange', 'scroll', 'resize', 'click', 'input', 'focusin' ];
			const go = ( { type, target } ) => {
				const user = /^(click|input|focusin)$/.test( type );
				const at = spot();
				if ( user ? ( target === input ) === ( 'focusin' === type ) : 'visible' !== document.visibilityState || at.left === at.right || at.top < 0 || at.below < ROOM ) {
					return;
				}
				until.forEach( ( name ) => removeEventListener( name, go, true ) );
				if ( ! user ) {
					loose = true;
					on.forEach( ( name ) => document.addEventListener( name, end, true ) );
				}
				if ( ! user || 'click' === type ) {
					search();
				}
			};
			until.forEach( ( name ) => addEventListener( name, go, true ) );
			go( {} );
		}
	}

	function init() {
		document.querySelectorAll( 'form[data-gorilla-search]:not([data-gorilla-search-ready])' ).forEach( ( form ) => {
			E.setAttribute.call( form, 'data-gorilla-search-ready', '' );
			// A bad form stops only itself.
			try {
				const input = [ ...E.querySelectorAll.call( form, 'input[name="s"]:enabled' ) ].find( textBox );
				if ( input && fine( form, 'method', 'action' ) && sends( form ).every( ( n ) => fine( n, 'formmethod', 'formaction' ) ) ) {
					setup( form, input );
				}
			} catch ( e ) {}
		} );
	}

	[ 'resize', 'scroll' ].forEach( ( type ) => {
		addEventListener( type, () => boxes.forEach( ( box ) => box.place() ), { capture: true, passive: true } );
	} );
	// After a swap: gone boxes go, new ones suggest.
	document.addEventListener( 'gorilla_search_swapped', () => {
		boxes = boxes.filter( ( box ) => document.contains( box.input ) || box.remove() );
		init();
	} );

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
