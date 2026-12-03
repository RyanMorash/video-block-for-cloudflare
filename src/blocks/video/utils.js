/**
 * Helpers shared by the video block, its transforms and the editor extensions.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later).
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { ACCEPTED_VIDEO_TYPES, PRIVACY } from '../../shared/constants';
import { hlsUrl, thumbnailUrl, watchUrl } from '../../shared/url';
import { errorMessage, getRestRoot, restUrl } from '../../components/utils';

export { getRestRoot, restUrl };

export const BLOCK_NAME = 'vbfc/video';

export const DEFAULT_PLAYBACK_RATES = [ 0.5, 0.75, 1, 1.25, 1.5, 2 ];

/**
 * Editor state printed by PHP (`window.vbfcEditorState`, spec §5.1).
 *
 * @return {Object} Editor state, never null.
 */
export function getEditorState() {
	return ( typeof window !== 'undefined' && window.vbfcEditorState ) || {};
}

/**
 * Whether the plugin is fully configured (credentials verified and customer
 * code detected).
 *
 * @return {boolean} Configured.
 */
export function isConfigured() {
	return !! getEditorState().isConfigured;
}

/**
 * URL of the plugin settings screen.
 *
 * @return {string} Settings URL.
 */
export function getSettingsUrl() {
	const state = getEditorState();
	return state.settingsUrl || 'upload.php?page=vbfc#/settings';
}

/**
 * URL of a video in the Cloudflare Stream library dashboard.
 *
 * @param {number} id Attachment ID.
 * @return {string} Dashboard URL.
 */
export function getDashboardVideoUrl( id ) {
	const state = getEditorState();
	const base = ( state.dashboardUrl || 'upload.php?page=vbfc' ).split(
		'#'
	)[ 0 ];
	return id ? `${ base }#/video/${ id }` : base;
}

/**
 * Collect the list of accepted mime types and extensions from the shared
 * constant, tolerating either an array or a `{ mimes, extensions }` object.
 *
 * @return {{mimes: string[], extensions: string[]}} Accepted types.
 */
export function getAcceptedVideoTypes() {
	const mimes = [];
	const extensions = [];
	const push = ( value ) => {
		if ( typeof value !== 'string' || ! value ) {
			return;
		}
		if ( value.includes( '/' ) ) {
			mimes.push( value.toLowerCase() );
		} else {
			extensions.push( value.replace( /^\./, '' ).toLowerCase() );
		}
	};
	const source = ACCEPTED_VIDEO_TYPES;
	if ( Array.isArray( source ) ) {
		source.forEach( push );
	} else if ( source && typeof source === 'object' ) {
		Object.keys( source ).forEach( ( key ) => {
			const value = source[ key ];
			if ( Array.isArray( value ) ) {
				value.forEach( push );
			} else {
				// `{ ext: mime }` map.
				push( key );
				push( value );
			}
		} );
	}
	const editorMimes = getEditorState().allowedMimeTypes;
	if ( Array.isArray( editorMimes ) ) {
		editorMimes.forEach( push );
	}
	return {
		mimes: [ ...new Set( mimes ) ],
		extensions: [ ...new Set( extensions ) ],
	};
}

/**
 * Value for the `accept` attribute of file inputs.
 *
 * @return {string} Accept attribute.
 */
export function getAcceptAttribute() {
	const { mimes, extensions } = getAcceptedVideoTypes();
	return [
		'video/*',
		...mimes,
		...extensions.map( ( ext ) => `.${ ext }` ),
	].join( ',' );
}

/**
 * Whether the given File looks like a video we can send to Stream.
 *
 * @param {File} file File.
 * @return {boolean} Is a video file.
 */
export function isVideoFile( file ) {
	if ( ! file || typeof file !== 'object' ) {
		return false;
	}
	const type = String( file.type || '' ).toLowerCase();
	if ( type.startsWith( 'video/' ) ) {
		return true;
	}
	const { mimes, extensions } = getAcceptedVideoTypes();
	if ( type && mimes.includes( type ) ) {
		return true;
	}
	const ext = String( file.name || '' )
		.split( '.' )
		.pop()
		.toLowerCase();
	return !! ext && extensions.includes( ext );
}

/**
 * Remove the extension from a file name.
 *
 * @param {string} name File name.
 * @return {string} Name without extension.
 */
export function removeFileNameExtension( name ) {
	if ( ! name ) {
		return '';
	}
	const index = name.lastIndexOf( '.' );
	return index > 0 ? name.slice( 0, index ) : name;
}

/**
 * Resolve the effective privacy of a privacy setting.
 *
 * @param {number} privacySetting PRIVACY value.
 * @return {boolean} Whether the video is private.
 */
export function isPrivacySettingPrivate( privacySetting ) {
	const setting = Number( privacySetting );
	if ( setting === PRIVACY.PRIVATE ) {
		return true;
	}
	if ( setting === PRIVACY.PUBLIC ) {
		return false;
	}
	return !! getEditorState().defaultPrivacy;
}

/**
 * Map the canonical REST video object (spec §4.1) onto block attributes.
 *
 * @param {Object} video Video object.
 * @return {Object} Attributes.
 */
