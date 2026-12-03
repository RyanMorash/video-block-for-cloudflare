/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { Button, Notice, Flex } from '@wordpress/components';

/**
 * Internal dependencies
 */
import { UploadProgress } from '../../components';
import useUploadQueue, {
	pauseUpload,
	resumeUpload,
	cancelUpload,
	retryUpload,
	removeUpload,
	clearFinished,
	setUploadTitle,
} from '../hooks/use-upload-queue';
import { Link } from '../router';

function UploadRow( { job } ) {
	if ( job.status === 'done' ) {
		return (
			<div className="vbfc-upload-queue__row is-done">
				<Notice
					status="success"
					isDismissible
					onRemove={ () => removeUpload( job.key ) }
				>
					<strong>{ job.title || job.name }</strong>{ ' ' }
					{ __(
						'uploaded. Cloudflare is now processing it.',
						'video-block-for-cloudflare'
					) }{ ' ' }
					{ job.attachmentId ? (
						<Link to={ `/video/${ job.attachmentId }` }>
							{ __(
								'Edit details',
								'video-block-for-cloudflare'
							) }
						</Link>
					) : null }
				</Notice>
			</div>
		);
	}

	if ( job.status === 'error' ) {
		return (
			<div className="vbfc-upload-queue__row is-error">
				<Notice
					status="error"
					isDismissible
					onRemove={ () => removeUpload( job.key ) }
					actions={ [
						{
							label: __( 'Retry', 'video-block-for-cloudflare' ),
							onClick: () => retryUpload( job.key ),
						},
					] }
				>
					<strong>{ job.name }</strong>: { job.error }
				</Notice>
			</div>
		);
	}

	return (
		<div className={ `vbfc-upload-queue__row is-${ job.status }` }>
			{ job.status === 'pending' && (
				<p className="vbfc-upload-queue__waiting">
					{ __( 'Waiting to upload…', 'video-block-for-cloudflare' ) }
				</p>
			) }
			<UploadProgress
				file={ job.file }
				progress={ job.progress }
				bytesUploaded={ job.bytesUploaded }
				bytesTotal={ job.bytesTotal }
				paused={ job.status === 'paused' }
				onPause={ () => pauseUpload( job.key ) }
				onResume={ () => resumeUpload( job.key ) }
				onCancel={ () => cancelUpload( job.key ) }
				title={ job.title }
				onTitleChange={ ( title ) => setUploadTitle( job.key, title ) }
			/>
		</div>
	);
}

/**
 * Queue of uploads in progress / finished.
 *
 * @return {Element|null} Queue.
 */
export default function UploadQueue() {
	const jobs = useUploadQueue();
	if ( ! jobs.length ) {
		return null;
	}
	const hasFinished = jobs.some( ( job ) => job.status === 'done' );
	return (
		<section
			className="vbfc-upload-queue"
			aria-label={ __( 'Uploads', 'video-block-for-cloudflare' ) }
		>
			{ jobs.map( ( job ) => (
				<UploadRow key={ job.key } job={ job } />
			) ) }
			{ hasFinished && (
				<Flex justify="flex-end">
					<Button variant="link" onClick={ clearFinished }>
						{ __(
							'Clear finished uploads',
							'video-block-for-cloudflare'
						) }
					</Button>
				</Flex>
			) }
		</section>
	);
}
