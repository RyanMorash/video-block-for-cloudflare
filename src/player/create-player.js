/**
 * Create a video.js player for a Cloudflare Stream video.
 *
 * Used by the frontend bundle (src/player/index.js), the block editor preview
 * and the admin dashboard. Works inside the editor canvas iframe: every element
 * is created with `containerEl.ownerDocument`.
 *
 * This module does not import CSS; the `vbfc-player` stylesheet (video.js skin)
 * must be present in the document hosting the container.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later).
 */

import videojs from 'video.js';

import { HLS_MIME_TYPE } from '../shared/constants';
import { normalizeConfig } from './lib/config';
import { addDownloadButton } from './lib/download-button';
import { setupDomEvents } from './lib/events';
import { hotkeys } from './lib/hotkeys';
import {
	isLanguageReady,
	loadPlayerLanguage,
	normalizeLanguage,
} from './lib/language';
import { setupPreviewOnHover } from './lib/preview-on-hover';
import { setupQualityMenu } from './lib/quality';
import { setupRatingGate } from './lib/rating-gate';
import { getPlayerSettings, t } from './lib/settings';
import { fetchPlaybackToken } from './lib/token';
import { setupTextTracks } from './lib/tracks';

export { normalizeConfig } from './lib/config';
export { fetchPlaybackToken, TokenError } from './lib/token';

/** Token refresh is attempted at most once per this many ms. */
const TOKEN_RETRY_WINDOW = 30000;

/**
 * Swallow play() promise rejections (autoplay policies).
 *
 * @param {Object} player Player.
 */
function safePlay( player ) {
	if ( ! player || player.isDisposed() ) {
		return;
	}
	const promise = player.play();
	if ( promise && typeof promise.catch === 'function' ) {
		promise.catch( () => {} );
	}
}

/**
 * Render an error message over the player.
 *
 * @param {Object} player  Player.
 * @param {string} message Message.
 */
export function showPlayerError( player, message ) {
	if ( ! player || player.isDisposed() ) {
		return;
	}
	const el = player.el();
	const doc = el.ownerDocument;
	let box = el.querySelector( '.vbfc-player__error' );
	if ( ! box ) {
		box = doc.createElement( 'div' );
		box.className = 'vbfc-player__error';
		box.setAttribute( 'role', 'alert' );
		el.appendChild( box );
	}
	box.textContent = message;
	player.addClass( 'vbfc-has-error' );
}

/**
 * Whether VHS should replace native HLS (everywhere except Safari / iOS,
 * where native HLS keeps AirPlay and battery efficiency).
 *
 * @return {boolean} True to use VHS.
 */
function shouldOverrideNative() {
	const browser = videojs.browser || {};
	return ! ( browser.IS_ANY_SAFARI || browser.IS_SAFARI || browser.IS_IOS );
}

/**
 * Build video.js options from a normalised config.
 *
 * @param {Object} config Normalised config.
 * @param {Object} extra  Extra options merged last (`videojsOptions`).
 * @return {Object} Options.
 */
export function buildPlayerOptions( config, extra = {} ) {
	const overrideNative = shouldOverrideNative();
	const autoplayAllowed =
		config.autoplay && ! config.previewOnHover && ! config.isRatingGated;

	const html5 = {
		vhs: {
			overrideNative,
			useDevicePixelRatio: true,
			limitRenditionByPlayerDimensions: true,
		},
	};
	if ( overrideNative ) {
		html5.nativeAudioTracks = false;
		html5.nativeVideoTracks = false;
	}

	return {
		controls: config.controls,
		autoplay: autoplayAllowed ? 'muted' : false,
		loop: config.loop && ! config.previewOnHover,
		muted: config.muted || !! config.previewOnHover,
		playsinline: config.playsinline,
		preload: config.preload,
		poster: config.poster || undefined,
		fluid: false,
		fill: true,
		playbackRates: config.playbackRates,
		sources: config.needsToken ? [] : config.sources,
		html5,
		userActions: { hotkeys },
		controlBar: {
			skipButtons: { forward: 10, backward: 10 },
			pictureInPictureToggle: true,
			remainingTimeDisplay: { displayNegative: false },
		},
		titleBar: !! config.showTitle,
		noUITitleAttributes: true,
		enableSmoothSeeking: true,
		...extra,
	};
}