export function videoToAttributes( video ) {
	if ( ! video || ! video.uid ) {
		return {};
	}
	const attributes = {
		uid: String( video.uid ).toLowerCase(),
		src: video.watch_url || watchUrl( video.uid ),
	};
	if ( video.id ) {
		attributes.id = Number( video.id );
	}
	if ( typeof video.title === 'string' ) {
		attributes.title = video.title;
	}
	if ( typeof video.description === 'string' ) {
		attributes.description = video.description;
	}
	if ( typeof video.duration === 'number' && video.duration > 0 ) {
		attributes.duration = video.duration;
	}
	if ( video.width > 0 && video.height > 0 ) {
		attributes.videoRatio = ( video.height / video.width ) * 100;
	}
	if ( video.privacy !== undefined && video.privacy !== null ) {
		attributes.privacySetting = Number( video.privacy );
	}
	if ( typeof video.is_private === 'boolean' ) {
		attributes.isPrivate = video.is_private;
	}
	if ( typeof video.allow_download === 'boolean' ) {
		attributes.allowDownload = video.allow_download;
	}
	if ( typeof video.display_embed === 'boolean' ) {
		attributes.displayEmbed = video.display_embed;
	}
	if ( typeof video.rating === 'string' ) {
		// An unrated video explicitly clears a rating left over from a
		// previous video (first-load sync and replace both rely on this key).
		attributes.rating = video.rating || undefined;
	}
	return attributes;
}

/**
 * Attributes that describe the remote video and must be cleared when the
 * block switches to another video.
 */
export const VIDEO_SPECIFIC_ATTRIBUTES = {
	uid: undefined,
	id: undefined,
	src: undefined,
	title: undefined,
	description: undefined,
	duration: undefined,
	videoRatio: undefined,
	isPrivate: undefined,
	rating: undefined,
	poster: undefined,
	posterData: {},
	tracks: [],
	startTime: 0,
};

/**
 * Compute the poster URL to show in the editor.
 *
 * @param {Object} attributes Block attributes.
 * @param {string} token      Playback token (private videos).
 * @param {string} fallback   Poster returned by the server.
 * @return {string} Poster URL ('' for none).
 */
export function getEditorPosterUrl( attributes, token = '', fallback = '' ) {
	const { uid, poster, posterData = {} } = attributes;
	if ( posterData.type === 'media-library' && ( posterData.url || poster ) ) {
		return posterData.url || poster;
	}
	if ( poster && posterData.type !== 'video-frame' ) {
		return poster;
	}
	if ( ! uid ) {
		return '';
	}
	const subject = token || uid;
	if (
		posterData.type === 'video-frame' &&
		typeof posterData.atTime === 'number'
	) {
		return thumbnailUrl( subject, {
			time: posterData.atTime / 1000,
			height: 720,
		} );
	}
	if ( fallback ) {
		return fallback;
	}
	return thumbnailUrl( subject, { height: 720 } );
}

/**
 * Build the player configuration (same contract as PHP
 * `Player_Renderer::player_config`, spec §5.3) for the editor preview.
 *
 * @param {Object} attributes     Block attributes.
 * @param {Object} options        Options.
 * @param {Object} options.video  Canonical video object (optional).
 * @param {Object} options.token  Token response `{ token, hls, poster }` (private videos).
 * @param {number} options.postId Current post ID.
 * @return {Object} Player config.
 */
export function buildEditorPlayerConfig(
	attributes,
	{ video = null, token = null, postId = 0 } = {}
) {
	const {
		uid,
		title,
		controls,
		loop,
		muted,
		playsinline,
		startTime,
		tracks,
		showCaptions,
		playbackRates,
		qualityMenu,
		showTitle,
		chapters,
		posterData = {},
		rating,
	} = attributes;

	const hls =
		token?.hls ||
		( token?.token ? hlsUrl( token.token ) : '' ) ||
		video?.hls ||
		hlsUrl( uid );
	const poster = getEditorPosterUrl(
		attributes,
		token?.token || '',
		token?.poster || video?.poster || ''
	);

	const textTracks = ( Array.isArray( tracks ) ? tracks : [] )
		.filter( ( track ) => track && track.src )
		.map( ( track ) => ( {
			src: track.src,
			kind: track.kind || 'captions',
			srclang: track.srcLang || track.srclang || '',
			label: track.label || track.srcLang || '',
			default: !! track.default,
		} ) );

	const hasChapters =
		chapters !== false &&
		Array.isArray( video?.chapters ) &&
		video.chapters.length > 1;

	const previewOnHover = posterData.previewOnHover
		? {
				atTime:
					Math.max( 0, Number( posterData.previewAtTime ) || 0 ) /
					1000,
				duration:
					Math.max(
						1000,
						Number( posterData.previewLoopDuration ) || 5000
					) / 1000,
			}
		: null;

	return {
		uid,
		postId: postId || 0,
		needsToken: false,
		sources: hls ? [ { src: hls, type: 'application/x-mpegURL' } ] : [],
		poster,
		// Only pass the title when it is displayed so typing in the Details
		// panel does not re-create the preview player on every keystroke.
		title: showTitle ? title || video?.title || '' : '',
		description: '',
		// Never autoplay inside the editor; preview on hover handles itself.
		autoplay: false,
		controls: previewOnHover ? false : controls !== false,
		loop: !! loop,
		muted: !! muted || !! previewOnHover,
		playsinline: playsinline !== false,
		preload: 'metadata',
		startTime: Number( startTime ) || 0,
		tracks: textTracks,
		chapters: hasChapters
			? restUrl( `chapters/${ uid }.vtt`, {
					post_id: postId || undefined,
				} )
			: null,
		showCaptions: !! showCaptions,
		playbackRates: playbackRates === false ? [] : DEFAULT_PLAYBACK_RATES,
		download: null,
		qualityMenu: qualityMenu !== false,
		showTitle: !! showTitle,
		previewOnHover,
		rating: rating || '',
		i18n: {
			privateError: __(
				'This video is private and could not be loaded.',
				'video-block-for-cloudflare'
			),
		},
	};
}

/**
 * Human readable error message from an apiFetch / tus error.
 *
 * @param {*}      error    Error.
 * @param {string} fallback Fallback message.
 * @return {string} Message.
 */
export function getErrorMessage( error, fallback ) {
	return errorMessage( error, fallback );
}
