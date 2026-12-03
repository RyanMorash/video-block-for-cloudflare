/**
 * Frontend player bundle (`build/player/index.js`, handle `vbfc-player`).
 *
 * Upgrades the lightweight facades printed by PHP `Player_Renderer`
 * (`[data-vbfc-player]`) into video.js players, lazily via
 * IntersectionObserver or immediately on click, and wires playlists.
 *
 * Public API: `window.vbfcPlayers = { init, initAll, get, dispose, registry }`.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later).
 */

import 'video.js/dist/video-js.css';
import 'videojs-contrib-quality-menu/dist/videojs-contrib-quality-menu.css';
import './style.scss';

import { createPlayer, disposePlayer, playPlayer } from './create-player';
import { readElementConfig } from './lib/config';
import { renderFacadeError } from './lib/facade';
import { documentLanguage, loadPlayerLanguage } from './lib/language';
import { initPlaylist } from './lib/playlist';
import { t } from './lib/settings';

const SELECTOR = '[data-vbfc-player]';
const PLAYLIST_SELECTOR = '[data-vbfc-playlist]';

/** @type {Map<string, {id: string, player: Object|null, facade: Element, figure: Element, config: Object}>} */
const registry = new Map();
const playlists = new Map();
let counter = 0;
let observer = null;

/**
 * Figure (event target) of a facade.
 *
 * @param {Element} facade Facade.
 * @return {Element} Figure or facade.
 */
function figureOf( facade ) {
	return (
		facade.closest( '.vbfc-player' ) ||
		facade.closest( 'figure' ) ||
		facade.parentElement ||
		facade
	);
}

/**
 * Lazily created IntersectionObserver.
 *
 * @return {IntersectionObserver|null} Observer or null when unsupported.
 */
function getObserver() {
	if ( observer || typeof window.IntersectionObserver !== 'function' ) {
		return observer;
	}
	observer = new window.IntersectionObserver(
		( items ) => {
			items.forEach( ( item ) => {
				if ( item.isIntersecting ) {
					observer.unobserve( item.target );
					upgrade( item.target );
				}
			} );
		},
		{ rootMargin: '200px 0px' }
	);
	return observer;
}

/**
 * Pause other playing (audible) players when one starts.
 *
 * @param {Object} current Player that started.
 */
function pauseOthers( current ) {
	if ( current.muted() ) {
		return;
	}
	registry.forEach( ( entry ) => {
		const other = entry.player;
		if (
			other &&
			other !== current &&
			! other.isDisposed() &&
			! other.paused() &&
			! other.muted()
		) {
			other.pause();
		}
	} );
}

/**
 * Prepare a facade: assign an id, bind the click handler and observe it.
 *
 * @param {Element} facade Facade.
 * @return {Object|null} Registry entry.
 */
function prepare( facade ) {
	if ( facade.dataset.vbfcState ) {
		return registry.get( facade.dataset.vbfcPlayerId ) || null;
	}
	const config = readElementConfig( facade );
	if ( ! config ) {
		facade.dataset.vbfcState = 'invalid';
		return null;
	}

	const figure = figureOf( facade );
	let id = facade.dataset.vbfcPlayerId;
	if ( ! id ) {
		id =
			figure && figure.id && ! registry.has( figure.id )
				? figure.id
				: `vbfc-player-${ ++counter }`;
		facade.dataset.vbfcPlayerId = id;
	}
	facade.dataset.vbfcState = 'idle';

	const entry = { id, player: null, facade, figure, config, promise: null };
	registry.set( id, entry );

	const onFacadeClick = ( event ) => {
		if ( facade.dataset.vbfcState === 'idle' ) {
			event.preventDefault();
			upgrade( facade, { play: true } );
		}
	};
	facade.addEventListener( 'click', onFacadeClick );
	entry.unbind = () => facade.removeEventListener( 'click', onFacadeClick );

	const io = getObserver();
	if ( io ) {
		io.observe( facade );
	} else {
		upgrade( facade );
	}
	return entry;
}

/**
 * Upgrade a facade into a video.js player.
 *
 * @param {Element} facade      Facade element.
 * @param {Object}  [opts]      Options.
 * @param {boolean} [opts.play] Start playback (user clicked).
 * @return {Object|null} The player (may still be fetching a token) or null.
 */
function upgrade( facade, { play = false } = {} ) {
	const entry = prepare( facade );
	if ( ! entry ) {
		return null;
	}
	if ( entry.player ) {
		if ( play ) {
			playPlayer( entry.player );
		}
		return entry.player;
	}
	if ( facade.dataset.vbfcState === 'error' ) {
		return null;
	}

	// Don't start video.js for a video Cloudflare can't stream yet (or ever).
	const { status, ready } = entry.config;
	if ( status === 'error' || ready === false ) {
		if ( observer ) {
			observer.unobserve( facade );
		}
		facade.dataset.vbfcState = 'error';
		renderFacadeError(
			facade,
			t(
				status === 'error' ? 'videoError' : 'processingError',
				entry.config
			)
		);
		return null;
	}

	if ( observer ) {
		observer.unobserve( facade );
	}
	facade.dataset.vbfcState = 'upgrading';

	// Keep the server poster visible until video.js paints its own.
	const keep = facade.querySelector( '.vbfc-player__poster' );
	Array.from( facade.childNodes ).forEach( ( node ) => {
		if ( node !== keep ) {
			node.remove();
		}
	} );
	facade.classList.add( 'is-upgraded' );

	let player;
	try {
		player = createPlayer( facade, entry.config, {
			eventTarget: entry.figure,
			playOnReady: play,
			onReady: () => {
				facade.dataset.vbfcState = 'ready';
				if ( keep ) {
					keep.remove();
				}
			},
			onError: () => {
				facade.dataset.vbfcState = 'error';
				if ( keep ) {
					keep.remove();
				}
			},
		} );
	} catch {
		facade.dataset.vbfcState = 'error';
		renderFacadeError( facade, t( 'loadError', entry.config ) );
		return null;
	}

	player.on( 'play', () => pauseOthers( player ) );
	entry.player = player;
	return player;
}