/**
 * Create a player.
 *
 * @param {Element}  containerEl              Element to render into (its content is kept; the player is appended).
 * @param {Object}   rawConfig                Player config (spec §5.3 shape, or block-attribute-like shape).
 * @param {Object}   [options]                Options.
 * @param {Document} [options.doc]            Document to create elements in (defaults to containerEl.ownerDocument).
 * @param {Element}  [options.eventTarget]    Element receiving `vbfc:*` events (default: closest `.vbfc-player`/figure, else container).
 * @param {boolean}  [options.playOnReady]    Start playback once ready (e.g. after a facade click).
 * @param {Function} [options.onReady]        Called with the player when ready (and sources are set).
 * @param {Function} [options.onError]        Called with ( error, player ) on token / playback errors.
 * @param {Function} [options.fetchToken]     ( uid, postId ) => Promise<{hls, poster, download}> override (e.g. apiFetch based in wp-admin).
 * @param {Object}   [options.videojsOptions] Extra video.js options.
 * @return {Object} The video.js player.
 */
export function createPlayer( containerEl, rawConfig, options = {} ) {
	if ( ! containerEl ) {
		throw new Error( 'createPlayer: a container element is required.' );
	}
	const doc = options.doc || containerEl.ownerDocument || document;
	const config = normalizeConfig( rawConfig );
	const eventTarget =
		options.eventTarget ||
		( containerEl.closest &&
			( containerEl.closest( '.vbfc-player' ) ||
				containerEl.closest( 'figure' ) ) ) ||
		containerEl;
	const getToken =
		typeof options.fetchToken === 'function'
			? options.fetchToken
			: ( uid, postId ) => fetchPlaybackToken( uid, postId );

	const el = doc.createElement( 'video-js' );
	el.className = 'video-js vjs-vbfc vjs-big-play-centered';
	if ( config.playsinline ) {
		el.setAttribute( 'playsinline', '' );
	}
	el.setAttribute( 'aria-label', config.title || t( 'videoPlayer', config ) );
	const lang =
		( doc.documentElement && doc.documentElement.lang ) ||
		( typeof navigator !== 'undefined' ? navigator.language : 'en' );
	if ( lang ) {
		el.setAttribute( 'lang', lang );
	}
	containerEl.appendChild( el );

	// video.js only ships English; load the matching language pack. It is
	// usually preloaded (see src/player/index.js); otherwise controls are
	// re-labelled through `languagechange` once it arrives.
	const language = normalizeLanguage( lang );
	const languagePending = ! isLanguageReady( language );
	const languageLoad = loadPlayerLanguage( language );

	const player = videojs(
		el,
		buildPlayerOptions( config, {
			language: language || undefined,
			...( options.videojsOptions || {} ),
		} )
	);

	if ( languagePending ) {
		languageLoad.then( ( loaded ) => {
			if ( loaded && ! player.isDisposed() ) {
				player.trigger( 'languagechange' );
			}
		} );
	}

	const cleanups = [];
	const state = {
		config,
		uid: config.uid,
		cleanups,
		previewController: null,
		lastTokenRefresh: 0,
		tokenized: ! config.needsToken,
		playRequested: !! options.playOnReady,
	};
	player.vbfc = state;

	const fail = ( error, message ) => {
		showPlayerError( player, message );
		if ( typeof options.onError === 'function' ) {
			options.onError( error, player );
		}
	};

	// Private videos: the page cannot carry a download URL (it must be signed),
	// so the token endpoint returns one when downloads are allowed. Applied on
	// every token (initial and refresh) because the signed URL expires too.
	const downloadViaToken =
		config.needsToken &&
		config.downloadViaToken &&
		! getPlayerSettings().downloadDisabled;
	const applyTokenDownload = ( data ) => {
		if ( ! downloadViaToken || player.isDisposed() ) {
			return;
		}
		config.download =
			data && typeof data.download === 'string' && data.download
				? data.download
				: null;
		addDownloadButton( player, config );
	};

	// Start time (applied once, after metadata so VHS honours it).
	if ( config.startTime > 0 && ! config.previewOnHover ) {
		player.one( 'loadedmetadata', () => {
			if ( ( player.currentTime() || 0 ) < 0.5 ) {
				player.currentTime( config.startTime );
			}
		} );
	}

	player.ready( () => {
		if ( player.isDisposed() ) {
			return;
		}

		if ( config.showTitle && player.titleBar ) {
			player.titleBar.update( {
				title: config.title,
				description: config.description,
			} );
		}

		cleanups.push( setupTextTracks( player, config ) );
		cleanups.push( setupQualityMenu( player, config ) );
		addDownloadButton( player, config );

		const gateCleanup = setupRatingGate( player, config, () => {
			if (
				state.previewController &&
				state.previewController.isActive()
			) {
				state.previewController.activate();
			} else {
				safePlay( player );
			}
		} );
		if ( gateCleanup ) {
			cleanups.push( gateCleanup );
		}

		state.previewController = setupPreviewOnHover( player, config );
		if ( state.previewController ) {
			cleanups.push( state.previewController.cleanup );
		}

		cleanups.push(
			setupDomEvents( player, eventTarget, config, () =>
				state.previewController
					? state.previewController.isActive()
					: false
			)
		);

		const finishReady = () => {
			if ( player.isDisposed() ) {
				return;
			}
			if ( typeof options.onReady === 'function' ) {
				options.onReady( player );
			}
			if ( state.playRequested ) {
				state.playRequested = false;
				if (
					state.previewController &&
					state.previewController.isActive()
				) {
					// A click on the facade counts as the "real" first click.
					state.previewController.activate();
				} else {
					safePlay( player );
				}
			}
		};

		if ( config.needsToken ) {
			getToken( config.uid, config.postId )
				.then( ( data ) => {
					if ( player.isDisposed() ) {
						return;
					}
					state.tokenized = true;
					state.lastTokenRefresh = Date.now();
					if (
						! config.poster &&
						( data.poster || data.thumbnail )
					) {
						player.poster( data.poster || data.thumbnail );
					}
					player.src( [ { src: data.hls, type: HLS_MIME_TYPE } ] );
					applyTokenDownload( data );
					finishReady();
				} )
				.catch( ( error ) => {
					const forbidden =
						error &&
						( error.isForbidden ||
							error.status === 401 ||
							error.status === 403 ||
							error.data?.status === 403 ||
							error.data?.status === 401 );
					fail(
						error,
						forbidden
							? t( 'privateError', config )
							: t( 'loadError', config )
					);
				} );
		} else {
			finishReady();
		}
	} );

	// Signed tokens expire; on a network/source error reload with a fresh one.
	if ( config.needsToken ) {
		player.on( 'error', () => {
			const err = player.error();
			if (
				! err ||
				! [ 2, 4 ].includes( err.code ) ||
				Date.now() - state.lastTokenRefresh < TOKEN_RETRY_WINDOW
			) {
				return;
			}
			state.lastTokenRefresh = Date.now();
			const resumeAt = player.currentTime() || 0;
			const wasPlaying = ! player.paused() || player.hasStarted();
			getToken( config.uid, config.postId )
				.then( ( data ) => {
					if ( player.isDisposed() ) {
						return;
					}
					player.error( null );
					player.src( [ { src: data.hls, type: HLS_MIME_TYPE } ] );
					applyTokenDownload( data );
					player.one( 'loadedmetadata', () => {
						if ( resumeAt > 0 ) {
							player.currentTime( resumeAt );
						}
						if ( wasPlaying ) {
							safePlay( player );
						}
					} );
				} )
				.catch( ( error ) => {
					fail(
						error,
						error && error.isForbidden
							? t( 'privateError', config )
							: t( 'loadError', config )
					);
				} );
		} );
	}

	return player;
}

/**
 * Request playback (respecting preview-on-hover and the rating gate).
 *
 * @param {Object} player Player created by createPlayer.
 */
export function playPlayer( player ) {
	if ( ! player || player.isDisposed() ) {
		return;
	}
	const state = player.vbfc;
	if ( state && ! state.tokenized ) {
		state.playRequested = true;
		return;
	}
	if (
		state &&
		state.previewController &&
		state.previewController.isActive()
	) {
		state.previewController.activate();
		return;
	}
	safePlay( player );
}

/**
 * Dispose a player created by createPlayer (idempotent).
 *
 * @param {Object} player Player.
 */
export function disposePlayer( player ) {
	if ( ! player || typeof player.isDisposed !== 'function' ) {
		return;
	}
	if ( player.isDisposed() ) {
		return;
	}
	const state = player.vbfc;
	if ( state && Array.isArray( state.cleanups ) ) {
		state.cleanups.splice( 0 ).forEach( ( fn ) => {
			try {
				if ( typeof fn === 'function' ) {
					fn();
				}
			} catch {
				// Ignore cleanup errors; disposal must proceed.
			}
		} );
	}
	player.dispose();
}

export default createPlayer;
