/**
 * File: js/search-grouped.js
 * Version: 0.1.10
 * Description: The grouped dropdown (the website's request for grouped suggestions), printed
 *              before js/search.js only while the site switches it on (SearchBox::grouped(); cfg.grouped). It gives
 *              js/search.js one part per box (window.gorillaSearchGrouped( box )): the searches of the one request
 *              (products as the flat dropdown's, then one content search whose key groups by post type: two at most);
 *              the drawing (groups with an icon, a heading and a count, each cut to its own size, two columns once
 *              the dropdown is wide enough, the typed letters marked, a typo line, "See all results", key hints, the
 *              timing line when switched on (js/search.js's took()) and the credit in the foot, one line when one
 *              of the searches failed, a live-region sentence with each group's count when there are two or more);
 *              PgDn and PgUp between groups. The public interface:
 *              gorillaSearch.open( input, words ), a promise of true once the words' suggestions are drawn; the
 *              events gorilla_search_ready (a box is set up) and gorilla_search_render (cancelable: the theme draws
 *              the answer itself; its detail frozen, its values untrusted plain text). Every text goes in as text: a
 *              mark is an element the script makes around part of a text, never HTML from the index. Lookups by a
 *              name from the index or the config use Map and WeakMap, so no Object.prototype name reaches them.
 *              Browsers (the developers' guide): one without Unicode property escapes (before Chrome 64,
 *              Firefox 78, Safari 11.1) cannot parse this file, so window.gorillaSearchGrouped stays undefined and
 *              js/search.js draws the flat dropdown; Intl dateStyle (about 2020) gives the long date. A word holds
 *              its combining marks, and the typed letters are marked on the text's own letters (cut()).
 */
