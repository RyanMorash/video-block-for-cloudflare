/**
 * REST client wrappers for the `vbfc/v1` namespace (and the playlist/stats
 * routes). Every function returns the promise from `@wordpress/api-fetch`,
 * which already handles the REST root URL, the `X-WP-Nonce` header and nonce
 * refreshes in wp-admin and the block editor.
 */

import apiFetch from '@wordpress/api-fetch';

import { REST_NAMESPACE } from './constants';

/**
 * Build a REST path with an optional query string, skipping empty values.
 *
 * @param {string} path    Path relative to the namespace (no leading slash).
 * @param {Object} [query] Query arguments.
 * @return {string} Absolute REST path such as `/vbfc/v1/videos?search=x`.
 */
export function restPath( path, query = {} ) {
	const params = new URLSearchParams();
	Object.entries( query || {} ).forEach( ( [ key, value ] ) => {
		if ( value === undefined || value === null || value === '' ) {
			return;
		}
		if ( Array.isArray( value ) ) {
			value.forEach( ( item ) => params.append( `${ key }[]`, item ) );
			return;
		}
		if ( typeof value === 'boolean' ) {
			params.set( key, value ? '1' : '0' );
			return;
		}
		params.set( key, String( value ) );
	} );
	const qs = params.toString();
	const clean = String( path || '' ).replace( /^\/+/, '' );
	return `/${ REST_NAMESPACE }${ clean ? `/${ clean }` : '' }${
		qs ? `?${ qs }` : ''
	}`;
}

/**
 * Encode a path segment.
 *
 * @param {string|number} value Segment.
 * @return {string} Encoded segment.
 */
const seg = ( value ) => encodeURIComponent( String( value ) );

/* ------------------------------------------------------------------------ */
/* Videos                                                                    */
/* ------------------------------------------------------------------------ */

/**
 * Get the canonical video object for an attachment (syncs when stale).
 *
 * @param {number} id Attachment ID.
 * @return {Promise<Object>} Video.
 */
export function getVideo( id ) {
	return apiFetch( { path: restPath( `videos/${ seg( id ) }` ) } );
}

/**
 * Update a video (title, description, privacy, allow_download, display_embed,
 * rating, poster_id, thumbnail_time, allowed_origins).
 *
 * @param {number} id   Attachment ID.
 * @param {Object} data Fields to update.
 * @return {Promise<Object>} Updated video.
 */
export function updateVideo( id, data ) {
	return apiFetch( {
		path: restPath( `videos/${ seg( id ) }` ),
		method: 'POST',
		data,
	} );
}

/**
 * Delete a video attachment (and, per settings, the Stream video).
 *
 * @param {number} id Attachment ID.
 * @return {Promise<{deleted: boolean}>} Result.
 */
export function deleteVideo( id ) {
	return apiFetch( {
		path: restPath( `videos/${ seg( id ) }` ),
		method: 'DELETE',
	} );
}

/**
 * Force a status sync.
 *
 * @param {number} id Attachment ID.
 * @return {Promise<{status: string, pct: number, ready: boolean, error: string, duration: number, poster: string}>} Status.
 */
export function getVideoStatus( id ) {
	return apiFetch( { path: restPath( `videos/${ seg( id ) }/status` ) } );
}

/**
 * Import an existing Stream video (by UID or Stream URL) or copy a video from
 * any other public URL.
 *
 * @param {{uid?: string, url?: string}} args UID or URL.
 * @return {Promise<Object>} Video.
 */
export function importVideo( args = {} ) {
	const data = {};
	if ( args.uid ) {
		data.uid = args.uid;
	}
	if ( args.url ) {
		data.url = args.url;
	}
	if ( args.postId || args.post_id ) {
		data.post_id = args.postId || args.post_id;
	}
	if ( args.privacy !== undefined && args.privacy !== null ) {
		data.privacy = args.privacy;
	}
	return apiFetch( {
		path: restPath( 'videos/import' ),
		method: 'POST',
		data,
	} );
}

/**
 * Upload a local video attachment to Cloudflare Stream (server side).
 *
 * @param {number} id Attachment ID.
 * @return {Promise<Object>} Video.
 */
export function promoteVideo( id ) {
	return apiFetch( {
		path: restPath( `videos/${ seg( id ) }/promote` ),
		method: 'POST',
	} );
}

