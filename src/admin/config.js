/**
 * Access to the localized `window.vbfcAdmin` state (see spec §5.9) with safe
 * defaults, plus a tiny React context so screens can react when the
 * connection becomes configured during the session.
 */

/**
 * WordPress dependencies
 */
import {
	createContext,
	useContext,
	useState,
	useMemo,
	useCallback,
} from '@wordpress/element';

const DEFAULTS = {
	restNamespace: 'vbfc/v1',
	nonce: '',
	contentNonce: '',
	siteId: 1,
	userId: 0,
	isConfigured: false,
	hasCredentials: false,
	canManageOptions: false,
	customerHost: 'videodelivery.net',
	settings: {},
	maxBasicUploadBytes: 200 * 1024 * 1024,
	allowedMimeTypes: {},
	newPostUrl: 'post-new.php',
	mediaUrl: 'upload.php',
	locale: 'en_US',
};

/**
 * Returns the merged admin configuration.
 *
 * @return {Object} Admin config.
 */
export function getAdminConfig() {
	const fromWindow =
		typeof window !== 'undefined' && window.vbfcAdmin
			? window.vbfcAdmin
			: {};
	return { ...DEFAULTS, ...fromWindow };
}

/**
 * Root URL of the REST API, with a trailing slash. Works with both pretty
 * permalinks (`/wp-json/`) and plain permalinks (`/?rest_route=/`).
 *
 * @return {string} REST root.
 */
export function getRestRoot() {
	const root =
		( typeof window !== 'undefined' &&
			( window.wpApiSettings?.root || window.vbfcAdmin?.restRoot ) ) ||
		'/wp-json/';
	return root.endsWith( '/' ) ? root : root + '/';
}

/**
 * Builds an absolute REST URL for a path inside our namespace, appending the
 * REST nonce so cookie authentication works for media elements (text tracks).
 *
 * @param {string}  path      Path relative to `vbfc/v1/`.
 * @param {boolean} withNonce Whether to append `_wpnonce`.
 * @return {string} URL.
 */
export function restUrl( path, withNonce = true ) {
	const config = getAdminConfig();
	let url = getRestRoot() + config.restNamespace + '/' + path;
	if ( withNonce && config.nonce ) {
		url +=
			( url.includes( '?' ) ? '&' : '?' ) +
			'_wpnonce=' +
			encodeURIComponent( config.nonce );
	}
	return url;
}

/**
 * URL of a new post pre-filled with a video block (spec §5.6).
 *
 * @param {string} uid Stream UID.
 * @return {string} URL.
 */
export function newPostUrlForUid( uid ) {
	const config = getAdminConfig();
	const base = config.newPostUrl || 'post-new.php';
	const sep = base.includes( '?' ) ? '&' : '?';
	return (
		base +
		sep +
		'vbfc_uid=' +
		encodeURIComponent( uid ) +
		'&_wpnonce=' +
		encodeURIComponent( config.contentNonce || '' )
	);
}

/**
 * Link to the attachment in the core Media Library.
 *
 * @param {number} id Attachment ID.
 * @return {string} URL.
 */
export function mediaLibraryUrl( id ) {
	const base = getAdminConfig().mediaUrl || 'upload.php';
	return base + ( base.includes( '?' ) ? '&' : '?' ) + 'item=' + id;
}

const ConfigContext = createContext( {
	config: DEFAULTS,
	isConfigured: false,
	setConfigured: () => {},
	updateSettings: () => {},
} );

export function ConfigProvider( { children } ) {
	const initial = getAdminConfig();
	const [ isConfigured, setIsConfigured ] = useState(
		!! initial.isConfigured
	);
	const [ settings, setSettings ] = useState( initial.settings || {} );

	const setConfigured = useCallback( ( value ) => {
		const next = !! value;
		if ( window.vbfcAdmin ) {
			window.vbfcAdmin.isConfigured = next;
		}
		setIsConfigured( next );
	}, [] );

	const updateSettings = useCallback( ( next ) => {
		if ( ! next || typeof next !== 'object' ) {
			return;
		}
		if ( window.vbfcAdmin ) {
			window.vbfcAdmin.settings = {
				...( window.vbfcAdmin.settings || {} ),
				...next,
			};
		}
		setSettings( ( prev ) => ( { ...prev, ...next } ) );
	}, [] );

	const value = useMemo(
		() => ( {
			config: { ...initial, isConfigured, settings },
			isConfigured,
			setConfigured,
			settings,
			updateSettings,
		} ),
		// eslint-disable-next-line react-hooks/exhaustive-deps
		[ isConfigured, settings, setConfigured, updateSettings ]
	);

	return (
		<ConfigContext.Provider value={ value }>
			{ children }
		</ConfigContext.Provider>
	);
}

export function useAdminConfig() {
	return useContext( ConfigContext );
}
