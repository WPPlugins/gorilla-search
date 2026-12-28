/**
 * File: js/admin.js
 * Version: 0.1.64
 * Description: The admin page's one script, plain JavaScript with no dependency, text only, never HTML:
 *              - data-gd-copy="<textarea id>": copies the field and says so in the status line beside it; a copy that
 *                worked gives the focus back to the button, a failed one focuses and selects the text;
 *              - data-gd-reveal="<input id>": shows or hides a key field's characters; while the key is shown the
 *                button's word and name become its data-gd-hide and data-gd-hide-label ("Hide", "Hide admin key"),
 *                and Show's come back when it is hidden;
 *              - data-gd-once on a form: sent once, its submit buttons disabled right after (a connect takes seconds,
 *                and a second one would ask the service for keys again), the form's status region says it is
 *                working (WordPress's own spinner first, so it is clear at once that it is working, hidden from
 *                screen readers, then the words) and takes the keyboard focus the disabled button had; usable again when the browser shows
 *                the page from its back-forward cache, or 90 s after sending when no new page loaded (a form that
 *                installs the background helper gives its own seconds as the attribute's value, data-gd-once="480");
 *              - data-gd-progress="<the poll's address>" on Overview's state banner and Tools' Rebuild card while an
 *                index is being built: asks the read-only progress action every 10 s (not while the tab is
 *                hidden), writes the summary line, the one bar, the time left (from the second answer on) and each
 *                source's line, and when nothing indexes any more stops and puts the answer's message ("Search is
 *                live on your shop.") in the heading's text span and the status region; the icon follows the
 *                outcome. Only numbers change, nothing animates (reduced motion needs nothing more); without
 *                JavaScript the card's Refresh link does the same. Only .gd-progress[data-gd-progress] inside
 *                #gd-admin, only an address with the origin and path of the site's admin-ajax (ajaxurl resolved
 *                against the page); an ok answer that is not JSON ends the poll. Once done the leave line and
 *                "While you wait" (data-gd-progress-wait) are hidden and "Show the new status" shown; the "keeps its own search" paragraph follows the answer's
 *                takes_over on every answer. On Overview the banner takes the ending's tone, and a stopped or
 *                disconnected store empties the tab but the banner's heading and that link. When the
 *                answer says search is live and usable, Overview hides the classic steps in place; the page
 *                never loads by itself (WCAG 2.2.1), and the link stays for the whole new page;
 *              - a closed one-time message (WordPress's close button) no longer marks the field it was about as
 *                invalid (aria-invalid and its id in aria-describedby are taken off);
 *              - the house tooltips (.gd-tooltip-wrapper, WCAG 1.4.13): a tap or a click opens one and closes the
 *                others, Escape dismisses it, a press elsewhere closes it; a "?" that links to the guide opens it in a
 *                new tab on a click or a key press (a mouse press then lets go of its focus), and on a touch screen
 *                on the second tap, the first showing its text; as it shows, its text is kept inside the window and
 *                inside every ancestor that clips (narrower if need be, moved sideways, its arrow still at the "?");
 *              - the redesigned indexing screen (data-gd-indexing, Admin\Indexing, behind its switch): the same poll,
 *                but the percentage, the bar out of 100, the time left and the steps' states come from the answer
 *                (Indexing::poll_fields()), never from the browser's own count; the percentage never goes lower
 *                while the build goes on (only a stop shows where it stopped), and once search is live it reads 100%
 *                (data-gd-percent-live); the steps' numbers keep the language's digits (data-gd-step-mark);
 *              - data-gd-toggle="<region id>" (Connection's Change key, 0.1.50): opens its form under the row in place
 *                (aria-expanded) and focuses the field; the button again or Escape inside it closes it with no page
 *                load and keeps what was typed, data-gd-close="<region id>" (Cancel) closes it and empties the field;
 *                each gives the focus back to Change key (Escape not while a "?" in it is open); both are links to the
 *                tab, so a page without the script still works, and a click with a modifier key or another mouse
 *                button opens that link as the browser would (a new tab); the space bar answers once, unmodified;
 *                while the form is being sent Cancel is its plain link; closing it removes gs_change from the address
 *                (history.replaceState), so a reload does not open it again;
 *              - data-gd-hide-next (Overview's Next steps): Hide takes the section away at once and saves it behind
 *                the page with the link's own address; the focus goes to the state card's heading above it. Without
 *                the script, or with a modifier key, it is the plain link;
 *              - data-gd-get="install" or "activate" (Help's cards of our other plugins): WordPress's own script
 *                (wp.updates) installs and activates the plugin in place, with WordPress's checks, the button saying
 *                where it is; a refusal shows WordPress's words under it and the button works again. Without that
 *                script, or with a modifier key, it is a plain link to WordPress's own screen.
 */