/**
 * List remote Stream videos.
 *
 * @param {Object} [query] search, status, after, limit, asc.
 * @return {Promise<Object>} Listing.
 */
export function listRemoteVideos( query = {} ) {
	return apiFetch( { path: restPath( 'videos', query ) } );
}

/**
 * Trim a video (creates a clip, keeps the original for restore).
 *
 * @param {number}                       id    Attachment ID.
 * @param {{start: number, end: number}} range Seconds.
 * @return {Promise<Object>} Video.
 */
export function clipVideo( id, { start, end } ) {
	return apiFetch( {
		path: restPath( `videos/${ seg( id ) }/clip` ),
		method: 'POST',
		data: { start, end },
	} );
}

/**
 * Restore the pre-trim original.
 *
 * @param {number} id Attachment ID.
 * @return {Promise<Object>} Video.
 */
export function restoreVideo( id ) {
	return apiFetch( {
		path: restPath( `videos/${ seg( id ) }/restore` ),
		method: 'POST',
	} );
}

/**
 * Ensure MP4 downloads exist and return their status/URL.
 *
 * @param {number} id Attachment ID.
 * @return {Promise<{status: string, url: string}>} Download info.
 */
export function getDownload( id ) {
	return apiFetch( { path: restPath( `videos/${ seg( id ) }/download` ) } );
}

/* ------------------------------------------------------------------------ */
/* Captions                                                                  */
/* ------------------------------------------------------------------------ */

/**
 * List captions of a video.
 *
 * @param {number} id Attachment ID.
 * @return {Promise<Array>} Captions.
 */
export function listCaptions( id ) {
	return apiFetch( { path: restPath( `videos/${ seg( id ) }/captions` ) } );
}

/**
 * Upload a caption track. Accepts a File/Blob (.vtt or .srt; SRT is converted
 * server side) or `{ vtt: string }`.
 *
 * @param {number}                 id   Attachment ID.
 * @param {string}                 lang BCP-47 language tag.
 * @param {File|Blob|{vtt:string}} file Caption file or VTT text.
 * @return {Promise<Object>} Caption.
 */
export function uploadCaption( id, lang, file ) {
	const path = restPath( `videos/${ seg( id ) }/captions/${ seg( lang ) }` );
	const isBlob =
		typeof Blob !== 'undefined' && file instanceof Blob && ! file.vtt;
	if ( isBlob ) {
		const body = new window.FormData();
		const name =
			file.name || `${ lang }.vtt`.replace( /[^A-Za-z0-9._-]/g, '' );
		body.append( 'file', file, name );
		return apiFetch( { path, method: 'POST', body } );
	}
	return apiFetch( {
		path,
		method: 'POST',
		data: { vtt: file && file.vtt ? file.vtt : String( file || '' ) },
	} );
}

/**
 * Ask Cloudflare to generate AI captions.
 *
 * @param {number} id   Attachment ID.
 * @param {string} lang Language.
 * @return {Promise<Object>} Caption.
 */
export function generateCaption( id, lang ) {
	return apiFetch( {
		path: restPath(
			`videos/${ seg( id ) }/captions/${ seg( lang ) }/generate`
		),
		method: 'POST',
	} );
}

/**
 * Delete a caption track.
 *
 * @param {number} id   Attachment ID.
 * @param {string} lang Language.
 * @return {Promise<Object>} Result.
 */
export function deleteCaption( id, lang ) {
	return apiFetch( {
		path: restPath( `videos/${ seg( id ) }/captions/${ seg( lang ) }` ),
		method: 'DELETE',
	} );
}

/* ------------------------------------------------------------------------ */
/* Settings                                                                  */
/* ------------------------------------------------------------------------ */

/**
 * @return {Promise<Object>} Settings.
 */
export function getSettings() {
	return apiFetch( { path: restPath( 'settings' ) } );
}

/**
 * @param {Object} data Settings to save (plus write-only `api_token`).
 * @return {Promise<Object>} Settings.
 */
export function saveSettings( data ) {
	return apiFetch( {
		path: restPath( 'settings' ),
		method: 'POST',
		data,
	} );
}

/**
 * @return {Promise<Object>} Connection status.
 */
export function verifyConnection() {
	return apiFetch( { path: restPath( 'settings/verify' ), method: 'POST' } );
}

/**
 * @return {Promise<{signing_key_id: string}>} Key info.
 */
