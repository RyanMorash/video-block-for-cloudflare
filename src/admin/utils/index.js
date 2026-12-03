/**
 * Small helpers shared across admin screens.
 */

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { decodeEntities } from '@wordpress/html-entities';

/**
 * Internal dependencies
 */
import { ACCEPTED_VIDEO_TYPES } from '../../shared/constants';
import { thumbnailUrl } from '../../shared/url';
import { getAdminConfig } from '../config';

/**
 * Extracts a human readable message from an apiFetch error / Error / string.
 *
 * @param {*}      error    Error-ish.
 * @param {string} fallback Fallback message.
 * @return {string} Message.
 */
export function errorMessage( error, fallback ) {
	if ( ! error ) {
		return (
			fallback ||
			__( 'An unknown error occurred.', 'video-block-for-cloudflare' )
		);
	}
	if ( typeof error === 'string' ) {
		return error;
	}
	if ( error.message ) {
		return error.message;
	}
	if ( error.code ) {
		return String( error.code );
	}
	return (
		fallback ||
		__( 'An unknown error occurred.', 'video-block-for-cloudflare' )
	);
}

/**
 * Runs `fn` over `items` with limited concurrency.
 *
 * @param {Array}    items Items.
 * @param {Function} fn    Async function( item ).
 * @param {number}   limit Max parallel calls.
 * @return {Promise<{fulfilled: Array, rejected: Array}>} Outcome lists.
 */
export async function runLimited( items, fn, limit = 3 ) {
	const fulfilled = [];
	const rejected = [];
	let cursor = 0;
	const worker = async () => {
		while ( cursor < items.length ) {
			const item = items[ cursor++ ];
			try {
				fulfilled.push( { item, value: await fn( item ) } );
			} catch ( error ) {
				rejected.push( { item, error } );
			}
		}
	};
	const workers = [];
	for ( let i = 0; i < Math.min( limit, items.length ); i++ ) {
		workers.push( worker() );
	}
	await Promise.all( workers );
	return { fulfilled, rejected };
}

/**
 * Opens the WordPress media modal (requires wp_enqueue_media on the page).
 *
 * @param {Object}   args          Args.
 * @param {string}   args.title    Frame title.
 * @param {string}   args.button   Button label.
 * @param {string}   args.type     Library type filter.
 * @param {Function} args.onSelect Called with the selected attachment JSON.
 * @return {boolean} Whether the frame could be opened.
 */
export function openMediaFrame( { title, button, type = 'image', onSelect } ) {
	const wp = window.wp;
	if ( ! wp || ! wp.media ) {
		return false;
	}
	const frame = wp.media( {
		title,
		button: { text: button },
		library: { type },
		multiple: false,
	} );
	frame.on( 'select', () => {
		const attachment = frame.state().get( 'selection' ).first();
		if ( attachment ) {
			onSelect( attachment.toJSON() );
		}
	} );
	frame.open();
	return true;
}

/**
 * Lists accepted mime types and extensions, from shared constants and the
 * localized allowed mime types (both may be arrays or objects of arrays).
 *
 * @return {{mimes: string[], extensions: string[]}} Accepted types.
 */
export function getAcceptedTypes() {
	const mimes = new Set();
	const extensions = new Set();
	const collect = ( value, key ) => {
		if ( ! value ) {
			return;
		}
		if ( Array.isArray( value ) ) {
			value.forEach( ( v ) => collect( v ) );
			return;
		}
		if ( typeof value === 'object' ) {
			Object.entries( value ).forEach( ( [ k, v ] ) => collect( v, k ) );
			return;
		}
		if ( typeof value !== 'string' ) {
			return;
		}
		if ( value.includes( '/' ) ) {
			mimes.add( value.toLowerCase() );
			// Object keyed by WP-style extension lists, e.g. 'mp4|m4v'.
			if ( key && ! /^\d+$/.test( key ) && ! key.includes( '/' ) ) {
				key.split( '|' ).forEach( ( ext ) =>
					extensions.add( ext.replace( /^\./, '' ).toLowerCase() )
				);
			}
		} else {
			value
				.split( '|' )
				.forEach( ( ext ) =>
					extensions.add( ext.replace( /^\./, '' ).toLowerCase() )
				);
		}
	};
	collect( ACCEPTED_VIDEO_TYPES );
	collect( getAdminConfig().allowedMimeTypes );
	return { mimes: [ ...mimes ], extensions: [ ...extensions ] };
}

/**
 * The `accept` attribute value for file inputs.
 *
 * @return {string} Accept string.
 */
