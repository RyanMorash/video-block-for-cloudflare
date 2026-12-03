/**
 * Fetch the newest Cloudflare Stream videos from the media library — the
 * same set the PHP render (`Playlists::render_latest_block`) shows.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later):
 * projects/packages/videopress/src/client/block-editor/blocks/latest-videos-playlist/fetch-latest-videos.ts
 */

/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';

/**
 * Internal dependencies
 */
import { cacheVideos } from '../playlist/hooks/use-video-metadata';
import { entryFromVideo, videoFromMediaItem } from '../playlist/utils';

// Bounds of the "Number of videos" control; the PHP render clamps to the same range.
export const MIN_VIDEO_COUNT = 1;
export const MAX_VIDEO_COUNT = 20;
export const DEFAULT_VIDEO_COUNT = 5;

/**
 * Clamp a requested count to the supported range.
 *
 * @param {*} count Requested number of videos.
 * @return {number} Count within bounds; the default when not a number.
 */
export function clampVideoCount( count ) {
	const value = Number( count );
	if ( ! Number.isFinite( value ) ) {
		return DEFAULT_VIDEO_COUNT;
	}
	return Math.min(
		MAX_VIDEO_COUNT,
		Math.max( MIN_VIDEO_COUNT, Math.round( value ) )
	);
}

/**
 * Newest ready Stream videos, newest first.
 *
 * @param {number} count How many videos.
 * @return {Promise<Array<{uid: string, title?: string}>>} Playlist entries.
 */
export async function fetchLatestVideos( count ) {
	const items = await apiFetch( {
		path: addQueryArgs( '/wp/v2/media', {
			vbfc_only: 1,
			vbfc_status: 'ready',
			per_page: clampVideoCount( count ),
			orderby: 'date',
			order: 'desc',
			_fields: 'id,title,date,vbfc',
		} ),
	} );
	const videos = ( Array.isArray( items ) ? items : [] )
		.map( videoFromMediaItem )
		.filter( Boolean );
	cacheVideos( videos );
	return videos.map( entryFromVideo ).filter( Boolean );
}
