/**
 * Language tags for caption tracks.
 *
 * Cloudflare Stream keys captions by BCP-47 language tag
 * (`/stream/{uid}/captions/{language}`) and allows one track per language.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later).
 */
import { __ } from '@wordpress/i18n';

/**
 * Languages Cloudflare Stream can generate AI captions for.
 */
export const GENERATE_LANGUAGES = [
	'cs',
	'nl',
	'en',
	'fr',
	'de',
	'it',
	'ja',
	'ko',
	'pl',
	'pt',
	'ru',
	'es',
];

/**
 * Curated list of BCP-47 tags offered when uploading caption files.
 */
export const LANGUAGE_TAGS = [
	'af',
	'am',
	'ar',
	'az',
	'be',
	'bg',
	'bn',
	'bs',
	'ca',
	'cs',
	'cy',
	'da',
	'de',
	'el',
	'en',
	'en-GB',
	'en-US',
	'eo',
	'es',
	'es-419',
	'es-MX',
	'et',
	'eu',
	'fa',
	'fi',
	'fil',
	'fr',
	'fr-CA',
	'ga',
	'gl',
	'gu',
	'he',
	'hi',
	'hr',
	'hu',
	'hy',
	'id',
	'is',
	'it',
	'ja',
	'ka',
	'kk',
	'km',
	'kn',
	'ko',
	'lo',
	'lt',
	'lv',
	'mk',
	'ml',
	'mn',
	'mr',
	'ms',
	'my',
	'nb',
	'ne',
	'nl',
	'pa',
	'pl',
	'ps',
	'pt',
	'pt-BR',
	'pt-PT',
	'ro',
	'ru',
	'si',
	'sk',
	'sl',
	'sq',
	'sr',
	'sv',
	'sw',
	'ta',
	'te',
	'th',
	'tr',
	'uk',
	'ur',
	'uz',
	'vi',
	'zh',
	'zh-Hans',
	'zh-Hant',
	'zu',
];

/**
 * Canonicalize a language tag ("pt_br" → "pt-BR").
 *
 * @param {string} tag Tag.
 * @return {string} Canonical tag or ''.
 */
export function canonicalizeLanguageTag( tag ) {
	if ( ! tag || typeof tag !== 'string' ) {
		return '';
	}
	const normalized = tag.trim().replace( /_/g, '-' );
	if ( ! /^[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*$/.test( normalized ) ) {
		return '';
	}
	try {
		if ( typeof Intl !== 'undefined' && Intl.getCanonicalLocales ) {
			return Intl.getCanonicalLocales( normalized )[ 0 ] || '';
		}
	} catch {
		return '';
	}
	return normalized;
}

/**
 * Display name of a language tag in the current UI locale.
 *
 * @param {string} tag Language tag.
 * @return {string} Display name.
 */
export function getLanguageLabel( tag ) {
	if ( ! tag ) {
		return __( 'Unknown language', 'video-block-for-cloudflare' );
	}
	try {
		if ( typeof Intl !== 'undefined' && Intl.DisplayNames ) {
			const uiLocale =
				( typeof document !== 'undefined' &&
					document.documentElement.lang ) ||
				'en';
			const names = new Intl.DisplayNames( [ uiLocale, 'en' ], {
				type: 'language',
			} );
			const name = names.of( tag );
			if ( name && name !== tag ) {
				return `${ name } (${ tag })`;
			}
		}
	} catch {
		// Fall through.
	}
	return tag;
}

/**
 * Default language for new captions: site locale's language.
 *
 * @param {string[]} allowed Optional list to restrict to.
 * @return {string} Tag.
 */
export function getDefaultLanguage( allowed = null ) {
	const state =
		( typeof window !== 'undefined' &&
			( window.vbfcEditorState || window.vbfcAdmin ) ) ||
		{};
	const locale =
		state.captionsLanguage ||
		state.siteLocale ||
		state.locale ||
		( typeof document !== 'undefined' && document.documentElement.lang ) ||
		'en';
	const tag = canonicalizeLanguageTag( locale ) || 'en';
	const primary = tag.split( '-' )[ 0 ];
	if ( Array.isArray( allowed ) && allowed.length ) {
		if ( allowed.includes( tag ) ) {
			return tag;
		}
		if ( allowed.includes( primary ) ) {
			return primary;
		}
		return allowed.includes( 'en' ) ? 'en' : allowed[ 0 ];
	}
	return LANGUAGE_TAGS.includes( tag ) ? tag : primary;
}

/**
 * SelectControl options for a list of language tags.
 *
 * @param {string[]} tags Tags.
 * @return {Array<{value:string,label:string}>} Options, sorted by label.
 */
export function getLanguageOptions( tags = LANGUAGE_TAGS ) {
	return tags
		.map( ( tag ) => ( { value: tag, label: getLanguageLabel( tag ) } ) )
		.sort( ( a, b ) => a.label.localeCompare( b.label ) );
}

export default LANGUAGE_TAGS;
