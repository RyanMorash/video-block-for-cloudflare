/**
 * Keyboard shortcuts (active while the player has focus).
 *
 * Extends the video.js defaults (k/space play-pause, f fullscreen, m mute)
 * with VideoPress-like seeking and volume keys:
 * ←/→ 5 s, j/l 10 s, ↑/↓ volume, Home/End, 0–9 jump to 0–90 %.
 */

/**
 * Hotkeys handler; `this` is the player.
 *
 * @param {KeyboardEvent} event Key event.
 */
export function hotkeys( event ) {
	if (
		event.defaultPrevented ||
		event.altKey ||
		event.ctrlKey ||
		event.metaKey
	) {
		return;
	}
	const target = event.target;
	if (
		target &&
		target.closest &&
		target.closest(
			'.vjs-menu, .vjs-menu-button, .vjs-text-track-settings, .vbfc-player__rating'
		)
	) {
		return;
	}

	const player = this;
	const duration = player.duration();
	const seekable = Number.isFinite( duration ) && duration > 0;
	const seekBy = ( delta ) => {
		if ( ! seekable ) {
			return;
		}
		const next = Math.min(
			duration,
			Math.max( 0, ( player.currentTime() || 0 ) + delta )
		);
		player.currentTime( next );
		player.userActive( true );
	};
	const volumeBy = ( delta ) => {
		const next = Math.min(
			1,
			Math.max( 0, Math.round( ( player.volume() + delta ) * 10 ) / 10 )
		);
		player.volume( next );
		if ( next > 0 && player.muted() ) {
			player.muted( false );
		}
		player.userActive( true );
	};

	let handled = true;
	switch ( event.key ) {
		case 'ArrowLeft':
			seekBy( -5 );
			break;
		case 'ArrowRight':
			seekBy( 5 );
			break;
		case 'j':
		case 'J':
			seekBy( -10 );
			break;
		case 'l':
		case 'L':
			seekBy( 10 );
			break;
		case 'ArrowUp':
			volumeBy( 0.1 );
			break;
		case 'ArrowDown':
			volumeBy( -0.1 );
			break;
		case 'Home':
			if ( seekable ) {
				player.currentTime( 0 );
			}
			break;
		case 'End':
			if ( seekable ) {
				player.currentTime( duration );
			}
			break;
		default:
			if ( /^[0-9]$/.test( event.key ) ) {
				if ( seekable ) {
					player.currentTime(
						( duration * parseInt( event.key, 10 ) ) / 10
					);
				}
			} else {
				handled = false;
			}
	}

	if ( handled ) {
		event.preventDefault();
		event.stopPropagation();
		return;
	}

	// k / space / f / m.
	player.handleHotkeys( event );
}
