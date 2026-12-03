/**
 * UploadProgress: progress bar, size, pause/resume, cancel and an editable
 * title field for an in-flight resumable upload.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later).
 */
import { Button, TextControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { formatBytes } from '../../shared/format';

import './editor.scss';

/**
 * Strip the extension from a file name.
 *
 * @param {string} name File name.
 * @return {string} Base name.
 */
function baseName( name ) {
	if ( ! name ) {
		return '';
	}
	const index = name.lastIndexOf( '.' );
	return index > 0 ? name.slice( 0, index ) : name;
}

/**
 * UploadProgress.
 *
 * @param {Object}   props               Props.
 * @param {File}     props.file          File being uploaded.
 * @param {number}   props.progress      0-100.
 * @param {number}   props.bytesUploaded Bytes sent.
 * @param {number}   props.bytesTotal    Total bytes.
 * @param {boolean}  props.paused        Paused state.
 * @param {Function} props.onPause       Pause handler (omit to hide button).
 * @param {Function} props.onResume      Resume handler.
 * @param {Function} props.onCancel      Cancel handler (omit to hide button).
 * @param {string}   props.title         Current title value.
 * @param {Function} props.onTitleChange Title change handler (omit to hide field).
 * @param {boolean}  props.isComplete    Upload finished.
 * @param {Function} props.onDone        "Done" handler shown when complete.
 * @param {boolean}  props.isFinishing   Busy state of the Done button.
 * @param {string}   props.statusText    Optional status text override.
 * @param {Element}  props.children      Extra content (e.g. notices).
 * @return {Element} Component.
 */
export default function UploadProgress( {
	file,
	progress = 0,
	bytesUploaded,
	bytesTotal,
	paused = false,
	onPause,
	onResume,
	onCancel,
	title,
	onTitleChange,
	isComplete = false,
	onDone,
	isFinishing = false,
	statusText,
	children,
} ) {
	const rounded = Math.max(
		0,
		Math.min( 100, Math.round( Number( progress ) || 0 ) )
	);
	const total = bytesTotal || file?.size || 0;
	const uploaded = bytesUploaded ?? ( total * rounded ) / 100;
	const filename = baseName( file?.name );

	let status = statusText;
	if ( ! status ) {
		if ( isComplete ) {
			status = __( 'Upload complete!', 'video-block-for-cloudflare' );
		} else if ( paused ) {
			status = sprintf(
				/* translators: %s: upload progress percentage */
				__( 'Paused (%s%%)', 'video-block-for-cloudflare' ),
				rounded
			);
		} else {
			status = sprintf(
				/* translators: %s: upload progress percentage */
				__( 'Uploading (%s%%)', 'video-block-for-cloudflare' ),
				rounded
			);
		}
	}

	return (
		<div
			className={ `vbfc-upload-progress${ paused ? ' is-paused' : '' }` }
		>
			{ onTitleChange && (
				<TextControl
					className="vbfc-upload-progress__title"
					label={ __( 'Video title', 'video-block-for-cloudflare' ) }
					value={ title || '' }
					placeholder={ filename }
					onChange={ onTitleChange }
					__nextHasNoMarginBottom
					__next40pxDefaultSize
				/>
			) }

			<div className="vbfc-upload-progress__file-info">
				<div
					className="vbfc-upload-progress__bar"
					role="progressbar"
					aria-valuemin={ 0 }
					aria-valuemax={ 100 }
					aria-valuenow={ rounded }
					aria-label={ __(
						'Upload progress',
						'video-block-for-cloudflare'
					) }
				>
					<div
						className="vbfc-upload-progress__bar-loaded"
						style={ { width: `${ rounded }%` } }
					/>
				</div>
				<div className="vbfc-upload-progress__meta">
					<span
						className="vbfc-upload-progress__status"
						aria-live="polite"
					>
						{ status }
					</span>
					{ total > 0 && (
						<span className="vbfc-upload-progress__size">
							{ isComplete
								? formatBytes( total )
								: sprintf(
										/* translators: 1: bytes uploaded, 2: total size */
										__(
											'%1$s of %2$s',
											'video-block-for-cloudflare'
										),
										formatBytes( uploaded ),
										formatBytes( total )
									) }
						</span>
					) }
				</div>
			</div>

			{ children }

			<div className="vbfc-upload-progress__actions">
				{ ! isComplete && ( onPause || onResume ) && (
					<Button
						variant="tertiary"
						onClick={ paused ? onResume : onPause }
						disabled={ paused ? ! onResume : ! onPause }
					>
						{ paused
							? __( 'Resume', 'video-block-for-cloudflare' )
							: __( 'Pause', 'video-block-for-cloudflare' ) }
					</Button>
				) }
				{ ! isComplete && onCancel && (
					<Button
						variant="tertiary"
						isDestructive
						onClick={ onCancel }
					>
						{ __( 'Cancel', 'video-block-for-cloudflare' ) }
					</Button>
				) }
				{ isComplete && onDone && (
					<Button
						variant="primary"
						onClick={ onDone }
						isBusy={ isFinishing }
						disabled={ isFinishing }
						__next40pxDefaultSize
					>
						{ __( 'Done', 'video-block-for-cloudflare' ) }
					</Button>
				) }
			</div>
		</div>
	);
}
