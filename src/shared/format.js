/**
 * Formatting helpers.
 */

/**
 * Format a duration like PHP `Utils::format_duration()`: `H:MM:SS` or `M:SS`.
 *
 * @param {number} seconds Seconds (negative / invalid → 0:00).
 * @return {string} Duration.
 */
export function formatDuration( seconds ) {
	const value = Number( seconds );
	const safe =
		Number.isFinite( value ) && value > 0 ? Math.round( value ) : 0;
	const h = Math.floor( safe / 3600 );
	const m = Math.floor( ( safe % 3600 ) / 60 );
	const s = safe % 60;
	const pad = ( n ) => String( n ).padStart( 2, '0' );
	return h > 0
		? `${ h }:${ pad( m ) }:${ pad( s ) }`
		: `${ m }:${ pad( s ) }`;
}

/**
 * Human readable byte size (base 1024).
 *
 * @param {number} bytes      Bytes.
 * @param {number} [decimals] Decimals (default 1).
 * @return {string} e.g. `12.3 MB`.
 */
export function formatBytes( bytes, decimals = 1 ) {
	const value = Number( bytes );
	if ( ! Number.isFinite( value ) || value <= 0 ) {
		return '0 B';
	}
	const units = [ 'B', 'KB', 'MB', 'GB', 'TB', 'PB' ];
	const exponent = Math.min(
		units.length - 1,
		Math.floor( Math.log( value ) / Math.log( 1024 ) )
	);
	const amount = value / Math.pow( 1024, exponent );
	const digits = exponent === 0 ? 0 : Math.max( 0, decimals );
	return `${ amount.toFixed( digits ).replace( /\.0+$/, '' ) } ${
		units[ exponent ]
	}`;
}

/**
 * Format a percentage.
 *
 * @param {number} value 0–100.
 * @return {string} e.g. `42%`.
 */
export function formatPercent( value ) {
	const n = Math.max(
		0,
		Math.min( 100, Math.round( Number( value ) || 0 ) )
	);
	return `${ n }%`;
}
