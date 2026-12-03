/**
 * Access to the localized `window.vbfcPlayerSettings` object.
 */

import { __ } from '@wordpress/i18n';

/**
 * Localized player settings.
 *
 * @param {Window} [win] Window to read from (editor iframes may differ).
 * @return {Object} Settings (never null).
 */
export function getPlayerSettings( win ) {
	const scope = win || ( typeof window !== 'undefined' ? window : {} );
	return (
		scope.vbfcPlayerSettings ||
		( typeof window !== 'undefined' && window.vbfcPlayerSettings ) ||
		{}
	);
}

/**
 * Default strings, overridable via `vbfcPlayerSettings.i18n` and per-player
 * `config.i18n`.
 *
 * @return {Object<string, string>} Strings.
 */
function defaultStrings() {
	return {
		privateError: __(
			'This video is private. You do not have permission to watch it.',
			'video-block-for-cloudflare'
		),
		loadError: __(
			'This video could not be loaded. Please try again later.',
			'video-block-for-cloudflare'
		),
		processingError: __(
			'This video is still being processed. Please try again in a few minutes.',
			'video-block-for-cloudflare'
		),
		videoError: __(
			'This video is not available.',
			'video-block-for-cloudflare'
		),
		download: __( 'Download video', 'video-block-for-cloudflare' ),
		/* translators: %s: content rating such as R-17. */
		ratingNotice: __(
			'This video is rated %s.',
			'video-block-for-cloudflare'
		),
		ratingAdvice: __(
			'It may contain content that is not suitable for all audiences.',
			'video-block-for-cloudflare'
		),
		ratingContinue: __( 'Continue', 'video-block-for-cloudflare' ),
		/* translators: %s: video title. */
		playVideo: __( 'Play video: %s', 'video-block-for-cloudflare' ),
		playVideoUntitled: __( 'Play video', 'video-block-for-cloudflare' ),
		chapters: __( 'Chapters', 'video-block-for-cloudflare' ),
		videoPlayer: __( 'Video player', 'video-block-for-cloudflare' ),
	};
}

/**
 * Resolve a translated string.
 *
 * @param {string} key      String key.
 * @param {Object} [config] Player config (may carry `i18n`).
 * @return {string} String.
 */
export function t( key, config ) {
	const local = config && config.i18n ? config.i18n : {};
	if ( local[ key ] ) {
		return local[ key ];
	}
	const global = getPlayerSettings().i18n || {};
	if ( global[ key ] ) {
		return global[ key ];
	}
	return defaultStrings()[ key ] || key;
}
