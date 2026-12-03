/**
 * Explicit dirty-diff form state for the video details screen
 * (port of VideoPress use-video-details-form).
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later).
 */

/**
 * WordPress dependencies
 */
import { useState, useMemo, useCallback } from '@wordpress/element';
import isShallowEqual from '@wordpress/is-shallow-equal';

export const FORM_FIELDS = [
	'title',
	'description',
	'privacy',
	'allow_download',
	'display_embed',
	'rating',
	'allowed_origins',
];

export function valuesFromVideo( video ) {
	return {
		title: video?.title || '',
		description: video?.description || '',
		privacy: Number( video?.privacy ?? 2 ),
		allow_download: !! video?.allow_download,
		display_embed: video?.display_embed !== false,
		rating: video?.rating || 'G',
		allowed_origins: Array.isArray( video?.allowed_origins )
			? video.allowed_origins
			: [],
	};
}

function isEqual( a, b ) {
	if ( Array.isArray( a ) && Array.isArray( b ) ) {
		return isShallowEqual( a, b );
	}
	return a === b;
}

/**
 * @param {Object|undefined} video Canonical video object.
 * @return {Object} Form API.
 */
export default function useVideoForm( video ) {
	const [ edits, setEdits ] = useState( {} );
	const base = useMemo( () => valuesFromVideo( video ), [ video ] );

	const values = useMemo( () => ( { ...base, ...edits } ), [ base, edits ] );

	const changes = useMemo( () => {
		const diff = {};
		Object.keys( edits ).forEach( ( key ) => {
			if ( ! isEqual( edits[ key ], base[ key ] ) ) {
				diff[ key ] = edits[ key ];
			}
		} );
		return diff;
	}, [ edits, base ] );

	const setField = useCallback( ( key, value ) => {
		setEdits( ( prev ) => ( { ...prev, [ key ]: value } ) );
	}, [] );

	const reset = useCallback( () => setEdits( {} ), [] );

	return {
		values,
		changes,
		isDirty: Object.keys( changes ).length > 0,
		setField,
		reset,
	};
}
