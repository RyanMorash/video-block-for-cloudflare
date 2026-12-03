/**
 * "Import from Cloudflare" tab: lists videos in the Cloudflare Stream account
 * that have no Media Library item yet, and imports them (single/bulk), plus
 * an "import by URL or video ID" form (Stream URL/UID or any public video URL
 * which Cloudflare copies).
 */

/**
 * External dependencies
 */
import { useInfiniteQuery, useQueryClient } from '@tanstack/react-query';

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';
import { DataViews, filterSortAndPaginate } from '@wordpress/dataviews';
import {
	Button,
	Card,
	CardBody,
	CardHeader,
	TextControl,
	ToggleControl,
	Flex,
	FlexBlock,
	FlexItem,
} from '@wordpress/components';
import { useMemo, useState, useEffect } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { listRemoteVideos, importVideo } from '../../../shared/api';
import { parseUidFromUrl, thumbnailUrl } from '../../../shared/url';
import { navigate } from '../../router';
import useNotices from '../../hooks/use-notices';
import { LIBRARY_KEY } from '../../hooks/use-library';
import FetchError from '../../components/fetch-error';
import StatusBadge from '../../components/status-badge';
import { Thumbnail, formatDate } from './fields';
import { useRemoteActions } from './actions';
import { formatDuration } from '../../../shared/format';

const PAGE_LIMIT = 100;

function normalizeRemote( video ) {
	const uid = video.uid || '';
	const isPrivate = !! video.requireSignedURLs;
	const state = video.status?.state || video.status || 'queued';
	return {
		id: uid,
		uid,
		title: video.meta?.name || video.title || uid,
		thumbnail: isPrivate
			? ''
			: video.thumbnail || thumbnailUrl( uid, { height: 180 } ),
		duration: Number( video.duration ) > 0 ? Number( video.duration ) : 0,
		status: typeof state === 'string' ? state : 'queued',
		pct: Number( video.status?.pctComplete ) || 0,
		error: video.status?.errorReasonText || '',
		date: video.created || video.uploaded || '',
		size: Number( video.size ) || 0,
		isPrivate,
		isLocal: false,
		attachmentId: Number( video.attachment_id ) || 0,
		imported: video.attachment_id ? 'yes' : 'no',
	};
}

function getRemoteFields() {
	return [
		{
			id: 'thumbnail',
			label: __( 'Thumbnail', 'video-block-for-cloudflare' ),
			type: 'media',
			render: Thumbnail,
			enableSorting: false,
			enableHiding: false,
			filterBy: false,
		},
		{
			id: 'title',
			label: __( 'Name', 'video-block-for-cloudflare' ),
			type: 'text',
			enableHiding: false,
			enableGlobalSearch: true,
			getValue: ( { item } ) => item.title,
			filterBy: false,
		},
		{
			id: 'status',
			label: __( 'Status', 'video-block-for-cloudflare' ),
			enableSorting: false,
			filterBy: false,
			getValue: ( { item } ) => item.status,
			render: ( { item } ) => (
				<StatusBadge
					status={ item.status }
					pct={ item.pct }
					error={ item.error }
				/>
			),
		},
		{
			id: 'imported',
			label: __( 'In Media Library', 'video-block-for-cloudflare' ),
			elements: [
				{
					value: 'yes',
					label: __( 'Imported', 'video-block-for-cloudflare' ),
				},
				{
					value: 'no',
					label: __( 'Not imported', 'video-block-for-cloudflare' ),
				},
			],
			filterBy: { operators: [ 'is' ] },
			enableSorting: false,
			getValue: ( { item } ) => item.imported,
		},
		{
			id: 'duration',
			label: __( 'Duration', 'video-block-for-cloudflare' ),
			type: 'number',
			filterBy: false,
			getValue: ( { item } ) => item.duration,
			render: ( { item } ) =>
				item.duration > 0 ? formatDuration( item.duration ) : '—',
		},
		{
			id: 'date',
			label: __( 'Uploaded', 'video-block-for-cloudflare' ),
			type: 'datetime',
			filterBy: false,
			getValue: ( { item } ) => item.date,
			render: ( { item } ) => formatDate( item.date ),
		},
	];
}

