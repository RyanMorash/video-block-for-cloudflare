/**
 * Captions and chapters as remote text tracks.
 *
 * Cloudflare Stream also exposes its captions as HLS subtitle renditions.
 * When the manifest provides a track in the same language we drop our
 * out-of-band copy so viewers never see duplicates.
 */

import { t } from './settings';

const CAPTION_KINDS = [ 'captions', 'subtitles' ];

/**
 * Base language subtag, lower-cased.
 *
 * @param {string} lang Language tag.
 * @return {string} e.g. `en`.
 */
function baseLang( lang ) {
	return String( lang || '' )
		.toLowerCase()
		.split( /[-_]/ )[ 0 ];
}

/**
 * Add remote tracks (captions + chapters) to a player.
 *
 * @param {Object} player Player.
 * @param {Object} config Normalised config.
 * @return {Function} Cleanup that removes the tracks it added.
 */
export function setupTextTracks( player, config ) {
	const added = [];

	config.tracks.forEach( ( track ) => {
		const element = player.addRemoteTextTrack(
			{
				kind: track.kind,
				src: track.src,
				srclang: track.srclang,
				label: track.label,
				default: config.showCaptions && track.default,
			},
			true
		);
		if ( element && element.track ) {
			element.track.vbfcRemote = true;
			added.push( element );
		}
	} );

	if ( config.chapters ) {
		const element = player.addRemoteTextTrack(
			{
				kind: 'chapters',
				src: config.chapters,
				srclang: baseLang(
					player.el().ownerDocument.documentElement.lang || 'en'
				),
				label: t( 'chapters', config ),
				default: true,
			},
			true
		);
		if ( element && element.track ) {
			element.track.vbfcRemote = true;
			// Chapters must be loaded (hidden) for the chapters menu to list cues.
			element.track.mode = 'hidden';
			added.push( element );
		}
	}

	/**
	 * Show the default caption track when "captions on by default" is set,
	 * and remove our copy of tracks the manifest already provides.
	 */
	const reconcile = () => {
		if ( player.isDisposed() ) {
			return;
		}
		const list = player.textTracks();
		const all = Array.from(
			{ length: list.length },
			( _, i ) => list[ i ]
		);
		const manifestLangs = new Set(
			all
				.filter(
					( track ) =>
						! track.vbfcRemote &&
						CAPTION_KINDS.includes( track.kind ) &&
						track.language
				)
				.map( ( track ) => baseLang( track.language ) )
		);

		added.slice().forEach( ( element ) => {
			const track = element.track;
			if (
				CAPTION_KINDS.includes( track.kind ) &&
				manifestLangs.has( baseLang( track.language ) )
			) {
				player.removeRemoteTextTrack( element );
				added.splice( added.indexOf( element ), 1 );
			}
		} );

		if ( ! config.showCaptions ) {
			return;
		}
		const remaining = Array.from(
			{ length: list.length },
			( _, i ) => list[ i ]
		).filter( ( track ) => CAPTION_KINDS.includes( track.kind ) );
		if ( ! remaining.length ) {
			return;
		}
		if ( remaining.some( ( track ) => track.mode === 'showing' ) ) {
			return;
		}
		const wanted = config.tracks.find(
			( track ) => track.default && CAPTION_KINDS.includes( track.kind )
		);
		const docLang = baseLang(
			player.el().ownerDocument.documentElement.lang
		);
		const pick =
			( wanted &&
				remaining.find(
					( track ) =>
						baseLang( track.language ) ===
						baseLang( wanted.srclang )
				) ) ||
			remaining.find(
				( track ) => baseLang( track.language ) === docLang
			) ||
			remaining[ 0 ];
		pick.mode = 'showing';
	};

	const onAddTrack = () => {
		// Let VHS finish wiring the track before inspecting it.
		window.setTimeout( reconcile, 0 );
	};

	player.textTracks().addEventListener( 'addtrack', onAddTrack );
	player.on( 'loadedmetadata', reconcile );

	return () => {
		if ( player.isDisposed() ) {
			return;
		}
		player.textTracks().removeEventListener( 'addtrack', onAddTrack );
		player.off( 'loadedmetadata', reconcile );
		added.forEach( ( element ) => player.removeRemoteTextTrack( element ) );
		added.length = 0;
	};
}
