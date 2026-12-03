/**
 * Initial placeholder of the video block: Upload, Media Library, Insert from
 * URL — or a configuration prompt when Cloudflare Stream is not set up.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later) — the
 * VideoPress uploader placeholder and connect banner.
 */
import { BlockIcon, MediaPlaceholder } from '@wordpress/block-editor';
import { Button, Placeholder, withNotices } from '@wordpress/components';
import { useEffect } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { VideoBlockIcon } from '../icon';
import { getAcceptAttribute, getEditorState, getSettingsUrl } from '../utils';

export const BLOCK_TITLE = __(
	'Cloudflare Stream Video',
	'video-block-for-cloudflare'
);
export const BLOCK_INSTRUCTIONS = __(
	'Upload a video file, pick one from your media library, or add a Cloudflare Stream URL.',
	'video-block-for-cloudflare'
);

/**
 * Placeholder frame with notices (port of VideoPress PlaceholderWrapper).
 */
export const PlaceholderWrapper = withNotices(
	function PlaceholderWrapperInner( {
		children,
		errorMessage,
		noticeUI,
		noticeOperations,
		instructions = BLOCK_INSTRUCTIONS,
		disableInstructions = false,
		className,
		label = BLOCK_TITLE,
	} ) {
		useEffect( () => {
			if ( ! errorMessage ) {
				return;
			}
			noticeOperations.removeAllNotices();
			noticeOperations.createErrorNotice( errorMessage );
		}, [ errorMessage, noticeOperations ] );

		return (
			<Placeholder
				icon={ <BlockIcon icon={ VideoBlockIcon } /> }
				label={ label }
				instructions={ disableInstructions ? null : instructions }
				notices={ noticeUI }
				className={ `vbfc-placeholder ${ className || '' }`.trim() }
			>
				{ children }
			</Placeholder>
		);
	}
);

/**
 * Shown when credentials are missing or not verified.
 *
 * @return {Element} Placeholder.
 */
export function NotConfiguredPlaceholder() {
	const state = getEditorState();
	const canManage = state.canManageOptions !== false;
	const instructions = state.hasCredentials
		? __(
				'The Cloudflare Stream connection could not be verified. Check the Account ID and API token in the plugin settings.',
				'video-block-for-cloudflare'
			)
		: __(
				'Connect your Cloudflare account (Account ID and an API token with Stream: Edit permission) to upload and embed videos.',
				'video-block-for-cloudflare'
			);
	return (
		<PlaceholderWrapper
			instructions={ instructions }
			className="is-not-configured"
		>
			{ canManage ? (
				<Button
					variant="primary"
					href={ getSettingsUrl() }
					target="_top"
					__next40pxDefaultSize
				>
					{ __(
						'Configure Cloudflare Stream',
						'video-block-for-cloudflare'
					) }
				</Button>
			) : (
				<p>
					{ __(
						'Ask a site administrator to configure Cloudflare Stream.',
						'video-block-for-cloudflare'
					) }
				</p>
			) }
		</PlaceholderWrapper>
	);
}

/**
 * Upload / library / URL placeholder.
 *
 * @param {Object}   props               Props.
 * @param {Function} props.onSelectFile  Called with a File.
 * @param {Function} props.onSelectMedia Called with a media library item.
 * @param {Function} props.onSelectURL   Called with a URL string.
 * @param {Function} props.onError       Called with an error message.
 * @param {string}   props.errorMessage  Error to show.
 * @param {Element}  props.children      Extra buttons.
 * @return {Element} Placeholder.
 */
export default function VideoPlaceholder( {
	onSelectFile,
	onSelectMedia,
	onSelectURL,
	onError,
	errorMessage,
	children,
} ) {
	const onSelect = ( media ) => {
		// A FileList / array of Files comes from the upload button or a drop.
		const first = media?.[ 0 ];
		if (
			first &&
			typeof first === 'object' &&
			'size' in first &&
			'name' in first &&
			! first.id
		) {
			onSelectFile( first );
			return;
		}
		if ( media && media.id ) {
			onSelectMedia( media );
			return;
		}
		onError?.(
			__(
				'Please select a video from the library or upload a new one.',
				'video-block-for-cloudflare'
			)
		);
	};

	return (
		<MediaPlaceholder
			className="vbfc-placeholder"
			icon={ <BlockIcon icon={ VideoBlockIcon } /> }
			labels={ { title: BLOCK_TITLE, instructions: BLOCK_INSTRUCTIONS } }
			handleUpload={ false }
			accept={ getAcceptAttribute() }
			allowedTypes={ [ 'video' ] }
			onSelect={ onSelect }
			onSelectURL={ onSelectURL }
			onError={ onError }
			notices={
				errorMessage ? (
					<div className="vbfc-placeholder__error components-notice is-error">
						<div className="components-notice__content">
							{ errorMessage }
						</div>
					</div>
				) : undefined
			}
		>
			{ children }
		</MediaPlaceholder>
	);
}
