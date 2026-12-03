/**
 * SubRip (.srt) → WebVTT conversion.
 */

const SRT_TIME =
	/(\d{1,2}):(\d{2}):(\d{2})[,.](\d{1,3})\s*-->\s*(\d{1,2}):(\d{2}):(\d{2})[,.](\d{1,3})(.*)$/;

/**
 * Normalise one SRT timestamp to WebVTT `HH:MM:SS.mmm`.
 *
 * @param {string} h  Hours.
 * @param {string} m  Minutes.
 * @param {string} s  Seconds.
 * @param {string} ms Milliseconds (1–3 digits).
 * @return {string} Timestamp.
 */
function vttStamp( h, m, s, ms ) {
	return `${ h.padStart( 2, '0' ) }:${ m }:${ s }.${ ms.padEnd( 3, '0' ) }`;
}

/**
 * Convert SubRip text to WebVTT. WebVTT input is returned normalised.
 *
 * @param {string} text SRT (or VTT) text.
 * @return {string} WebVTT text.
 */
export function srtToVtt( text ) {
	const source = String( text || '' )
		.replace( /^\uFEFF/, '' )
		.replace( /\r\n?/g, '\n' );

	if ( /^WEBVTT(?:[ \t].*)?(?:\n|$)/.test( source ) ) {
		return source.endsWith( '\n' ) ? source : `${ source }\n`;
	}

	const blocks = source
		.trim()
		.split( /\n{2,}/ )
		.map( ( block ) => block.split( '\n' ) );

	const cues = [];
	blocks.forEach( ( lines ) => {
		const timeIndex = lines.findIndex( ( line ) => SRT_TIME.test( line ) );
		if ( timeIndex === -1 ) {
			return;
		}
		const m = SRT_TIME.exec( lines[ timeIndex ] );
		const timing = `${ vttStamp( m[ 1 ], m[ 2 ], m[ 3 ], m[ 4 ] ) } --> ${ vttStamp(
			m[ 5 ],
			m[ 6 ],
			m[ 7 ],
			m[ 8 ]
		) }`;
		// SRT position hints (X1:… Y1:…) have no VTT equivalent; drop them.
		const payload = lines
			.slice( timeIndex + 1 )
			.map( ( line ) => line.replace( /-->/g, '→' ) )
			.join( '\n' )
			.trim();
		if ( ! payload ) {
			return;
		}
		const id =
			timeIndex > 0 ? lines.slice( 0, timeIndex ).join( ' ' ).trim() : '';
		cues.push( `${ id ? `${ id }\n` : '' }${ timing }\n${ payload }` );
	} );

	return `WEBVTT\n\n${ cues.join( '\n\n' ) }${ cues.length ? '\n' : '' }`;
}

/**
 * Whether text looks like SubRip.
 *
 * @param {string} text Text.
 * @return {boolean} True when an SRT timing line is present and no WEBVTT header.
 */
export function isSrt( text ) {
	const source = String( text || '' ).replace( /^\uFEFF/, '' );
	return (
		! /^WEBVTT/.test( source ) &&
		SRT_TIME.test(
			source.split( /\r?\n/ ).find( ( l ) => SRT_TIME.test( l ) ) || ''
		)
	);
}