( function () {
	'use strict';

	const str = ( value ) => ( 'string' === typeof value ? value : '' );
	const num = Number.isFinite;
	// Each box's part by its input, for gorillaSearch.open(); a box gone from the page lets its part go.
	const parts = new WeakMap();

	// Words for matching and marking: letters, their combining marks and digits, lower case, accents folded (a word
	// written with a combining mark is one word, as the index reads it).
	const fold = ( value ) => String( value ).toLowerCase().normalize( 'NFD' ).replace( /[\u0300-\u036f]/g, '' );
	const words = ( value ) => fold( value ).match( /[\p{L}\p{M}\p{N}]+/gu ) || [];
	// How much of piece (its own code units) holds the first len units of its folded form: folding can change a
	// text's length (a combining mark dropped, a capital that lower-cases to two), so the cut is counted character
	// by character, and the marks that follow the last character marked go with it.
	function cut( piece, len ) {
		let folded = 0;
		let at = 0;
		for ( const ch of piece ) {
			const add = fold( ch ).length;
			if ( folded >= len && add > 0 ) {
				break;
			}
			folded += add;
			at += ch.length;
		}
		return at;
	}

	// The edit distance of two short words (the typo line).
	function distance( a, b ) {
		const row = [];
		for ( let j = 0; j <= b.length; j++ ) {
			row[ j ] = j;
		}
		for ( let i = 1; i <= a.length; i++ ) {
			let prev = row[ 0 ];
			row[ 0 ] = i;
			for ( let j = 1; j <= b.length; j++ ) {
				const next = row[ j ];
				row[ j ] = Math.min( row[ j ] + 1, row[ j - 1 ] + 1, prev + ( a[ i - 1 ] === b[ j - 1 ] ? 0 : 1 ) );
				prev = next;
			}
		}
		return row[ b.length ];
	}

	// The words the search server matched in a hit's title and excerpt (both answer formats), folded.
	function tokens( hit ) {
		const out = [];
		const add = ( list ) => ( Array.isArray( list ) ? list : [] ).forEach( ( t ) => 'string' === typeof t && out.push( fold( t ) ) );
		const h = ( hit && hit.highlight ) || {};
		[ 'title', 'excerpt' ].forEach( ( field ) => add( h[ field ] && h[ field ].matched_tokens ) );
		( hit && Array.isArray( hit.highlights ) ? hit.highlights : [] ).forEach( ( x ) => add( x && x.matched_tokens ) );
		return out;
	}

	// "Showing results for staging": a typed word (4 letters or more) that no hit's title or excerpt starts a word
	// with, replaced by the word the server matched most often for it; '' when every typed word was found as typed.
	function correction( typed, hits ) {
		let changed = false;
		const fixed = typed.map( ( t ) => {
			if ( t.length < 4 ) {
				return t;
			}
			const tally = new Map();
			let plain = false;
			hits.forEach( ( hit ) => {
				const doc = hit.document || {};
				words( str( doc.title ) + ' ' + str( doc.excerpt ) ).forEach( ( w ) => {
					plain = plain || w.startsWith( t );
				} );
				tokens( hit ).forEach( ( w ) => {
					if ( ! w.startsWith( t ) && distance( t, w.slice( 0, t.length + 1 ) ) <= 2 ) {
						tally.set( w, ( tally.get( w ) || 0 ) + 1 );
					}
				} );
			} );
			const best = [ ...tally.keys() ].sort( ( a, b ) => tally.get( b ) - tally.get( a ) )[ 0 ];
			if ( plain || ! best ) {
				return t;
			}
			changed = true;
			return best;
		} );
		return changed ? fixed.join( ' ' ) : '';
	}

	// A group's or a row's type icon: fixed shapes, hidden from screen readers. A post type named like an
	// Object.prototype member ("constructor") gets the page icon.
	const ICONS = new Map( [
		[ 'products', 'M3.5 5.5h9l-.8 8h-7.4zM6 5.5V4.5a2 2 0 014 0v1' ],
		[ 'post', 'M3.5 2h6l3 3v9h-9zM5.8 8h4.4M5.8 10.8h4.4M9.5 2v3h3' ],
		[ 'page', 'M4.5 2.5h7a2 2 0 012 2v7a2 2 0 01-2 2h-7a2 2 0 01-2-2v-7a2 2 0 012-2zM2.5 6h11' ],
		[ 'topic', 'M6 2.5L4.8 13.5M11.2 2.5L10 13.5M2.8 6h11M2.2 10h11' ]
	] );
	const SVG = { width: '16', height: '16', viewBox: '0 0 16 16', fill: 'none', stroke: 'currentColor', 'stroke-width': '1.5' };
	const SVG_MORE = { 'stroke-linecap': 'round', 'stroke-linejoin': 'round', 'aria-hidden': 'true', focusable: 'false' };

	// Frozen all the way down: one theme's listener cannot change what the next one reads.
	function frozen( value ) {
		if ( value && 'object' === typeof value ) {
			Object.values( value ).forEach( frozen );
			Object.freeze( value );
		}
		return value;
	}

	/*
	 * One box's part. box: what js/search.js shares of the box (its elements, its helpers, its state through now()).
	 */
	window.gorillaSearchGrouped = function ( box ) {
		const { cfg, form, input, wrap, list, status, el, attrs, format, number, safe, hidden, HIDE } = box;
		const G = cfg.grouped;
		const text = cfg.text || {};
		const gtext = G.text || {};
		const show = cfg.show || {};
		const searches = Array.isArray( G.searches ) ? G.searches : [];
		const groups = Array.isArray( G.groups ) ? G.groups : [];
		// The first option of each group, then "See all": PgDn and PgUp move between them.
		let starts = [];
		let reveal = 0;

		function icon( kind ) {
			const ns = 'http://www.w3.org/2000/svg';
			const svg = attrs( attrs( document.createElementNS( ns, 'svg' ), SVG ), SVG_MORE );
			svg.appendChild( document.createElementNS( ns, 'path' ) ).setAttribute( 'd', ICONS.get( kind ) || ICONS.get( 'page' ) );
			return svg;
		}

		// The text into node with the marked words in <mark>: a word that starts with a typed word (its typed part),
		// or a whole word the server matched (a typo it forgave). Text nodes and mark elements only.
		function marked( node, value, typed, matched ) {
			String( value ).split( /([\p{L}\p{M}\p{N}]+)/u ).forEach( ( piece, i ) => {
				if ( ! piece ) {
					return;
				}
				const w = fold( piece );
				let len = 0;
				if ( i % 2 ) {
					typed.forEach( ( t ) => {
						if ( t.length > len && w.startsWith( t ) ) {
							len = t.length;
						}
					} );
					// The folded length back to the piece's own.
					len = len ? cut( piece, len ) : 0;
					if ( ! len && matched.includes( w ) ) {
						len = piece.length;
					}
				}
				if ( len ) {
					node.appendChild( el( 'mark', '', piece.slice( 0, len ) ) );
					if ( len < piece.length ) {
						node.append( piece.slice( len ) );
					}
				} else {
					node.append( piece );
				}
			} );
			return node;
		}

		// A pattern with a node in place of its %s.
		function fill( node, pattern, part ) {
			str( pattern ).split( /(%(?:1\$)?s)/ ).forEach( ( piece ) => {
				node.append( /^%(1\$)?s$/.test( piece ) ? part : piece );
			} );
			return node;
		}

		// A post's date (seconds) in the site's language and time zone; a language or time zone the browser refuses
		// gives way to the browser's own; '' when there is no date.
		function day( seconds ) {
			if ( ! num( seconds ) || seconds <= 0 ) {
				return '';
			}
			const when = new Date( seconds * 1000 );
			const zone = { dateStyle: 'long', timeZone: G.timeZone || undefined };
			const tries = [ [ G.locale, zone ], [ G.locale, { dateStyle: 'long' } ], [ undefined, zone ], [ undefined, { dateStyle: 'long' } ] ];
			for ( const [ locale, options ] of tries ) {
				try {
					return new Intl.DateTimeFormat( locale || undefined, options ).format( when );
				} catch ( e ) {
					// The next, plainer try.
				}
			}
			return '';
		}

		// A page's address as read, its path only.
		function path( url ) {
			const value = new URL( url ).pathname;
			try {
				return decodeURI( value );
			} catch ( e ) {
				return value;
			}
		}

		// One suggestion (mode: products, topic or content; type: its post type, for the icon and the meta line):
		// its type icon, the title with the typed letters marked, then a badge, the excerpt and a line of what its
		// type shows (a post's topic and date, a page's address, a topic's number of posts).
		function row( mode, type, doc, typed, matched, into ) {
			if ( 'products' === mode ) {
				box.product( doc, into );
				const options = box.now().options;
				const node = options[ options.length - 1 ];
				const title = node.querySelector( '.gs-suggest-title' );
				if ( title ) {
					title.textContent = '';
					marked( title, str( doc.title ), typed, matched );
				}
				if ( ! show.image ) {
					// No product images: the products icon in their place, so every row's title starts in one line.
					node.insertBefore( el( 'span', 'gs-suggest-icon' ), node.firstChild ).appendChild( icon( 'products' ) );
				}
				return;
			}
			const url = safe( doc.url );
			const node = box.option( url, 'gs-suggest-page gs-suggest-row', into );
			node.appendChild( el( 'span', 'gs-suggest-icon' ) ).appendChild( icon( 'topic' === mode ? mode : type ) );
			const body = node.appendChild( el( 'span', 'gs-suggest-body' ) );
			const title = marked( body.appendChild( el( 'span', 'gs-suggest-title' ) ), str( doc.title ), typed, matched );
			if ( str( doc.badge ) ) {
				title.append( ' ', el( 'span', 'gs-suggest-badge', doc.badge ) );
			}
			if ( show.excerpt && str( doc.excerpt ) ) {
				marked( body.appendChild( el( 'span', 'gs-suggest-excerpt' ) ), doc.excerpt, typed, matched );
			}
			let meta = '';
			if ( 'topic' === mode ) {
				meta = num( doc.count ) ? format( gtext.posts, number( doc.count ) ) : '';
			} else if ( 'post' === type ) {
				meta = [ str( doc.category ), day( doc.date ) ].filter( Boolean ).join( ' \u00b7 ' );
			} else if ( url ) {
				meta = path( url );
			}
			if ( meta ) {
				body.appendChild( el( 'span', 'gs-suggest-meta', meta ) );
			}
		}

		// The credit in the foot; on the site it points to, the same tab and no new-tab note (the website's request 8).
		// Not an option: Tab from the box reaches it, as "Search the shop for" (js/search.js link()).
		function credit( foot ) {
			const own = '' !== safe( cfg.credit.url );
			let w = String( cfg.credit.text ).split( /%(?:1\$)?s/ );
			if ( w.length < 2 ) {
				w = [ w[ 0 ] + ' ', '' ];
			}
			const link = attrs( foot.appendChild( el( 'a', 'gs-suggest-credit', w[ 0 ] ) ), { href: cfg.credit.url } );
			if ( ! own ) {
				attrs( link, { target: '_blank', rel: ( true === cfg.credit.sponsored ? 'sponsored ' : '' ) + 'nofollow noopener noreferrer' } );
			}
			link.append( el( 'strong', '', cfg.credit.name ), w.slice( 1 ).join( '' ) );
			if ( cfg.credit.note && ! own ) {
				link.appendChild( hidden( ' ' + cfg.credit.note ) );
			}
		}

		// What a theme gets with gorilla_search_render: each hit's document as the server returned it (untrusted
		// plain text: a theme puts it in with textContent), its link checked as the dropdown's.
		const share = ( sets ) => sets.map( ( s ) => ( {
			group: s.group,
			label: s.label,
			found: s.found,
			hits: s.hits.map( ( hit ) => Object.assign( {}, hit.document, { url: safe( ( hit.document || {} ).url ) } ) )
		} ) );

		// A group's hits and count from its search's answer: products as they come; posts and pages from the
		// content search's groups (grouped_hits, one per post type), the group's post types together, best first.
		function collect( g, result ) {
			const types = Array.isArray( g.types ) ? g.types : [];
			if ( ! types.length ) {
				return { found: result.found, hits: Array.isArray( result.hits ) ? result.hits : [] };
			}
			let found = 0;
			let hits = [];
			( Array.isArray( result.grouped_hits ) ? result.grouped_hits : [] ).forEach( ( one ) => {
				const key = one && Array.isArray( one.group_key ) ? one.group_key[ 0 ] : '';
				if ( types.includes( key ) && Array.isArray( one.hits ) ) {
					found += num( one.found ) ? one.found : one.hits.length;
					hits = hits.concat( one.hits );
				}
			} );
			if ( types.length > 1 ) {
				// Equal matches the newest first, as the results page sorts (_text_match:desc,date:desc). The score is a
				// 64-bit number a JavaScript number rounds: text_match_info.score holds it exactly, as text.
				const score = ( hit ) => {
					const s = hit && hit.text_match_info ? hit.text_match_info.score : '';
					const n = hit && num( hit.text_match ) ? Math.max( 0, Math.floor( hit.text_match ) ) : 0;
					// A browser without BigInt (Safari 13 and older) compares the rounded number, as 1.0.0 did.
					if ( 'function' !== typeof BigInt ) {
						return n;
					}
					return 'string' === typeof s && /^[0-9]{1,20}$/.test( s ) ? BigInt( s ) : BigInt( n );
				};
				const date = ( hit ) => ( hit && hit.document && num( hit.document.date ) ? hit.document.date : 0 );
				hits.sort( ( a, b ) => {
					const x = score( a );
					const y = score( b );
					return ( y > x ? 1 : ( y < x ? -1 : 0 ) ) || date( b ) - date( a );
				} );
			}
			return { found, hits };
		}

		// The request's answers in the config's order (ok: which of them answered), drawn by group in the groups'
		// order, each group cut to its size; a group with nothing found is left out.
		function draw( q, results, ok ) {
			const typed = words( q );
			const sets = groups.map( ( g ) => {
				const got = collect( g, results[ g.search ] || { found: 0, hits: [] } );
				const types = Array.isArray( g.types ) ? g.types : [];
				// Products have no post types here; topics are one type of their own (cfg.grouped.topic).
				let mode = types.length ? 'content' : 'products';
				if ( 1 === types.length && str( G.topic ) && types[ 0 ] === G.topic ) {
					mode = 'topic';
				}
				// The heading's icon: products, topics, the group's one post type, or the page icon for "More results".
				const kind = 'content' === mode ? ( 1 === types.length ? str( types[ 0 ] ) : 'page' ) : mode;
				return { group: str( g.group ), label: str( g.label ), mode, kind, found: got.found, hits: got.hits.slice( 0, g.limit ) };
			} ).filter( ( s ) => s.found > 0 && s.hits.length );
			const failed = Array.isArray( ok ) && ok.includes( false );
			const hits = [].concat( ...sets.map( ( s ) => s.hits ) );
			const matched = [].concat( ...hits.map( tokens ) );
			const fixed = correction( typed, hits );
			const found = sets.reduce( ( n, s ) => n + s.found, 0 );
			const entering = ! box.now().opened;
			// A reveal still running from the opening stops here: a quick second answer does not replay it.
			clearTimeout( reveal );
			wrap.removeAttribute( 'data-gs-enter' );
			box.quiet();
			box.clear();
			starts = [];
			box.drawn( q );
			const detail = Object.freeze( { input, query: q, found, typo: fixed, failed, groups: frozen( share( sets ) ) } );
			if ( ! input.dispatchEvent( new CustomEvent( 'gorilla_search_render', { bubbles: true, cancelable: true, detail } ) ) ) {
				// The theme draws it: open() is told it was drawn, the dropdown stays closed.
				box.done( true );
				return box.close();
			}
			if ( fixed ) {
				const bar = wrap.insertBefore( el( 'div', 'gs-suggest-bar' ), list );
				fill( bar.appendChild( el( 'span', 'gs-suggest-fix' ) ), gtext.showing, el( 'strong', '', fixed ) );
				bar.appendChild( el( 'span', 'gs-suggest-typed', format( gtext.typed, q ) ) );
			}
			// Two columns once the dropdown is wide enough (the CSS): the first half of the groups, then the rest, so
			// the arrows follow the reading order.
			const half = Math.ceil( sets.length / 2 );
			const cols = [ el( 'div', 'gs-suggest-col' ), el( 'div', 'gs-suggest-col' ) ];
			sets.forEach( ( s, i ) => {
				const group = cols[ i < half ? 0 : 1 ].appendChild( el( 'div', 'gs-suggest-group' ) );
				attrs( group, { role: 'group', 'aria-label': s.label } ).style.setProperty( '--gs-i', String( i ) );
				const heading = attrs( group.appendChild( el( 'div', 'gs-suggest-heading' ) ), HIDE );
				heading.append( icon( s.kind ), el( 'span', 'gs-suggest-label', s.label ), el( 'span', 'gs-suggest-count', number( s.found ) ) );
				starts.push( box.now().options.length );
				s.hits.forEach( ( hit ) => {
					const doc = hit.document || {};
					row( s.mode, str( doc.post_type ) || s.kind, doc, typed, matched, group );
				} );
			} );
			cols.forEach( ( col ) => col.childNodes.length && list.appendChild( attrs( col, { role: 'presentation' } ) ) );
			list.classList.toggle( 'gs-suggest-list--two', 2 === list.childNodes.length );
			const options = box.now().options;
			// The link counts what its page lists: the products where there are some; a shop's pages and posts without
			// products (their words and link, as the flat dropdown's; topics are not on that page); else every group.
			const of = ( mode ) => sets.reduce( ( n, s ) => n + ( mode === s.mode ? s.found : 0 ), 0 );
			const products = of( 'products' );
			const listed = of( 'content' );
			// Only when each products search answered, with none: a failed one keeps the ordinary link.
			const empty = ( g ) => ( Array.isArray( g.types ) && g.types.length > 0 ) || ( ! ( Array.isArray( ok ) && false === ok[ g.search ] ) && ! ( results[ g.search ] && results[ g.search ].found ) );
			const pages = !! text.foundContent && listed > 0 && groups.every( empty );
			const all = box.resultsUrl( q, pages );
			const foot = el( 'div', 'gs-suggest-foot' );
			if ( options.length ) {
				box.option( all, 'gs-suggest-all', foot ).textContent = pages ? format( text.seeAllContent, number( listed ) ) : format( gtext.seeAll, number( products || found ) );
				list.setAttribute( 'aria-owns', options[ options.length - 1 ].id );
				starts.push( options.length - 1 );
				const keys = attrs( foot.appendChild( el( 'span', 'gs-suggest-keys' ) ), HIDE );
				( Array.isArray( gtext.keys ) ? gtext.keys : [] ).forEach( ( k ) => {
					keys.appendChild( el( 'span', '' ) ).append( el( 'kbd', '', str( k[ 0 ] ) ), ' ' + str( k[ 1 ] ) );
				} );
				// After the key hints, before the credit (as drawn).
				const time = box.took( found );
				if ( time ) {
					foot.appendChild( time );
				}
				if ( cfg.credit ) {
					credit( foot );
				}
			} else {
				const none = wrap.insertBefore( el( 'div', 'gs-suggest-none' ), list );
				none.append( el( 'strong', '', format( gtext.none, q ) ), el( 'span', 'gs-suggest-hint', str( gtext.hint ) ) );
				attrs( foot.appendChild( el( 'a', 'gs-suggest-all', format( text.searchAll, q ) ) ), { href: all } );
			}
			if ( failed ) {
				// One of the searches failed: what is shown may be incomplete, said once, plainly.
				foot.appendChild( el( 'span', 'gs-suggest-failed', str( gtext.failed ) ) );
			}
			wrap.appendChild( foot );
			// One sentence: the total, each group's count when there are two groups or more, the word searched
			// instead, a failed search.
			status.textContent = [
				options.length ? format( gtext.found, number( found ) ) : format( gtext.none, q ),
				sets.length > 1 ? sets.map( ( s ) => format( gtext.group, number( s.found ), s.label ) ).join( ', ' ) : '',
				fixed ? format( gtext.showing, fixed ) : '',
				failed ? str( gtext.failed ).replace( /\.$/, '' ) : ''
			].filter( Boolean ).join( '. ' );
			if ( entering ) {
				// The reveal, on opening only (none with reduced motion: the CSS).
				wrap.setAttribute( 'data-gs-enter', '' );
				reveal = setTimeout( () => wrap.removeAttribute( 'data-gs-enter' ), 700 );
			}
			box.open();
			if ( box.now().opened ) {
				box.done( true );
			}
		}

		const part = {
			// The one request's searches: products as the flat dropdown's, then the content search, whose key embeds
			// the grouping, the groups a page and the hits a group.
			searches: ( q ) => searches.map( ( s ) => (
				{ collection: s.collection, q, per_page: s.limit, include_fields: s.fields, 'x-typesense-api-key': s.key }
			) ),
			draw,
			// PgDn: the first option of the next group ("See all" last); PgUp: of this group, or the one before;
			// -1 when nothing is listed, so the page scrolls as usual.
			page: ( key, active ) => {
				const here = starts.filter( ( start ) => start <= active ).length - 1;
				if ( ! starts.length ) {
					return -1;
				}
				if ( 'PageDown' === key ) {
					return starts[ Math.min( here + 1, starts.length - 1 ) ];
				}
				return here < 0 ? starts[ 0 ] : starts[ Math.max( here - ( starts[ here ] === active ? 1 : 0 ), 0 ) ];
			},
			// The words in the box, searched at once (no pause), the box focused; true once drawn.
			open: ( value ) => new Promise( ( resolve ) => {
				box.done( false );
				if ( 'string' === typeof value ) {
					input.value = value;
				}
				if ( document.activeElement !== input ) {
					input.focus();
				}
				box.cancel();
				box.select( -1 );
				if ( box.now().composing || input.value.trim().length < box.MIN ) {
					box.close();
					return resolve( false );
				}
				box.wait( resolve );
				box.search();
			} ),
			// The box is set up: a theme may call gorillaSearch.open() on it (instead of watching the attribute).
			ready: () => form.dispatchEvent( new CustomEvent( 'gorilla_search_ready', { bubbles: true, detail: Object.freeze( { input } ) } ) )
		};
		parts.set( input, part );
		return part;
	};

	/*
	 * gorillaSearch.open( input, words ): puts the words in a box js/search.js set up (its own words without them),
	 * opens its suggestions at once, and gives a promise of true once they are drawn (or a theme drew them), false
	 * when they are not (too short, a failure, another search first, no such box).
	 */
	window.gorillaSearch = Object.assign( window.gorillaSearch || {}, {
		open: ( input, value ) => {
			const part = input && document.contains( input ) ? parts.get( input ) : null;
			return part ? part.open( value ) : Promise.resolve( false );
		}
	} );
}() );
