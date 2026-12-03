/**
 * Playlist behaviour for `[data-vbfc-playlist]` (playlist and latest-videos
 * blocks): entry selection swaps the stage player, and `ended` advances to the
 * next entry when `autoplayNext` is on (wrapping when `loop` is on).
 */

import { renderFacade } from './facade';

/**
 * Parse JSON from an attribute.
 *
 * @param {Element} el   Element.
 * @param {string}  attr Attribute.
 * @return {Object|null} Parsed value.
 */
function readJson( el, attr ) {
	try {
		return JSON.parse( el.getAttribute( attr ) || 'null' );
	} catch {
		return null;
	}
}

/**
 * Initialise one playlist.
 *
 * @param {Element} root Playlist root.
 * @param {Object}  api  Player API: { upgrade( facade, opts ), disposeFacade( facade ) }.
 * @return {Object|null} Controller { activate( index, opts ), next(), destroy() }.
 */
export function initPlaylist( root, api ) {
	if ( ! root || root.dataset.vbfcPlaylistState ) {
		return null;
	}
	root.dataset.vbfcPlaylistState = 'ready';

	const settings = {
		autoplayNext: true,
		loop: false,
		...( readJson( root, 'data-vbfc-playlist' ) || {} ),
	};
	const stage = root.querySelector( '.vbfc-playlist__stage' );
	const entries = Array.from(
		root.querySelectorAll( '.vbfc-playlist__entry[data-vbfc-entry]' )
	);
	if ( ! stage || ! entries.length ) {
		return null;
	}

	let current = entries.findIndex( ( entry ) =>
		entry.classList.contains( 'is-active' )
	);
	if ( current < 0 ) {
		current = 0;
	}

	const markActive = ( index ) => {
		entries.forEach( ( entry, i ) => {
			const active = i === index;
			entry.classList.toggle( 'is-active', active );
			const button = entry.querySelector(
				'.vbfc-playlist__entry-button'
			);
			if ( button ) {
				if ( active ) {
					button.setAttribute( 'aria-current', 'true' );
				} else {
					button.removeAttribute( 'aria-current' );
				}
			}
		} );
	};

	const stageFacade = () => stage.querySelector( '[data-vbfc-player]' );

	const activate = ( index, { play = true } = {} ) => {
		if ( index < 0 || index >= entries.length ) {
			return;
		}
		const config = readJson( entries[ index ], 'data-vbfc-entry' );
		if ( ! config ) {
			return;
		}
		const oldFacade = stageFacade();
		if ( index === current && oldFacade ) {
			api.upgrade( oldFacade, { play } );
			return;
		}
		current = index;
		markActive( index );

		const doc = root.ownerDocument;
		const facade = renderFacade( doc, config );
		if ( oldFacade ) {
			api.disposeFacade( oldFacade );
			oldFacade.replaceWith( facade );
		} else {
			const wrapper =
				stage.querySelector( '.vbfc-player__wrapper' ) || stage;
			wrapper.appendChild( facade );
		}

		const figure = stage.querySelector( '.vbfc-player' );
		if ( figure ) {
			const caption = figure.querySelector( 'figcaption' );
			if ( caption ) {
				caption.remove();
			}
		}

		api.upgrade( facade, { play } );
	};

	const next = () => {
		let index = current + 1;
		if ( index >= entries.length ) {
			if ( ! settings.loop ) {
				return false;
			}
			index = 0;
		}
		activate( index, { play: true } );
		return true;
	};

	const onClick = ( event ) => {
		const button =
			event.target.closest &&
			event.target.closest( '.vbfc-playlist__entry-button' );
		if ( ! button || ! root.contains( button ) ) {
			return;
		}
		const entry = button.closest( '.vbfc-playlist__entry' );
		const index = entries.indexOf( entry );
		if ( index === -1 ) {
			return;
		}
		event.preventDefault();
		activate( index, { play: true } );
		const facade = stageFacade();
		if ( facade && facade.scrollIntoView && ! isInViewport( stage ) ) {
			stage.scrollIntoView( { behavior: 'smooth', block: 'nearest' } );
		}
	};

	const onEnded = ( event ) => {
		if ( ! settings.autoplayNext || ! stage.contains( event.target ) ) {
			return;
		}
		next();
	};

	root.addEventListener( 'click', onClick );
	root.addEventListener( 'vbfc:ended', onEnded );
	markActive( current );

	return {
		activate,
		next,
		get current() {
			return current;
		},
		destroy() {
			root.removeEventListener( 'click', onClick );
			root.removeEventListener( 'vbfc:ended', onEnded );
			delete root.dataset.vbfcPlaylistState;
		},
	};
}

/**
 * Whether an element is (mostly) visible.
 *
 * @param {Element} el Element.
 * @return {boolean} True when its top is within the viewport.
 */
function isInViewport( el ) {
	const view = el.ownerDocument.defaultView || window;
	const rect = el.getBoundingClientRect();
	return rect.top >= 0 && rect.top < view.innerHeight;
}