const DEFAULT_LAYOUTS = {
	table: {
		fields: [ 'status', 'imported', 'duration', 'date' ],
		layout: { styles: { thumbnail: { width: 96 } } },
	},
	grid: {
		fields: [ 'imported', 'duration' ],
		layout: { badgeFields: [ 'imported' ], previewSize: 230 },
	},
};

function ImportByUrl() {
	const queryClient = useQueryClient();
	const notices = useNotices();
	const [ value, setValue ] = useState( '' );
	const [ busy, setBusy ] = useState( false );

	const onSubmit = async ( event ) => {
		event.preventDefault();
		const input = value.trim();
		if ( ! input ) {
			return;
		}
		const uid = parseUidFromUrl( input );
		let payload = null;
		if ( uid ) {
			payload = { uid };
		} else if ( /^https?:\/\//i.test( input ) ) {
			payload = { url: input };
		} else {
			notices.error(
				__(
					'Enter a Cloudflare Stream URL, a 32-character video ID, or a public video URL.',
					'video-block-for-cloudflare'
				)
			);
			return;
		}
		setBusy( true );
		try {
			const video = await importVideo( payload );
			queryClient.invalidateQueries( { queryKey: LIBRARY_KEY } );
			queryClient.invalidateQueries( { queryKey: [ 'vbfc', 'remote' ] } );
			setValue( '' );
			notices.success(
				uid
					? __( 'Video imported.', 'video-block-for-cloudflare' )
					: __(
							'Cloudflare is copying the video. It will be ready shortly.',
							'video-block-for-cloudflare'
						)
			);
			if ( video?.id ) {
				navigate( `/video/${ video.id }` );
			}
		} catch ( error ) {
			notices.error( error );
		} finally {
			setBusy( false );
		}
	};

	return (
		<Card className="vbfc-import-url">
			<CardHeader>
				<h2>
					{ __(
						'Import by URL or video ID',
						'video-block-for-cloudflare'
					) }
				</h2>
			</CardHeader>
			<CardBody>
				<form onSubmit={ onSubmit }>
					<Flex align="flex-end">
						<FlexBlock>
							<TextControl
								label={ __(
									'Video URL or ID',
									'video-block-for-cloudflare'
								) }
								value={ value }
								onChange={ setValue }
								placeholder="https://customer-….cloudflarestream.com/…/watch"
								help={ __(
									'Stream URLs and IDs are linked as-is. Other public video URLs (e.g. an MP4) are copied into Cloudflare Stream.',
									'video-block-for-cloudflare'
								) }
								__next40pxDefaultSize
								__nextHasNoMarginBottom
							/>
						</FlexBlock>
						<FlexItem>
							<Button
								type="submit"
								variant="secondary"
								isBusy={ busy }
								disabled={ busy || ! value.trim() }
								__next40pxDefaultSize
							>
								{ __( 'Import', 'video-block-for-cloudflare' ) }
							</Button>
						</FlexItem>
					</Flex>
				</form>
			</CardBody>
		</Card>
	);
}

