/* Slow Plugin Finder: measure an address, wait for its result, show the report (SPEC F1, F7). */
( function () {
	'use strict';
	const cfg = window.perfslowReport;
	const form = document.getElementById( 'perfslow-measure' );
	if ( ! cfg || ! form ) {
		return;
	}
	const picks = Array.from( document.querySelectorAll( '.perfslow-pick' ) );
	const compareForm = document.getElementById( 'perfslow-compare' );
	const notices = document.getElementById( 'perfslow-notices' );
	const status = document.getElementById( 'perfslow-status' );
	const spinner = document.getElementById( 'perfslow-spinner' );
	const button = form.querySelector( 'button' );
	let timer = null;
	let frame = null;

	/**
	 * Call one of our REST routes as the logged-in user.
	 *
	 * @param {string} method HTTP method.
	 * @param {string} route  Route under our namespace.
	 * @param {Object} body   JSON body, if any.
	 * @return {Promise<Object>} The decoded response; rejects with the error message.
	 */
	function request( method, route, body ) {
		return fetch( cfg.restUrl + route, {
			method,
			credentials: 'same-origin',
			headers: {
				'X-WP-Nonce': cfg.nonce,
				'Content-Type': 'application/json',
			},
			body: body ? JSON.stringify( body ) : undefined,
		} ).then( ( response ) =>
			response.json().then( ( data ) => {
				if ( ! response.ok ) {
					throw new Error(
						data && data.message ? data.message : cfg.requestFail
					);
				}
				return data;
			} )
		);
	}

	/**
	 * Put text in an element, with `code` spans where the text has backticks.
	 *
	 * @param {Element} el   Target.
	 * @param {string}  text Text.
	 */
	function fill( el, text ) {
		text.split( '`' ).forEach( ( part, i ) => {
			if ( i % 2 ) {
				const code = document.createElement( 'code' );
				code.textContent = part;
				el.appendChild( code );
			} else {
				el.appendChild( document.createTextNode( part ) );
			}
		} );
	}

	/**
	 * Show an error notice.
	 *
	 * @param {string[]} lines One paragraph each.
	 */
	function notice( lines ) {
		const box = document.createElement( 'div' );
		box.className = 'notice notice-error';
		lines.forEach( ( line ) => {
			const p = document.createElement( 'p' );
			fill( p, line );
			box.appendChild( p );
		} );
		notices.appendChild( box );
	}

	/** Stop waiting and clear the loading state. */
	function stop() {
		clearInterval( timer );
		if ( frame ) {
			frame.remove();
			frame = null;
		}
		spinner.classList.remove( 'is-active' );
		status.textContent = '';
		button.disabled = false;
	}

	/**
	 * Load the address in a hidden frame and poll for its run.
	 *
	 * @param {Object} started Response of POST /measure.
	 */
	function wait( started ) {
		const since = started.expires - cfg.ttl;
		const begun = Date.now();
		frame = document.createElement( 'iframe' );
		frame.hidden = true;
		frame.setAttribute( 'aria-hidden', 'true' );
		frame.tabIndex = -1;
		frame.src = started.url;
		document.body.appendChild( frame );

		const route =
			'/runs?path=' + encodeURIComponent( started.path ) + '&since=';
		timer = setInterval( () => {
			request( 'GET', route + since )
				.then( ( runs ) => {
					if ( runs.length ) {
						stop();
						window.location.href =
							cfg.screenUrl +
							'&path=' +
							encodeURIComponent( started.path ) +
							'&run=' +
							runs[ 0 ].id;
					} else if ( Date.now() - begun >= cfg.timeout * 1000 ) {
						stop();
						notice( [ cfg.noResult ].concat( cfg.causes ) );
					}
				} )
				.catch( ( error ) => {
					stop();
					notice( [ error.message ] );
				} );
		}, cfg.interval * 1000 );
	}

	form.addEventListener( 'submit', ( event ) => {
		event.preventDefault();
		notices.textContent = '';
		button.disabled = true;
		spinner.classList.add( 'is-active' );
		status.textContent = cfg.measuring;

		request( 'POST', '/measure', {
			url: document.getElementById( 'perfslow-url' ).value,
		} )
			.then( wait )
			.catch( ( error ) => {
				stop();
				notice( [ error.message ] );
			} );
	} );

	/** Enable Compare only while exactly two runs are ticked. */
	function updateCompare() {
		const ticked = picks.filter( ( box ) => box.checked );
		compareForm.querySelector( '[name=compare]' ).value = ticked
			.map( ( box ) => box.value )
			.join( ',' );
		document.getElementById( 'perfslow-compare-go' ).disabled =
			ticked.length !== 2;
	}

	if ( compareForm ) {
		picks.forEach( ( box ) =>
			box.addEventListener( 'change', updateCompare )
		);
		updateCompare();
	}

	document.querySelectorAll( '.perfslow-delete' ).forEach( ( el ) => {
		el.addEventListener( 'click', () => {
			const all = !! el.dataset.all;
			const path = el.dataset.path;
			const text = all
				? cfg.confirmAll
				: cfg.confirmOne.replace( '%s', path );
			// eslint-disable-next-line no-alert -- The spec asks for a confirm() naming what will go.
			if ( ! window.confirm( text ) ) {
				return;
			}
			notices.textContent = '';
			request(
				'DELETE',
				all
					? '/runs?all=true'
					: '/runs?path=' + encodeURIComponent( path )
			)
				.then( () => {
					window.location.href = cfg.screenUrl;
				} )
				.catch( ( error ) => notice( [ error.message ] ) );
		} );
	} );

	const copyButton = document.getElementById( 'perfslow-diagnostics-copy' );
	if ( copyButton ) {
		const box = document.getElementById( 'perfslow-diagnostics' );
		const copyStatus = document.getElementById(
			'perfslow-diagnostics-status'
		);
		copyButton.hidden = false;
		copyButton.addEventListener( 'click', () => {
			copyStatus.textContent = '';
			request( 'GET', '/diagnostics' )
				.then( ( data ) => {
					box.value = data.text;
					return navigator.clipboard.writeText( data.text );
				} )
				.then( () => {
					copyStatus.textContent = cfg.copied;
				} )
				.catch( () => {
					box.hidden = false;
					box.select();
					copyStatus.textContent = cfg.copyFailed;
				} );
		} );
	}
} )();
