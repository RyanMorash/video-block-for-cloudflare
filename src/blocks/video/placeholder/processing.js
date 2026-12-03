/**
 * Processing and processing-error states of the video block.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later) — "Generating
 * preview…" and PreviewError.
 */
import { Button, Notice, Spinner } from '@wordpress/components';
import { useCopyToClipboard } from '@wordpress/compose';
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { PlaceholderWrapper } from './index';

/**
 * Text for a Stream processing state.
 *
 * @param {Object} video Video object.
 * @return {string} Label.
 */
function statusLabel( video ) {
	switch ( video?.status ) {
		case 'pendingupload':
			return __(
				'Waiting for the upload to finish…',
				'video-block-for-cloudflare'
			);
		case 'downloading':
			return __(
				'Cloudflare Stream is fetching the video…',
				'video-block-for-cloudflare'
			);
		case 'queued':
			return __( 'Queued for processing…', 'video-block-for-cloudflare' );
		default:
			return sprintf(
				/* translators: %d: processing percentage */
				__( 'Processing… %d%%', 'video-block-for-cloudflare' ),
				Math.max(
					0,
					Math.min( 100, Math.round( Number( video?.pct ) || 0 ) )
				)
			);
	}
}

/**
 * Processing state.
 *
 * @param {Object} props       Props.
 * @param {Object} props.video Video object.
 * @param {string} props.title Video title.
 * @return {Element} Placeholder.
 */
export function ProcessingPlaceholder( { video, title } ) {
	const pct = Math.max( 0, Math.min( 100, Number( video?.pct ) || 0 ) );
	return (
		<PlaceholderWrapper
			className="is-processing"
			instructions={
				title
					? sprintf(
							/* translators: %s: video title */
							__(
								'“%s” is being processed by Cloudflare Stream. The preview appears when it is ready; you can keep editing and save the post.',
								'video-block-for-cloudflare'
							),
							title
						)
					: __(
							'The video is being processed by Cloudflare Stream. The preview appears when it is ready; you can keep editing and save the post.',
							'video-block-for-cloudflare'
						)
			}
		>
			<div className="vbfc-processing">
				<div className="vbfc-processing__status">
					<Spinner />
					<span aria-live="polite">{ statusLabel( video ) }</span>
				</div>
				{ video?.status === 'inprogress' && (
					<div
						className="vbfc-upload-progress__bar"
						aria-hidden="true"
					>
						<div
							className="vbfc-upload-progress__bar-loaded"
							style={ { width: `${ pct }%` } }
						/>
					</div>
				) }
			</div>
		</PlaceholderWrapper>
	);
}

/**
 * Loading state while the video data is fetched.
 *
 * @return {Element} Placeholder.
 */
export function LoadingPlaceholder() {
	return (
		<PlaceholderWrapper disableInstructions className="is-loading">
			<div className="vbfc-job__loading">
				<Spinner />
				<span>
					{ __( 'Loading video…', 'video-block-for-cloudflare' ) }
				</span>
			</div>
		</PlaceholderWrapper>
	);
}

/**
 * Error state (Stream processing failed or the video could not be loaded).
 *
 * @param {Object}   props                 Props.
 * @param {string}   props.uid             Stream UID.
 * @param {string}   props.message         Error message.
 * @param {Function} props.onRetry         Retry handler.
 * @param {Function} props.onChooseAnother Reset handler.
 * @return {Element} Placeholder.
 */
export function ProcessingError( { uid, message, onRetry, onChooseAnother } ) {
	const [ copied, setCopied ] = useState( false );
	const details = `uid: ${ uid || '-' }\n${ message || '' }`;
	const copyRef = useCopyToClipboard( details, () => {
		setCopied( true );
		setTimeout( () => setCopied( false ), 2000 );
	} );

	return (
		<PlaceholderWrapper disableInstructions className="is-error">
			<Notice
				status="error"
				isDismissible={ false }
				className="vbfc-job__notice"
			>
				<p>
					<strong>
						{ __(
							'We couldn’t load a preview of this video.',
							'video-block-for-cloudflare'
						) }
					</strong>
				</p>
				{ message && <p>{ message }</p> }
			</Notice>
			<div className="vbfc-job__actions">
				<Button
					variant="primary"
					onClick={ onRetry }
					__next40pxDefaultSize
				>
					{ __( 'Try again', 'video-block-for-cloudflare' ) }
				</Button>
				<Button
					variant="secondary"
					onClick={ onChooseAnother }
					__next40pxDefaultSize
				>
					{ __(
						'Choose another video',
						'video-block-for-cloudflare'
					) }
				</Button>
				<Button
					variant="tertiary"
					ref={ copyRef }
					__next40pxDefaultSize
				>
					{ copied
						? __( 'Copied!', 'video-block-for-cloudflare' )
						: __(
								'Copy error details',
								'video-block-for-cloudflare'
							) }
				</Button>
			</div>
		</PlaceholderWrapper>
	);
}
