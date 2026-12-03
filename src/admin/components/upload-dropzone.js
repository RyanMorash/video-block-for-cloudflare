/**
 * Upload intake: a drop target card with a file picker, plus the
 * `useAddFiles` helper used by the page-wide DropZone and header button.
 */

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';
import { DropZone, FormFileUpload, Button } from '@wordpress/components';
import { useCallback } from '@wordpress/element';
import { upload as uploadIcon } from '@wordpress/icons';

/**
 * Internal dependencies
 */
import { addFiles } from '../hooks/use-upload-queue';
import useNotices from '../hooks/use-notices';
import { acceptAttribute } from '../utils';

/**
 * Returns a callback that validates and queues files, reporting rejects.
 *
 * @param {Object} options Upload options ({ privacy }).
 * @return {Function} ( files ) => void.
 */
export function useAddFiles( options = {} ) {
	const notices = useNotices();
	const { privacy } = options;
	return useCallback(
		( files ) => {
			const { added, rejected } = addFiles( files, { privacy } );
			rejected.forEach( ( { file, error } ) =>
				notices.error(
					sprintf(
						/* translators: 1: file name, 2: reason */
						__(
							'%1$s was not uploaded: %2$s',
							'video-block-for-cloudflare'
						),
						file.name,
						error
					)
				)
			);
			if ( added.length ) {
				notices.info(
					sprintf(
						/* translators: %d: number of files */
						__(
							'Uploading %d file(s)…',
							'video-block-for-cloudflare'
						),
						added.length
					)
				);
			}
			return added;
		},
		[ notices, privacy ]
	);
}

/**
 * Button that opens the file picker.
 *
 * @param {Object} props         Props.
 * @param {string} props.variant Button variant.
 * @param {string} props.label   Button label.
 * @param {number} props.privacy Privacy for new uploads.
 * @return {Element} Button.
 */
export function UploadButton( {
	variant = 'primary',
	label,
	privacy,
	...rest
} ) {
	const onFiles = useAddFiles( { privacy } );
	return (
		<FormFileUpload
			accept={ acceptAttribute() }
			multiple
			onChange={ ( event ) => {
				onFiles( event.currentTarget.files );
				event.currentTarget.value = '';
			} }
			render={ ( { openFileDialog } ) => (
				<Button
					variant={ variant }
					icon={ uploadIcon }
					onClick={ openFileDialog }
					__next40pxDefaultSize
					{ ...rest }
				>
					{ label ||
						__( 'Select files', 'video-block-for-cloudflare' ) }
				</Button>
			) }
		/>
	);
}

/**
 * Card-sized drop target.
 *
 * @param {Object} props             Props.
 * @param {number} props.privacy     Privacy for new uploads.
 * @param {string} props.title       Heading.
 * @param {string} props.description Description text.
 * @return {Element} Dropzone.
 */
export default function UploadDropzone( { privacy, title, description } ) {
	const onFiles = useAddFiles( { privacy } );
	return (
		<div className="vbfc-upload-dropzone">
			<DropZone
				onFilesDrop={ onFiles }
				label={ __(
					'Drop videos to upload',
					'video-block-for-cloudflare'
				) }
			/>
			<div className="vbfc-upload-dropzone__inner">
				<h2>
					{ title ||
						__(
							'Drag and drop your videos here',
							'video-block-for-cloudflare'
						) }
				</h2>
				<p>
					{ description ||
						__(
							'Videos are uploaded directly to Cloudflare Stream with resumable uploads. MP4, MOV, MKV, WebM, AVI and more are supported, up to 30 GB.',
							'video-block-for-cloudflare'
						) }
				</p>
				<UploadButton privacy={ privacy } />
			</div>
		</div>
	);
}
