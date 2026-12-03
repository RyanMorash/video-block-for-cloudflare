/**
 * Poster and preview panel: video-frame poster, media library poster and
 * preview on hover.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later) — PosterPanel,
 * VideoPosterCard and VideoHoverPreviewControl.
 */
import { MediaUpload, MediaUploadCheck } from '@wordpress/block-editor';
import {
	Button,
	PanelBody,
	RangeControl,
	ToggleControl,
} from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { PosterPicker, TimestampControl } from '../../../components';

const PREVIEW_MIN = 3000;
const PREVIEW_MAX = 10000;
const PREVIEW_DEFAULT = 5000;

/**
 * Attribute helpers shared with the toolbar poster control.
 *
 * @param {Object}   attributes    Attributes.
 * @param {Function} setAttributes Setter.
 * @return {Object} Helpers.
 */
export function getPosterActions( attributes, setAttributes ) {
	const posterData = attributes.posterData || {};
	const keepPreview = {
		previewOnHover: posterData.previewOnHover,
		previewAtTime: posterData.previewAtTime,
		previewLoopDuration: posterData.previewLoopDuration,
	};
	Object.keys( keepPreview ).forEach(
		( key ) => keepPreview[ key ] === undefined && delete keepPreview[ key ]
	);

	return {
		posterData,
		setFrame: ( { atTime } ) =>
			setAttributes( {
				poster: '',
				posterData: {
					...keepPreview,
					type: 'video-frame',
					atTime: Math.max( 0, Math.round( atTime ) ),
				},
			} ),
		setImage: ( media ) => {
			if ( ! media?.url ) {
				return;
			}
			setAttributes( {
				poster: media.url,
				posterData: {
					...keepPreview,
					type: 'media-library',
					id: media.id,
					url: media.url,
				},
			} );
		},
		remove: () =>
			setAttributes( { poster: '', posterData: { ...keepPreview } } ),
	};
}

/**
 * Card describing the current poster.
 *
 * @param {Object} props            Props.
 * @param {Object} props.posterData Poster data.
 * @param {string} props.poster     Poster URL.
 * @return {Element} Card.
 */
export function VideoPosterCard( { posterData = {}, poster } ) {
	let text;
	if ( posterData.type === 'media-library' && ( posterData.url || poster ) ) {
		text = __(
			'You are using a custom poster image from your media library.',
			'video-block-for-cloudflare'
		);
	} else if ( posterData.type === 'video-frame' ) {
		text = __(
			'You are using a frame of the video as the poster image.',
			'video-block-for-cloudflare'
		);
	} else {
		text = __(
			'No custom poster image selected. Cloudflare Stream’s default thumbnail is used.',
			'video-block-for-cloudflare'
		);
	}
	return <p className="vbfc-poster-card">{ text }</p>;
}

/**
 * PosterPanel.
 *
 * @param {Object}   props               Props.
 * @param {Object}   props.attributes    Attributes.
 * @param {Function} props.setAttributes Setter.
 * @param {Object}   props.token         Playback token response (private videos).
 * @param {boolean}  props.disabled      Disable the controls.
 * @return {Element} Panel.
 */
