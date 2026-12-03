/**
 * Playlists list (#/playlists).
 */

/**
 * External dependencies
 */
import { useQuery, useQueryClient } from '@tanstack/react-query';

/**
 * WordPress dependencies
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import { DataViews, filterSortAndPaginate } from '@wordpress/dataviews';
import { Button, Flex, Card, CardBody } from '@wordpress/components';
import { useMemo, useState } from '@wordpress/element';
import { pencil, trash, plus, copy as copyIcon } from '@wordpress/icons';
import { dateI18n, getSettings as getDateSettings } from '@wordpress/date';

/**
 * Internal dependencies
 */
import { listPlaylists, deletePlaylist } from '../../../shared/api';
import { navigate } from '../../router';
import useNotices from '../../hooks/use-notices';
import FetchError from '../../components/fetch-error';
import { copyText } from '../../components/copy-button';
import { runLimited } from '../../utils';

export const PLAYLISTS_KEY = [ 'vbfc', 'playlists' ];

/**
 * Normalises the playlists REST response (array, or keyed object).
 *
 * @param {*} response Response.
 * @return {Array} Playlists.
 */
export function normalizePlaylists( response ) {
	if ( Array.isArray( response ) ) {
		return response;
	}
	if ( response && typeof response === 'object' ) {
		const source = response.playlists || response;
		return Object.values( source ).filter(
			( p ) => p && typeof p === 'object' && p.id
		);
	}
	return [];
}

export function formatUpdated( value ) {
	if ( ! value ) {
		return '—';
	}
	const date =
		typeof value === 'number' || /^\d+$/.test( String( value ) )
			? new Date( Number( value ) * 1000 )
			: value;
	return dateI18n( getDateSettings().formats.date, date );
}

function DeletePlaylistModal( { items, closeModal } ) {
	const queryClient = useQueryClient();
	const notices = useNotices();
	const [ busy, setBusy ] = useState( false );
	return (
		<div>
			<p>
				{ items.length === 1
					? sprintf(
							/* translators: %s: playlist title */
							__(
								'Delete the playlist “%s”? Blocks using it will show nothing.',
								'video-block-for-cloudflare'
							),
							items[ 0 ].title || items[ 0 ].id
						)
					: sprintf(
							/* translators: %d: number of playlists */
							__(
								'Delete %d playlists? Blocks using them will show nothing.',
								'video-block-for-cloudflare'
							),
							items.length
						) }
			</p>
			<Flex justify="flex-end">
				<Button
					variant="tertiary"
					onClick={ closeModal }
					disabled={ busy }
					__next40pxDefaultSize
				>
					{ __( 'Cancel', 'video-block-for-cloudflare' ) }
				</Button>
				<Button
					variant="primary"
					isDestructive
					isBusy={ busy }
					disabled={ busy }
					__next40pxDefaultSize
					onClick={ async () => {
						setBusy( true );
						const { fulfilled, rejected } = await runLimited(
							items,
							( p ) => deletePlaylist( p.id )
						);
						setBusy( false );
						if ( fulfilled.length ) {
							notices.success(
								sprintf(
									/* translators: %d: number of playlists */
									_n(
										'%d playlist deleted.',
										'%d playlists deleted.',
										fulfilled.length,
										'video-block-for-cloudflare'
									),
									fulfilled.length
								)
							);
						}
						if ( rejected.length ) {
							notices.error( rejected[ 0 ].error );
						}
						queryClient.invalidateQueries( {
							queryKey: PLAYLISTS_KEY,
						} );
						closeModal();
					} }
				>
					{ __( 'Delete', 'video-block-for-cloudflare' ) }
				</Button>
			</Flex>
		</div>
	);
}