/**
 * Dispose the player of a facade and forget it.
 *
 * @param {Element} facade Facade.
 */
function disposeFacade( facade ) {
	const id = facade && facade.dataset.vbfcPlayerId;
	if ( ! id ) {
		return;
	}
	const entry = registry.get( id );
	if ( observer ) {
		observer.unobserve( facade );
	}
	if ( entry ) {
		if ( entry.unbind ) {
			entry.unbind();
		}
		disposePlayer( entry.player );
		registry.delete( id );
	}
}

/**
 * Find facades in (and including) a root.
 *
 * @param {Document|Element} root     Root.
 * @param {string}           selector Selector.
 * @return {Element[]} Elements.
 */
function within( root, selector ) {
	const found = [];
	if ( root && root.nodeType === 1 && root.matches( selector ) ) {
		found.push( root );
	}
	if ( root && typeof root.querySelectorAll === 'function' ) {
		found.push( ...root.querySelectorAll( selector ) );
	}
	return found;
}

/**
 * Initialise every facade and playlist under a root.
 *
 * @param {Document|Element} [root] Root (default document).
 */
function initAll( root = document ) {
	within( root, PLAYLIST_SELECTOR ).forEach( ( el ) => {
		const controller = initPlaylist( el, { upgrade, disposeFacade } );
		if ( controller ) {
			playlists.set( el, controller );
		}
	} );
	within( root, SELECTOR ).forEach( ( facade ) => prepare( facade ) );
}

/**
 * Initialise and immediately upgrade a facade (or the facades inside an element).
 *
 * @param {Element} el Facade, figure or container.
 * @return {Object|null} First player.
 */
function init( el ) {
	const facades = within( el, SELECTOR );
	let first = null;
	facades.forEach( ( facade ) => {
		const player = upgrade( facade );
		first = first || player;
	} );
	return first;
}

/**
 * Get a player by registry id, figure/anchor id, UID, or element.
 *
 * @param {string|Element} key Key.
 * @return {Object|null} Player.
 */
function get( key ) {
	if ( ! key ) {
		return null;
	}
	if ( typeof key === 'string' ) {
		if ( registry.has( key ) ) {
			return registry.get( key ).player;
		}
		for ( const entry of registry.values() ) {
			if ( entry.config.uid === key || entry.figure?.id === key ) {
				return entry.player;
			}
		}
		return null;
	}
	for ( const entry of registry.values() ) {
		if (
			entry.facade === key ||
			entry.figure === key ||
			( key.contains && key.contains( entry.facade ) )
		) {
			return entry.player;
		}
	}
	return null;
}

/**
 * Dispose by key (see get()).
 *
 * @param {string|Element} key Key.
 */
function dispose( key ) {
	for ( const entry of Array.from( registry.values() ) ) {
		if (
			entry.id === key ||
			entry.facade === key ||
			entry.figure === key ||
			entry.config.uid === key
		) {
			disposeFacade( entry.facade );
		}
	}
}

/**
 * Dispose players whose facade left the DOM; init newly inserted ones.
 *
 * @param {MutationRecord[]} records Records.
 */
function onMutations( records ) {
	let removed = false;
	const added = [];
	records.forEach( ( record ) => {
		if ( record.removedNodes.length ) {
			removed = true;
		}
		record.addedNodes.forEach( ( node ) => {
			if (
				node.nodeType === 1 &&
				! node.closest( '.vbfc-player__facade.is-upgraded' )
			) {
				added.push( node );
			}
		} );
	} );

	if ( removed ) {
		registry.forEach( ( entry ) => {
			if ( ! entry.facade.isConnected ) {
				disposeFacade( entry.facade );
			}
		} );
		playlists.forEach( ( controller, el ) => {
			if ( ! el.isConnected ) {
				controller.destroy();
				playlists.delete( el );
			}
		} );
	}
	added.forEach( ( node ) => {
		if (
			node.matches( `${ SELECTOR }, ${ PLAYLIST_SELECTOR }` ) ||
			node.querySelector( `${ SELECTOR }, ${ PLAYLIST_SELECTOR }` )
		) {
			initAll( node );
		}
	} );
}

/**
 * Boot.
 */
function boot() {
	initAll( document );
	if ( typeof window.MutationObserver === 'function' && document.body ) {
		new window.MutationObserver( onMutations ).observe( document.body, {
			childList: true,
			subtree: true,
		} );
	}
}

window.vbfcPlayers = Object.assign( window.vbfcPlayers || {}, {
	init,
	initAll,
	get,
	dispose,
	registry,
	createPlayer,
	disposePlayer,
} );

// Fetch the video.js language pack early so players are built already
// localized (facades upgrade lazily, usually well after this).
loadPlayerLanguage( documentLanguage( document ) );

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', boot, { once: true } );
} else {
	boot();
}
