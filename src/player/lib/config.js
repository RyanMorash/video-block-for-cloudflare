/**
 * Normalisation of the `player_config` JSON contract (spec §5.3).
 *
 * Accepts the server JSON as-is, and also the looser shapes the editor and the
 * admin may pass to `createPlayer()` (block attributes such as
 * `playbackRates: true`, `srcLang`, `posterData.previewOnHover`, a bare `uid`,
 * or a ready-made signed `token`).
 */

import {
	GATED_RATINGS,
	HLS_MIME_TYPE,
	PLAYBACK_RATES,
} from '../../shared/constants';
import { hlsUrl, sanitizeUid } from '../../shared/url';
import { getPlayerSettings } from './settings';

const PRELOAD_VALUES = [ 'auto', 'metadata', 'none' ];

/**
 * Coerce to boolean, treating '0', 'false', '' as false.
 *
 * @param {*}       value    Value.
 * @param {boolean} fallback Default for undefined/null.
 * @return {boolean} Boolean.
 */
function bool( value, fallback = false ) {
	if ( value === undefined || value === null ) {
		return fallback;
	}
	if ( typeof value === 'string' ) {
		return ! [ '', '0', 'false', 'no', 'off' ].includes(
			value.toLowerCase()
		);
	}
	return !! value;
}

/**
 * Positive finite number or fallback.
 *
 * @param {*}      value    Value.
 * @param {number} fallback Fallback.
 * @return {number} Number.
 */
function num( value, fallback = 0 ) {
	const n = Number( value );
	return Number.isFinite( n ) && n >= 0 ? n : fallback;
}

/**
 * Normalise text tracks.
 *
 * @param {Array} tracks Tracks.
 * @return {Array<{src: string, kind: string, srclang: string, label: string, default: boolean}>} Tracks.
 */
function normalizeTracks( tracks ) {
	if ( ! Array.isArray( tracks ) ) {
		return [];
	}
	return tracks
		.filter( ( track ) => track && track.src )
		.map( ( track ) => {
			const srclang = String(
				track.srclang || track.srcLang || track.language || 'en'
			);
			return {
				src: String( track.src ),
				kind: [
					'subtitles',
					'captions',
					'descriptions',
					'chapters',
					'metadata',
				].includes( track.kind )
					? track.kind
					: 'captions',
				srclang,
				label: String( track.label || srclang ),
				default: bool( track.default, false ),
			};
		} );
}

/**
 * Normalise preview-on-hover settings to seconds.
 *
 * The server contract is `{ atTime, duration }` in seconds. The VideoPress
 * block attribute shape (`posterData.previewAtTime` /
 * `previewLoopDuration`, milliseconds) is accepted too; when only
 * `atTime`/`duration` are present and the duration is larger than 60 the values
 * are assumed to be milliseconds.
 *
 * @param {Object} raw Raw config.
 * @return {{atTime: number, duration: number}|null} Settings.
 */
function normalizePreview( raw ) {
	let source = raw.previewOnHover;
	const posterData = raw.posterData || {};
	if ( ! source && posterData.previewOnHover ) {
		source = {
			atTime: num( posterData.previewAtTime, 0 ) / 1000,
			duration: num( posterData.previewLoopDuration, 0 ) / 1000,
		};
	}
	if ( ! source || typeof source !== 'object' ) {
		return null;
	}
	let atTime = num( source.atTime ?? source.previewAtTime, 0 );
	let duration = num( source.duration ?? source.previewLoopDuration, 0 );
	if (
		source.previewAtTime !== undefined ||
		source.previewLoopDuration !== undefined ||
		duration > 60
	) {
		atTime /= 1000;
		duration /= 1000;
	}
	if ( ! duration ) {
		duration = 4;
	}
	return { atTime, duration: Math.max( 1, duration ) };
}

/**
 * Normalise playback rates.
 *
 * @param {*} value Array, boolean or undefined.
 * @return {number[]} Rates ([] hides the menu).
 */
