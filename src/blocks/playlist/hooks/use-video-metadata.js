/**
 * Live per-uid video metadata for the playlist editors.
 *
 * Stored entries only carry `{uid, title}`; thumbnails, durations, status and
 * privacy are read live from the Stream attachments in the media library
 * (`/wp/v2/media?vbfc_only=1`, which exposes the canonical `vbfc` field) and
 * kept in a session-wide cache so every playlist block shares one lookup.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later):
 * projects/packages/videopress/src/client/block-editor/blocks/playlist/use-live-metadata.ts
 */

/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { useEffect, useMemo, useState } from '@wordpress/element';
import { addQueryArgs } from '@wordpress/url';

/**
 * Internal dependencies
 */
import { thumbnailUrl } from '../../../shared/url';
import { normalizeUid, videoFromMediaItem } from '../utils';

const PER_PAGE = 100;
// Upper bound on library pages scanned to resolve unknown uids (500 videos).
const MAX_PAGES = 5;
const FIELDS = 'id,title,date,vbfc';

const cache = new Map();
const listeners = new Set();
let pagesFetched = 0;
let totalPages = null;
let inflight = null;

function notify() {
	listeners.forEach( ( listener ) => listener() );
}

/**
 * Store a canonical video object (or partial one) in the session cache.
 *
 * @param {Object} video Video object with at least a `uid`.
 */
export function cacheVideo( video ) {
	const uid = normalizeUid( video?.uid );
	if ( ! uid ) {
		return;
	}
	cache.set( uid, { ...( cache.get( uid ) || {} ), ...video, uid } );
	notify();
}

/**
 * Store several video objects at once.
 *
 * @param {Array<Object>} videos Video objects.
 */
export function cacheVideos( videos ) {
	let changed = false;
	for ( const video of videos || [] ) {
		const uid = normalizeUid( video?.uid );
		if ( uid ) {
			cache.set( uid, { ...( cache.get( uid ) || {} ), ...video, uid } );
			changed = true;
		}
	}
	if ( changed ) {
		notify();
	}
}

/**
 * Read a cached video.
 *
 * @param {string} uid Stream uid.
 * @return {Object|undefined} Cached video.
 */
export function getCachedVideo( uid ) {
	return cache.get( normalizeUid( uid ) );
}

/**
 * Fetch the next page of Stream attachments into the cache.
 *
 * @return {Promise<boolean>} Whether more pages may exist.
 */
function fetchNextPage() {
	if ( inflight ) {
		return inflight;
	}
	if (
		pagesFetched >= MAX_PAGES ||
		( totalPages !== null && pagesFetched >= totalPages )
	) {
		return Promise.resolve( false );
	}
	const page = pagesFetched + 1;
	inflight = apiFetch( {
		path: addQueryArgs( '/wp/v2/media', {
			vbfc_only: 1,
			per_page: PER_PAGE,
			page,
			orderby: 'date',
			order: 'desc',
			_fields: FIELDS,
		} ),
		parse: false,
	} )
		.then( async ( response ) => {
			const header = Number( response.headers?.get( 'X-WP-TotalPages' ) );
			totalPages = Number.isFinite( header ) ? header : page;
			const items = await response.json();
			pagesFetched = page;
			cacheVideos(
				( Array.isArray( items ) ? items : [] )
					.map( videoFromMediaItem )
					.filter( Boolean )
			);
			return pagesFetched < Math.min( totalPages, MAX_PAGES );
		} )
		.catch( () => {
			// Stop scanning on errors (e.g. no permission); stored titles remain.
			pagesFetched = MAX_PAGES;
			return false;
		} )
		.finally( () => {
			inflight = null;
		} );
	return inflight;
}

/**
 * Display data for an entry: cached video merged with the stored title and
 * a computed thumbnail for public videos.
 *
 * @param {{uid: string, title?: string}} entry Stored entry.
 * @param {Object|undefined}              video Cached video.
 * @return {Object} Display data.
 */
export function entryDisplayData( entry, video ) {
	const isPrivate = !! video?.is_private;
	let poster = video?.poster || '';
	if ( ! poster && ! isPrivate ) {
		poster = thumbnailUrl( entry.uid, { height: 180 } );
	}
	return {
		uid: entry.uid,
		id: video?.id || 0,
		title: video?.title || entry.title || '',
		poster,
		duration: Number( video?.duration ) > 0 ? Number( video.duration ) : 0,
		height: Number( video?.height ) || 0,
		status: video?.status || '',
		ready: video ? !! video.ready : true,
		isPrivate,
		known: !! video,
	};
}

/**
 * Live metadata for a set of entries. Unknown uids trigger (bounded) library
 * scans; results are shared across every block in the editor session.
 *
 * @param {Array<{uid: string}>} entries Entries to describe.
 * @return {{ metadata: Object<string, Object>, isResolving: boolean }} Map uid → display data.
 */
export default function useVideoMetadata( entries ) {
	const [ version, setVersion ] = useState( 0 );
	const [ isResolving, setIsResolving ] = useState( false );

	useEffect( () => {
		const listener = () => setVersion( ( v ) => v + 1 );
		listeners.add( listener );
		return () => listeners.delete( listener );
	}, [] );

	const uidsKey = ( entries || [] ).map( ( entry ) => entry.uid ).join( ',' );

	useEffect( () => {
		let cancelled = false;
		const uids = uidsKey ? uidsKey.split( ',' ) : [];
		const missing = () => uids.some( ( uid ) => uid && ! cache.has( uid ) );

		if ( ! missing() ) {
			// A scan started for a previous set of uids may have been cancelled
			// before it could clear the flag.
			setIsResolving( false );
			return undefined;
		}

		const resolve = async () => {
			setIsResolving( true );
			try {
				let more = true;
				while ( ! cancelled && missing() && more ) {
					more = await fetchNextPage();
				}
			} catch {
				// Unknown uids simply stay unresolved.
			} finally {
				if ( ! cancelled ) {
					setIsResolving( false );
				}
			}
		};
		resolve();

		return () => {
			cancelled = true;
		};
	}, [ uidsKey ] );

	const metadata = useMemo( () => {
		const map = {};
		for ( const entry of entries || [] ) {
			map[ entry.uid ] = entryDisplayData(
				entry,
				cache.get( entry.uid )
			);
		}
		return map;
		// `version` invalidates the memo whenever the shared cache changes.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ entries, version ] );

	return { metadata, isResolving };
}
