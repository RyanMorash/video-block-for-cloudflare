/**
 * Pure helpers shared by the playlist and latest-videos blocks.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later):
 * projects/packages/videopress/src/client/block-editor/blocks/playlist/utils.ts
 * and entries.ts.
 */

/**
 * WordPress dependencies
 */
import { decodeEntities } from '@wordpress/html-entities';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { isValidUid, parseUidFromUrl } from '../../shared/url';

/**
 * Playlists longer than this get a filter box and position numbers in the
 * sidebar manager (same threshold as VideoPress).
 */
export const LONG_PLAYLIST_THRESHOLD = 8;

/**
 * Supported layouts. Values are the `layout` attribute contract (spec §5.7).
 *
 * @return {Array<{value: string, label: string}>} Layout options.
 */
export function getLayoutOptions() {
	return [
		{ value: 'list', label: __( 'List', 'video-block-for-cloudflare' ) },
		{ value: 'grid', label: __( 'Grid', 'video-block-for-cloudflare' ) },
	];
}

/**
 * Normalise a uid: trimmed + lower-cased, or '' when invalid.
 *
 * @param {*} uid Candidate.
 * @return {string} Normalised uid or ''.
 */
export function normalizeUid( uid ) {
	if ( typeof uid !== 'string' ) {
		return '';
	}
	const value = uid.trim().toLowerCase();
	return isValidUid( value ) ? value : '';
}

/**
 * Resolve raw user input (a Cloudflare Stream URL or a bare uid) to a uid.
 *
 * @param {string} input Raw input.
 * @return {string} The uid, or '' when the input isn't a Stream reference.
 */
export function uidFromInput( input ) {
	const value = ( input || '' ).trim();
	if ( ! value ) {
		return '';
	}
	const direct = normalizeUid( value );
	if ( direct ) {
		return direct;
	}
	return normalizeUid( parseUidFromUrl( value ) || '' );
}

/**
 * Whether the input looks like an http(s) URL.
 *
 * @param {string} input Raw input.
 * @return {boolean} True for absolute http(s) URLs.
 */
export function isHttpUrl( input ) {
	return /^https?:\/\/\S+$/i.test( ( input || '' ).trim() );
}

/**
 * Sanitise the `entries` attribute into `[{uid, title}]`, dropping invalid
 * items. Titles are optional and kept only when non-empty.
 *
 * @param {*} entries Raw attribute value.
 * @return {Array<{uid: string, title?: string}>} Clean entries.
 */
export function sanitizeEntries( entries ) {
	if ( ! Array.isArray( entries ) ) {
		return [];
	}
	const clean = [];
	for ( const item of entries ) {
		const uid = normalizeUid( item?.uid );
		if ( ! uid ) {
			continue;
		}
		const entry = { uid };
		if ( typeof item.title === 'string' && item.title.trim() ) {
			entry.title = item.title.trim();
		}
		clean.push( entry );
	}
	return clean;
}

/**
 * Build a stored entry from a canonical video object (spec §4.1 shape).
 *
 * @param {Object} video Canonical video object.
 * @return {{uid: string, title?: string}|null} Entry, or null without a uid.
 */
export function entryFromVideo( video ) {
	const uid = normalizeUid( video?.uid );
	if ( ! uid ) {
		return null;
	}
	const entry = { uid };
	const title =
		typeof video.title === 'string'
			? decodeEntities( video.title ).trim()
			: '';
	if ( title ) {
		entry.title = title;
	}
	return entry;
}

/**
 * Turn a `/wp/v2/media` item (with the `vbfc` REST field) into the canonical
 * video object, falling back to core fields where the vbfc field is partial.
 *
 * @param {Object} item Media REST item.
 * @return {Object|null} Video object or null when the item has no Stream uid.
 */
export function videoFromMediaItem( item ) {
	const vbfc = item?.vbfc && typeof item.vbfc === 'object' ? item.vbfc : null;
	const uid = normalizeUid( vbfc?.uid );
	if ( ! uid ) {
		return null;
	}
	let title = vbfc.title;
	if ( ! title ) {
		const raw = item.title;
		title = typeof raw === 'string' ? raw : raw?.raw || raw?.rendered || '';
	}
	return {
		...vbfc,
		id: vbfc.id || item.id,
		uid,
		title: decodeEntities( title || '' ),
		created: vbfc.created || item.date || '',
	};
}

/**
 * Return a copy of the list with one item moved.
 *
 * @param {Array}  list Source list.
 * @param {number} from Index to move.
 * @param {number} to   Destination index.
 * @return {Array} Reordered copy, or the original list for no-op/out-of-range moves.
 */
