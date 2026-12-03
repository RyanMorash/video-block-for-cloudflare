/**
 * Playlist block transforms.
 *
 * - From one or more Cloudflare Stream Video blocks: one playlist with their videos.
 * - To Cloudflare Stream Video blocks: one video block per entry (own entries only).
 */

/**
 * WordPress dependencies
 */
import { createBlock } from '@wordpress/blocks';

/**
 * Internal dependencies
 */
import { normalizeUid, sanitizeEntries } from './utils';

const transforms = {
	from: [
		{
			type: 'block',
			blocks: [ 'vbfc/video' ],
			isMultiBlock: true,
			isMatch: ( attributesList ) =>
				( Array.isArray( attributesList )
					? attributesList
					: [ attributesList ]
				).some( ( attrs ) => !! normalizeUid( attrs?.uid ) ),
			transform: ( attributesList ) => {
				const list = Array.isArray( attributesList )
					? attributesList
					: [ attributesList ];
				const entries = [];
				for ( const attrs of list ) {
					const uid = normalizeUid( attrs?.uid );
					if ( ! uid ) {
						continue;
					}
					const entry = { uid };
					if (
						typeof attrs.title === 'string' &&
						attrs.title.trim()
					) {
						entry.title = attrs.title.trim();
					}
					entries.push( entry );
				}
				return createBlock( 'vbfc/playlist', {
					source: 'own',
					entries,
				} );
			},
		},
	],
	to: [
		{
			type: 'block',
			blocks: [ 'vbfc/video' ],
			isMatch: ( attributes ) =>
				attributes?.source !== 'index' &&
				sanitizeEntries( attributes?.entries ).length > 0,
			transform: ( attributes ) =>
				sanitizeEntries( attributes.entries ).map( ( entry ) =>
					createBlock( 'vbfc/video', {
						uid: entry.uid,
						...( entry.title ? { title: entry.title } : {} ),
					} )
				),
		},
	],
};

export default transforms;
