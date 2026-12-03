/**
 * Quality (rendition) menu via videojs-contrib-quality-menu.
 *
 * The plugin registers as `qualityMenu` and (re)adds a `QualityMenuButton`
 * to the control bar on every `loadstart`. We hide it unless at least two
 * renditions exist (native HLS on Safari/iOS exposes none).
 */

import 'videojs-contrib-quality-menu';

/**
 * Install the quality menu.
 *
 * @param {Object} player Player.
 * @param {Object} config Normalised config.
 * @return {Function} Cleanup.
 */
export function setupQualityMenu( player, config ) {
	if (
		! config.qualityMenu ||
		typeof player.qualityMenu !== 'function' ||
		typeof player.qualityLevels !== 'function'
	) {
		return () => {};
	}

	player.qualityMenu( {
		useResolutionLabels: true,
		defaultResolution: 'none',
	} );

	const levels = player.qualityLevels();
	let timer = 0;

	const sync = () => {
		window.clearTimeout( timer );
		// Run after the button's own `update()` so our visibility wins.
		timer = window.setTimeout( () => {
			if ( player.isDisposed() ) {
				return;
			}
			const controlBar = player.getChild( 'ControlBar' );
			const button =
				controlBar && controlBar.getChild( 'QualityMenuButton' );
			if ( ! button ) {
				return;
			}
			if ( levels.length < 2 ) {
				button.hide();
			} else {
				button.show();
			}
		}, 0 );
	};

	levels.on( 'addqualitylevel', sync );
	levels.on( 'removequalitylevel', sync );
	player.on( [ 'loadstart', 'loadedmetadata' ], sync );
	player.ready( sync );

	return () => {
		window.clearTimeout( timer );
		if ( player.isDisposed() ) {
			return;
		}
		levels.off( 'addqualitylevel', sync );
		levels.off( 'removequalitylevel', sync );
		player.off( [ 'loadstart', 'loadedmetadata' ], sync );
	};
}
