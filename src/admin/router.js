/**
 * Minimal hash router for the admin app (spec §8):
 * #/library, #/library/local, #/library/import, #/video/:id, #/upload,
 * #/playlists, #/playlists/:id, #/stats, #/settings.
 *
 * Includes a navigation guard so screens with unsaved changes can ask the
 * user before leaving (both for in-app links and browser back/forward).
 */

/**
 * WordPress dependencies
 */
import { useSyncExternalStore, useEffect, useRef } from '@wordpress/element';

export const DEFAULT_PATH = '/library';

const ROUTES = [
	{ name: 'library', pattern: /^\/library\/?$/, keys: [] },
	{ name: 'library-local', pattern: /^\/library\/local\/?$/, keys: [] },
	{ name: 'library-import', pattern: /^\/library\/import\/?$/, keys: [] },
	{ name: 'video', pattern: /^\/video\/(\d+)\/?$/, keys: [ 'id' ] },
	{ name: 'upload', pattern: /^\/upload\/?$/, keys: [] },
	{ name: 'playlists', pattern: /^\/playlists\/?$/, keys: [] },
	{
		name: 'playlist',
		pattern: /^\/playlists\/([a-z0-9]+)\/?$/,
		keys: [ 'id' ],
	},
	{ name: 'stats', pattern: /^\/stats\/?$/, keys: [] },
	{ name: 'settings', pattern: /^\/settings\/?$/, keys: [] },
];

const blockers = new Set();
let lastPath = null;

function readHash() {
	const raw = window.location.hash.replace( /^#/, '' );
	return raw && raw.startsWith( '/' ) ? raw : DEFAULT_PATH;
}

/**
 * Parses a hash path into a route descriptor.
 *
 * @param {string} fullPath Path including optional query string.
 * @return {{name: string, params: Object, query: Object, path: string}} Route.
 */
export function parsePath( fullPath ) {
	const [ path, search = '' ] = fullPath.split( '?' );
	const query = {};
	new URLSearchParams( search ).forEach( ( value, key ) => {
		query[ key ] = value;
	} );
	for ( const route of ROUTES ) {
		const match = path.match( route.pattern );
		if ( match ) {
			const params = {};
			route.keys.forEach( ( key, i ) => {
				params[ key ] = match[ i + 1 ];
			} );
			return { name: route.name, params, query, path };
		}
	}
	return { name: 'not-found', params: {}, query, path };
}

function confirmLeave() {
	for ( const blocker of blockers ) {
		if ( blocker.when() ) {
			// eslint-disable-next-line no-alert
			return window.confirm( blocker.message );
		}
	}
	return true;
}

/**
 * Navigates to a hash path, honouring navigation guards.
 *
 * @param {string}  path            Target path, e.g. `/video/12`.
 * @param {Object}  options         Options.
 * @param {boolean} options.replace Replace the current history entry.
 * @param {boolean} options.force   Skip guards.
 * @return {boolean} Whether navigation happened.
 */
export function navigate( path, { replace = false, force = false } = {} ) {
	if ( path === readHash() ) {
		return true;
	}
	if ( ! force && ! confirmLeave() ) {
		return false;
	}
	lastPath = path;
	if ( replace ) {
		window.history.replaceState( null, '', '#' + path );
		window.dispatchEvent( new window.HashChangeEvent( 'hashchange' ) );
	} else {
		window.location.hash = path;
	}
	return true;
}

function subscribe( callback ) {
	const handler = () => {
		const current = readHash();
		if ( lastPath !== null && current !== lastPath && ! confirmLeave() ) {
			// Restore the previous location (browser back/forward/manual edit).
			window.history.replaceState( null, '', '#' + lastPath );
			return;
		}
		lastPath = current;
		callback();
	};
	window.addEventListener( 'hashchange', handler );
	return () => window.removeEventListener( 'hashchange', handler );
}

/**
 * Current route, re-rendering on hash changes.
 *
 * @return {{name: string, params: Object, query: Object, path: string}} Route.
 */
export function useRoute() {
	const path = useSyncExternalStore(
		subscribe,
		readHash,
		() => DEFAULT_PATH
	);
	if ( lastPath === null ) {
		lastPath = path;
	}
	return parsePath( path );
}

/**
 * Registers a navigation guard while `when` is true.
 *
 * @param {boolean} when    Whether navigation should be confirmed.
 * @param {string}  message Confirmation message.
 */
export function useNavigationGuard( when, message ) {
	const whenRef = useRef( when );
	whenRef.current = when;
	useEffect( () => {
		const blocker = { when: () => whenRef.current, message };
		blockers.add( blocker );
		return () => blockers.delete( blocker );
	}, [ message ] );
}

/**
 * Builds an href for a path.
 *
 * @param {string} path Path.
 * @return {string} Href.
 */
export function hrefFor( path ) {
	return '#' + path;
}

/**
 * Anchor that navigates through the router (so guards apply).
 *
 * @param {Object}   props          Props.
 * @param {string}   props.to       Target path.
 * @param {Element}  props.children Link content.
 * @param {Function} props.onClick  Click handler.
 * @return {Element} Link.
 */
export function Link( { to, children, onClick, ...rest } ) {
	return (
		<a
			href={ hrefFor( to ) }
			onClick={ ( event ) => {
				if ( onClick ) {
					onClick( event );
				}
				if (
					event.defaultPrevented ||
					event.button !== 0 ||
					event.metaKey ||
					event.ctrlKey ||
					event.shiftKey ||
					event.altKey
				) {
					return;
				}
				event.preventDefault();
				navigate( to );
			} }
			{ ...rest }
		>
			{ children }
		</a>
	);
}
