/**
 * Cloudflare Stream Playlist block (`vbfc/playlist`).
 *
 * Dynamic block: `save` returns null and the markup is produced by
 * `Playlists::render_block` in PHP.
 */

/**
 * WordPress dependencies
 */
import { registerBlockType } from '@wordpress/blocks';

/**
 * Internal dependencies
 */
import metadata from './block.json';
import edit from './edit';
import { playlistIcon } from './icon';
import transforms from './transforms';

registerBlockType( metadata.name, {
	...metadata,
	icon: playlistIcon,
	edit,
	save: () => null,
	transforms,
} );
