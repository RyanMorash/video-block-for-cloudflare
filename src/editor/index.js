/**
 * Editor-wide extensions for Cloudflare Stream:
 *
 * - core/video: a "Move to Cloudflare Stream" toolbar button that converts the
 *   block into a vbfc/video block (the attachment is transferred on mount).
 * - core/embed: a "Cloudflare Stream" embed variation matched by Stream URLs
 *   (rendered by the PHP embed handler).
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later) — block editor
 * extensions.
 */
import { BlockControls } from '@wordpress/block-editor';
import {
	createBlock,
	getBlockType,
	registerBlockVariation,
} from '@wordpress/blocks';
import { ToolbarButton, ToolbarGroup } from '@wordpress/components';
import { createHigherOrderComponent } from '@wordpress/compose';
import { useDispatch } from '@wordpress/data';
import { addFilter } from '@wordpress/hooks';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { VideoBlockIcon, moveToStreamIcon } from '../blocks/video/icon';
import { fromCoreVideoAttributes } from '../blocks/video/transforms';
import { BLOCK_NAME, isConfigured } from '../blocks/video/utils';
import { parseUidFromUrl } from '../shared/url';

/**
 * Regular expression matching Cloudflare Stream URLs (embed variation).
 */
export const STREAM_URL_PATTERN =
	/^https?:\/\/(?:customer-[a-z0-9]+\.cloudflarestream\.com|watch\.cloudflarestream\.com|iframe\.videodelivery\.net|videodelivery\.net|(?:www\.)?cloudflarestream\.com)\/[a-f0-9]{32}(?:[/?#].*)?$/i;

/**
 * Toolbar button on core/video.
 */
const withMoveToStreamButton = createHigherOrderComponent(
	( BlockEdit ) =>
		function MoveToStreamBlockEdit( props ) {
			const { name, attributes, clientId, isSelected } = props;
			const { replaceBlock } = useDispatch( 'core/block-editor' );

			if ( name !== 'core/video' ) {
				return <BlockEdit { ...props } />;
			}

			const isStreamSrc = !! parseUidFromUrl( attributes?.src || '' );
			const canMove =
				isSelected &&
				isConfigured() &&
				!! getBlockType( BLOCK_NAME ) &&
				( !! attributes?.id || isStreamSrc ) &&
				! String( attributes?.src || '' ).startsWith( 'blob:' );

			return (
				<>
					<BlockEdit { ...props } />
					{ canMove && (
						<BlockControls group="other">
							<ToolbarGroup>
								<ToolbarButton
									icon={ moveToStreamIcon }
									label={ __(
										'Move to Cloudflare Stream',
										'video-block-for-cloudflare'
									) }
									showTooltip
									onClick={ () =>
										replaceBlock(
											clientId,
											createBlock(
												BLOCK_NAME,
												fromCoreVideoAttributes(
													attributes
												)
											)
										)
									}
								>
									{ __(
										'Move to Cloudflare Stream',
										'video-block-for-cloudflare'
									) }
								</ToolbarButton>
							</ToolbarGroup>
						</BlockControls>
					) }
				</>
			);
		},
	'withMoveToStreamButton'
);

addFilter(
	'editor.BlockEdit',
	'vbfc/core-video/move-to-stream',
	withMoveToStreamButton
);

/**
 * core/embed variation.
 */
registerBlockVariation( 'core/embed', {
	name: 'cloudflare-stream',
	title: __( 'Cloudflare Stream', 'video-block-for-cloudflare' ),
	icon: VideoBlockIcon,
	keywords: [
		__( 'video', 'video-block-for-cloudflare' ),
		__( 'cloudflare', 'video-block-for-cloudflare' ),
		__( 'stream', 'video-block-for-cloudflare' ),
	],
	description: __(
		'Embed a Cloudflare Stream video.',
		'video-block-for-cloudflare'
	),
	patterns: [ STREAM_URL_PATTERN ],
	attributes: {
		providerNameSlug: 'cloudflare-stream',
		responsive: true,
		type: 'video',
	},
	isActive: [ 'providerNameSlug' ],
} );
