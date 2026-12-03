/**
 * "Add a video" form: paste a Cloudflare Stream URL or uid (or a direct video
 * file URL to import it) and press Enter / Add.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later):
 * projects/packages/videopress/src/client/block-editor/blocks/playlist/edit.tsx
 */

/**
 * WordPress dependencies
 */
import { Button, Notice, TextControl } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { importVideo } from '../../../shared/api';
import { cacheVideo, getCachedVideo } from '../hooks/use-video-metadata';
import { entryFromVideo, isHttpUrl, uidFromInput } from '../utils';

/**
 * @param {Object}   props
 * @param {Array}    props.entries  Current entries (duplicate detection).
 * @param {Function} props.onAdd    Called with an array of new entries.
 * @param {boolean}  props.disabled Disable the form (e.g. not configured).
 * @return {Element} Form.
 */
export default function AddVideoForm( { entries, onAdd, disabled = false } ) {
	const [ value, setValue ] = useState( '' );
	const [ isAdding, setIsAdding ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ duplicateUid, setDuplicateUid ] = useState( '' );

	const clearFeedback = () => {
		setError( '' );
		setDuplicateUid( '' );
	};

	const titleOf = ( uid ) => {
		const cached = getCachedVideo( uid );
		const stored = entries.find( ( entry ) => entry.uid === uid );
		return cached?.title || stored?.title || uid;
	};

	const add = async ( request ) => {
		setIsAdding( true );
		clearFeedback();
		try {
			const video = await importVideo( request );
			const entry = entryFromVideo( video );
			if ( ! entry ) {
				throw new Error( 'invalid' );
			}
			cacheVideo( video );
			onAdd( [ entry ] );
			setValue( '' );
		} catch ( err ) {
			const status = err?.data?.status;
			if ( request.url && status !== 404 ) {
				setError(
					err?.message ||
						__(
							'The video could not be imported from that link.',
							'video-block-for-cloudflare'
						)
				);
			} else {
				setError(
					__(
						'No video found at that link. Check the URL, or paste the link or ID of a video in your Cloudflare Stream library.',
						'video-block-for-cloudflare'
					)
				);
			}
		} finally {
			setIsAdding( false );
		}
	};

	const submit = () => {
		if ( isAdding || disabled ) {
			return;
		}
		const input = value.trim();
		if ( ! input ) {
			return;
		}
		const uid = uidFromInput( input );
		if ( uid ) {
			if ( entries.some( ( entry ) => entry.uid === uid ) ) {
				setError( '' );
				setDuplicateUid( uid );
				return;
			}
			add( { uid } );
			return;
		}
		if ( isHttpUrl( input ) ) {
			add( { url: input } );
			return;
		}
		setDuplicateUid( '' );
		setError(
			__(
				'That is not a Cloudflare Stream link. Paste a Stream video URL, a 32-character video ID, or a direct link to a video file.',
				'video-block-for-cloudflare'
			)
		);
	};

	return (
		<div className="vbfc-playlist-editor__add">
			<div className="vbfc-playlist-editor__add-row">
				<TextControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'Add a video', 'video-block-for-cloudflare' ) }
					hideLabelFromVision
					placeholder={ __(
						'Paste a video URL or ID',
						'video-block-for-cloudflare'
					) }
					value={ value }
					disabled={ disabled }
					onChange={ ( next ) => {
						setValue( next );
						clearFeedback();
					} }
					onKeyDown={ ( event ) => {
						if ( event.key === 'Enter' ) {
							event.preventDefault();
							submit();
						}
					} }
				/>
				<Button
					__next40pxDefaultSize
					variant="primary"
					isBusy={ isAdding }
					disabled={ disabled || isAdding || ! value.trim() }
					accessibleWhenDisabled
					onClick={ submit }
				>
					{ isAdding &&
						__( 'Adding…', 'video-block-for-cloudflare' ) }
					{ ! isAdding && __( 'Add', 'video-block-for-cloudflare' ) }
				</Button>
			</div>
			{ isAdding && (
				<p className="vbfc-playlist-editor__help" aria-live="polite">
					{ __(
						'Reading video details…',
						'video-block-for-cloudflare'
					) }
				</p>
			) }
			{ error && (
				<Notice
					className="vbfc-playlist-editor__notice"
					status="error"
					isDismissible={ false }
				>
					{ error }
				</Notice>
			) }
			{ duplicateUid && (
				<Notice
					className="vbfc-playlist-editor__notice"
					status="warning"
					isDismissible={ false }
				>
					{ sprintf(
						/* translators: %s: title (or ID) of the video. */
						__(
							'“%s” is already in this playlist.',
							'video-block-for-cloudflare'
						),
						titleOf( duplicateUid )
					) }
					<span className="vbfc-playlist-editor__duplicate-actions">
						<Button
							size="small"
							variant="secondary"
							onClick={ () => add( { uid: duplicateUid } ) }
						>
							{ __( 'Add anyway', 'video-block-for-cloudflare' ) }
						</Button>
						<Button
							size="small"
							variant="tertiary"
							onClick={ () => setDuplicateUid( '' ) }
						>
							{ __( 'Cancel', 'video-block-for-cloudflare' ) }
						</Button>
					</span>
				</Notice>
			) }
		</div>
	);
}
