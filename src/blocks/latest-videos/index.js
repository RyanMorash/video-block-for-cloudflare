/**
 * Latest Cloudflare Stream Videos block (`vbfc/latest-videos`).
 *
 * Dynamic block: `save` returns null and the markup is produced by
 * `Playlists::render_latest_block` in PHP.
 */

/**
 * WordPress dependencies
 */
import { registerBlockType } from '@wordpress/blocks';

/**
 * Internal dependencies
 */
import { latestVideosIcon } from '../playlist/icon';
import metadata from './block.json';
import edit from './edit';

registerBlockType( metadata.name, {
	...metadata,
	icon: latestVideosIcon,
	edit,
	save: () => null,
} );
