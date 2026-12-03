/**
 * WordPress dependencies
 */
import { useState, useCallback } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { getAdminConfig } from '../config';

// View properties that are remembered between visits. Search, page and
// filters are intentionally session-only (VideoPress parity).
const PERSISTED_KEYS = [
	'type',
	'fields',
	'sort',
	'perPage',
	'layout',
	'titleField',
	'mediaField',
	'descriptionField',
	'showMedia',
	'showTitle',
	'showDescription',
];

function storageKey( name ) {
	const { siteId, userId } = getAdminConfig();
	return `vbfc-${ name }-view-${ siteId }-${ userId }`;
}

function load( name, defaultView ) {
	try {
		const raw = window.localStorage.getItem( storageKey( name ) );
		if ( ! raw ) {
			return defaultView;
		}
		const stored = JSON.parse( raw );
		const restored = { ...defaultView };
		PERSISTED_KEYS.forEach( ( key ) => {
			if ( stored[ key ] !== undefined ) {
				restored[ key ] = stored[ key ];
			}
		} );
		return restored;
	} catch {
		return defaultView;
	}
}

function save( name, view ) {
	try {
		const data = {};
		PERSISTED_KEYS.forEach( ( key ) => {
			if ( view[ key ] !== undefined ) {
				data[ key ] = view[ key ];
			}
		} );
		window.localStorage.setItem(
			storageKey( name ),
			JSON.stringify( data )
		);
	} catch {
		// Storage may be unavailable (private mode / quota); ignore.
	}
}

/**
 * DataViews view state persisted in localStorage under
 * `vbfc-{name}-view-{siteId}-{userId}` (spec: `vbfc-library-view-…`).
 *
 * @param {string} name        View name, e.g. 'library'.
 * @param {Object} defaultView Default view.
 * @return {[Object, Function, Function]} [view, setView, resetView].
 */
export default function usePersistedView( name, defaultView ) {
	const [ view, setViewState ] = useState( () => load( name, defaultView ) );

	const setView = useCallback(
		( next ) => {
			setViewState( ( prev ) => {
				const resolved =
					typeof next === 'function' ? next( prev ) : next;
				save( name, resolved );
				return resolved;
			} );
		},
		[ name ]
	);

	const resetView = useCallback( () => {
		try {
			window.localStorage.removeItem( storageKey( name ) );
		} catch {
			// Ignore.
		}
		setViewState( defaultView );
	}, [ name, defaultView ] );

	return [ view, setView, resetView ];
}
