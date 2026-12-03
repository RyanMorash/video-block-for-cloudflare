/**
 * DataViews field definitions for the library.
 *
 * Portions adapted from Jetpack VideoPress (GPL-2.0-or-later).
 */

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { dateI18n, getSettings as getDateSettings } from '@wordpress/date';
import { Icon, video as videoIcon, lock } from '@wordpress/icons';

/**
 * Internal dependencies
 */
import { formatDuration, formatBytes } from '../../../shared/format';
import StatusBadge from '../../components/status-badge';

export const PRIVACY_OPTIONS = [
	{ value: 2, label: __( 'Site default', 'video-block-for-cloudflare' ) },
	{ value: 0, label: __( 'Public', 'video-block-for-cloudflare' ) },
	{ value: 1, label: __( 'Private', 'video-block-for-cloudflare' ) },
];

export const STATUS_FILTER_OPTIONS = [
	{ value: 'ready', label: __( 'Ready', 'video-block-for-cloudflare' ) },
	{
		value: 'processing',
		label: __( 'Processing', 'video-block-for-cloudflare' ),
	},
	{ value: 'error', label: __( 'Failed', 'video-block-for-cloudflare' ) },
];

export function Thumbnail( { item } ) {
	const isProcessing =
		! item.isLocal && item.status !== 'ready' && item.status !== 'error';
	return (
		<div className="vbfc-thumbnail">
			{ item.thumbnail ? (
				<img
					src={ item.thumbnail }
					alt=""
					loading="lazy"
					decoding="async"
					onError={ ( event ) => {
						event.currentTarget.style.visibility = 'hidden';
					} }
				/>
			) : (
				<span className="vbfc-thumbnail__placeholder">
					<Icon
						icon={ item.isPrivate ? lock : videoIcon }
						size={ 32 }
					/>
				</span>
			) }
			{ item.duration > 0 && (
				<span className="vbfc-thumbnail__duration">
					{ formatDuration( item.duration ) }
				</span>
			) }
			{ isProcessing && (
				<span className="vbfc-thumbnail__progress" aria-hidden="true">
					<span
						style={ {
							width: `${ Math.max( 5, item.pct || 0 ) }%`,
						} }
					/>
				</span>
			) }
		</div>
	);
}

export function formatDate( value ) {
	if ( ! value ) {
		return '';
	}
	return dateI18n( getDateSettings().formats.date, value );
}

function privacyLabel( value ) {
	const option = PRIVACY_OPTIONS.find( ( o ) => o.value === Number( value ) );
	return option ? option.label : '';
}

/**
 * Library (Stream videos) fields.
 *
 * @return {Array} Fields.
 */
export function getLibraryFields() {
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
			label: __( 'Title', 'video-block-for-cloudflare' ),
			type: 'text',
			enableHiding: false,
			enableGlobalSearch: true,
			getValue: ( { item } ) => item.title,
			render: ( { item } ) => (
				<span className="vbfc-library__title">
					{ item.title ||
						__( '(no title)', 'video-block-for-cloudflare' ) }
				</span>
			),
			filterBy: false,
		},
		{
			id: 'status',
			label: __( 'Status', 'video-block-for-cloudflare' ),
			elements: STATUS_FILTER_OPTIONS,
			filterBy: { operators: [ 'is' ] },
			enableSorting: false,
			getValue: ( { item } ) =>
				[ 'ready', 'error' ].includes( item.status )
					? item.status
					: 'processing',
			render: ( { item } ) => (
				<StatusBadge
					status={ item.status }
					pct={ item.pct }
					error={ item.error }
				/>
			),
		},
		{
			id: 'duration',
			label: __( 'Duration', 'video-block-for-cloudflare' ),
			enableSorting: false,
			filterBy: false,
			getValue: ( { item } ) => item.duration,
			render: ( { item } ) =>
				item.duration > 0 ? formatDuration( item.duration ) : '—',
		},
		{
			id: 'privacy',
			label: __( 'Privacy', 'video-block-for-cloudflare' ),
			elements: PRIVACY_OPTIONS,
			filterBy: { operators: [ 'is' ] },
			enableSorting: false,
			getValue: ( { item } ) => item.privacy,
			render: ( { item } ) => (
				<span className="vbfc-library__privacy">
					{ privacyLabel( item.privacy ) }
					{ item.privacy === 2 && item.isPrivate && (
						<span className="vbfc-library__privacy-effective">
							{ ' ' }
							{ __( '(private)', 'video-block-for-cloudflare' ) }
						</span>
					) }
				</span>
			),
		},
		{
			id: 'date',
			label: __( 'Upload date', 'video-block-for-cloudflare' ),
			type: 'datetime',
			filterBy: { operators: [ 'before', 'after' ] },
			getValue: ( { item } ) => item.date,
			render: ( { item } ) => formatDate( item.date ),
		},
		{
			id: 'size',
			label: __( 'File size', 'video-block-for-cloudflare' ),
			enableSorting: false,
			filterBy: false,
			getValue: ( { item } ) => item.size,
			render: ( { item } ) =>
				item.size ? formatBytes( item.size ) : '—',
		},
		{
			id: 'dimensions',
			label: __( 'Dimensions', 'video-block-for-cloudflare' ),
			enableSorting: false,
			filterBy: false,
			getValue: ( { item } ) =>
				item.width && item.height
					? `${ item.width }×${ item.height }`
					: '',
			render: ( { item } ) =>
				item.width && item.height
					? `${ item.width } × ${ item.height }`
					: '—',
		},
	];
}

/**
 * Local (not yet promoted) video fields.
 *
 * @return {Array} Fields.
 */
export function getLocalFields() {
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
			label: __( 'Title', 'video-block-for-cloudflare' ),
			type: 'text',
			enableHiding: false,
			getValue: ( { item } ) => item.title,
			filterBy: false,
		},
		{
			id: 'filename',
			label: __( 'File name', 'video-block-for-cloudflare' ),
			getValue: ( { item } ) => item.filename,
			filterBy: false,
		},
		{
			id: 'duration',
			label: __( 'Duration', 'video-block-for-cloudflare' ),
			enableSorting: false,
			filterBy: false,
			getValue: ( { item } ) => item.duration,
			render: ( { item } ) =>
				item.duration > 0 ? formatDuration( item.duration ) : '—',
		},
		{
			id: 'size',
			label: __( 'File size', 'video-block-for-cloudflare' ),
			enableSorting: false,
			filterBy: false,
			getValue: ( { item } ) => item.size,
			render: ( { item } ) =>
				item.size ? formatBytes( item.size ) : '—',
		},
		{
			id: 'date',
			label: __( 'Upload date', 'video-block-for-cloudflare' ),
			type: 'datetime',
			filterBy: { operators: [ 'before', 'after' ] },
			getValue: ( { item } ) => item.date,
			render: ( { item } ) => formatDate( item.date ),
		},
	];
}