export function acceptAttribute() {
	const { mimes, extensions } = getAcceptedTypes();
	const parts = [
		'video/*',
		...mimes,
		...extensions.map( ( e ) => '.' + e ),
	];
	return [ ...new Set( parts ) ].join( ',' );
}

// Cloudflare Stream accepts files up to 30 GB.
export const MAX_UPLOAD_BYTES = 30 * 1024 * 1024 * 1024;

/**
 * Validates a file for upload.
 *
 * @param {File} file File.
 * @return {string|null} Error message or null when valid.
 */
export function validateVideoFile( file ) {
	if ( ! file ) {
		return __( 'No file selected.', 'video-block-for-cloudflare' );
	}
	const { mimes, extensions } = getAcceptedTypes();
	const type = ( file.type || '' ).toLowerCase();
	const ext = ( file.name.split( '.' ).pop() || '' ).toLowerCase();
	const typeOk =
		type.startsWith( 'video/' ) ||
		mimes.includes( type ) ||
		extensions.includes( ext );
	if ( ! typeOk ) {
		return __(
			'This file type is not supported. Please choose a video file.',
			'video-block-for-cloudflare'
		);
	}
	if ( ! file.size ) {
		return __( 'The file is empty.', 'video-block-for-cloudflare' );
	}
	if ( file.size > MAX_UPLOAD_BYTES ) {
		return __(
			'The file is larger than the 30 GB limit of Cloudflare Stream.',
			'video-block-for-cloudflare'
		);
	}
	return null;
}

const FINAL_STATUSES = [ 'ready', 'error' ];

/**
 * Whether a video status is still in flight.
 *
 * @param {string} status Status.
 * @return {boolean} Processing.
 */
export function isProcessingStatus( status ) {
	return (
		!! status && ! FINAL_STATUSES.includes( status ) && status !== 'local'
	);
}

/**
 * Normalises a `/wp/v2/media` item (with the `vbfc` REST field) into the
 * row shape used by the library views.
 *
 * @param {Object} media Media REST item.
 * @return {Object} Row.
 */
export function normalizeMediaItem( media ) {
	const v = media.vbfc || {};
	const details = media.media_details || {};
	const uid = v.uid || '';
	const isLocal = ! uid;
	const isPrivate = !! v.is_private;
	let thumbnail = v.poster || '';
	if ( ! thumbnail && uid && ! isPrivate ) {
		thumbnail = thumbnailUrl( uid, { height: 180 } );
	}
	if (
		! thumbnail &&
		media.image?.src &&
		! media.image.src.includes( '/wp-includes/' )
	) {
		thumbnail = media.image.src;
	}
	const rawTitle =
		v.title ||
		( media.title && ( media.title.raw || media.title.rendered ) ) ||
		'';
	return {
		id: String( media.id ),
		attachmentId: media.id,
		uid,
		title: decodeEntities( rawTitle ),
		description: v.description || '',
		status: isLocal ? 'local' : v.status || 'queued',
		pct: Number( v.pct ) || 0,
		ready: !! v.ready,
		error: v.error || '',
		duration:
			v.duration !== undefined && v.duration !== null && v.duration >= 0
				? Number( v.duration )
				: Number( details.length ) || 0,
		width: v.width || details.width || 0,
		height: v.height || details.height || 0,
		size: Number( v.size || details.filesize ) || 0,
		privacy: v.privacy !== undefined ? Number( v.privacy ) : 2,
		isPrivate,
		thumbnail,
		date: media.date_gmt ? media.date_gmt + 'Z' : media.date,
		watchUrl: v.watch_url || '',
		hls: v.hls || '',
		sourceUrl: media.source_url || '',
		mime: media.mime_type || '',
		filename: ( media.source_url || '' ).split( '/' ).pop(),
		isLocal,
	};
}

/**
 * Maps a canonical video object (spec §4.1) onto the row shape.
 *
 * @param {Object} video Video object.
 * @return {Object} Partial row.
 */
export function videoToRowPatch( video ) {
	if ( ! video ) {
		return {};
	}
	const patch = {};
	[ 'status', 'pct', 'ready', 'error' ].forEach( ( key ) => {
		if ( video[ key ] !== undefined ) {
			patch[ key ] = video[ key ];
		}
	} );
	if ( video.duration !== undefined && video.duration >= 0 ) {
		patch.duration = Number( video.duration );
	}
	if ( video.poster ) {
		patch.thumbnail = video.poster;
	}
	return patch;
}
