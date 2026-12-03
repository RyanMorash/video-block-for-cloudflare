/**
 * External dependencies
 */
import { useQuery } from '@tanstack/react-query';

/**
 * WordPress dependencies
 */
import { __, sprintf, _n } from '@wordpress/i18n';
import { Spinner } from '@wordpress/components';

/**
 * Internal dependencies
 */
import { getStorage } from '../../shared/api';

export function useStorage() {
	return useQuery( {
		queryKey: [ 'vbfc', 'storage' ],
		queryFn: getStorage,
		staleTime: 5 * 60 * 1000,
		retry: false,
	} );
}

function formatMinutes( minutes ) {
	const value = Math.round( Number( minutes ) || 0 );
	if ( value >= 120 ) {
		return sprintf(
			/* translators: %s: number of hours */
			__( '%s hours', 'video-block-for-cloudflare' ),
			( value / 60 ).toLocaleString( undefined, {
				maximumFractionDigits: 1,
			} )
		);
	}
	return sprintf(
		/* translators: %s: number of minutes */
		_n( '%s minute', '%s minutes', value, 'video-block-for-cloudflare' ),
		value.toLocaleString()
	);
}

/**
 * Storage usage meter (minutes stored vs. plan limit) from
 * `GET /vbfc/v1/settings/storage`.
 *
 * @param {Object}  props         Props.
 * @param {boolean} props.compact Compact rendering.
 * @return {Element|null} Meter.
 */
export default function StorageMeter( { compact = false } ) {
	const { data, isLoading, isError } = useStorage();

	if ( isLoading ) {
		return (
			<div className="vbfc-storage-meter is-loading">
				<Spinner />
			</div>
		);
	}
	if ( isError || ! data ) {
		return null;
	}

	const used =
		Number( data.totalStorageMinutes ?? data.total_storage_minutes ) || 0;
	const limit =
		Number(
			data.totalStorageMinutesLimit ?? data.total_storage_minutes_limit
		) || 0;
	const count = Number( data.videoCount ?? data.video_count ) || 0;
	const pct = limit > 0 ? Math.min( 100, ( used / limit ) * 100 ) : 0;
	let level = '';
	if ( pct >= 90 ) {
		level = 'is-critical';
	} else if ( pct >= 75 ) {
		level = 'is-warning';
	}

	return (
		<div
			className={ `vbfc-storage-meter ${ compact ? 'is-compact' : '' } ${ level }` }
		>
			<div className="vbfc-storage-meter__label">
				<strong>
					{ __( 'Storage', 'video-block-for-cloudflare' ) }
				</strong>
				<span>
					{ limit > 0
						? sprintf(
								/* translators: 1: used, 2: limit */
								__(
									'%1$s of %2$s used',
									'video-block-for-cloudflare'
								),
								formatMinutes( used ),
								formatMinutes( limit )
							)
						: sprintf(
								/* translators: %s: used amount */
								__( '%s stored', 'video-block-for-cloudflare' ),
								formatMinutes( used )
							) }
				</span>
			</div>
			{ limit > 0 && (
				<div
					className="vbfc-storage-meter__bar"
					role="meter"
					aria-valuemin={ 0 }
					aria-valuemax={ 100 }
					aria-valuenow={ Math.round( pct ) }
					aria-label={ __(
						'Storage used',
						'video-block-for-cloudflare'
					) }
				>
					<span style={ { width: `${ pct }%` } } />
				</div>
			) }
			{ ! compact && (
				<div className="vbfc-storage-meter__count">
					{ sprintf(
						/* translators: %s: number of videos */
						_n(
							'%s video',
							'%s videos',
							count,
							'video-block-for-cloudflare'
						),
						count.toLocaleString()
					) }
				</div>
			) }
		</div>
	);
}
