/**
 * Stats screen (#/stats): period selector, totals, minutes-per-day chart and
 * top videos, from Cloudflare GraphQL analytics via `GET /vbfc/v1/stats`.
 */

/**
 * External dependencies
 */
import { useQuery } from '@tanstack/react-query';

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import {
	Card,
	CardBody,
	CardHeader,
	ExternalLink,
	Notice,
	SelectControl,
	Spinner,
} from '@wordpress/components';
import { useMemo, useState } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { getStats } from '../../../shared/api';
import FetchError from '../../components/fetch-error';
import StorageMeter from '../../components/storage-meter';
import { Link } from '../../router';
import BarChart from './chart';

const PERIODS = [
	{ value: '7', label: __( 'Last 7 days', 'video-block-for-cloudflare' ) },
	{ value: '30', label: __( 'Last 30 days', 'video-block-for-cloudflare' ) },
	{ value: '90', label: __( 'Last 90 days', 'video-block-for-cloudflare' ) },
];

function formatMinutes( value ) {
	return Number( value || 0 ).toLocaleString( undefined, {
		maximumFractionDigits: 1,
	} );
}

/**
 * Fills missing days with zeroes so the chart has a continuous axis.
 *
 * @param {Array}  byDay  [{date, minutes, views}].
 * @param {number} period Days.
 * @return {Array} [{date, value}].
 */
function fillDays( byDay, period ) {
	const map = {};
	( byDay || [] ).forEach( ( row ) => {
		map[ row.date ] = Number( row.minutes ) || 0;
	} );
	const days = [];
	const today = new Date();
	for ( let i = period - 1; i >= 0; i-- ) {
		const d = new Date(
			Date.UTC(
				today.getUTCFullYear(),
				today.getUTCMonth(),
				today.getUTCDate() - i
			)
		);
		const key = d.toISOString().slice( 0, 10 );
		days.push( { date: key, value: map[ key ] || 0 } );
	}
	return days;
}

function Kpi( { label, value } ) {
	return (
		<div className="vbfc-kpi">
			<span className="vbfc-kpi__label">{ label }</span>
			<span className="vbfc-kpi__value">{ value }</span>
		</div>
	);
}

export default function StatsScreen() {
	const [ period, setPeriod ] = useState( '30' );
	const { data, isLoading, isError, error, refetch, isFetching } = useQuery( {
		queryKey: [ 'vbfc', 'stats', period ],
		queryFn: () => getStats( { period: Number( period ) } ),
		staleTime: 10 * 60 * 1000,
	} );

	const series = useMemo(
		() =>
			data?.available ? fillDays( data.by_day, Number( period ) ) : [],
		[ data, period ]
	);

	return (
		<div className="vbfc-screen vbfc-screen--stats">
			<div className="vbfc-screen__header">
				<h2>{ __( 'Stats', 'video-block-for-cloudflare' ) }</h2>
				<SelectControl
					label={ __( 'Period', 'video-block-for-cloudflare' ) }
					hideLabelFromVision
					value={ period }
					options={ PERIODS }
					onChange={ setPeriod }
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				/>
			</div>

			{ isLoading && <Spinner /> }
			{ isError && <FetchError error={ error } onRetry={ refetch } /> }

			{ data && ! data.available && (
				<Notice status="warning" isDismissible={ false }>
					<p>
						{ __(
							'Statistics are not available. Your Cloudflare API token needs the “Account Analytics › Read” permission in addition to “Stream › Edit”.',
							'video-block-for-cloudflare'
						) }
					</p>
					{ data.error && (
						<p>
							<code>{ data.error }</code>
						</p>
					) }
					<p>
						<ExternalLink href="https://dash.cloudflare.com/profile/api-tokens">
							{ __(
								'Manage API tokens',
								'video-block-for-cloudflare'
							) }
						</ExternalLink>
					</p>
				</Notice>
			) }

			{ data?.available && (
				<div className={ isFetching ? 'is-fetching' : '' }>
					<div className="vbfc-kpis">
						<Kpi
							label={ __(
								'Minutes viewed',
								'video-block-for-cloudflare'
							) }
							value={ formatMinutes(
								data.totals?.minutes_viewed
							) }
						/>
						<Kpi
							label={ __(
								'Views',
								'video-block-for-cloudflare'
							) }
							value={ Number(
								data.totals?.views || 0
							).toLocaleString() }
						/>
						<Kpi
							label={ __(
								'Avg. minutes per view',
								'video-block-for-cloudflare'
							) }
							value={
								data.totals?.views
									? formatMinutes(
											data.totals.minutes_viewed /
												data.totals.views
										)
									: '—'
							}
						/>
					</div>
					<Card>
						<CardHeader>
							<h3>
								{ __(
									'Minutes viewed per day',
									'video-block-for-cloudflare'
								) }
							</h3>
						</CardHeader>
						<CardBody>
							<BarChart
								data={ series }
								label={ __(
									'Minutes viewed',
									'video-block-for-cloudflare'
								) }
								format={ formatMinutes }
							/>
						</CardBody>
					</Card>
					<Card>
						<CardHeader>
							<h3>
								{ __(
									'Top videos',
									'video-block-for-cloudflare'
								) }
							</h3>
						</CardHeader>
						<CardBody>
							{ data.top?.length ? (
								<table className="widefat striped vbfc-top-videos">
									<thead>
										<tr>
											<th scope="col">
												{ __(
													'Video',
													'video-block-for-cloudflare'
												) }
											</th>
											<th scope="col" className="num">
												{ __(
													'Minutes viewed',
													'video-block-for-cloudflare'
												) }
											</th>
											<th scope="col" className="num">
												{ __(
													'Views',
													'video-block-for-cloudflare'
												) }
											</th>
										</tr>
									</thead>
									<tbody>
										{ data.top.map( ( row ) => (
											<tr key={ row.uid }>
												<td>
													{ row.attachment_id ? (
														<Link
															to={ `/video/${ row.attachment_id }` }
														>
															{ row.title ||
																row.uid }
														</Link>
													) : (
														<span>
															{ row.title || (
																<code>
																	{ row.uid }
																</code>
															) }{ ' ' }
															<em>
																{ __(
																	'(not in Media Library)',
																	'video-block-for-cloudflare'
																) }
															</em>
														</span>
													) }
												</td>
												<td className="num">
													{ formatMinutes(
														row.minutes
													) }
												</td>
												<td className="num">
													{ Number(
														row.views || 0
													).toLocaleString() }
												</td>
											</tr>
										) ) }
									</tbody>
								</table>
							) : (
								<p className="vbfc-help">
									{ __(
										'No views in this period yet.',
										'video-block-for-cloudflare'
									) }
								</p>
							) }
						</CardBody>
					</Card>
				</div>
			) }

			<Card>
				<CardBody>
					<StorageMeter />
				</CardBody>
			</Card>
		</div>
	);
}