export function createSigningKey() {
	return apiFetch( {
		path: restPath( 'settings/signing-key' ),
		method: 'POST',
	} );
}

/**
 * @return {Promise<{webhook_url: string}>} Webhook info.
 */
export function registerWebhook() {
	return apiFetch( { path: restPath( 'settings/webhook' ), method: 'POST' } );
}

/**
 * @return {Promise<Object>} Result.
 */
export function unregisterWebhook() {
	return apiFetch( {
		path: restPath( 'settings/webhook' ),
		method: 'DELETE',
	} );
}

/**
 * @return {Promise<Object>} Storage usage.
 */
export function getStorage() {
	return apiFetch( { path: restPath( 'settings/storage' ) } );
}

/* ------------------------------------------------------------------------ */
/* Stats                                                                     */
/* ------------------------------------------------------------------------ */

/**
 * @param {{period?: number, uid?: string}} [params] Query.
 * @return {Promise<Object>} Stats.
 */
export function getStats( params = {} ) {
	return apiFetch( { path: restPath( 'stats', params ) } );
}

/* ------------------------------------------------------------------------ */
/* Playlists                                                                 */
/* ------------------------------------------------------------------------ */

/**
 * @return {Promise<Array>} Playlists.
 */
export function listPlaylists() {
	return apiFetch( { path: restPath( 'playlists' ) } );
}

/**
 * @param {string} id Playlist ID.
 * @return {Promise<Object>} Playlist.
 */
export function getPlaylist( id ) {
	return apiFetch( { path: restPath( `playlists/${ seg( id ) }` ) } );
}

/**
 * Create (no id) or update (with id) a playlist.
 *
 * @param {Object} playlist Playlist.
 * @return {Promise<Object>} Saved playlist.
 */
export function savePlaylist( playlist ) {
	const path =
		playlist && playlist.id
			? restPath( `playlists/${ seg( playlist.id ) }` )
			: restPath( 'playlists' );
	return apiFetch( { path, method: 'POST', data: playlist } );
}

/**
 * @param {string} id Playlist ID.
 * @return {Promise<Object>} Result.
 */
export function deletePlaylist( id ) {
	return apiFetch( {
		path: restPath( `playlists/${ seg( id ) }` ),
		method: 'DELETE',
	} );
}

/* ------------------------------------------------------------------------ */
/* Uploads & playback                                                        */
/* ------------------------------------------------------------------------ */

/**
 * Request a one-shot direct (basic POST) upload URL.
 *
 * @param {{name: string, size: number, privacy?: number, postId?: number}} args Args.
 * @return {Promise<{upload_url: string, uid: string, attachment_id: number}>} Upload target.
 */
export function requestDirectUpload( { name, size, privacy, postId } = {} ) {
	const data = { name, size };
	if ( privacy !== undefined && privacy !== null ) {
		data.privacy = privacy;
	}
	if ( postId ) {
		data.post_id = postId;
	}
	return apiFetch( {
		path: restPath( 'uploads/direct' ),
		method: 'POST',
		data,
	} );
}

/**
 * Tell the server the browser finished uploading.
 *
 * @param {number} id Attachment ID.
 * @return {Promise<Object>} Video.
 */
export function completeUpload( id ) {
	return apiFetch( {
		path: restPath( `uploads/${ seg( id ) }/complete` ),
		method: 'POST',
	} );
}

/**
 * Get a signed playback token for a (private) video.
 *
 * @param {string} uid    Stream UID.
 * @param {number} postId Post embedding the video (for access checks).
 * @return {Promise<{token: string, expires: number, hls: string, poster: string, thumbnail: string}>} Token.
 */
export function getPlaybackToken( uid, postId = 0 ) {
	return apiFetch( {
		path: restPath( 'token' ),
		method: 'POST',
		data: { uid, post_id: postId || 0 },
	} );
}

/**
 * Extract a human readable message from an apiFetch rejection.
 *
 * @param {*}      error    Error / REST error object.
 * @param {string} fallback Fallback message.
 * @return {string} Message.
 */
export function getErrorMessage( error, fallback = '' ) {
	if ( ! error ) {
		return fallback;
	}
	if ( typeof error === 'string' ) {
		return error;
	}
	if ( error.message ) {
		return error.message;
	}
	if ( error.data && error.data.message ) {
		return error.data.message;
	}
	return fallback;
}
