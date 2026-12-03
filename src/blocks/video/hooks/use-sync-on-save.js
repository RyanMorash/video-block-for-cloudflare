/**
 * Push video-level metadata (title, description, privacy, download, embed,
 * rating, poster) to the server when the post is saved, diffing against the
 * last values known to be in sync.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later) — useSyncMedia.
 */
import { useDispatch, useSelect } from '@wordpress/data';
import { useEffect, useRef } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { updateVideo } from '../../../shared/api';
import { getErrorMessage } from '../utils';

/**
 * Server payload derived from block attributes.
 *
 * @param {Object} attributes Attributes.
 * @return {Object} Payload.
 */
export function attributesToPayload( attributes ) {
	const {
		title,
		description,
		privacySetting,
		allowDownload,
		displayEmbed,
		rating,
		posterData = {},
	} = attributes;
	const payload = {
		title: title || '',
		description: description || '',
		privacy: Number.isFinite( Number( privacySetting ) )
			? Number( privacySetting )
			: 2,
		allow_download: !! allowDownload,
		display_embed: displayEmbed !== false,
		rating: rating || '',
	};
	if ( posterData.type === 'media-library' && posterData.id ) {
		payload.poster_id = Number( posterData.id );
	} else if (
		posterData.type === 'video-frame' &&
		typeof posterData.atTime === 'number'
	) {
		payload.poster_id = 0;
		payload.thumbnail_time = Math.max( 0, posterData.atTime / 1000 );
	} else {
		payload.poster_id = 0;
	}
	return payload;
}

/**
 * Server payload derived from a canonical video object.
 *
 * @param {Object} video      Video.
 * @param {Object} attributes Attributes (for the poster baseline).
 * @return {Object} Payload.
 */
function videoToPayload( video, attributes ) {
	const base = attributesToPayload( attributes );
	return {
		...base,
		title: video.title ?? base.title,
		description: video.description ?? base.description,
		privacy: video.privacy ?? base.privacy,
		allow_download: video.allow_download ?? base.allow_download,
		display_embed: video.display_embed ?? base.display_embed,
		rating: video.rating ?? base.rating,
	};
}

/**
 * Hook.
 *
 * @param {Object}   options                   Options.
 * @param {Object}   options.attributes        Block attributes.
 * @param {Object}   options.video             Canonical video object.
 * @param {Function} options.setVideo          Video setter.
 * @param {Function} options.setAttributes     Attribute setter.
 * @param {Function} options.markNotPersistent `__unstableMarkNextChangeAsNotPersistent`.
 * @return {{isSyncing: boolean}} State.
 */
export default function useSyncOnSave( {
	attributes,
	video,
	setVideo,
	setAttributes,
	markNotPersistent,
} ) {
	const baseline = useRef( null );
	const baselineKey = useRef( '' );
	const isSyncing = useRef( false );
	const attributesRef = useRef( attributes );
	attributesRef.current = attributes;

	const { createErrorNotice } = useDispatch( 'core/notices' );

	const { isSaving, isAutosaving } = useSelect( ( select ) => {
		const editor = select( 'core/editor' );
		if ( ! editor || typeof editor.isSavingPost !== 'function' ) {
			return { isSaving: false, isAutosaving: false };
		}
		return {
			isSaving: !! editor.isSavingPost(),
			isAutosaving: !! editor.isAutosavingPost?.(),
		};
	}, [] );

	// Reset the baseline whenever a different video is loaded.
	useEffect( () => {
		if ( ! video?.id ) {
			return;
		}
		const key = `${ video.id }:${ video.uid }`;
		if ( baselineKey.current === key ) {
			return;
		}
		baselineKey.current = key;
		baseline.current = videoToPayload( video, attributesRef.current );
	}, [ video ] );

	useEffect( () => {
		if ( ! isSaving || isAutosaving ) {
			return;
		}
		const current = attributesRef.current;
		const id = current.id;
		if (
			! id ||
			! baseline.current ||
			isSyncing.current ||
			! video ||
			video.id !== id
		) {
			return;
		}
		const next = attributesToPayload( current );
		// A video-frame poster that has been removed (or replaced by a library
		// image) must reset Stream's default thumbnail, which otherwise keeps
		// showing the previously chosen frame.
		if (
			! ( 'thumbnail_time' in next ) &&
			Number( baseline.current.thumbnail_time ) > 0
		) {
			next.thumbnail_time = 0;
		}
		const diff = {};
		// `thumbnail_time` is the only key that can be missing from `next`
		// while present in the baseline; it is made explicit above.
		Object.keys( next ).forEach( ( key ) => {
			if ( next[ key ] !== baseline.current[ key ] ) {
				diff[ key ] = next[ key ];
			}
		} );
		// Poster id and frame time travel together.
		if ( 'thumbnail_time' in diff || 'poster_id' in diff ) {
			diff.poster_id = next.poster_id;
			if ( 'thumbnail_time' in next ) {
				diff.thumbnail_time = next.thumbnail_time;
			}
		}
		if ( ! Object.keys( diff ).length ) {
			return;
		}

		isSyncing.current = true;
		const previousBaseline = baseline.current;
		baseline.current = { ...baseline.current, ...next };

		Promise.resolve( updateVideo( id, diff ) )
			.then( ( updated ) => {
				if ( ! updated ) {
					return;
				}
				setVideo?.( updated );
				baseline.current = videoToPayload(
					updated,
					attributesRef.current
				);
				if (
					typeof updated.is_private === 'boolean' &&
					updated.is_private !== attributesRef.current.isPrivate
				) {
					markNotPersistent?.();
					setAttributes( { isPrivate: updated.is_private } );
				}
			} )
			.catch( ( err ) => {
				baseline.current = previousBaseline;
				createErrorNotice?.(
					getErrorMessage(
						err,
						__(
							'Error updating the video details.',
							'video-block-for-cloudflare'
						)
					),
					{ id: `vbfc-sync-error-${ id }`, type: 'snackbar' }
				);
			} )
			.finally( () => {
				isSyncing.current = false;
			} );
		// Only react to save transitions; everything else is read through refs
		// or is stable.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ isSaving, isAutosaving ] );

	return { isSyncing: isSyncing.current };
}
