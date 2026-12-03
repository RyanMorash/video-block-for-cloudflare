/**
 * "Local videos" tab: video attachments stored on this site that are not yet
 * on Cloudflare Stream, with a (bulk) "Upload to Cloudflare Stream" action.
 */

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { DataViews } from '@wordpress/dataviews';
import { useMemo } from '@wordpress/element';
import { Notice } from '@wordpress/components';

/**
 * Internal dependencies
 */
import { useMediaQuery } from '../../hooks/use-library';
import usePersistedView from '../../hooks/use-persisted-view';
import FetchError from '../../components/fetch-error';
import { getLocalFields } from './fields';
import { useLocalActions } from './actions';

const DEFAULT_LAYOUTS = {
	table: {
		fields: [ 'filename', 'duration', 'size', 'date' ],
		layout: { styles: { thumbnail: { width: 96 } } },
	},
	grid: {
		fields: [ 'duration', 'size' ],
		layout: { previewSize: 230 },
	},
};

const DEFAULT_VIEW = {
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
};

export default function LocalVideos() {
	const [ view, setView ] = usePersistedView( 'local', DEFAULT_VIEW );
	const fields = useMemo( () => getLocalFields(), [] );
	const actions = useLocalActions();
	const { data, isLoading, isError, error, refetch } = useMediaQuery( view, {
		media_type: 'video',
		vbfc_local: 1,
	} );

	if ( isError && ! data ) {
		return <FetchError error={ error } onRetry={ refetch } />;
	}

	return (
		<div className="vbfc-library vbfc-library--local">
			<Notice
				status="info"
				isDismissible={ false }
				className="vbfc-library__intro"
			>
				{ __(
					'These videos are stored on your own server. Upload them to Cloudflare Stream for adaptive streaming; the Media Library item is kept and existing embeds switch to the Stream player.',
					'video-block-for-cloudflare'
				) }
			</Notice>
			<DataViews
				view={ view }
				onChangeView={ setView }
				fields={ fields }
				data={ data?.items || [] }
				actions={ actions }
				isLoading={ isLoading }
				getItemId={ ( item ) => item.id }
				paginationInfo={ {
					totalItems: data?.total || 0,
					totalPages: data?.totalPages || 0,
				} }
				defaultLayouts={ DEFAULT_LAYOUTS }
				config={ { perPageSizes: [ 12, 24, 48, 96 ] } }
				searchLabel={ __(
					'Search local videos',
					'video-block-for-cloudflare'
				) }
				empty={
					<p className="vbfc-library__empty">
						{ __(
							'All of your video files are already on Cloudflare Stream.',
							'video-block-for-cloudflare'
						) }
					</p>
				}
			/>
		</div>
	);
}
