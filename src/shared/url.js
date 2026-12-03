/**
 * Cloudflare Stream URL helpers (JS twin of PHP `Utils`).
 *
 * Pure functions with no WordPress dependencies so the frontend player can use
 * them too.
 */

import { UID_REGEX } from './constants';

const DEFAULT_HOST = 'videodelivery.net';

/**
 * Matches any Cloudflare Stream URL whose first path segment is a UID.
 * Group 1 is the UID. Used for embed variations / paste transforms.
 *
 * @type {RegExp}
 */
export const STREAM_URL_REGEX =
	/^https?:\/\/(?:[a-z0-9-]+\.)*(?:cloudflarestream\.com|videodelivery\.net)\/([a-f0-9]{32})(?:[/?#].*)?$/i;

const STREAM_HOST_REGEX =
	/(?:^|\.)(?:cloudflarestream\.com|videodelivery\.net)$/i;

/**
 * Whether the value is a valid Stream UID (case-insensitive).
 *
 * @param {*} value Value to test.
 * @return {boolean} True when valid.
 */
export function isValidUid( value ) {
	return (
		typeof value === 'string' &&
		UID_REGEX.test( value.trim().toLowerCase() )
	);
}

/**
 * Normalise a UID: trimmed, lower-cased, or '' when invalid.
 *
 * @param {*} value Value to sanitize.
 * @return {string} The UID or ''.
 */
export function sanitizeUid( value ) {
	if ( ! isValidUid( value ) ) {
		return '';
	}
	return value.trim().toLowerCase();
}

/**
 * Extract a Stream UID from a bare UID or any supported Stream URL:
 *
 * - `<uid>`
 * - `https://customer-<code>.cloudflarestream.com/<uid>/(watch|iframe|manifest/video.m3u8|manifest/video.mpd|thumbnails/…|downloads/…)`
 * - `https://watch.cloudflarestream.com/<uid>`
 * - `https://iframe.videodelivery.net/<uid>`
 * - `https://videodelivery.net/<uid>/…`
 * - `https://cloudflarestream.com/<uid>/…`
 * - `https://embed.cloudflarestream.com/embed/…?video=<uid>`
 *
 * @param {string} url URL or UID.
 * @return {string} Lower-cased UID or '' when none found.
 */
export function parseUidFromUrl( url ) {
	if ( typeof url !== 'string' ) {
		return '';
	}
	const value = url.trim();
	if ( ! value ) {
		return '';
	}
	if ( isValidUid( value ) ) {
		return value.toLowerCase();
	}

	let parsed;
	try {
		const withScheme = /^[a-z][a-z0-9+.-]*:\/\//i.test( value )
			? value
			: `https://${ value.replace( /^\/\//, '' ) }`;
		parsed = new URL( withScheme );
	} catch {
		return '';
	}

	if ( ! STREAM_HOST_REGEX.test( parsed.hostname ) ) {
		return '';
	}

	const segments = parsed.pathname.split( '/' ).filter( Boolean );
	if ( segments.length && isValidUid( segments[ 0 ] ) ) {
		return segments[ 0 ].toLowerCase();
	}

	const videoParam = parsed.searchParams.get( 'video' );
	if ( videoParam && isValidUid( videoParam ) ) {
		return videoParam.toLowerCase();
	}

	return '';
}

/**
 * Whether a URL is a Cloudflare Stream URL carrying a UID.
 *
 * @param {string} url URL to test.
 * @return {boolean} True when a UID can be extracted from a Stream host.
 */
export function isStreamUrl( url ) {
	return (
		typeof url === 'string' &&
		! isValidUid( url ) &&
		parseUidFromUrl( url ) !== ''
	);
}

/**
 * Customer playback host, e.g. `customer-abc123.cloudflarestream.com`.
 *
 * Read from the localized state of whichever bundle is running, falling back
 * to the generic `videodelivery.net` host.
 *
 * @return {string} Host name (no scheme).
 */
export function customerHost() {
	const w = typeof window !== 'undefined' ? window : {};
	const host =
		w.vbfcEditorState?.customerHost ||
		w.vbfcAdmin?.customerHost ||
		w.vbfcPlayerSettings?.customerHost ||
		DEFAULT_HOST;
	return String( host )
		.replace( /^https?:\/\//i, '' )
		.replace( /\/+$/, '' );
}

/**
 * Base URL for a UID or signed token.
 *
 * @param {string} uidOrToken UID or signed token.
 * @return {string} `https://{host}/{uidOrToken}`.
 */
function base( uidOrToken ) {
	return `https://${ customerHost() }/${ encodeURIComponent(
		String( uidOrToken || '' )
	) }`;
}

/**
 * HLS manifest URL.
 *
 * @param {string} uidOrToken UID or signed token.
 * @return {string} URL.
 */
export function hlsUrl( uidOrToken ) {
	return `${ base( uidOrToken ) }/manifest/video.m3u8`;
}

/**
 * DASH manifest URL.
 *
 * @param {string} uidOrToken UID or signed token.
 * @return {string} URL.
 */
export function dashUrl( uidOrToken ) {
	return `${ base( uidOrToken ) }/manifest/video.mpd`;
}

/**
 * Watch page URL.
 *
 * @param {string} uid UID.
 * @return {string} URL.
 */
export function watchUrl( uid ) {
	return `${ base( uid ) }/watch`;
}

/**
 * Iframe player URL.
 *
 * @param {string} uidOrToken UID or signed token.
 * @return {string} URL.
 */
export function iframeUrl( uidOrToken ) {
	return `${ base( uidOrToken ) }/iframe`;
}

/**
 * Default MP4 download URL (only valid once downloads are enabled).
 *
 * @param {string} uidOrToken UID or signed token.
 * @return {string} URL.
 */
export function downloadUrl( uidOrToken ) {
	return `${ base( uidOrToken ) }/downloads/default.mp4`;
}

/**
 * Format a seconds value for the Stream thumbnail `time` parameter.
 *
 * @param {number} seconds Seconds.
 * @return {string} e.g. `12.5s`.
 */
function formatThumbnailTime( seconds ) {
	const value = Math.max( 0, Number( seconds ) || 0 );
	// Round to milliseconds and strip trailing zeros.
	const rounded = Math.round( value * 1000 ) / 1000;
	return `${ rounded }s`;
}

/**
 * Thumbnail URL.
 *
 * @param {string} uidOrToken      UID or signed token.
 * @param {Object} [args]          Arguments.
 * @param {number} [args.time]     Seconds into the video.
 * @param {number} [args.height]   Height in pixels.
 * @param {number} [args.width]    Width in pixels.
 * @param {string} [args.fit]      crop|clip|scale-down|clip.
 * @param {string} [args.format]   'jpg' (default) or 'gif' for animated.
 * @param {number} [args.duration] Animated thumbnail duration (seconds).
 * @return {string} URL.
 */
export function thumbnailUrl( uidOrToken, args = {} ) {
	const { time, height, width, fit, format, duration } = args || {};
	const file = format === 'gif' ? 'thumbnail.gif' : 'thumbnail.jpg';
	const params = new URLSearchParams();
	if ( time !== undefined && time !== null && time !== '' ) {
		params.set( 'time', formatThumbnailTime( time ) );
	}
	if ( height ) {
		params.set( 'height', String( Math.round( height ) ) );
	}
	if ( width ) {
		params.set( 'width', String( Math.round( width ) ) );
	}
	if ( fit ) {
		params.set( 'fit', String( fit ) );
	}
	if ( format === 'gif' && duration ) {
		params.set( 'duration', formatThumbnailTime( duration ) );
	}
	const query = params.toString();
	return `${ base( uidOrToken ) }/thumbnails/${ file }${
		query ? `?${ query }` : ''
	}`;
}
