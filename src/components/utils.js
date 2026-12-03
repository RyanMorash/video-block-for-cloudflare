/**
 * Small helpers shared by the editor components.
 */

/**
 * REST API root (with trailing slash).
 *
 * @return {string} REST root.
 */
export function getRestRoot() {
	const root =
		( typeof window !== 'undefined' &&
			( window.wpApiSettings?.root || window.vbfcAdmin?.restRoot ) ) ||
		'/wp-json/';
	return root.endsWith( '/' ) ? root : `${ root }/`;
}

/**
 * Build a URL for a route in the `vbfc/v1` namespace, coping with both
 * pretty and plain (`?rest_route=`) permalinks.
 *
 * @param {string} route Route relative to `vbfc/v1/`.
 * @param {Object} query Query args.
 * @return {string} URL.
 */
export function restUrl( route, query = {} ) {
	const root = getRestRoot();
	const params = new URLSearchParams();
	Object.keys( query ).forEach( ( key ) => {
		const value = query[ key ];
		if (
			value !== undefined &&
			value !== null &&
			value !== '' &&
			value !== 0
		) {
			params.set( key, String( value ) );
		}
	} );
	const qs = params.toString();
	const separator = root.includes( '?' ) ? '&' : '?';
	return `${ root }vbfc/v1/${ route }${ qs ? `${ separator }${ qs }` : '' }`;
}

/**
 * Human readable message from an apiFetch error.
 *
 * @param {*}      error    Error.
 * @param {string} fallback Fallback.
 * @return {string} Message.
 */
export function errorMessage( error, fallback ) {
	if ( ! error ) {
		return fallback;
	}
	if ( typeof error === 'string' ) {
		return error;
	}
	if ( typeof error.message === 'string' && error.message ) {
		return error.message.split( '\n' )[ 0 ].replace( /^tus: /, '' );
	}
	return fallback;
}

/**
 * Normalize the various shapes a captions list can come back in.
 *
 * @param {*} response REST response.
 * @return {Array} Captions.
 */
export function normalizeCaptions( response ) {
	if ( Array.isArray( response ) ) {
		return response;
	}
	if ( response && Array.isArray( response.captions ) ) {
		return response.captions;
	}
	if ( response && Array.isArray( response.result ) ) {
		return response.result;
	}
	return [];
}