function normalizeRates( value ) {
	if ( Array.isArray( value ) ) {
		return value
			.map( Number )
			.filter( ( n ) => Number.isFinite( n ) && n > 0 );
	}
	if ( value === undefined || value === null ) {
		return [ ...PLAYBACK_RATES ];
	}
	return bool( value ) ? [ ...PLAYBACK_RATES ] : [];
}

/**
 * Normalise a player config.
 *
 * @param {Object|string} input Config object or its JSON.
 * @return {Object} Normalised config (always has every key).
 */
export function normalizeConfig( input ) {
	let raw = input;
	if ( typeof raw === 'string' ) {
		try {
			raw = JSON.parse( raw );
		} catch {
			raw = {};
		}
	}
	raw = raw && typeof raw === 'object' ? raw : {};
	const settings = getPlayerSettings();

	const uid = sanitizeUid( raw.uid || '' );
	let needsToken = bool( raw.needsToken, false );
	let sources = Array.isArray( raw.sources )
		? raw.sources
				.filter( ( source ) => source && source.src )
				.map( ( source ) => ( {
					src: String( source.src ),
					type: source.type || HLS_MIME_TYPE,
				} ) )
		: [];

	if ( raw.token ) {
		sources = [ { src: hlsUrl( raw.token ), type: HLS_MIME_TYPE } ];
		needsToken = false;
	} else if ( ! sources.length && uid && ! needsToken ) {
		sources = [ { src: hlsUrl( uid ), type: HLS_MIME_TYPE } ];
	}

	const autoplay = bool( raw.autoplay, false );
	let preload = PRELOAD_VALUES.includes( raw.preload )
		? raw.preload
		: 'metadata';
	if ( settings.preloadDisabled ) {
		preload = 'none';
	}

	const rating = String( raw.rating || '' );
	const download =
		settings.downloadDisabled || ! raw.download
			? null
			: String( raw.download );

	return {
		uid,
		postId: parseInt( raw.postId || raw.post_id || 0, 10 ) || 0,
		needsToken,
		sources,
		// Processing state from the server; `ready: null` means unknown.
		status: raw.status ? String( raw.status ) : '',
		ready: typeof raw.ready === 'boolean' ? raw.ready : null,
		poster: raw.poster ? String( raw.poster ) : '',
		title: raw.title ? String( raw.title ) : '',
		description: raw.description ? String( raw.description ) : '',
		autoplay,
		controls: bool( raw.controls, true ),
		loop: bool( raw.loop, false ),
		// Browsers only allow muted autoplay.
		muted: autoplay || bool( raw.muted, false ),
		playsinline: autoplay || bool( raw.playsinline, true ),
		preload,
		startTime: num( raw.startTime, 0 ),
		tracks: normalizeTracks( raw.tracks ),
		chapters:
			typeof raw.chapters === 'string' && raw.chapters
				? raw.chapters
				: null,
		showCaptions: bool( raw.showCaptions, false ),
		playbackRates: normalizeRates( raw.playbackRates ),
		download,
		// Private videos get their (signed) download URL from the token
		// endpoint; `downloadViaToken: false` opts a player out.
		downloadViaToken: needsToken && bool( raw.downloadViaToken, true ),
		qualityMenu: bool( raw.qualityMenu, true ),
		showTitle: bool( raw.showTitle, false ),
		previewOnHover: normalizePreview( raw ),
		rating,
		isRatingGated: GATED_RATINGS.includes( rating ),
		i18n: raw.i18n && typeof raw.i18n === 'object' ? raw.i18n : {},
	};
}

/**
 * Parse the JSON of a `[data-vbfc-player]` element.
 *
 * @param {Element} el Element.
 * @return {Object|null} Normalised config or null when unparsable.
 */
export function readElementConfig( el ) {
	const json = el ? el.getAttribute( 'data-vbfc-player' ) : '';
	if ( ! json ) {
		return null;
	}
	try {
		return normalizeConfig( JSON.parse( json ) );
	} catch {
		return null;
	}
}