export function moveEntry( list, from, to ) {
	if (
		from === to ||
		from < 0 ||
		to < 0 ||
		from >= list.length ||
		to >= list.length
	) {
		return list;
	}
	const next = [ ...list ];
	const [ moved ] = next.splice( from, 1 );
	next.splice( to, 0, moved );
	return next;
}

/**
 * Format seconds as a timecode (m:ss or h:mm:ss).
 *
 * @param {number} seconds Duration in seconds.
 * @return {string} Timecode or '' when unknown.
 */
export function formatTimecode( seconds ) {
	const value = Number( seconds );
	if ( ! Number.isFinite( value ) || value <= 0 ) {
		return '';
	}
	const total = Math.round( value );
	const hours = Math.floor( total / 3600 );
	const minutes = Math.floor( ( total % 3600 ) / 60 );
	const secs = String( total % 60 ).padStart( 2, '0' );
	if ( hours > 0 ) {
		return `${ hours }:${ String( minutes ).padStart( 2, '0' ) }:${ secs }`;
	}
	return `${ minutes }:${ secs }`;
}

/**
 * Format seconds as a long runtime, e.g. "1 hr 13 min".
 *
 * @param {number} seconds Duration in seconds.
 * @return {string} Runtime or '' when unknown.
 */
export function formatRuntime( seconds ) {
	const value = Number( seconds );
	if ( ! Number.isFinite( value ) || value <= 0 ) {
		return '';
	}
	const totalMinutes = Math.max( 1, Math.round( value / 60 ) );
	const hours = Math.floor( totalMinutes / 60 );
	const minutes = totalMinutes % 60;
	if ( hours > 0 && minutes > 0 ) {
		return sprintf(
			/* translators: 1: number of hours. 2: number of minutes. */
			__( '%1$d hr %2$d min', 'video-block-for-cloudflare' ),
			hours,
			minutes
		);
	}
	if ( hours > 0 ) {
		return sprintf(
			/* translators: %d: number of hours. */
			__( '%d hr', 'video-block-for-cloudflare' ),
			hours
		);
	}
	return sprintf(
		/* translators: %d: number of minutes. */
		__( '%d min', 'video-block-for-cloudflare' ),
		minutes
	);
}

/**
 * Map a pixel height to a resolution label ("1080p", "4K").
 *
 * @param {number} height Height in pixels.
 * @return {string} Label or ''.
 */
export function resolutionLabel( height ) {
	const value = Number( height );
	if ( ! Number.isFinite( value ) || value <= 0 ) {
		return '';
	}
	return value >= 2160 ? '4K' : `${ Math.round( value ) }p`;
}

/**
 * Normalise the response of `listPlaylists()` into an array. The REST
 * controller returns a list; older/alternate shapes (`{playlists:{id:…}}`)
 * are tolerated too.
 *
 * @param {*} response API response.
 * @return {Array<Object>} Playlists, newest update first.
 */
export function normalizePlaylists( response ) {
	let list = [];
	if ( Array.isArray( response ) ) {
		list = response;
	} else if ( response && typeof response === 'object' ) {
		const inner = response.playlists ?? response.items ?? response;
		list = Array.isArray( inner ) ? inner : Object.values( inner || {} );
	}
	return list
		.filter( ( item ) => item && typeof item === 'object' && item.id )
		.map( ( item ) => ( {
			...item,
			id: String( item.id ),
			title: decodeEntities( item.title || '' ),
			entries: sanitizeEntries( item.entries ),
		} ) )
		.sort( ( a, b ) => {
			const ua = Number( a.updated ) || Date.parse( a.updated ) || 0;
			const ub = Number( b.updated ) || Date.parse( b.updated ) || 0;
			return ub - ua;
		} );
}

/**
 * URL of the admin dashboard, optionally with a hash route.
 *
 * @param {string} route Hash route without '#', e.g. '/playlists/abc'.
 * @return {string} URL or '' when unknown.
 */
export function dashboardUrl( route = '' ) {
	const base =
		window.vbfcEditorState?.dashboardUrl ||
		( window.vbfcEditorState?.settingsUrl || '' ).split( '#' )[ 0 ];
	if ( ! base ) {
		return '';
	}
	return route ? `${ base.split( '#' )[ 0 ] }#${ route }` : base;
}

/**
 * Settings screen URL.
 *
 * @return {string} URL or ''.
 */
export function settingsUrl() {
	return window.vbfcEditorState?.settingsUrl || dashboardUrl( '/settings' );
}

/**
 * Whether the plugin is configured (credentials verified).
 *
 * @return {boolean} Configured state; true when the state is unknown.
 */
export function isConfigured() {
	const state = window.vbfcEditorState;
	if ( ! state || typeof state.isConfigured === 'undefined' ) {
		return true;
	}
	return !! state.isConfigured;
}
