/**
 * Click-through overlay for age-rated videos (R-17 / X-18).
 *
 * VideoPress stores a rating per video; here mature ratings block playback
 * until the viewer confirms. Confirmation is remembered for the session.
 */

import { sprintf } from '@wordpress/i18n';

import { t } from './settings';

const STORAGE_PREFIX = 'vbfc-rating-ok-';

/**
 * Whether the viewer already confirmed this video in this session.
 *
 * @param {string} uid UID.
 * @return {boolean} True if confirmed.
 */
export function isRatingConfirmed( uid ) {
	try {
		return (
			!! uid &&
			window.sessionStorage.getItem( STORAGE_PREFIX + uid ) === '1'
		);
	} catch {
		return false;
	}
}

/**
 * Remember confirmation for this session.
 *
 * @param {string} uid UID.
 */
function rememberConfirmation( uid ) {
	try {
		if ( uid ) {
			window.sessionStorage.setItem( STORAGE_PREFIX + uid, '1' );
		}
	} catch {
		// Storage unavailable (privacy mode); confirmation lasts for this player.
	}
}

/**
 * Install the rating gate.
 *
 * @param {Object}   player     Player.
 * @param {Object}   config     Normalised config.
 * @param {Function} [onPassed] Called once the viewer continued.
 * @return {Function|null} Cleanup function or null when no gate is needed.
 */
export function setupRatingGate( player, config, onPassed ) {
	if ( ! config.isRatingGated || isRatingConfirmed( config.uid ) ) {
		return null;
	}

	const doc = player.el().ownerDocument;
	let gated = true;

	const overlay = doc.createElement( 'div' );
	overlay.className = 'vbfc-player__rating';
	overlay.setAttribute( 'role', 'alertdialog' );
	const textId = `vbfc-rating-${ player.id() }`;
	overlay.setAttribute( 'aria-labelledby', textId );

	const inner = doc.createElement( 'div' );
	inner.className = 'vbfc-player__rating-inner';

	const badge = doc.createElement( 'span' );
	badge.className = 'vbfc-player__rating-badge';
	badge.textContent = config.rating;

	const text = doc.createElement( 'p' );
	text.className = 'vbfc-player__rating-text';
	text.id = textId;
	text.textContent = sprintf( t( 'ratingNotice', config ), config.rating );

	const advice = doc.createElement( 'p' );
	advice.className = 'vbfc-player__rating-advice';
	advice.textContent = t( 'ratingAdvice', config );

	const button = doc.createElement( 'button' );
	button.type = 'button';
	button.className = 'vbfc-player__rating-continue';
	button.textContent = t( 'ratingContinue', config );

	inner.append( badge, text, advice, button );
	overlay.appendChild( inner );
	player.el().appendChild( overlay );
	player.addClass( 'vbfc-is-rating-gated' );

	const blockPlay = () => {
		if ( gated ) {
			player.pause();
		}
	};
	player.on( 'play', blockPlay );

	// Keep the overlay from triggering video.js click-to-play.
	const stop = ( event ) => event.stopPropagation();
	overlay.addEventListener( 'click', stop );
	overlay.addEventListener( 'keydown', stop );

	const release = () => {
		gated = false;
		player.off( 'play', blockPlay );
		overlay.remove();
		player.removeClass( 'vbfc-is-rating-gated' );
	};

	button.addEventListener( 'click', ( event ) => {
		event.preventDefault();
		event.stopPropagation();
		rememberConfirmation( config.uid );
		release();
		if ( typeof onPassed === 'function' ) {
			onPassed();
		} else {
			const promise = player.play();
			if ( promise && promise.catch ) {
				promise.catch( () => {} );
			}
		}
		player.focus();
	} );

	return () => {
		if ( gated ) {
			release();
		}
	};
}

/**
 * Whether a player is currently blocked by the gate.
 *
 * @param {Object} player Player.
 * @return {boolean} True if gated.
 */
export function isRatingGated( player ) {
	return !! player && player.hasClass( 'vbfc-is-rating-gated' );
}
