/**
 * Shared constants for Video Block for Cloudflare Stream.
 *
 * Importable from the editor, the admin dashboard and the frontend player.
 * Keep this file free of WordPress package imports so the frontend player can
 * use it without pulling extra script dependencies.
 */

/**
 * Cloudflare Stream video UID: 32 lower-case hex characters.
 *
 * @type {RegExp}
 */
export const UID_REGEX = /^[a-f0-9]{32}$/;

/**
 * REST namespace of the plugin.
 *
 * @type {string}
 */
export const REST_NAMESPACE = 'vbfc/v1';

/**
 * Attachment MIME type used for Stream-only attachments.
 *
 * @type {string}
 */
export const VBFC_MIME_TYPE = 'video/cloudflare-stream';

/**
 * HLS source MIME type understood by video.js / VHS.
 *
 * @type {string}
 */
export const HLS_MIME_TYPE = 'application/x-mpegURL';

/**
 * DASH source MIME type.
 *
 * @type {string}
 */
export const DASH_MIME_TYPE = 'application/dash+xml';

/**
 * Privacy settings (mirrors PHP `Privacy` constants).
 *
 * @type {{PUBLIC: number, PRIVATE: number, SITE_DEFAULT: number}}
 */
export const PRIVACY = Object.freeze( {
	PUBLIC: 0,
	PRIVATE: 1,
	SITE_DEFAULT: 2,
} );

/**
 * Content ratings (VideoPress values).
 *
 * @type {string[]}
 */
export const RATINGS = Object.freeze( [ 'G', 'PG-13', 'R-17', 'X-18' ] );

/**
 * Ratings that require a click-through confirmation before playback.
 *
 * @type {string[]}
 */
export const GATED_RATINGS = Object.freeze( [ 'R-17', 'X-18' ] );

/**
 * Largest file accepted by the basic (non-resumable) upload endpoint.
 *
 * @type {number}
 */
export const MAX_BASIC_UPLOAD_BYTES = 200 * 1024 * 1024;

/**
 * Chunk size used for resumable tus uploads. Cloudflare requires chunks to be
 * a multiple of 256 KiB and at least 5 MiB (except the final chunk).
 *
 * @type {number}
 */
export const TUS_CHUNK_SIZE = 50 * 1024 * 1024;

/**
 * Video MIME types accepted by Cloudflare Stream.
 *
 * @type {string[]}
 */
export const ACCEPTED_VIDEO_MIME_TYPES = Object.freeze( [
	'video/mp4',
	'video/x-m4v',
	'video/quicktime',
	'video/x-matroska',
	'video/webm',
	'video/x-msvideo',
	'video/avi',
	'video/msvideo',
	'video/x-flv',
	'video/mp2t',
	'video/MP2T',
	'application/mxf',
	'video/mxf',
	'video/3gpp',
	'video/3gpp2',
	'video/mpeg',
	'video/ogg',
] );

/**
 * File extensions (with leading dot) accepted by Cloudflare Stream.
 *
 * @type {string[]}
 */
export const ACCEPTED_VIDEO_EXTENSIONS = Object.freeze( [
	'.mp4',
	'.m4v',
	'.mov',
	'.qt',
	'.mkv',
	'.webm',
	'.avi',
	'.flv',
	'.ts',
	'.mts',
	'.m2ts',
	'.mxf',
	'.3gp',
	'.3g2',
	'.mpg',
	'.mpeg',
	'.ogv',
] );

/**
 * Combined list of accepted MIME types and extensions. Join with `,` for an
 * `<input type="file" accept="…">` attribute.
 *
 * @type {string[]}
 */
export const ACCEPTED_VIDEO_TYPES = Object.freeze( [
	...ACCEPTED_VIDEO_MIME_TYPES,
	...ACCEPTED_VIDEO_EXTENSIONS,
] );

/**
 * Value for a file input `accept` attribute.
 *
 * @type {string}
 */
export const ACCEPT_ATTRIBUTE = ACCEPTED_VIDEO_TYPES.join( ',' );

/**
 * Whether a File looks like a video Cloudflare Stream can ingest.
 *
 * Checks the MIME type first (any `video/*` is accepted, as browsers report
 * many variants) and falls back to the extension when the type is empty.
 *
 * @param {File|{name?: string, type?: string}} file File to test.
 * @return {boolean} True when accepted.
 */
export function isAcceptedVideoFile( file ) {
	if ( ! file ) {
		return false;
	}
	const type = String( file.type || '' ).toLowerCase();
	if ( type ) {
		if ( type.startsWith( 'video/' ) ) {
			return true;
		}
		if (
			ACCEPTED_VIDEO_MIME_TYPES.some(
				( mime ) => mime.toLowerCase() === type
			)
		) {
			return true;
		}
	}
	const name = String( file.name || '' ).toLowerCase();
	const dot = name.lastIndexOf( '.' );
	if ( dot === -1 ) {
		return false;
	}
	return ACCEPTED_VIDEO_EXTENSIONS.includes( name.slice( dot ) );
}

/**
 * Default playback rates offered by the player menu.
 *
 * @type {number[]}
 */
export const PLAYBACK_RATES = Object.freeze( [ 0.5, 0.75, 1, 1.25, 1.5, 2 ] );

/**
 * Processing states reported by Cloudflare Stream.
 *
 * @type {Object<string, string>}
 */
export const VIDEO_STATUS = Object.freeze( {
	PENDING_UPLOAD: 'pendingupload',
	DOWNLOADING: 'downloading',
	QUEUED: 'queued',
	IN_PROGRESS: 'inprogress',
	READY: 'ready',
	ERROR: 'error',
} );

/**
 * Whether a status is final (no further polling required).
 *
 * @param {string} status Stream status.
 * @return {boolean} True for ready/error.
 */
export function isFinalStatus( status ) {
	return status === VIDEO_STATUS.READY || status === VIDEO_STATUS.ERROR;
}
