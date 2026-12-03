/**
 * Signed playback tokens for private videos.
 *
 * Uses `fetch` directly (not apiFetch) so the frontend bundle does not depend
 * on `wp-api-fetch`. Tokens are never printed into HTML (page caches); they are
 * requested at upgrade time and refreshed when they expire mid-playback.
 */

import { REST_NAMESPACE } from '../../shared/constants';
import { getPlayerSettings } from './settings';

/**
 * Token endpoint URL.
 *
 * @return {string} URL.
 */
export function getTokenEndpoint() {
	const settings = getPlayerSettings();
	if ( settings.tokenEndpoint ) {
		return settings.tokenEndpoint;
	}
	const w = typeof window !== 'undefined' ? window : {};
	const root =
		settings.restUrl ||
		( w.wpApiSettings?.root
			? `${ w.wpApiSettings.root.replace( /\/?$/, '/' ) }${ REST_NAMESPACE }/`
			: `/wp-json/${ REST_NAMESPACE }/` );
	return `${ root.replace( /\/?$/, '/' ) }token`;
}

/**
 * Nonce for cookie-authenticated REST calls (logged-in users only).
 *
 * @return {string} Nonce or ''.
 */
function getNonce() {
	const settings = getPlayerSettings();
	const w = typeof window !== 'undefined' ? window : {};
	return (
		settings.nonce ||
		w.wp?.apiFetch?.nonceMiddleware?.nonce ||
		w.wpApiSettings?.nonce ||
		w.vbfcEditorState?.nonce ||
		w.vbfcAdmin?.nonce ||
		''
	);
}

/**
 * Error thrown by fetchPlaybackToken.
 */
export class TokenError extends Error {
	/**
	 * @param {string} message Message.
	 * @param {number} status  HTTP status (0 for network errors).
	 * @param {string} code    REST error code.
	 */
	constructor( message, status = 0, code = '' ) {
		super( message );
		this.name = 'TokenError';
		this.status = status;
		this.code = code;
	}

	/**
	 * Whether the viewer is not allowed to watch the video.
	 *
	 * @return {boolean} True for 401/403.
	 */
	get isForbidden() {
		return this.status === 401 || this.status === 403;
	}
}

/**
 * Request a playback token.
 *
 * @param {string}      uid      Stream UID.
 * @param {number}      [postId] Post embedding the video.
 * @param {AbortSignal} [signal] Abort signal.
 * @return {Promise<{token: string, expires: number, hls: string, poster: string, thumbnail: string, download: (string|null)}>} Token payload.
 */
export async function fetchPlaybackToken( uid, postId = 0, signal ) {
	const headers = {
		Accept: 'application/json',
		'Content-Type': 'application/json',
	};
	const nonce = getNonce();
	if ( nonce ) {
		headers[ 'X-WP-Nonce' ] = nonce;
	}

	const send = ( extraHeaders ) =>
		window.fetch( getTokenEndpoint(), {
			method: 'POST',
			credentials: 'same-origin',
			headers: extraHeaders,
			body: JSON.stringify( { uid, post_id: postId || 0 } ),
			signal,
		} );

	let response;
	try {
		response = await send( headers );
		// A stale nonce from a cached page makes WordPress reject the request
		// outright; retry anonymously so public-post access checks still work.
		if ( response.status === 403 && nonce ) {
			const data = await response
				.clone()
				.json()
				.catch( () => ( {} ) );
			if ( data && data.code === 'rest_cookie_invalid_nonce' ) {
				const { 'X-WP-Nonce': _omit, ...anonymous } = headers;
				response = await send( anonymous );
			}
		}
	} catch ( error ) {
		if ( error && error.name === 'AbortError' ) {
			throw error;
		}
		throw new TokenError( error?.message || 'Network error', 0, 'network' );
	}

	let data = {};
	try {
		data = await response.json();
	} catch {
		data = {};
	}

	if ( ! response.ok || ! data || ! ( data.hls || data.token ) ) {
		throw new TokenError(
			data?.message || `HTTP ${ response.status }`,
			response.status,
			data?.code || ''
		);
	}

	return data;
}
