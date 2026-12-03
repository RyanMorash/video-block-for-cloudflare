/**
 * Toolbar "Poster image" dropdown: media library image, video frame picker,
 * or the default Stream thumbnail.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later) —
 * PosterImageBlockControl.
 */
import { MediaUpload, MediaUploadCheck } from '@wordpress/block-editor';
import {
	Button,
	Dropdown,
	MenuGroup,
	MenuItem,
	Modal,
	NavigableMenu,
	ToolbarButton,
} from '@wordpress/components';
import { useInstanceId } from '@wordpress/compose';
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { image as imageIcon } from '@wordpress/icons';

/**
 * Internal dependencies
 */
import { PosterPicker } from '../../../components';
import { getPosterActions, VideoPosterCard } from '../inspector/poster-panel';

/**
 * PosterControl.
 *
 * @param {Object}   props               Props.
 * @param {Object}   props.attributes    Attributes.
 * @param {Function} props.setAttributes Setter.
 * @param {Object}   props.token         Playback token response.
 * @param {boolean}  props.isReady       Whether the video is ready (frames available).
 * @return {Element} Control.
 */
export default function PosterControl( {
	attributes,
	setAttributes,
	token,
	isReady,
} ) {
	const { uid, duration, poster } = attributes;
	const { posterData, setFrame, setImage, remove } = getPosterActions(
		attributes,
		setAttributes
	);
	const [ isFrameModalOpen, setFrameModalOpen ] = useState( false );
	const [ frame, setFrameValue ] = useState( {
		atTime: posterData.atTime || 0,
	} );
	const descriptionId = useInstanceId(
		PosterControl,
		'vbfc-poster-control-description'
	);
	const hasCustom =
		posterData.type === 'video-frame' ||
		posterData.type === 'media-library' ||
		!! poster;

	return (
		<>
			<Dropdown
				contentClassName="vbfc-poster-control__dropdown"
				popoverProps={ { placement: 'bottom-start' } }
				renderToggle={ ( { isOpen, onToggle } ) => (
					<ToolbarButton
						label={ __(
							'Poster image',
							'video-block-for-cloudflare'
						) }
						showTooltip
						aria-expanded={ isOpen }
						aria-haspopup="true"
						onClick={ onToggle }
						icon={ imageIcon }
					/>
				) }
				renderContent={ ( { onClose } ) => (
					<NavigableMenu className="vbfc-poster-control__menu">
						<MenuGroup
							label={ __(
								'Poster image',
								'video-block-for-cloudflare'
							) }
						>
							<MediaUploadCheck>
								<MediaUpload
									title={ __(
										'Select poster image',
										'video-block-for-cloudflare'
									) }
									onSelect={ ( media ) => {
										setImage( media );
										onClose();
									} }
									allowedTypes={ [ 'image' ] }
									value={ posterData.id }
									render={ ( { open } ) => (
										<MenuItem
											onClick={ open }
											aria-describedby={ descriptionId }
										>
											{ __(
												'Open Media Library',
												'video-block-for-cloudflare'
											) }
										</MenuItem>
									) }
								/>
							</MediaUploadCheck>
							<MenuItem
								disabled={ ! uid || ! isReady }
								onClick={ () => {
									setFrameValue( {
										atTime: posterData.atTime || 0,
									} );
									setFrameModalOpen( true );
									onClose();
								} }
							>
								{ __(
									'Select frame…',
									'video-block-for-cloudflare'
								) }
							</MenuItem>
						</MenuGroup>
						<div
							className="vbfc-poster-control__card"
							id={ descriptionId }
						>
							<VideoPosterCard
								posterData={ posterData }
								poster={ poster }
							/>
							{ posterData.type === 'media-library' &&
								( posterData.url || poster ) && (
									<p className="screen-reader-text">
										{ sprintf(
											/* translators: %s: poster image URL */
											__(
												'The current poster image url is %s',
												'video-block-for-cloudflare'
											),
											posterData.url || poster
										) }
									</p>
								) }
						</div>
						{ hasCustom && (
							<MenuGroup>
								<MenuItem
									isDestructive
									onClick={ () => {
										remove();
										onClose();
									} }
								>
									{ __(
										'Remove and use default',
										'video-block-for-cloudflare'
									) }
								</MenuItem>
							</MenuGroup>
						) }
					</NavigableMenu>
				) }
			/>

			{ isFrameModalOpen && (
				<Modal
					title={ __(
						'Select poster frame',
						'video-block-for-cloudflare'
					) }
					onRequestClose={ () => setFrameModalOpen( false ) }
					className="vbfc-poster-frame-modal"
					size="medium"
				>
					<PosterPicker
						uid={ uid }
						duration={ duration || 0 }
						value={ frame }
						onChange={ setFrameValue }
						token={ token?.token || '' }
					/>
					<div className="vbfc-poster-frame-modal__footer">
						<Button
							variant="tertiary"
							onClick={ () => setFrameModalOpen( false ) }
						>
							{ __( 'Cancel', 'video-block-for-cloudflare' ) }
						</Button>
						<Button
							variant="primary"
							onClick={ () => {
								setFrame( frame );
								setFrameModalOpen( false );
							} }
							__next40pxDefaultSize
						>
							{ __(
								'Use this frame',
								'video-block-for-cloudflare'
							) }
						</Button>
					</div>
				</Modal>
			) }
		</>
	);
}
