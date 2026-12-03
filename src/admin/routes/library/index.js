/**
 * Library screen: Stream videos (DataViews table + grid), Local videos and
 * Import from Cloudflare tabs.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later).
 */

/**
 * External dependencies
 */
import { useQueryClient } from '@tanstack/react-query';

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { DataViews } from '@wordpress/dataviews';
import { useState, useMemo, useCallback } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { CaptionsModal } from '../../../components';
import { Link, navigate } from '../../router';
import {
	useMediaQuery,
	useLiveStatus,
	LIBRARY_KEY,
} from '../../hooks/use-library';
import usePersistedView from '../../hooks/use-persisted-view';
import useUploadQueue from '../../hooks/use-upload-queue';
import UploadQueue from '../../components/upload-queue';
import UploadDropzone from '../../components/upload-dropzone';
import FetchError from '../../components/fetch-error';
import { getLibraryFields } from './fields';
import { useLibraryActions } from './actions';
import LocalVideos from './local-videos';
import ImportPanel from './import-panel';

const PER_PAGE_SIZES = [ 12, 24, 48, 96 ];

export const DEFAULT_LAYOUTS = {
	grid: {
		fields: [ 'status', 'duration' ],
		layout: { badgeFields: [ 'status' ], previewSize: 230 },
	},
	table: {
		fields: [ 'status', 'duration', 'privacy', 'date', 'size' ],
		layout: {
			styles: {
				thumbnail: { width: 96 },
				duration: { width: 90 },
				status: { width: 150 },
			},
		},
	},
};

const DEFAULT_VIEW = {
	type: 'grid',
	search: '',
	page: 1,
	perPage: 24,
	filters: [],
	sort: { field: 'date', direction: 'desc' },
	titleField: 'title',
	mediaField: 'thumbnail',
	fields: DEFAULT_LAYOUTS.grid.fields,
	layout: DEFAULT_LAYOUTS.grid.layout,
};

function LibraryTabs( { tab } ) {
	const tabs = [
		{
			id: 'videos',
			path: '/library',
			label: __(
				'Cloudflare Stream videos',
				'video-block-for-cloudflare'
			),
		},
		{
			id: 'local',
			path: '/library/local',
			label: __( 'Local videos', 'video-block-for-cloudflare' ),
		},
		{
			id: 'import',
			path: '/library/import',
			label: __( 'Import from Cloudflare', 'video-block-for-cloudflare' ),
		},
	];
	return (
		<nav
			className="vbfc-subtabs"
			aria-label={ __( 'Library views', 'video-block-for-cloudflare' ) }
		>
			{ tabs.map( ( t ) => (
				<Link
					key={ t.id }
					to={ t.path }
					className={ `vbfc-subtabs__tab ${ t.id === tab ? 'is-active' : '' }` }
					aria-current={ t.id === tab ? 'page' : undefined }
				>
					{ t.label }
				</Link>
			) ) }
		</nav>
	);
}

function StreamVideos() {
	const queryClient = useQueryClient();
	const [ view, setView ] = usePersistedView( 'library', DEFAULT_VIEW );
	const [ captionsItem, setCaptionsItem ] = useState( null );
	const uploads = useUploadQueue();
	const fields = useMemo( () => getLibraryFields(), [] );
	const onManageCaptions = useCallback(
		( item ) => setCaptionsItem( item ),
		[]
	);
	const actions = useLibraryActions( { onManageCaptions } );

	const { data, isLoading, isFetching, isError, error, refetch } =
		useMediaQuery( view, {
			vbfc_only: 1,
		} );
	const items = useLiveStatus( data?.items || [] );

	const isEmptyLibrary =
		! isLoading &&
		! isError &&
		data &&
		data.total === 0 &&
		! view.search &&
		! ( view.filters || [] ).length &&
		! uploads.length;

	if ( isError && ! data ) {
		return <FetchError error={ error } onRetry={ refetch } />;
	}

	return (
		<>
			<UploadQueue />
			{ isEmptyLibrary ? (
				<UploadDropzone
					title={ __(
						'Add your first video',
						'video-block-for-cloudflare'
					) }
				/>
			) : (
				<div
					className={ `vbfc-library ${ isFetching ? 'is-fetching' : '' }` }
				>
					<DataViews
						view={ view }
						onChangeView={ setView }
						fields={ fields }
						data={ items }
						actions={ actions }
						isLoading={ isLoading }
						getItemId={ ( item ) => item.id }
						paginationInfo={ {
							totalItems: data?.total || 0,
							totalPages: data?.totalPages || 0,
						} }
						defaultLayouts={ DEFAULT_LAYOUTS }
						config={ { perPageSizes: PER_PAGE_SIZES } }
						searchLabel={ __(
							'Search videos',
							'video-block-for-cloudflare'
						) }
						onClickItem={ ( item ) =>
							navigate( `/video/${ item.attachmentId }` )
						}
						isItemClickable={ () => true }
						empty={
							<p className="vbfc-library__empty">
								{ __(
									'No videos match your search.',
									'video-block-for-cloudflare'
								) }
							</p>
						}
					/>
				</div>
			) }
			{ captionsItem && (
				<CaptionsModal
					attachmentId={ captionsItem.attachmentId }
					uid={ captionsItem.uid }
					onClose={ () => setCaptionsItem( null ) }
					onChange={ () => {
						queryClient.invalidateQueries( {
							queryKey: [
								'vbfc',
								'video',
								captionsItem.attachmentId,
							],
						} );
						queryClient.invalidateQueries( {
							queryKey: LIBRARY_KEY,
						} );
					} }
				/>
			) }
		</>
	);
}

/**
 * @param {Object} props     Props.
 * @param {string} props.tab Active tab: videos | local | import.
 * @return {Element} Screen.
 */
export default function LibraryScreen( { tab = 'videos' } ) {
	return (
		<div className="vbfc-screen vbfc-screen--library">
			<LibraryTabs tab={ tab } />
			{ tab === 'videos' && <StreamVideos /> }
			{ tab === 'local' && <LocalVideos /> }
			{ tab === 'import' && <ImportPanel /> }
		</div>
	);
}
