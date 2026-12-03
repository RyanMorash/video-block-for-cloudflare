/**
 * Upload / transfer / import progress screen of the video block.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later) — uploader
 * progress and upload error screens.
 */
import { Button, Notice, Spinner } from '@wordpress/components';
import { useEffect, useRef } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { UploadProgress } from '../../../components';
import { PlaceholderWrapper } from './index';

/**
 * Error screen (port of VideoPress UploadError).
 *
 * @param {Object}   props          Props.
 * @param {string}   props.message  Message.
 * @param {Function} props.onRetry  Retry handler.
 * @param {Function} props.onCancel Cancel handler.
 * @return {Element} Screen.
 */
export function JobError( { message, onRetry, onCancel } ) {
	return (
		<PlaceholderWrapper disableInstructions className="is-error">
			<Notice
				status="error"
				isDismissible={ false }
				className="vbfc-job__notice"
			>
				{ message ||
					__(
						'Failed to upload your video. Please try again.',
						'video-block-for-cloudflare'
					) }
			</Notice>
			<div className="vbfc-job__actions">
				{ onRetry && (
					<Button
						variant="primary"
						onClick={ onRetry }
						__next40pxDefaultSize
					>
						{ __( 'Try again', 'video-block-for-cloudflare' ) }
					</Button>
				) }
				{ onCancel && (
					<Button
						variant="tertiary"
						onClick={ onCancel }
						__next40pxDefaultSize
					>
						{ __( 'Cancel', 'video-block-for-cloudflare' ) }
					</Button>
				) }
			</div>
		</PlaceholderWrapper>
	);
}

/**
 * Job screen.
 *
 * @param {Object}   props               Props.
 * @param {Object}   props.job           Job state from useUploadJob.
 * @param {string}   props.title         Title attribute.
 * @param {Function} props.onTitleChange Title setter.
 * @param {Function} props.onPause       Pause.
 * @param {Function} props.onResume      Resume.
 * @param {Function} props.onCancel      Cancel.
 * @param {Function} props.onRetry       Retry.
 * @param {Function} props.onFinish      Finish (receives title).
 * @return {Element} Screen.
 */
export default function JobScreen( {
	job,
	title,
	onTitleChange,
	onPause,
	onResume,
	onCancel,
	onRetry,
	onFinish,
} ) {
	const titleEdited = useRef( false );
	const autoFinished = useRef( false );

	// Auto-complete when the user did not edit the title (VideoPress behaviour);
	// otherwise show "Upload complete! Done".
	useEffect( () => {
		if (
			job.type !== 'upload' ||
			! job.isComplete ||
			autoFinished.current
		) {
			return;
		}
		if ( ! titleEdited.current ) {
			autoFinished.current = true;
			onFinish( '' );
		}
	}, [ job.type, job.isComplete, onFinish ] );

	if ( job.error ) {
		return (
			<JobError
				message={ job.error }
				onRetry={ onRetry }
				onCancel={ onCancel }
			/>
		);
	}

	if ( job.type === 'upload' ) {
		return (
			<PlaceholderWrapper disableInstructions className="is-uploading">
				<UploadProgress
					file={ job.file }
					progress={ job.progress }
					bytesUploaded={ job.bytesUploaded }
					bytesTotal={ job.bytesTotal }
					paused={ job.paused }
					onPause={ onPause }
					onResume={ onResume }
					onCancel={ onCancel }
					title={ title }
					onTitleChange={ ( value ) => {
						titleEdited.current = true;
						onTitleChange( value );
					} }
					isComplete={ job.isComplete }
					isFinishing={ !! job.isFinishing }
					onDone={ () => onFinish( title || '' ) }
					statusText={
						job.isComplete && ! titleEdited.current
							? __(
									'Finishing up…',
									'video-block-for-cloudflare'
								)
							: undefined
					}
				>
					<p className="vbfc-job__hint">
						{ __(
							'You can pick a poster frame once Cloudflare Stream has processed the video.',
							'video-block-for-cloudflare'
						) }
					</p>
				</UploadProgress>
			</PlaceholderWrapper>
		);
	}

	const label =
		job.type === 'promote'
			? __(
					'Transferring the video to Cloudflare Stream…',
					'video-block-for-cloudflare'
				)
			: __( 'Importing the video…', 'video-block-for-cloudflare' );

	return (
		<PlaceholderWrapper disableInstructions className="is-transferring">
			<div className="vbfc-job__loading">
				<Spinner />
				<span>{ label }</span>
			</div>
		</PlaceholderWrapper>
	);
}
