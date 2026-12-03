/**
 * Cloudflare Stream video block (vbfc/video). Dynamic: rendered by PHP
 * (`Player_Renderer::render_block`), so `save` returns null.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later).
 */
import { registerBlockType } from '@wordpress/blocks';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import metadata from './block.json';
import edit from './edit';
import { VideoBlockIcon } from './icon';
import transforms from './transforms';

import './style.scss';

registerBlockType( metadata.name, {
	...metadata,
	title: __( 'Cloudflare Stream Video', 'video-block-for-cloudflare' ),
	description: __(
		'Embed a video from your Cloudflare Stream library or upload a new one.',
		'video-block-for-cloudflare'
	),
	icon: VideoBlockIcon,
	edit,
	save: () => null,
	transforms,
} );