export default function PlaylistsScreen() {
	const notices = useNotices();
	const { data, isLoading, isError, error, refetch } = useQuery( {
		queryKey: PLAYLISTS_KEY,
		queryFn: async () => normalizePlaylists( await listPlaylists() ),
	} );
	const [ view, setView ] = useState( {
		type: 'table',
		search: '',
		page: 1,
		perPage: 20,
		filters: [],
		sort: { field: 'updated', direction: 'desc' },
		titleField: 'title',
		fields: [ 'count', 'updated' ],
	} );

	const fields = useMemo(
		() => [
			{
				id: 'title',
				label: __( 'Title', 'video-block-for-cloudflare' ),
				type: 'text',
				enableHiding: false,
				enableGlobalSearch: true,
				getValue: ( { item } ) =>
					item.title ||
					__( '(untitled)', 'video-block-for-cloudflare' ),
				filterBy: false,
			},
			{
				id: 'count',
				label: __( 'Videos', 'video-block-for-cloudflare' ),
				type: 'integer',
				filterBy: false,
				getValue: ( { item } ) => ( item.entries || [] ).length,
			},
			{
				id: 'updated',
				label: __( 'Last updated', 'video-block-for-cloudflare' ),
				type: 'integer',
				filterBy: false,
				getValue: ( { item } ) => {
					const v = item.updated;
					return typeof v === 'number' ||
						/^\d+$/.test( String( v || '' ) )
						? Number( v )
						: Date.parse( v || '' ) / 1000 || 0;
				},
				render: ( { item } ) => formatUpdated( item.updated ),
			},
		],
		[]
	);

	const actions = useMemo(
		() => [
			{
				id: 'edit',
				label: __( 'Edit', 'video-block-for-cloudflare' ),
				icon: pencil,
				isPrimary: true,
				callback: ( [ item ] ) => navigate( `/playlists/${ item.id }` ),
			},
			{
				id: 'copy-id',
				label: __( 'Copy playlist ID', 'video-block-for-cloudflare' ),
				icon: copyIcon,
				callback: async ( [ item ] ) => {
					try {
						await copyText( item.id );
						notices.success(
							__(
								'Playlist ID copied.',
								'video-block-for-cloudflare'
							)
						);
					} catch ( e ) {
						notices.error( e );
					}
				},
			},
			{
				id: 'delete',
				label: __( 'Delete', 'video-block-for-cloudflare' ),
				icon: trash,
				supportsBulk: true,
				modalHeader: __(
					'Delete playlist',
					'video-block-for-cloudflare'
				),
				RenderModal: DeletePlaylistModal,
			},
		],
		[ notices ]
	);

	const { data: shown, paginationInfo } = useMemo(
		() => filterSortAndPaginate( data || [], view, fields ),
		[ data, view, fields ]
	);

	return (
		<div className="vbfc-screen vbfc-screen--playlists">
			<div className="vbfc-screen__header">
				<div>
					<h2>{ __( 'Playlists', 'video-block-for-cloudflare' ) }</h2>
					<p className="vbfc-help">
						{ __(
							'Group videos into playlists and show them with the “Cloudflare Stream Playlist” block.',
							'video-block-for-cloudflare'
						) }
					</p>
				</div>
				<Button
					variant="primary"
					icon={ plus }
					onClick={ () => navigate( '/playlists/new' ) }
					__next40pxDefaultSize
				>
					{ __( 'New playlist', 'video-block-for-cloudflare' ) }
				</Button>
			</div>
			{ isError && ! data ? (
				<FetchError error={ error } onRetry={ refetch } />
			) : (
				<Card>
					<CardBody>
						<DataViews
							view={ view }
							onChangeView={ setView }
							fields={ fields }
							data={ shown }
							actions={ actions }
							isLoading={ isLoading }
							getItemId={ ( item ) => String( item.id ) }
							paginationInfo={ paginationInfo }
							defaultLayouts={ { table: {} } }
							onClickItem={ ( item ) =>
								navigate( `/playlists/${ item.id }` )
							}
							isItemClickable={ () => true }
							searchLabel={ __(
								'Search playlists',
								'video-block-for-cloudflare'
							) }
							empty={
								<p className="vbfc-library__empty">
									{ __(
										'No playlists yet.',
										'video-block-for-cloudflare'
									) }
								</p>
							}
						/>
					</CardBody>
				</Card>
			) }
		</div>
	);
}