export default function ImportPanel() {
	const [ showImported, setShowImported ] = useState( false );
	const [ view, setView ] = useState( {
		type: 'table',
		search: '',
		page: 1,
		perPage: 24,
		filters: [],
		sort: { field: 'date', direction: 'desc' },
		titleField: 'title',
		mediaField: 'thumbnail',
		fields: DEFAULT_LAYOUTS.table.fields,
		layout: DEFAULT_LAYOUTS.table.layout,
	} );
	const search = useDebouncedValue( view.search || '' );
	const fields = useMemo( () => getRemoteFields(), [] );
	const actions = useRemoteActions();

	const query = useInfiniteQuery( {
		queryKey: [ 'vbfc', 'remote', search ],
		initialPageParam: '',
		queryFn: async ( { pageParam } ) => {
			const args = { limit: PAGE_LIMIT, asc: true };
			if ( search ) {
				args.search = search;
			}
			if ( pageParam ) {
				args.after = pageParam;
			}
			const response = await listRemoteVideos( args );
			const videos = Array.isArray( response )
				? response
				: response?.videos || response?.result || [];
			return {
				videos,
				total: Array.isArray( response )
					? null
					: ( response?.total ?? null ),
			};
		},
		getNextPageParam: ( lastPage ) => {
			if ( ! lastPage || lastPage.videos.length < PAGE_LIMIT ) {
				return undefined;
			}
			const last = lastPage.videos[ lastPage.videos.length - 1 ];
			return last?.created || undefined;
		},
	} );

	const allItems = useMemo( () => {
		const seen = new Set();
		const items = [];
		( query.data?.pages || [] ).forEach( ( page ) =>
			page.videos.forEach( ( video ) => {
				if ( video?.uid && ! seen.has( video.uid ) ) {
					seen.add( video.uid );
					items.push( normalizeRemote( video ) );
				}
			} )
		);
		return showImported
			? items
			: items.filter( ( item ) => ! item.attachmentId );
	}, [ query.data, showImported ] );

	// Search is applied server-side; filters/sort/pagination client-side.
	const { data: shown, paginationInfo } = useMemo(
		() =>
			filterSortAndPaginate( allItems, { ...view, search: '' }, fields ),
		[ allItems, view, fields ]
	);

	const total = query.data?.pages?.[ 0 ]?.total;

	return (
		<div className="vbfc-import-panel">
			<ImportByUrl />
			<Card className="vbfc-import-panel__remote">
				<CardHeader>
					<h2>
						{ __(
							'Videos in your Cloudflare account',
							'video-block-for-cloudflare'
						) }
					</h2>
					<ToggleControl
						label={ __(
							'Show already imported',
							'video-block-for-cloudflare'
						) }
						checked={ showImported }
						onChange={ setShowImported }
						__nextHasNoMarginBottom
					/>
				</CardHeader>
				<CardBody>
					{ query.isError && ! query.data ? (
						<FetchError
							error={ query.error }
							onRetry={ query.refetch }
						/>
					) : (
						<>
							{ typeof total === 'number' && (
								<p className="vbfc-import-panel__summary">
									{ sprintf(
										/* translators: %d: number of videos in the Cloudflare account */
										__(
											'%d videos in your Cloudflare Stream account.',
											'video-block-for-cloudflare'
										),
										total
									) }
								</p>
							) }
							<DataViews
								view={ view }
								onChangeView={ setView }
								fields={ fields }
								data={ shown }
								actions={ actions }
								isLoading={ query.isLoading }
								getItemId={ ( item ) => item.id }
								paginationInfo={ paginationInfo }
								defaultLayouts={ DEFAULT_LAYOUTS }
								config={ { perPageSizes: [ 12, 24, 48, 96 ] } }
								searchLabel={ __(
									'Search Cloudflare videos',
									'video-block-for-cloudflare'
								) }
								empty={
									<p className="vbfc-library__empty">
										{ showImported
											? __(
													'No videos found in your Cloudflare Stream account.',
													'video-block-for-cloudflare'
												)
											: __(
													'Every Cloudflare Stream video is already in your Media Library.',
													'video-block-for-cloudflare'
												) }
									</p>
								}
							/>
							{ query.hasNextPage && (
								<Flex
									justify="center"
									className="vbfc-import-panel__more"
								>
									<Button
										variant="secondary"
										onClick={ () => query.fetchNextPage() }
										isBusy={ query.isFetchingNextPage }
										disabled={ query.isFetchingNextPage }
										__next40pxDefaultSize
									>
										{ __(
											'Load more videos',
											'video-block-for-cloudflare'
										) }
									</Button>
								</Flex>
							) }
						</>
					) }
				</CardBody>
			</Card>
		</div>
	);
}

function useDebouncedValue( value, delay = 400 ) {
	const [ debounced, setDebounced ] = useState( value );
	useEffect( () => {
		const timer = setTimeout( () => setDebounced( value ), delay );
		return () => clearTimeout( timer );
	}, [ value, delay ] );
	return debounced;
}
