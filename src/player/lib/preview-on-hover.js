/**
 * Preview on hover (port of VideoPress `previewOnHoverEffect`).
 *
 * While in preview mode the player shows the poster and the big play button;
 * hovering plays a muted loop of `duration` seconds starting at `atTime`, and
 * leaving pauses and rewinds. The first real click (or tap / keyboard
 * activation) leaves preview mode for good and starts normal playback.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later).
 */

import { isRatingGated } from './rating-gate';

/**
 * Install preview-on-hover behaviour.
 *
 * @param {Object}   player             Player.
 * @param {Object}   config             Normalised config.
 * @param {Object}   [hooks]            Hooks.
 * @param {Function} [hooks.onActivate] Called when the viewer leaves preview mode.
 * @return {{cleanup: Function, activate: Function, isActive: Function}|null} Controller, or null when disabled.
 */
export function setupPreviewOnHover( player, config, hooks = {} ) {
	const preview = config.previewOnHover;
	if ( ! preview ) {
		return null;
	}

	const el = player.el();
	const start = Math.max( 0, preview.atTime || 0 );
	const end = start + Math.max( 1, preview.duration || 4 );
	let active = true;
	let hovering = false;

	player.muted( true );
	player.addClass( 'vbfc-is-preview' );
	player.addClass( 'vbfc-preview-idle' );

	const safePlay = () => {
		const promise = player.play();
		if ( promise && promise.catch ) {
			promise.catch( () => {} );
		}
	};

	const onEnter = () => {
		if ( ! active || isRatingGated( player ) ) {
			return;
		}
		hovering = true;
		player.removeClass( 'vbfc-preview-idle' );
		const now = player.currentTime() || 0;
		if ( now < start || now >= end ) {
			player.currentTime( start );
		}
		safePlay();
	};

	const onLeave = () => {
		if ( ! active ) {
			return;
		}
		hovering = false;
		player.pause();
		player.currentTime( start );
		player.addClass( 'vbfc-preview-idle' );
	};

	const onTimeUpdate = () => {
		if ( ! active ) {
			return;
		}
		const now = player.currentTime() || 0;
		if ( now >= end || now < start - 0.5 ) {
			player.currentTime( start );
			if ( hovering && player.paused() ) {
				safePlay();
			}
		}
	};

	// Looping by ourselves; never let the preview reach "ended".
	const onEnded = () => {
		if ( active && hovering ) {
			player.currentTime( start );
			safePlay();
		}
	};

	const activate = ( event ) => {
		if ( ! active ) {
			return;
		}
		if (
			event &&
			event.target &&
			event.target.closest &&
			event.target.closest( '.vbfc-player__rating' )
		) {
			// Let the rating gate handle its own buttons.
			return;
		}
		if ( event ) {
			// Stop video.js from toggling play/pause on the same click.
			event.preventDefault();
			event.stopPropagation();
		}
		active = false;
		hovering = false;
		player.removeClass( 'vbfc-is-preview' );
		player.removeClass( 'vbfc-preview-idle' );
		player.muted( !! config.muted );
		player.currentTime( config.startTime || 0 );
		if ( typeof hooks.onActivate === 'function' ) {
			hooks.onActivate();
		}
		if ( ! isRatingGated( player ) ) {
			safePlay();
		}
	};

	const onKeyDown = ( event ) => {
		if ( active && ( event.key === 'Enter' || event.key === ' ' ) ) {
			activate( event );
		}
	};

	el.addEventListener( 'mouseenter', onEnter );
	el.addEventListener( 'mouseleave', onLeave );
	el.addEventListener( 'click', activate, true );
	el.addEventListener( 'keydown', onKeyDown, true );
	player.on( 'timeupdate', onTimeUpdate );
	player.on( 'ended', onEnded );

	const cleanup = () => {
		el.removeEventListener( 'mouseenter', onEnter );
		el.removeEventListener( 'mouseleave', onLeave );
		el.removeEventListener( 'click', activate, true );
		el.removeEventListener( 'keydown', onKeyDown, true );
		if ( ! player.isDisposed() ) {
			player.off( 'timeupdate', onTimeUpdate );
			player.off( 'ended', onEnded );
		}
	};

	return {
		cleanup,
		activate: () => activate(),
		isActive: () => active,
	};
}