( function () {
	'use strict';

	function say( button, done ) {
		var message = button.parentNode.querySelector( '.gd-copy-message' );
		var words   = button.getAttribute( done ? 'data-gd-copied' : 'data-gd-copy-failed' ) || '';
		if ( message ) {
			// Emptied first, then written: the same words twice are announced twice.
			message.textContent = '';
			window.setTimeout( function () {
				message.textContent = words;
			}, 50 );
		}
	}

	// WordPress's close button on a one-time message: the field the message was about is no longer marked invalid,
	// and no longer described by a message that is gone.
	document.addEventListener( 'click', function ( event ) {
		var close = event.target.closest ? event.target.closest( '#gd-admin .notice-dismiss' ) : null;
		var notice = close ? close.closest( '.notice' ) : null;
		var fields;
		var i;
		var ids;
		if ( ! notice || ! notice.id ) {
			return;
		}
		fields = document.querySelectorAll( '#gd-admin [aria-describedby]' );
		for ( i = 0; i < fields.length; i++ ) {
			ids = fields[ i ].getAttribute( 'aria-describedby' ).split( /\s+/ );
			if ( -1 === ids.indexOf( notice.id ) ) {
				continue;
			}
			ids = ids.filter( function ( id ) {
				return id && id !== notice.id;
			} );
			fields[ i ].removeAttribute( 'aria-invalid' );
			if ( ids.length ) {
				fields[ i ].setAttribute( 'aria-describedby', ids.join( ' ' ) );
			} else {
				fields[ i ].removeAttribute( 'aria-describedby' );
			}
		}
	} );

	document.addEventListener( 'click', function ( event ) {
		var hide = event.target.closest ? event.target.closest( '[data-gd-hide-next]' ) : null;
		var next = hide ? hide.closest( '[data-gd-next]' ) : null;
		var heading;
		if ( ! next || ! window.fetch || event.button || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey ) {
			return;
		}
		event.preventDefault();
		// Saved even when the person leaves the page at once; the answer sends to Overview, which is not needed here.
		window.fetch( hide.href, { credentials: 'same-origin', keepalive: true, redirect: 'manual' } ).catch( function () {} );
		heading = document.querySelector( '#gd-admin .gd-banner h2' );
		next.parentNode.removeChild( next );
		if ( heading ) {
			heading.setAttribute( 'tabindex', '-1' );
			heading.focus( { preventScroll: true } );
		}
	} );

	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest ? event.target.closest( '[data-gd-get]' ) : null;
		var updates = window.wp && window.wp.updates;
		var words;
		var problem;
		var before;

		function say( text ) {
			words.textContent = text;
			window.wp.a11y.speak( text + ': ' + button.dataset.name );
		}

		function failed( answer ) {
			button.removeAttribute( 'aria-disabled' );
			words.textContent   = before;
			problem.textContent = answer && 'string' === typeof answer.errorMessage && answer.errorMessage ? answer.errorMessage : button.dataset.failed;
			problem.hidden      = false;
			window.wp.a11y.speak( problem.textContent, 'assertive' );
		}

		// WordPress does one thing at a time, and forgets an activation that is asked for while it is busy.
		function activate() {
			if ( updates.ajaxLocked ) {
				window.setTimeout( activate, 100 );
				return;
			}
			before = button.dataset.activate;
			button.dataset.gdGet = 'activate';
			say( button.dataset.activating );
			updates.activatePlugin( {
				name: button.dataset.name,
				slug: button.dataset.slug,
				plugin: button.dataset.plugin,
				success: function () {
					button.dataset.gdGet = 'active';
					// Words from here on, no longer a link; the keyboard stays where it is.
					button.setAttribute( 'tabindex', '-1' );
					button.removeAttribute( 'href' );
					button.removeAttribute( 'aria-disabled' );
					say( button.dataset.active );
				},
				error: failed
			} );
		}

		if ( ! button || ! updates || ! updates.activatePlugin || event.button || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey ) {
			return;
		}
		event.preventDefault();
		if ( button.getAttribute( 'aria-disabled' ) || 'active' === button.dataset.gdGet ) {
			return;
		}
		words   = button.firstElementChild;
		problem = button.closest( 'li' ).querySelector( '.gd-more-problem' );
		before  = words.textContent;
		problem.hidden = true;
		button.setAttribute( 'aria-disabled', 'true' );
		if ( 'activate' === button.dataset.gdGet ) {
			activate();
			return;
		}
		say( button.dataset.installing );
		updates.installPlugin( { slug: button.dataset.slug, success: activate, error: failed } );
	} );

	document.addEventListener( 'click', function ( event ) {
		var target = event.target.closest ? event.target : null;
		var reveal = target ? target.closest( '[data-gd-reveal]' ) : null;
		var input;
		var shown;
		if ( reveal ) {
			input = document.getElementById( reveal.getAttribute( 'data-gd-reveal' ) );
			if ( input ) {
				shown = 'text' === input.type;
				if ( undefined === reveal.dataset.gdShow ) {
					// The button's own words, kept the first time, so Hide can give them back.
					reveal.dataset.gdShow      = reveal.textContent;
					reveal.dataset.gdShowLabel = reveal.getAttribute( 'aria-label' ) || '';
				}
				input.type = shown ? 'password' : 'text';
				// The visible word and the name say what the next press does: Show, or Hide while the key is shown.
				reveal.textContent = shown ? reveal.dataset.gdShow : ( reveal.dataset.gdHide || reveal.dataset.gdShow );
				reveal.setAttribute( 'aria-label', shown ? reveal.dataset.gdShowLabel : ( reveal.dataset.gdHideLabel || reveal.dataset.gdShowLabel ) );
			}
		}
	} );

	document.addEventListener( 'submit', function ( event ) {
		var form = event.target;
		var buttons;
		var region;
		var focused;
		var wait;
		var i;
		if ( ! form || ! form.hasAttribute || ! form.hasAttribute( 'data-gd-once' ) || event.defaultPrevented ) {
			return;
		}
		if ( form.hasAttribute( 'data-gd-sent' ) ) {
			event.preventDefault();
			return;
		}
		form.setAttribute( 'data-gd-sent', '1' );
		buttons = form.querySelectorAll( 'button[type="submit"], input[type="submit"]' );
		focused = form.contains( document.activeElement );
		region  = form.querySelector( '[data-gd-working]' );
		// Disabled after the browser has built what it sends: a button disabled inside this event is left out, and the
		// one pressed may carry a value (the move button on a copy). data-gd-sent stops a second send meanwhile.
		window.setTimeout( function () {
			for ( i = 0; i < buttons.length; i++ ) {
				buttons[ i ].disabled = true;
			}
			// A disabled button drops the keyboard focus: it goes to the status region, still empty, and the words
			// written after it are announced once by the live region, not again as the focused element's text.
			if ( focused && region ) {
				region.setAttribute( 'tabindex', '-1' );
				region.focus();
				working( form, true );
			}
		}, 0 );
		// Say that it is working, in the form's status region (WCAG 4.1.3).
		if ( ! focused || ! region ) {
			working( form, true );
		}
		// No new page after 90 seconds (the request was lost, or answered without a page): usable again. A connect
		// may wait up to 25 s on the service and then test the keys on the node. A form that also installs the
		// background helper names its own wait in seconds (data-gd-once="480"): the install may take minutes.
		wait = parseInt( form.getAttribute( 'data-gd-once' ), 10 );
		window.setTimeout( function () {
			release( form );
		}, wait > 0 ? wait * 1000 : 90000 );
	} );

	function release( form ) {
		var buttons = form.querySelectorAll( 'button[type="submit"], input[type="submit"]' );
		var region;
		var i;
		form.removeAttribute( 'data-gd-sent' );
		for ( i = 0; i < buttons.length; i++ ) {
			buttons[ i ].disabled = false;
		}
		region = working( form, false );
		// The region took the focus only while the form was sending.
		if ( region ) {
			region.removeAttribute( 'tabindex' );
		}
	}

	// Writes or empties the form's status region; returns it (null when the form has none). While working, WordPress's
	// own spinner comes first (so it is clear at once that it is working), hidden from screen readers, which
	// read the words only.
	function working( form, on ) {
		var region = form.querySelector( '[data-gd-working]' );
		var spinner;
		if ( region && ! on ) {
			region.textContent = '';
		} else if ( region ) {
			// The spinner first, then the words, so the live region changes once with its whole line.
			spinner = document.createElement( 'span' );
			spinner.className = 'spinner is-active';
			spinner.setAttribute( 'aria-hidden', 'true' );
			region.textContent = '';
			region.appendChild( spinner );
			region.appendChild( document.createTextNode( region.getAttribute( 'data-gd-working' ) ) );
		}
		return region;
	}

	window.addEventListener( 'pageshow', function ( event ) {
		var forms;
		var i;
		if ( ! event.persisted ) {
			return;
		}
		forms = document.querySelectorAll( 'form[data-gd-sent]' );
		for ( i = 0; i < forms.length; i++ ) {
			release( forms[ i ] );
		}
	} );

	function show( box, data ) {
		var names  = Object.keys( data.sources || {} );
		var card   = box.closest ? box.closest( '.gd-card' ) : null;
		var before = card ? card.querySelector( '[data-gd-progress-before]' ) : null;
		var line;
		var i;
		// The take-over line follows the server's one rule on every answer.
		if ( before ) {
			before.hidden = ! data.takes_over;
		}
		if ( box.hasAttribute( 'data-gd-indexing' ) ) {
			indexing( box, data );
		} else {
			summary( box, data );
		}
		for ( i = 0; i < names.length; i++ ) {
			line = box.querySelector( '[data-gd-progress-line="' + names[ i ] + '"]' );
			if ( line ) {
				line.textContent = String( data.sources[ names[ i ] ].line || '' );
				// A source's own line shows when the answer says so: a stop, or getting ready beside a running source.
				if ( 'shown' in data.sources[ names[ i ] ] ) {
					line.hidden = ! data.sources[ names[ i ] ].shown;
				}
			}
		}
	}

	// The one summary line, the one bar and the time left: the bar is not shown while the build is
	// getting ready; the time left is estimated from the rate seen so far, and said only from the second answer on.
	function summary( box, data ) {
		var words = box.querySelector( '[data-gd-progress-summary]' );
		var bar   = box.querySelector( '[data-gd-progress-total]' );
		var eta   = box.querySelector( '[data-gd-progress-eta]' );
		var sent  = Number( data.sent ) || 0;
		var total = Number( data.total ) || 0;
		var now   = Date.now();
		var seen;
		var rate;
		var minutes;
		if ( words && 'string' === typeof data.summary ) {
			words.textContent = data.summary;
			// The line is printed even when empty, for the poll: shown once the answer has words.
			if ( words.parentNode ) {
				words.parentNode.hidden = '' === data.summary;
			}
		}
		if ( bar ) {
			if ( data.ready || total <= 0 ) {
				bar.hidden = true;
			} else {
				bar.max    = total;
				bar.value  = Math.min( sent, total );
				bar.hidden = false;
			}
		}
		if ( ! eta ) {
			return;
		}
		eta.textContent = '';
		// No sample while getting ready: the clock starts at the first answer that counts.
		if ( data.ready || total <= 0 ) {
			box.gdSeen = [];
			return;
		}
		seen = box.gdSeen || [];
		// A new build (fewer sent than before) starts the count again.
		if ( seen.length && sent < seen[ seen.length - 1 ].sent ) {
			seen = [];
		}
		seen.push( { at: now, sent: sent } );
		box.gdSeen = seen;
		if ( seen.length < 2 || total <= sent ) {
			return;
		}
		rate = ( sent - seen[ 0 ].sent ) / ( ( now - seen[ 0 ].at ) / 1000 );
		if ( ! ( rate > 0 ) ) {
			return;
		}
		minutes = Math.max( 1, Math.ceil( ( total - sent ) / rate / 60 ) );
		eta.textContent = 1 === minutes
			? String( box.getAttribute( 'data-gd-eta-one' ) || '' )
			: String( box.getAttribute( 'data-gd-eta-many' ) || '' ).replace( '%s', minutes.toLocaleString() );
	}

	// The redesigned indexing screen (data-gd-indexing): the answer's percentage, summary, time left and steps,
	// text only. A field the answer lacks leaves its part as drawn.
	function indexing( box, data ) {
		var percent = box.querySelector( '[data-gd-progress-percent]' );
		var words   = box.querySelector( '[data-gd-progress-summary]' );
		var eta     = box.querySelector( '[data-gd-progress-eta]' );
		var bar     = box.querySelector( '[data-gd-progress-total]' );
		var list    = box.querySelector( '[data-gd-step-done]' );
		var steps   = box.querySelectorAll( '[data-gd-step]' );
		var value   = Number( data.percent );
		// Never lower while the build goes on: a total that grows (a source that starts) waits to be caught up.
		var back    = !! bar && 'stopped' !== data.phase && value < Number( bar.value );
		var state;
		var mark;
		var said;
		var i;
		if ( percent && 'string' === typeof data.percent_words && ! back ) {
			percent.textContent = data.percent_words;
		}
		if ( words && 'string' === typeof data.summary ) {
			words.textContent = data.summary;
		}
		if ( eta && 'string' === typeof data.eta_words ) {
			eta.textContent = data.eta_words;
		}
		if ( bar && value >= 0 && value <= 100 && ! back ) {
			bar.max   = 100;
			bar.value = value;
		}
		if ( ! list || ! Array.isArray( data.steps ) ) {
			return;
		}
		for ( i = 0; i < steps.length && i < data.steps.length; i++ ) {
			state = String( data.steps[ i ] );
			if ( -1 === [ 'done', 'current', 'next' ].indexOf( state ) ) {
				continue;
			}
			steps[ i ].className = 'gd-setup-step-' + state;
			if ( 'current' === state ) {
				steps[ i ].setAttribute( 'aria-current', 'step' );
			} else {
				steps[ i ].removeAttribute( 'aria-current' );
			}
			mark = steps[ i ].querySelector( '.gd-setup-step-mark' );
			if ( mark ) {
				mark.textContent = 'done' === state ? '' : String( steps[ i ].getAttribute( 'data-gd-step-mark' ) || steps[ i ].getAttribute( 'data-gd-step' ) || '' );
			}
			said = steps[ i ].querySelector( '[data-gd-step-said]' );
			if ( said ) {
				said.textContent = String( list.getAttribute( 'data-gd-step-' + state ) || '' );
			}
		}
	}

	// The banner's five tones (Status::tone()), one list for the check and the change.
	var TONES = [ 'good', 'info', 'warn', 'paused', 'stop' ];

	// Hides everything inside root but the kept nodes and the elements on their way up to it, whatever the nesting.
	// A kept node of null is skipped.
	function keepOnly( root, kept ) {
		var path = [];
		var node;
		var i;
		var j;
		// Each kept node's way up, root included, without repeats.
		for ( i = 0; i < kept.length; i++ ) {
			for ( node = kept[ i ]; node; node = node.parentNode ) {
				if ( -1 === path.indexOf( node ) ) {
					path.push( node );
				}
				if ( node === root ) {
					break;
				}
			}
		}
		for ( i = 0; i < path.length; i++ ) {
			if ( -1 !== kept.indexOf( path[ i ] ) ) {
				continue;
			}
			for ( j = 0; j < path[ i ].children.length; j++ ) {
				if ( -1 === path.indexOf( path[ i ].children[ j ] ) ) {
					path[ i ].children[ j ].hidden = true;
				}
			}
		}
	}


	// Nothing indexes any more: the leave line goes, and the card's heading and its status region say the outcome.
	// Live: the redesigned screen's percentage and bar read 100%.
	function done( box, message, icon, tone, usable, live ) {
		var leave   = box.querySelector( '[data-gd-progress-leave]' );
		var said    = box.querySelector( '[data-gd-progress-said]' );
		var link    = box.querySelector( '[data-gd-progress-new]' );
		var card    = box.closest ? box.closest( '.gd-card' ) : null;
		var heading = card ? card.querySelector( 'h2 [data-gd-progress-heading]' ) : null;
		var wait    = card ? card.querySelector( '[data-gd-progress-wait]' ) : null;
		var stale   = document.querySelectorAll( '#gd-admin .gd-pause-control, #gd-admin .gd-resume-control' );
		var alldone;
		var i;
		if ( leave ) {
			leave.hidden = true;
		}
		// "While you wait" too: the wait is over.
		if ( wait ) {
			wait.hidden = true;
		}
		if ( box.querySelector( '[data-gd-progress-eta]' ) ) {
			box.querySelector( '[data-gd-progress-eta]' ).textContent = '';
		}
		if ( live && box.hasAttribute( 'data-gd-indexing' ) ) {
			if ( box.querySelector( '[data-gd-progress-total]' ) ) {
				box.querySelector( '[data-gd-progress-total]' ).value = 100;
			}
			if ( box.querySelector( '[data-gd-progress-percent]' ) && box.getAttribute( 'data-gd-percent-live' ) ) {
				box.querySelector( '[data-gd-progress-percent]' ).textContent = box.getAttribute( 'data-gd-percent-live' );
			}
			// Every step done too, also from an answer without the redesign's steps: indexing() with only steps changes
			// nothing else.
			alldone = [];
			for ( i = 0; i < box.querySelectorAll( '[data-gd-step]' ).length; i++ ) {
				alldone.push( 'done' );
			}
			indexing( box, { steps: alldone } );
		}
		// A plain link to the page; focus moves only when what held it is hidden below. Refresh, beside the leave line,
		// goes: the one link left says what it does.
		if ( link ) {
			link.hidden = false;
			if ( box.querySelector( '[data-gd-progress-refresh]' ) ) {
				box.querySelector( '[data-gd-progress-refresh]' ).hidden = true;
			}
		}
		// Once the poll ends, the Pause or Resume drawn before may be stale whatever the outcome: it goes, and "Show the
		// new status" draws the right one (on every ending, also one without words).
		for ( i = 0; i < stale.length; i++ ) {
			stale[ i ].hidden = true;
		}
		if ( '' !== message ) {
			if ( heading ) {
				heading.textContent = message;
			}
			// The heading's icon follows the outcome: only a dashicon name, so no other class can be set.
			if ( heading && /^[a-z-]+$/.test( icon ) && heading.previousElementSibling && heading.previousElementSibling.classList.contains( 'dashicons' ) ) {
				heading.previousElementSibling.className = ( heading.previousElementSibling.classList.contains( 'gd-banner-icon' ) ? 'gd-banner-icon ' : '' ) + 'dashicons dashicons-' + icon;
			}
			// The banner's color repeats the answer's own words and icon; one of the five names, else unchanged.
			// Only on the state banner (Overview): the Rebuild card on Tools keeps its look.
			if ( card && card.classList.contains( 'gd-banner' ) && -1 !== TONES.indexOf( tone ) ) {
				for ( i = 0; i < TONES.length; i++ ) {
					card.classList.remove( 'gd-banner-' + TONES[ i ] );
				}
				card.classList.add( 'gd-banner-' + tone );
			}
			// Said before focus moves, so the outcome is read out, not cut by the link's announcement.
			if ( said ) {
				said.textContent = message;
			}
		}
		// Once stopped, the page drawn before says nothing true but the banner's heading: everything else in the tab is
		// hidden, the said line and "Show the new status" stay, and that link draws the stopped page.
		// Also when disconnected meanwhile, and the notices above the tabs with it.
		// Only on Overview's banner: Tools keeps its cards when the connection stops.
		if ( ( 'stop' === tone || ! usable ) && card && card.classList.contains( 'gd-banner' ) ) {
			keepOnly( card.parentNode, [ heading ? heading.parentNode : null, link, said ] );
			stale = document.querySelectorAll( '#gd-admin > .notice, #gd-admin > .updated, #gd-admin > .error' );
			for ( i = 0; i < stale.length; i++ ) {
				stale[ i ].hidden = true;
			}
		}
		// Live and usable, on Overview's banner: the classic view's steps drawn before ("Building your search index
		// (now)") go, in place; the redesign's steps stay, all marked done by indexing(). The page never loads by
		// itself (a screen reader keeps its place, WCAG 2.2.1), and the one-time message above the tabs stays until its
		// own close button: "Show the new status" stays for the person who wants the whole new page.
		if ( live && usable && card && card.classList.contains( 'gd-banner' ) ) {
			stale = box.querySelectorAll( '.gd-progress-steps' );
			for ( i = 0; i < stale.length; i++ ) {
				stale[ i ].hidden = true;
			}
		}
		// Focus that was on something now hidden in the page goes to the link that draws the new page, so
		// keyboard focus is never lost:
		// a Pause or Resume just hidden, or anything the stop hid.
		if ( link && document.activeElement && document.activeElement.closest && document.activeElement.closest( '#gd-admin [hidden]' ) ) {
			link.querySelector( 'a' ).focus();
		}
	}

	// The poll's address only when it is the site's own admin-ajax.php (ajaxurl, which WordPress prints relative):
	// the same origin and path once both are resolved against the page.
	function address( box ) {
		var ajax;
		var asked;
		if ( ! window.URL || 'string' !== typeof window.ajaxurl ) {
			return '';
		}
		try {
			ajax  = new window.URL( window.ajaxurl, window.location.href );
			asked = new window.URL( box.getAttribute( 'data-gd-progress' ) || '', window.location.href );
		} catch ( e ) {
			return '';
		}
		return asked.origin === ajax.origin && asked.pathname === ajax.pathname ? asked.href : '';
	}

	function poll( box, url ) {
		window.setTimeout( function () {
			if ( document.hidden ) {
				poll( box, url );
				return;
			}
			window.fetch( url, { credentials: 'same-origin' } ).then(
				function ( response ) {
					// A refusal (an expired nonce, a lost capability) or an answer that is not JSON (a login page)
					// ends the poll; the Refresh link stays.
					return response.ok ? response.json().then( null, function () {
						return null;
					} ) : null;
				},
				function () {
					// No answer (the network, a slow server): asked again at the next turn.
					return 'again';
				}
			).then( function ( answer ) {
				if ( 'again' === answer ) {
					poll( box, url );
					return;
				}
				if ( ! answer || ! answer.success || ! answer.data ) {
					return;
				}
				show( box, answer.data );
				if ( answer.data.indexing ) {
					poll( box, url );
					return;
				}
				done( box, String( answer.data.message || '' ), String( answer.data.icon || '' ), String( answer.data.tone || '' ), false !== answer.data.usable, true === answer.data.live );
			} );
		}, 10000 );
	}

	( function () {
		var box = document.querySelector( '#gd-admin .gd-progress[data-gd-progress]' );
		var url = box && window.fetch ? address( box ) : '';
		if ( '' !== url ) {
			poll( box, url );
		}
	}() );

	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest ? event.target.closest( '[data-gd-copy]' ) : null;
		var field;
		if ( ! button ) {
			return;
		}
		field = document.getElementById( button.getAttribute( 'data-gd-copy' ) );
		if ( ! field ) {
			return;
		}
		field.select();
		if ( navigator.clipboard && window.isSecureContext ) {
			navigator.clipboard.writeText( field.value ).then(
				function () {
					copied( button, field, true );
				},
				function () {
					copied( button, field, false );
				}
			);
			return;
		}
		copied( button, field, command() );
	} );

	// The older browsers' copy of the selected text: false when it did not copy or threw, so the button still says
	// what happened.
	function command() {
		try {
			return !! ( document.execCommand && document.execCommand( 'copy' ) );
		} catch ( e ) {
			return false;
		}
	}

	// After a copy: copied, the focus goes back to the button; failed, to the text, selected, so "The text is selected:
	// press Ctrl+C" holds.
	function copied( button, field, done ) {
		say( button, done );
		if ( done ) {
			button.focus();
			return;
		}
		field.focus();
		field.select();
	}

	// A form opened under its button (the Connection tab's Change key, data-gd-toggle="<region id>"): the button
	// opens it in place (it is also a link to the tab with the form open, for a page without this script), says so
	// in aria-expanded and moves the focus to its first field. The button again, or Escape inside it, closes it and
	// keeps what was typed; Cancel (data-gd-close="<region id>") closes it and empties it; each gives the focus back
	// to the button. Nothing is sent; a form already being sent stays as it is. Escape on an open "?" only dismisses
	// that "?". A click with a modifier key or another mouse button is left to the browser (the link in a new tab).
	function toggler( region ) {
		return document.querySelector( '#gd-admin [data-gd-toggle="' + region.id + '"]' );
	}

	// Closes the region; false when it stays open (its form is being sent: Cancel then works as its plain link).
	// Closed, the address loses gs_change (put there by Change key's link without this script, or in a new tab), so a
	// reload does not open it again; the other parameters stay.
	function closeRegion( region, empty ) {
		var form   = region.querySelector( 'form' );
		var button = toggler( region );
		if ( form && form.hasAttribute( 'data-gd-sent' ) ) {
			return false;
		}
		if ( form && empty ) {
			form.reset();
		}
		region.hidden = true;
		if ( button ) {
			button.setAttribute( 'aria-expanded', 'false' );
			button.focus();
		}
		forget( 'gs_change' );
		return true;
	}

	// Removes one parameter from the address shown, without a page load or a new history entry.
	function forget( name ) {
		var url;
		if ( ! window.history || 'function' !== typeof window.history.replaceState || 'function' !== typeof window.URL ) {
			return;
		}
		try {
			url = new window.URL( window.location.href );
		} catch ( e ) {
			return;
		}
		if ( ! url.searchParams.has( name ) ) {
			return;
		}
		url.searchParams.delete( name );
		window.history.replaceState( window.history.state, '', url.toString() );
	}

	function openRegion( region ) {
		var button = toggler( region );
		var field  = region.querySelector( 'input:not([type="hidden"]), textarea, select' );
		region.hidden = false;
		if ( button ) {
			button.setAttribute( 'aria-expanded', 'true' );
		}
		if ( field ) {
			field.focus();
		}
	}

	function pressed( target ) {
		var opener = target ? target.closest( '#gd-admin [data-gd-toggle]' ) : null;
		var closer = target ? target.closest( '#gd-admin [data-gd-close]' ) : null;
		var region;
		if ( opener ) {
			region = document.getElementById( opener.getAttribute( 'data-gd-toggle' ) );
			if ( region ) {
				if ( region.hidden ) {
					openRegion( region );
				} else {
					closeRegion( region, false );
				}
				return true;
			}
		}
		if ( closer ) {
			region = document.getElementById( closer.getAttribute( 'data-gd-close' ) );
			if ( region ) {
				return closeRegion( region, true );
			}
		}
		return false;
	}

	document.addEventListener( 'click', function ( event ) {
		if ( 0 !== event.button || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey ) {
			return;
		}
		if ( pressed( event.target instanceof Element ? event.target : null ) ) {
			event.preventDefault();
		}
	} );

	document.addEventListener( 'keydown', function ( event ) {
		var target = event.target instanceof Element ? event.target : null;
		var region = target ? target.closest( '#gd-admin .gd-connect-again' ) : null;
		// A link drawn as a button (role="button") also answers the space bar, as a button does: once per press (a
		// held key repeats nothing), and not with a modifier key (left to the browser).
		if ( ' ' === event.key && target && target.matches( '#gd-admin a[role="button"][data-gd-toggle], #gd-admin a[role="button"][data-gd-close]' ) ) {
			if ( event.metaKey || event.ctrlKey || event.shiftKey || event.altKey ) {
				return;
			}
			event.preventDefault();
			// Not acted on (Cancel while its form is sent): the link is followed, as a click would.
			if ( ! event.repeat && ! pressed( target ) ) {
				target.click();
			}
			return;
		}
		if ( 'Escape' !== event.key || ! region || region.hidden ) {
			return;
		}
		if ( target.closest( '.gd-tooltip-wrapper' ) || region.querySelector( '.gd-tooltip-wrapper.is-open' ) ) {
			return;
		}
		closeRegion( region, false );
	} );

	// The house tooltips: CSS shows the text on hover and focus; this adds a tap or a click that
	// keeps it open, Escape that dismisses it, and one open at a time (WCAG 1.4.13: dismissible, hoverable, persistent).
	( function () {
		var WRAPPER = '#gd-admin .gd-tooltip-wrapper';
		var lastPointer = '';
		// The "?" whose text already showed when the last press began (open, hovered or focused, not dismissed).
		var shownAtPress = null;

		function showing( w ) {
			var text = w.querySelector( '.gd-tooltip-text' );
			return !! text && 'none' !== window.getComputedStyle( text ).display;
		}

		function closeAll( except ) {
			Array.prototype.forEach.call( document.querySelectorAll( WRAPPER + '.is-open' ), function ( w ) {
				if ( w !== except ) {
					w.classList.remove( 'is-open' );
				}
			} );
		}

		// Keeps a tooltip's text inside the window and inside every ancestor that clips its overflow (the setup card's
		// rounded corners clip it): narrower when the room is narrower than the text, then moved sideways by
		// --gd-tip-shift (admin.css moves the text by it and its arrow back, so the arrow still points at the "?").
		// Measured with the text shown for that moment only, so it is placed before the hover or focus paints it.
		function place( w ) {
			var text = w.querySelector( '.gd-tooltip-text' );
			var GAP  = 8;
			var room;
			var rect;
			var shown;
			var a;
			var box;
			var left;
			if ( ! text ) {
				return;
			}
			text.style.removeProperty( '--gd-tip-shift' );
			text.style.maxWidth = '';
			shown = 'none' !== window.getComputedStyle( text ).display;
			if ( ! shown ) {
				text.style.display = 'block';
			}
			room = { left: 0, right: document.documentElement.clientWidth };
			for ( a = w.parentElement; a && a !== document.body && a !== document.documentElement; a = a.parentElement ) {
				if ( 'visible' !== window.getComputedStyle( a ).overflowX ) {
					box        = a.getBoundingClientRect();
					room.left  = Math.max( room.left, box.left + a.clientLeft );
					room.right = Math.min( room.right, box.left + a.clientLeft + a.clientWidth );
				}
			}
			room.left  += GAP;
			room.right -= GAP;
			rect        = text.getBoundingClientRect();
			if ( rect.width > room.right - room.left && room.right - room.left > 0 ) {
				text.style.maxWidth = ( room.right - room.left ) + 'px';
				rect                = text.getBoundingClientRect();
			}
			left = Math.max( room.left, Math.min( rect.left, room.right - rect.width ) );
			if ( Math.abs( left - rect.left ) >= 0.5 ) {
				text.style.setProperty( '--gd-tip-shift', Math.round( left - rect.left ) + 'px' );
			}
			if ( ! shown ) {
				text.style.display = '';
			}
		}

		// Placed as the pointer comes onto a "?" (not again while it moves inside it) and as a "?" takes the focus.
		document.addEventListener( 'mouseover', function ( event ) {
			var target  = event.target instanceof Element ? event.target : null;
			var wrapper = target ? target.closest( WRAPPER ) : null;
			if ( wrapper && ! ( event.relatedTarget instanceof Element && wrapper.contains( event.relatedTarget ) ) ) {
				place( wrapper );
			}
		} );

		document.addEventListener( 'focusin', function ( event ) {
			var target  = event.target instanceof Element ? event.target : null;
			var wrapper = target ? target.closest( WRAPPER ) : null;
			if ( wrapper ) {
				place( wrapper );
			}
		} );

		// An open tooltip is placed again when the window changes size.
		window.addEventListener( 'resize', function () {
			Array.prototype.forEach.call( document.querySelectorAll( WRAPPER + '.is-open' ), function ( w ) {
				place( w );
			} );
		} );

		document.addEventListener( 'pointerdown', function ( event ) {
			var target  = event.target instanceof Element ? event.target : null;
			var pressed = target ? target.closest( '.gd-tooltip-wrapper' ) : null;
			lastPointer = event.pointerType || '';
			// Read before this press's own hover and focus apply, so a first tap never counts as the second.
			shownAtPress = pressed && showing( pressed ) ? pressed : null;
			closeAll( pressed );
		} );

		document.addEventListener( 'click', function ( event ) {
			var target  = event.target instanceof Element ? event.target : null;
			var button  = target ? target.closest( '#gd-admin .gd-tooltip' ) : null;
			var wrapper = button ? button.closest( '.gd-tooltip-wrapper' ) : null;
			if ( ! wrapper ) {
				return;
			}
			// A "?" that links to the guide: a mouse or the keyboard opens the guide in a new tab (hover and focus show the
			// text). After a mouse press the "?" lets go of its focus, so no ring and no open text wait in this tab; the
			// keyboard keeps its focus. On a touch screen the first tap shows the text and a second tap follows the link; a
			// keyboard or screen reader press (no detail) follows it at once, even after a touch. The second tap follows
			// when the text already showed as it began, not only when this script opened it: Safari on iOS can swallow
			// the first tap's click when its :hover reveals the text, and that tap then showed the text by itself.
			if ( button.hasAttribute( 'href' ) ) {
				if ( 'touch' !== lastPointer || 0 === event.detail || wrapper.classList.contains( 'is-open' ) || shownAtPress === wrapper ) {
					closeAll( null );
					if ( event.detail > 0 ) {
						window.setTimeout( function () {
							button.blur();
						}, 0 );
					}
					return;
				}
				place( wrapper );
				event.preventDefault();
				closeAll( wrapper );
				wrapper.classList.remove( 'is-dismissed' );
				wrapper.classList.add( 'is-open' );
				return;
			}
			event.preventDefault();
			closeAll( wrapper );
			if ( wrapper.classList.contains( 'is-open' ) ) {
				// A second press closes it. A pointer leaves focus (and a phone its :hover) on the "?", so the text is
				// dismissed, not only closed; the keyboard keeps its focus (a press by the keyboard has no detail).
				if ( event.detail > 0 || 'touch' === lastPointer ) {
					button.blur();
				}
				wrapper.classList.remove( 'is-open' );
				wrapper.classList.add( 'is-dismissed' );
			} else {
				wrapper.classList.remove( 'is-dismissed' );
				wrapper.classList.add( 'is-open' );
				place( wrapper );
			}
		} );

		document.addEventListener( 'keydown', function ( event ) {
			if ( 'Escape' !== event.key ) {
				return;
			}
			Array.prototype.forEach.call( document.querySelectorAll( WRAPPER ), function ( w ) {
				if ( w.classList.contains( 'is-open' ) || w.matches( ':hover' ) || w.contains( document.activeElement ) ) {
					w.classList.remove( 'is-open' );
					w.classList.add( 'is-dismissed' );
				}
			} );
		} );

		Array.prototype.forEach.call( document.querySelectorAll( WRAPPER ), function ( w ) {
			w.addEventListener( 'mouseleave', function () {
				w.classList.remove( 'is-dismissed' );
			} );
			w.addEventListener( 'focusout', function ( event ) {
				if ( event.relatedTarget && w.contains( event.relatedTarget ) ) {
					return;
				}
				w.classList.remove( 'is-dismissed' );
				// Focus leaving by the keyboard closes it; a pointer press elsewhere already did.
				if ( 'touch' !== lastPointer ) {
					w.classList.remove( 'is-open' );
				}
			} );
		} );
	}() );
}() );
