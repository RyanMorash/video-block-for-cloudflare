/**
 * Editor player of the video block: a live video.js preview (shared player
 * bundle) with a selection overlay, a resize handle for max width and the
 * RichText caption.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later) — editor Player.
 */
import { RichText } from '@wordpress/block-editor';
import { createBlock, getDefaultBlockName } from '@wordpress/blocks';
import { ResizableBox } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { PreviewPlayer } from '../../../components';
import { buildEditorPlayerConfig } from '../utils';

/**
 * Editor player.
 *
 * @param {Object}   props                   Props.
 * @param {Object}   props.attributes        Block attributes.
 * @param {Function} props.setAttributes     Attribute setter.
 * @param {boolean}  props.isSelected        Block selected.
 * @param {boolean}  props.showCaption       Show the caption field.
 * @param {Object}   props.video             Canonical video object.
 * @param {number}   props.postId            Current post ID.
 * @param {boolean}  props.isPrivate         Whether a token is needed.
 * @param {Object}   props.token             Playback token response (private videos).
 * @param {*}        props.tokenError        Token request error.
 * @param {number}   props.revision          Bumped to force a player remount.
 * @param {Function} props.onPlayerReady     Receives the video.js player.
 * @param {Function} props.insertBlocksAfter Insert blocks after (caption Enter).
 * @return {Element} Player figure.
 */
export default function EditorPlayer( {
	attributes,
	setAttributes,
	isSelected,
	showCaption,
	video,
	postId,
	isPrivate,
	token = null,
	tokenError = null,
	revision = 0,
	onPlayerReady,
	insertBlocksAfter,
} ) {
	const { uid, caption, maxWidth, align, videoRatio } = attributes;
	const [ isResizing, setIsResizing ] = useState( false );

	const config = buildEditorPlayerConfig( attributes, {
		video,
		postId,
		token,
	} );

	const ratio = videoRatio > 0 ? videoRatio : 56.25;
	const canResize = isSelected && ! [ 'wide', 'full' ].includes( align );
	const width = maxWidth && maxWidth !== '100%' ? maxWidth : '100%';

	const player = (
		<div className="vbfc-block-player__wrapper">
			<PreviewPlayer
				key={ `${ uid }-${ revision }` }
				uid={ uid }
				isPrivate={ isPrivate }
				postId={ postId }
				token={ isPrivate ? token : undefined }
				tokenError={ tokenError }
				config={ config }
				ratio={ ratio }
				onReady={ onPlayerReady }
			/>
			{ ( ! isSelected || isResizing ) && (
				<div
					className="vbfc-block-player__overlay"
					aria-hidden="true"
				/>
			) }
		</div>
	);

	return (
		<figure
			className="vbfc-block-player"
			style={ {
				'--vbfc-seekbar': attributes.seekbarColor || undefined,
				'--vbfc-loaded': attributes.seekbarLoadingColor || undefined,
				'--vbfc-played': attributes.seekbarPlayedColor || undefined,
			} }
		>
			{ /*
			 * Always render the ResizableBox (only its handle is toggled) so the
			 * preview player keeps the same parent element and is not torn down
			 * and rebuilt whenever the block is selected, deselected or aligned.
			 */ }
			<ResizableBox
				className={ `vbfc-block-player__resizable${
					canResize ? ' is-resizable' : ''
				}` }
				size={ { width, height: 'auto' } }
				minWidth={ canResize ? 200 : undefined }
				maxWidth="100%"
				enable={ {
					top: false,
					right: canResize,
					bottom: false,
					left: false,
					topRight: false,
					bottomRight: false,
					bottomLeft: false,
					topLeft: false,
				} }
				showHandle={ canResize }
				style={ align === 'center' ? { margin: '0 auto' } : undefined }
				onResizeStart={ () => setIsResizing( true ) }
				onResizeStop={ ( event, direction, element ) => {
					setIsResizing( false );
					const parentWidth =
						element?.parentElement?.offsetWidth || 0;
					const newWidth = element?.offsetWidth || 0;
					if ( ! newWidth ) {
						return;
					}
					setAttributes( {
						maxWidth:
							parentWidth && newWidth >= parentWidth - 1
								? '100%'
								: `${ newWidth }px`,
					} );
				} }
			>
				{ player }
			</ResizableBox>

			{ showCaption &&
				( ! RichText.isEmpty( caption ) || isSelected ) && (
					<RichText
						tagName="figcaption"
						className="wp-element-caption"
						aria-label={ __(
							'Video caption text',
							'video-block-for-cloudflare'
						) }
						placeholder={ __(
							'Add caption',
							'video-block-for-cloudflare'
						) }
						value={ caption }
						onChange={ ( value ) =>
							setAttributes( { caption: value } )
						}
						inlineToolbar
						__unstableOnSplitAtEnd={ () =>
							insertBlocksAfter?.(
								createBlock(
									getDefaultBlockName() || 'core/paragraph'
								)
							)
						}
					/>
				) }
		</figure>
	);
}
