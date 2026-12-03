/**
 * Transforms of the Cloudflare Stream video block.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later) — transforms.
 */
import { createBlobURL } from '@wordpress/blob';
import {
	createBlock,
	findTransform,
	getBlockTransforms,
} from '@wordpress/blocks';

/**
 * Internal dependencies
 */
import { parseUidFromUrl, watchUrl } from '../../shared/url';
import { BLOCK_NAME, isConfigured, isVideoFile } from './utils';

/**
 * Attributes for a Stream uid.
 *
 * @param {string} uid Stream UID.
 * @return {Object} Attributes.
 */
function uidAttributes( uid ) {
	return { uid, src: watchUrl( uid ) };
}

/**
 * Map core/video tracks to our tracks attribute.
 *
 * @param {Array} tracks Core tracks.
 * @return {Array} Tracks.
 */
function mapCoreTracks( tracks ) {
	if ( ! Array.isArray( tracks ) ) {
		return [];
	}
	return tracks
		.filter( ( track ) => track && track.src )
		.map( ( track ) => ( {
			src: track.src,
			kind: track.kind || 'subtitles',
			srcLang: track.srcLang || '',
			label: track.label || '',
			default: !! track.default,
		} ) );
}

/**
 * Convert core/video attributes to vbfc/video attributes.
 *
 * @param {Object} attributes core/video attributes.
 * @return {Object} vbfc/video attributes.
 */
export function fromCoreVideoAttributes( attributes ) {
	const {
		id,
		src,
		autoplay,
		loop,
		muted,
		controls,
		playsInline,
		preload,
		poster,
		caption,
		tracks,
		anchor,
		align,
		className,
	} = attributes || {};
	const next = {
		autoplay: !! autoplay,
		loop: !! loop,
		muted: !! muted,
		controls: controls !== false,
		playsinline: !! playsInline,
		preload: preload || 'metadata',
		caption: caption || undefined,
		tracks: mapCoreTracks( tracks ),
	};
	if ( poster ) {
		next.poster = poster;
		next.posterData = { type: 'media-library', url: poster };
	}
	if ( anchor ) {
		next.anchor = anchor;
	}
	if ( align ) {
		next.align = align;
	}
	if ( className ) {
		next.className = className;
	}
	const uid = src ? parseUidFromUrl( src ) : '';
	if ( uid ) {
		Object.assign( next, uidAttributes( uid ) );
		if ( id ) {
			next.id = id;
		}
	} else if ( id ) {
		// The edit component promotes the attachment to Stream on mount.
		next.id = id;
	} else if ( src && /^https?:\/\//i.test( src ) ) {
		// The edit component imports the remote file into Stream on mount.
		next.src = src;
	}
	return next;
}

const transforms = {
	from: [
		{
			type: 'files',
			// Run before core/video (priority 9) when the plugin is configured.
			priority: 8,
			isMatch: ( files ) =>
				isConfigured() && Array.from( files || [] ).some( isVideoFile ),
			transform: ( files ) => {
				const blocks = [];
				Array.from( files ).forEach( ( file ) => {
					if ( isVideoFile( file ) ) {
						blocks.push(
							createBlock( BLOCK_NAME, {
								src: createBlobURL( file ),
							} )
						);
						return;
					}
					// Hand other files to the block that normally handles them.
					const transformation = findTransform(
						getBlockTransforms( 'from' ),
						( transform ) =>
							transform.type === 'files' &&
							transform.blockName !== BLOCK_NAME &&
							( ! transform.isMatch ||
								transform.isMatch( [ file ] ) )
					);
					if ( transformation ) {
						const result = transformation.transform( [ file ] );
						( Array.isArray( result )
							? result
							: [ result ]
						).forEach( ( block ) => block && blocks.push( block ) );
					}
				} );
				return blocks;
			},
		},
		{
			type: 'block',
			blocks: [ 'core/video' ],
			isMatch: ( attributes ) =>
				!! parseUidFromUrl( attributes?.src || '' ) ||
				( isConfigured() &&
					( !! attributes?.id ||
						/^https?:\/\//i.test( attributes?.src || '' ) ) ),
			transform: ( attributes ) =>
				createBlock(
					BLOCK_NAME,
					fromCoreVideoAttributes( attributes )
				),
		},
		{
			type: 'block',
			blocks: [ 'core/embed' ],
			isMatch: ( attributes ) =>
				!! parseUidFromUrl( attributes?.url || '' ),
			transform: ( attributes ) => {
				const uid = parseUidFromUrl( attributes.url );
				const className = String( attributes.className || '' )
					.split( /\s+/ )
					.filter(
						( name ) =>
							name &&
							! /^wp-embed-aspect-/.test( name ) &&
							name !== 'wp-has-aspect-ratio'
					)
					.join( ' ' );
				return createBlock( BLOCK_NAME, {
					...uidAttributes( uid ),
					caption: attributes.caption || undefined,
					align: attributes.align || undefined,
					className: className || undefined,
				} );
			},
		},
		{
			type: 'raw',
			isMatch: ( node ) => {
				if (
					! node ||
					( node.nodeName !== 'P' &&
						node.nodeName !== 'A' &&
						node.nodeName !== '#text' )
				) {
					return false;
				}
				const text = String( node.textContent || '' ).trim();
				if ( ! text || /\s/.test( text ) ) {
					return false;
				}
				return !! parseUidFromUrl( text );
			},
			transform: ( node ) =>
				createBlock(
					BLOCK_NAME,
					uidAttributes( parseUidFromUrl( node.textContent.trim() ) )
				),
		},
	],
};

export default transforms;
