/**
 * video.js UI translations.
 *
 * video.js only ships English in its main build; the other languages live in
 * `video.js/dist/lang/<code>.json`. The pack matching the document language is
 * loaded on demand (one small webpack chunk per language) and registered with
 * `videojs.addLanguage()`, so control-bar labels, aria labels, the caption
 * settings dialog and video.js error messages follow the site language.
 */

import videojs from 'video.js';

/**
 * Locale codes that have no pack of their own, mapped to the closest pack.
 * `null` means "built in" (English needs no pack).
 *
 * @type {Object<string, string|null>}
 */
const ALIASES = {
	en: null,
	zh: 'zh-Hans',
	'zh-hk': 'zh-Hant',
	'zh-mo': 'zh-Hant',
	'zh-sg': 'zh-Hans',
	pt: 'pt-PT',
	no: 'nb',
	ne: 'np',
};

/** @type {Map<string, Promise<boolean>>} Loads keyed by player language. */
const loads = new Map();

/** @type {Set<string>} Player languages whose pack is registered. */
const ready = new Set();

/**
 * Normalise a BCP 47 / WordPress locale (`fr-FR`, `de_DE_formal`) to the
 * lowercase form video.js uses for `language`.
 *
 * @param {string} lang Language tag.
 * @return {string} Normalised code ('' when empty).
 */
export function normalizeLanguage( lang ) {
	return String( lang || '' )
		.trim()
		.replace( /_/g, '-' )
		.toLowerCase();
}

/**
 * Language of a document (`<html lang>`), falling back to the browser.
 *
 * @param {Document} [doc] Document.
 * @return {string} Normalised language code ('' when unknown).
 */
export function documentLanguage( doc ) {
	const scope = doc || ( typeof document !== 'undefined' ? document : null );
	const fromDoc =
		scope && scope.documentElement ? scope.documentElement.lang : '';
	const fromBrowser =
		typeof navigator !== 'undefined' ? navigator.language : '';
	return normalizeLanguage( fromDoc || fromBrowser || '' );
}

/**
 * Import a video.js language pack. Webpack turns the template literal into a
 * lazy context: one chunk per JSON file in `video.js/dist/lang`.
 *
 * @param {string} pack Pack name as found on disk (e.g. `fr`, `pt-BR`).
 * @return {Promise<Object>} Dictionary.
 */
function importPack( pack ) {
	return import(
		/* webpackChunkName: "player/lang/[request]" */
		/* webpackMode: "lazy" */
		`video.js/dist/lang/${ pack }.json`
	).then( ( mod ) => ( mod && mod.default ? mod.default : mod ) );
}

/**
 * Candidate pack names for a code, most specific first, each tried
 * case-sensitively as found on disk (`pt-br` → `pt-BR`).
 *
 * @param {string} code Normalised language code.
 * @return {Array<string|null>} Candidates; a `null` entry means English.
 */
function candidates( code ) {
	const parts = code.split( '-' ).filter( Boolean );
	const list = [];
	for ( let i = parts.length; i > 0; i-- ) {
		const tag = parts.slice( 0, i ).join( '-' );
		if ( Object.prototype.hasOwnProperty.call( ALIASES, tag ) ) {
			list.push( ALIASES[ tag ] );
		} else if ( i === 1 ) {
			list.push( tag );
		} else if ( i === 2 ) {
			// Packs use `xx-YY` (region) or `xx-Yyyy` (script) casing.
			const [ base, sub ] = parts;
			const subtag =
				sub.length === 4
					? sub.charAt( 0 ).toUpperCase() + sub.slice( 1 )
					: sub.toUpperCase();
			list.push( `${ base }-${ subtag }` );
		}
		// Longer tags (`zh-hant-tw`) have no packs; their prefixes are tried.
	}
	return list;
}

/**
 * Whether the dictionary for a player language is registered.
 *
 * @param {string} lang Language code.
 * @return {boolean} True when ready (or when no pack is needed).
 */
export function isLanguageReady( lang ) {
	const code = normalizeLanguage( lang );
	return ! code || ready.has( code );
}

/**
 * Load and register the video.js language pack for a language.
 *
 * The dictionary is registered under the exact player language (e.g.
 * `fr-fr`, `zh-hk`) so video.js finds it whatever fallback was used.
 * Never rejects.
 *
 * @param {string} lang Language code (`fr-FR`, `pt_BR`, …).
 * @return {Promise<boolean>} True when a dictionary was registered.
 */
export function loadPlayerLanguage( lang ) {
	const code = normalizeLanguage( lang );
	if ( ! code ) {
		return Promise.resolve( false );
	}
	if ( loads.has( code ) ) {
		return loads.get( code );
	}

	const list = candidates( code );
	const attempt = ( index ) => {
		if ( index >= list.length || list[ index ] === null ) {
			// English (built in) or no pack available.
			ready.add( code );
			return Promise.resolve( false );
		}
		return importPack( list[ index ] ).then(
			( dictionary ) => {
				if ( dictionary && typeof dictionary === 'object' ) {
					videojs.addLanguage( code, dictionary );
				}
				ready.add( code );
				return true;
			},
			() => attempt( index + 1 )
		);
	};

	const promise = attempt( 0 ).catch( () => {
		ready.add( code );
		return false;
	} );
	loads.set( code, promise );
	return promise;
}