export default function PosterPanel( {
	attributes,
	setAttributes,
	token,
	disabled = false,
} ) {
	const { uid, duration, poster } = attributes;
	const { posterData, setFrame, setImage, remove } = getPosterActions(
		attributes,
		setAttributes
	);
	const isFrame = posterData.type === 'video-frame';
	const imageUrl =
		posterData.type === 'media-library' ? posterData.url || poster : '';
	const previewOnHover = !! posterData.previewOnHover;
	const loopDuration =
		Number( posterData.previewLoopDuration ) || PREVIEW_DEFAULT;
	const previewStart = Math.max(
		0,
		( Number( posterData.previewAtTime ) || 0 ) / 1000
	);
	const previewMax = duration > 3 ? duration - 3 : duration || undefined;

	const setPreview = ( patch ) =>
		setAttributes( {
			posterData: { ...posterData, ...patch },
			...( patch.previewOnHover ? { autoplay: false } : {} ),
		} );

	return (
		<PanelBody
			title={ __( 'Poster and preview', 'video-block-for-cloudflare' ) }
			initialOpen={ false }
			className="vbfc-poster-panel"
		>
			<ToggleControl
				label={ __(
					'Pick from video frame',
					'video-block-for-cloudflare'
				) }
				checked={ isFrame }
				disabled={ disabled || ! uid }
				onChange={ ( checked ) => {
					if ( checked ) {
						setFrame( { atTime: posterData.atTime || 0 } );
					} else {
						remove();
					}
				} }
				__nextHasNoMarginBottom
			/>

			{ isFrame ? (
				<PosterPicker
					uid={ uid }
					duration={ duration || 0 }
					value={ { atTime: posterData.atTime || 0 } }
					onChange={ setFrame }
					token={ token?.token || '' }
					disabled={ disabled }
				/>
			) : (
				<MediaUploadCheck>
					<div className="vbfc-poster-panel__image">
						{ imageUrl && (
							<img
								className="vbfc-poster-panel__thumb"
								src={ imageUrl }
								alt={ __(
									'Poster image preview',
									'video-block-for-cloudflare'
								) }
							/>
						) }
						<MediaUpload
							title={ __(
								'Select poster image',
								'video-block-for-cloudflare'
							) }
							onSelect={ setImage }
							allowedTypes={ [ 'image' ] }
							value={ posterData.id }
							render={ ( { open } ) => (
								<Button
									variant="secondary"
									onClick={ open }
									disabled={ disabled }
								>
									{ imageUrl
										? __(
												'Replace poster image',
												'video-block-for-cloudflare'
											)
										: __(
												'Select poster image',
												'video-block-for-cloudflare'
											) }
								</Button>
							) }
						/>
					</div>
				</MediaUploadCheck>
			) }

			<VideoPosterCard posterData={ posterData } poster={ poster } />

			{ ( isFrame || imageUrl ) && (
				<Button
					variant="link"
					isDestructive
					onClick={ remove }
					disabled={ disabled }
				>
					{ __(
						'Remove and use default',
						'video-block-for-cloudflare'
					) }
				</Button>
			) }

			<hr className="vbfc-poster-panel__separator" />

			<ToggleControl
				label={ __(
					'Video preview on hover',
					'video-block-for-cloudflare'
				) }
				checked={ previewOnHover }
				disabled={ disabled || ! uid }
				onChange={ ( checked ) =>
					setPreview( {
						previewOnHover: checked,
						previewAtTime: posterData.previewAtTime || 0,
						previewLoopDuration:
							posterData.previewLoopDuration || PREVIEW_DEFAULT,
					} )
				}
				help={ __(
					'Play a short, muted loop of the video when visitors hover over it.',
					'video-block-for-cloudflare'
				) }
				__nextHasNoMarginBottom
			/>

			{ previewOnHover && (
				<>
					<TimestampControl
						label={ __(
							'Starting point',
							'video-block-for-cloudflare'
						) }
						value={ previewStart }
						max={ previewMax }
						decimalPlaces={ 1 }
						onDebounceChange={ ( value ) =>
							setPreview( {
								previewAtTime: Math.round( value * 1000 ),
							} )
						}
						wait={ 400 }
						disabled={ disabled }
					/>
					<RangeControl
						label={ __(
							'Loop duration',
							'video-block-for-cloudflare'
						) }
						value={ loopDuration / 1000 }
						min={ PREVIEW_MIN / 1000 }
						max={ PREVIEW_MAX / 1000 }
						step={ 1 }
						marks
						onChange={ ( value ) =>
							setPreview( {
								previewLoopDuration: Math.round(
									Math.max(
										PREVIEW_MIN,
										Math.min(
											PREVIEW_MAX,
											( Number( value ) || 5 ) * 1000
										)
									)
								),
							} )
						}
						help={ sprintf(
							/* translators: 1: minimum seconds, 2: maximum seconds */
							__(
								'Between %1$d and %2$d seconds.',
								'video-block-for-cloudflare'
							),
							PREVIEW_MIN / 1000,
							PREVIEW_MAX / 1000
						) }
						disabled={ disabled }
						__nextHasNoMarginBottom
						__next40pxDefaultSize
					/>
				</>
			) }
		</PanelBody>
	);
}
