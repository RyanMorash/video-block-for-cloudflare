/**
 * Saved playlists from the site's playlist index (`vbfc/v1/playlists`).
 */

/**
 * WordPress dependencies
 */
import { useCallback, useEffect, useState } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { getPlaylist, listPlaylists } from '../../../shared/api';
import { normalizePlaylists, sanitizeEntries } from '../utils';

// Session cache shared by every playlist block in the editor.
let cachedList = null;
let listPromise = null;
const listeners = new Set();

function setList( list ) {
	cachedList = list;
	listeners.forEach( ( listener ) => listener( list ) );
}

/**
 * Load (or reload) the playlist index.
 *
 * @param {boolean} force Bypass the session cache.
 * @return {Promise<Array<Object>>} Playlists.
 */
export function loadPlaylists( force = false ) {
	if ( cachedList && ! force ) {
		return Promise.resolve( cachedList );
	}
	if ( listPromise && ! force ) {
		return listPromise;
	}
	listPromise = listPlaylists()
		.then( ( response ) => {
			const list = normalizePlaylists( response );
			setList( list );
			return list;
		} )
		.finally( () => {
			listPromise = null;
		} );
	return listPromise;
}

/**
 * Insert or replace a playlist in the session cache (after a save).
 *
 * @param {Object} playlist Playlist object.
 */
export function rememberPlaylist( playlist ) {
	const [ normalized ] = normalizePlaylists( [ playlist ] );
	if ( ! normalized ) {
		return;
	}
	const list = ( cachedList || [] ).filter(
		( item ) => item.id !== normalized.id
	);
	setList( [ normalized, ...list ] );
}

/**
 * Hook: every saved playlist.
 *
 * @param {boolean} enabled Whether to load (e.g. only when the index source is in use).
 * @return {{playlists: Array<Object>, isLoading: boolean, error: string, reload: Function}} State.
 */
export function useSavedPlaylists( enabled = true ) {
	const [ playlists, setPlaylists ] = useState( cachedList || [] );
	const [ isLoading, setIsLoading ] = useState( enabled && ! cachedList );
	const [ error, setError ] = useState( '' );

	useEffect( () => {
		const listener = ( list ) => setPlaylists( list );
		listeners.add( listener );
		return () => listeners.delete( listener );
	}, [] );

	const reload = useCallback( ( force = true ) => {
		setIsLoading( true );
		setError( '' );
		return loadPlaylists( force )
			.then( ( list ) => {
				setPlaylists( list );
				return list;
			} )
			.catch( ( err ) => {
				setError( err?.message || '' );
				return [];
			} )
			.finally( () => setIsLoading( false ) );
	}, [] );

	useEffect( () => {
		if ( enabled ) {
			reload( false );
		}
	}, [ enabled, reload ] );

	return { playlists, isLoading, error, reload };
}

/**
 * Hook: one saved playlist, fetched fresh so the editor reflects edits made
 * in the dashboard.
 *
 * @param {string} id Playlist id ('' for none).
 * @return {{playlist: Object|null, isLoading: boolean, notFound: boolean, error: string}} State.
 */
export function useSavedPlaylist( id ) {
	const [ state, setState ] = useState( {
		playlist: null,
		isLoading: !! id,
		notFound: false,
		error: '',
	} );

	useEffect( () => {
		if ( ! id ) {
			setState( {
				playlist: null,
				isLoading: false,
				notFound: false,
				error: '',
			} );
			return undefined;
		}
		let cancelled = false;
		const cached =
			( cachedList || [] ).find( ( item ) => item.id === id ) || null;
		setState( {
			playlist: cached,
			isLoading: true,
			notFound: false,
			error: '',
		} );

		getPlaylist( id )
			.then( ( playlist ) => {
				if ( cancelled ) {
					return;
				}
				if ( ! playlist || ! playlist.id ) {
					setState( {
						playlist: null,
						isLoading: false,
						notFound: true,
						error: '',
					} );
					return;
				}
				const normalized = {
					...playlist,
					id: String( playlist.id ),
					entries: sanitizeEntries( playlist.entries ),
				};
				setState( {
					playlist: normalized,
					isLoading: false,
					notFound: false,
					error: '',
				} );
			} )
			.catch( ( err ) => {
				if ( cancelled ) {
					return;
				}
				const status = err?.data?.status;
				const notFound =
					status === 404 ||
					err?.code === 'rest_not_found' ||
					/not[_ ]found/i.test( err?.code || '' );
				setState( {
					playlist: null,
					isLoading: false,
					notFound,
					error: notFound ? '' : err?.message || '',
				} );
			} );

		return () => {
			cancelled = true;
		};
	}, [ id ] );

	return state;
}
