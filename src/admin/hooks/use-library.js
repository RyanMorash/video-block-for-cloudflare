/**
 * Library data: `/wp/v2/media` listing with totals from `X-WP-Total`, plus
 * live processing status polling for rows that are not final yet.
 */

/**
 * External dependencies
 */
import {
	useQuery,
	useQueryClient,
	keepPreviousData,
} from '@tanstack/react-query';

/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';
import { useEffect, useMemo, useRef } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { getVideoStatus } from '../../shared/api';
import {
	normalizeMediaItem,
	isProcessingStatus,
	videoToRowPatch,
} from '../utils';

export const LIBRARY_KEY = [ 'vbfc', 'library' ];

/**
 * Maps a DataViews view to `/wp/v2/media` query args.
 *
 * @param {Object} view DataViews view.
 * @param {Object} base Base args (e.g. vbfc_only / vbfc_local).
 * @return {Object} Query args.
 */
export function viewToMediaQuery( view, base ) {
	const query = {
		...base,
		per_page: view.perPage || 20,
		page: view.page || 1,
		context: 'edit',
	};
	if ( view.search ) {
		query.search = view.search;
	}
	if ( view.sort?.field ) {
		const map = { title: 'title', date: 'date', filename: 'slug' };
		if ( map[ view.sort.field ] ) {
			query.orderby = map[ view.sort.field ];
			query.order = view.sort.direction === 'asc' ? 'asc' : 'desc';
		}
	}
	( view.filters || [] ).forEach( ( filter ) => {
		const value = Array.isArray( filter.value )
			? filter.value[ 0 ]
			: filter.value;
		if ( value === undefined || value === null || value === '' ) {
			return;
		}
		if ( filter.field === 'privacy' && filter.operator === 'is' ) {
			query.vbfc_privacy = value;
		}
		if ( filter.field === 'status' && filter.operator === 'is' ) {
			query.vbfc_status = value;
		}
		if ( filter.field === 'date' ) {
			const iso = new Date( value ).toISOString();
			if ( filter.operator === 'before' ) {
				query.before = iso;
			} else if ( filter.operator === 'after' ) {
				query.after = iso;
			}
		}
	} );
	return query;
}

/**
 * Fetches one page of media.
 *
 * @param {Object} query Query args.
 * @return {Promise<{items: Array, total: number, totalPages: number}>} Page.
 */
export async function fetchMediaPage( query ) {
	const response = await apiFetch( {
		path: addQueryArgs( '/wp/v2/media', query ),
		parse: false,
	} );
	const items = await response.json();
	const total = parseInt( response.headers.get( 'X-WP-Total' ), 10 ) || 0;
	const totalPages =
		parseInt( response.headers.get( 'X-WP-TotalPages' ), 10 ) ||
		( total ? Math.ceil( total / ( query.per_page || 20 ) ) : 0 );
	return {
		items: Array.isArray( items ) ? items.map( normalizeMediaItem ) : [],
		total,
		totalPages,
	};
}

/**
 * Library page query.
 *
 * @param {Object} view DataViews view.
 * @param {Object} base Base query args.
 * @return {Object} React Query result.
 */
export function useMediaQuery( view, base ) {
	const query = viewToMediaQuery( view, base );
	return useQuery( {
		queryKey: [ ...LIBRARY_KEY, query ],
		queryFn: () => fetchMediaPage( query ),
		placeholderData: keepPreviousData,
	} );
}

/**
 * Polls `/videos/{id}/status` for processing rows and merges results.
 *
 * Polls every 5 s for the first minute, then every 15 s, and stops after
 * 15 minutes (VideoPress parity). When a row turns final the library list
 * is invalidated so posters/durations refresh.
 *
 * @param {Array} items Rows.
 * @return {Array} Rows with live status merged in.
 */
export function useLiveStatus( items ) {
	const queryClient = useQueryClient();
	const processingIds = useMemo(
		() =>
			items
				.filter(
					( item ) =>
						! item.isLocal && isProcessingStatus( item.status )
				)
				.map( ( item ) => item.attachmentId )
				.sort( ( a, b ) => a - b ),
		[ items ]
	);
	const startedAt = useRef( Date.now() );
	const key = processingIds.join( ',' );

	useEffect( () => {
		startedAt.current = Date.now();
	}, [ key ] );

	const { data: statuses } = useQuery( {
		queryKey: [ 'vbfc', 'statuses', key ],
		enabled: processingIds.length > 0,
		queryFn: async () => {
			const results = await Promise.allSettled(
				processingIds.map( ( id ) => getVideoStatus( id ) )
			);
			const map = {};
			results.forEach( ( result, i ) => {
				if ( result.status === 'fulfilled' && result.value ) {
					map[ processingIds[ i ] ] = result.value;
				}
			} );
			return map;
		},
		refetchInterval: () => {
			const elapsed = Date.now() - startedAt.current;
			if ( elapsed > 15 * 60 * 1000 ) {
				return false;
			}
			return elapsed > 60 * 1000 ? 15000 : 5000;
		},
		refetchOnWindowFocus: true,
		staleTime: 0,
	} );

	const anyFinal = useMemo(
		() =>
			!! statuses &&
			Object.values( statuses ).some(
				( s ) => s && ! isProcessingStatus( s.status )
			),
		[ statuses ]
	);

	useEffect( () => {
		if ( anyFinal ) {
			queryClient.invalidateQueries( { queryKey: LIBRARY_KEY } );
		}
	}, [ anyFinal, queryClient ] );

	return useMemo( () => {
		if ( ! statuses ) {
			return items;
		}
		return items.map( ( item ) =>
			statuses[ item.attachmentId ]
				? {
						...item,
						...videoToRowPatch( statuses[ item.attachmentId ] ),
					}
				: item
		);
	}, [ items, statuses ] );
}
